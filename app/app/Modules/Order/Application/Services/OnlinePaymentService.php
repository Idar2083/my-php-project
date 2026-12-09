<?php

declare(strict_types=1);

namespace App\Modules\Order\Application\Services;

use App\Modules\Auth\Domain\Models\User;
use App\Modules\Order\Domain\Enums\OrderStatus;
use App\Modules\Order\Domain\Enums\PaymentStatus;
use App\Modules\Order\Domain\Models\DTO\AddressDto;
use App\Modules\Order\Domain\Models\Order;
use App\Modules\Order\Domain\Models\Payment;
use App\Modules\Order\Domain\TestPaymentEnvironment;
use App\Modules\Order\Infrastructure\Payments\YooKassaClient;
use App\Shared\Application\Exceptions\TranslatableException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

final class OnlinePaymentService
{
    private const int IDEMPOTENCY_WINDOW_SECONDS = 86_400;

    private const int SUBMISSION_GRACE_SECONDS = 60;

    public function __construct(
        private OrderService $orders,
        private PaymentService $payments,
        private YooKassaClient $provider,
    ) {
    }

    public function isAvailable(User $user): bool
    {
        try {
            $this->assertSubmissionAllowed($user->id);

            return true;
        } catch (TranslatableException) {
            return false;
        }
    }

    /** @return array{Order, ?Payment} */
    public function checkout(User $user, AddressDto $address, ?string $checkoutKey, ?string $paymentMethod = null, ?string $expectedCart = null): array
    {
        // A keyed request with no method is the original online checkout contract.
        $manual = $paymentMethod === 'manual' || ($paymentMethod === null && $checkoutKey === null);
        if ($checkoutKey === null) {
            if (!$manual) {
                throw new \InvalidArgumentException('Online checkout requires an idempotency key.');
            }

            $this->assertManualCheckoutAllowed($user->id);

            return [$this->orders->create($user, $address, $expectedCart), null];
        }

        $fingerprint = hash('sha256', json_encode([$address, $paymentMethod, $expectedCart], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($user, $address, $checkoutKey, $expectedCart, $fingerprint, $manual): array {
            User::query()->lock('FOR NO KEY UPDATE')->findOrFail($user->id);
            $order = Order::query()
                ->where('user_id', $user->id)
                ->where('checkout_key', $checkoutKey)
                ->first();

            if ($order !== null) {
                if ($order->requires_online_payment === $manual || $order->test_order === $manual || $order->checkout_fingerprint !== $fingerprint) {
                    throw new TranslatableException('api.order.checkout_key_conflict');
                }

                return [$order->load('items.product'), $manual ? null : $order->payments()->latest('id')->firstOrFail()];
            }

            if ($manual) {
                $this->assertManualCheckoutAllowed($user->id);
            } else {
                $this->assertSubmissionAllowed($user->id);
            }

            $order = $this->orders->create($user, $address, $expectedCart, holdCart: !$manual);
            $order->requires_online_payment = !$manual;
            $order->test_order = !$manual;
            $order->checkout_key = $checkoutKey;
            $order->checkout_fingerprint = $fingerprint;
            $order->save();

            return [$order, $manual ? null : $this->prepareAttempt($order)];
        });
    }

    public function attemptForOrder(User $user, int $orderId, int $paymentId, bool $replaceCanceled): Payment
    {
        return DB::transaction(function () use ($user, $orderId, $paymentId, $replaceCanceled): Payment {
            $order = Order::query()
                ->where('user_id', $user->id)
                ->where('test_order', true)
                ->where('requires_online_payment', true)
                ->lockForUpdate()
                ->findOrFail($orderId);
            $payment = $order->payments()->findOrFail($paymentId);
            $this->assertSubmissionAllowed($user->id);

            if (!$replaceCanceled) {
                return $payment;
            }

            if ($payment->status !== PaymentStatus::CANCELED) {
                throw new TranslatableException('api.order.payment_retry_not_allowed');
            }

            $replacement = $order->payments()->where('replaces_payment_id', $payment->id)->first();

            if ($replacement !== null) {
                return $replacement;
            }

            if ($order->status !== OrderStatus::CREATED || $order->paid_at !== null) {
                throw new TranslatableException('api.order.payment_retry_not_allowed');
            }

            return $this->prepareAttempt($order, $payment->id);
        });
    }

    /** @return array{payment: Payment, error: ?string} */
    public function submit(Payment $attempt): array
    {
        try {
            [$payment, $reserved] = DB::transaction(function () use ($attempt): array {
                $payment = Payment::query()->lockForUpdate()->findOrFail($attempt->id);

                if ($payment->status !== PaymentStatus::PENDING || $payment->provider_payment_id !== null) {
                    return [$payment, false];
                }

                $this->assertSubmissionAllowed($payment->order()->firstOrFail()->user_id);

                if ($payment->needsReviewBeforeSubmission()) {
                    throw new TranslatableException('api.order.payment_retry_expired');
                }

                $now = now()->startOfSecond();
                if ($payment->submission_locked_until?->gt($now)) {
                    throw new TranslatableException('api.order.payment_in_progress');
                }

                $duration = $this->provider->submissionTimeout($payment) + self::SUBMISSION_GRACE_SECONDS;
                $lease = $now->copy()->addSeconds($duration);

                // YooKassa may treat the same key as a new operation once its window expires.
                if (
                    $duration >= self::IDEMPOTENCY_WINDOW_SECONDS
                    || ($payment->first_submitted_at !== null
                        && $lease->gte($payment->first_submitted_at->copy()->addSeconds(self::IDEMPOTENCY_WINDOW_SECONDS)))
                ) {
                    throw new TranslatableException('api.order.payment_retry_expired');
                }

                $payment->first_submitted_at ??= $now;
                $payment->submission_started = true;
                $payment->submission_locked_until = $lease;
                $payment->save();

                return [$payment, true];
            });

            if (!$reserved) {
                return ['payment' => $payment, 'error' => null];
            }

            try {
                $snapshot = $this->provider->create($payment);
                $result = DB::transaction(function () use ($payment, $snapshot): Payment {
                    Order::query()->lockForUpdate()->findOrFail($payment->order_id);
                    $current = Payment::query()->lockForUpdate()->findOrFail($payment->id);
                    if (!$current->submission_locked_until?->equalTo($payment->submission_locked_until)) {
                        throw new TranslatableException('api.order.payment_in_progress');
                    }

                    return $this->payments->recordProviderState(
                        $payment->id,
                        $snapshot->id,
                        $snapshot->status ?? throw new \DomainException('Unsupported payment creation status.'),
                        $snapshot->amount,
                        $snapshot->currency,
                        $snapshot->test,
                        $snapshot->confirmationUrl,
                    );
                });

                return ['payment' => $result, 'error' => null];
            } finally {
                Payment::query()
                    ->whereKey($payment->id)
                    ->where('submission_locked_until', $payment->submission_locked_until)
                    ->update(['submission_locked_until' => null]);
            }
        } catch (TranslatableException $exception) {
            return ['payment' => $attempt->refresh(), 'error' => $exception->translationKey()];
        } catch (\DomainException|UniqueConstraintViolationException) {
            return ['payment' => $attempt->refresh(), 'error' => 'api.order.payment_invalid_response'];
        }
    }

    private function prepareAttempt(Order $order, ?int $replaces = null): Payment
    {
        try {
            $payment = $this->payments->startAttempt($order->id, true);
        } catch (\DomainException) {
            throw new TranslatableException('api.order.payment_retry_not_allowed');
        }

        $snapshot = $this->provider->prepare($payment);
        $payment->creation_body = $snapshot['body'];
        $payment->merchant_fingerprint = $snapshot['fingerprint'];
        $payment->replaces_payment_id = $replaces;
        $payment->submission_started = false;
        $payment->save();

        return $payment;
    }

    private function assertManualCheckoutAllowed(int $userId): void
    {
        if (!TestPaymentEnvironment::allowsManualCheckoutFor($userId)) {
            throw new TranslatableException('api.order.payment_configuration', statusCode: 503);
        }
    }

    private function assertSubmissionAllowed(int $userId): void
    {
        if (!TestPaymentEnvironment::allowsSubmissionFor($userId)) {
            throw new TranslatableException('api.order.payment_configuration', statusCode: 503);
        }

        $this->provider->assertConfigured();
    }
}
