<?php

declare(strict_types=1);

namespace App\Modules\Order\Application\Services;

use App\Modules\Order\Domain\Enums\PaymentStatus;
use App\Modules\Order\Domain\Models\Order;
use App\Modules\Order\Domain\Models\Payment;
use App\Modules\Order\Domain\TestPaymentEnvironment;
use App\Modules\Order\Infrastructure\Payments\YooKassaClient;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** @phpstan-import-type PaymentSnapshot from YooKassaClient */
final class YooKassaPaymentState
{
    public function __construct(private PaymentService $payments)
    {
    }

    /** @param PaymentSnapshot $snapshot */
    public function apply(array $snapshot, ?string $event = null, ?int $expectedPayment = null): bool
    {
        if (!TestPaymentEnvironment::allowsTestPayments() || !$snapshot['test']) {
            return false;
        }

        $providerId = $snapshot['id'];
        $paymentId = $this->localId($snapshot['payment_id']);
        $orderId = $this->localId($snapshot['order_id']);

        if ($paymentId === null || $orderId === null || ($expectedPayment !== null && $expectedPayment !== $paymentId)) {
            return false;
        }

        try {
            return DB::transaction(function () use ($snapshot, $providerId, $event, $paymentId, $orderId): bool {
                $order = Order::query()->where('requires_online_payment', true)->where('test_order', true)
                    ->lockForUpdate()->find($orderId);
                $payment = $order?->payments()->lockForUpdate()->find($paymentId);

                if (
                    $payment === null || $payment->first_submitted_at === null
                    || $payment->idempotency_key !== $snapshot['attempt_id']
                    || $payment->merchant_fingerprint !== $snapshot['merchant_fingerprint']
                    || $payment->amount !== $snapshot['amount'] || $payment->currency !== $snapshot['currency']
                    || !$payment->test
                    || ($payment->provider_payment_id !== null && $payment->provider_payment_id !== $providerId)
                    || Payment::query()->where('provider_payment_id', $providerId)->whereKeyNot($paymentId)->exists()
                ) {
                    return false;
                }

                $status = $snapshot['status'];
                if ($payment->status !== PaymentStatus::PENDING) {
                    if ($status !== $payment->status) {
                        Log::warning('YooKassa state conflicts with a terminal local payment.', [
                            'payment_id' => $paymentId,
                            'local_status' => $payment->status->value,
                            'provider_status' => $status->value ?? 'waiting_for_capture',
                        ]);
                    }

                    return true;
                }

                $verifiedEvent = 'payment.' . ($status->value ?? 'waiting_for_capture');
                if ($event !== null && ($event !== $verifiedEvent || ($status === null && $payment->provider_payment_id !== null))) {
                    return true;
                }

                if ($event === null && $status === null) {
                    Log::warning('YooKassa payment is waiting for capture.', ['payment_id' => $paymentId]);
                }

                $this->payments->recordProviderState(
                    $paymentId,
                    $providerId,
                    $status ?? PaymentStatus::PENDING,
                    $snapshot['amount'],
                    $snapshot['currency'],
                    true,
                    $snapshot['confirmation_url'] ?? $payment->confirmation_url,
                );

                return true;
            });
        } catch (UniqueConstraintViolationException $exception) {
            // A different order may have tried to bind this external ID concurrently.
            if (!Payment::query()->where('provider_payment_id', $providerId)->whereKeyNot($paymentId)->exists()) {
                throw $exception;
            }

            Log::warning('YooKassa external payment already belongs to another attempt.', ['payment_id' => $paymentId]);

            return false;
        }
    }

    private function localId(?string $value): ?int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $id !== false && (string) $id === $value ? $id : null;
    }
}
