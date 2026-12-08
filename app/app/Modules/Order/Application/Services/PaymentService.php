<?php

declare(strict_types=1);

namespace App\Modules\Order\Application\Services;

use App\Modules\Cart\Domain\Models\Cart;
use App\Modules\Order\Domain\Enums\OrderStatus;
use App\Modules\Order\Domain\Enums\PaymentStatus;
use App\Modules\Order\Domain\Models\Order;
use App\Modules\Order\Domain\Models\Payment;
use App\Modules\Order\Domain\TestPaymentEnvironment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PaymentService
{
    public function startAttempt(int $orderId, bool $test): Payment
    {
        return DB::transaction(static function () use ($orderId, $test): Payment {
            $order = Order::query()->lockForUpdate()->findOrFail($orderId);

            if (
                ($test && !TestPaymentEnvironment::allowsSubmissionFor($order->user_id))
                || $test !== $order->test_order
                || $order->status !== OrderStatus::CREATED
                || $order->paid_at !== null
                || $order->total_price <= 0
                || $order->payments()->whereIn('status', [PaymentStatus::PENDING, PaymentStatus::SUCCEEDED])->exists()
            ) {
                throw new \DomainException('The order cannot start a new payment attempt.');
            }

            $payment = new Payment();
            $payment->amount = $order->total_price;
            $payment->currency = $order->currency;
            $payment->status = PaymentStatus::PENDING;
            $payment->test = $test;
            $payment->idempotency_key = (string) Str::uuid();
            $order->payments()->save($payment);

            return $payment;
        });
    }

    /**
     * Apply a verified provider snapshot. The amount uses two decimal places.
     */
    public function recordProviderState(
        int $paymentId,
        string $providerPaymentId,
        PaymentStatus $status,
        string $amount,
        string $currency,
        bool $test,
        ?string $confirmationUrl = null,
    ): Payment {
        return DB::transaction(static function () use ($paymentId, $providerPaymentId, $status, $amount, $currency, $test, $confirmationUrl): Payment {
            $orderId = Payment::query()->findOrFail($paymentId)->order_id;
            $order = Order::query()->lockForUpdate()->findOrFail($orderId);
            $payment = $order->payments()->lockForUpdate()->findOrFail($paymentId);

            if (
                ($test && !TestPaymentEnvironment::allowsReconciliation())
                || $test !== $order->test_order
                || trim($providerPaymentId) === ''
                || ($payment->provider_payment_id !== null && $payment->provider_payment_id !== $providerPaymentId)
                || $payment->amount !== $amount
                || $payment->currency !== $currency
                || $payment->test !== $test
            ) {
                throw new \DomainException('The provider payment does not match the local attempt.');
            }

            if ($payment->status !== PaymentStatus::PENDING) {
                return $payment;
            }

            $syncedAt = now();
            $payment->provider_payment_id = $providerPaymentId;
            $payment->status = $status;
            $payment->last_synced_at = $syncedAt;
            $payment->confirmation_url = $status === PaymentStatus::PENDING ? $confirmationUrl : null;
            $payment->save();

            if ($status === PaymentStatus::SUCCEEDED || $status === PaymentStatus::CANCELED) {
                self::completeCartCheckout($order);
            }

            if ($status === PaymentStatus::SUCCEEDED) {
                if ($order->status !== OrderStatus::CANCELLED) {
                    $order->status = OrderStatus::PAID;
                }
                $order->paid_at = $syncedAt;
                $order->save();
            }

            return $payment;
        });
    }

    private static function completeCartCheckout(Order $order): void
    {
        $cart = Cart::query()
            ->where('user_id', $order->user_id)
            ->where('checkout_order_id', $order->id)
            ->lockForUpdate()
            ->first();

        if ($cart === null) {
            return;
        }

        // Catalog deletion can cascade to cart items without going through CartService.
        if (!$cart->checkout_modified && $cart->items()->count() === $order->items()->count()) {
            $cart->items()->delete();
        }

        $cart->releaseCheckout();
    }
}
