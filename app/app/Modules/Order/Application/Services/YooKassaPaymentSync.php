<?php

declare(strict_types=1);

namespace App\Modules\Order\Application\Services;

use App\Modules\Order\Domain\Enums\PaymentStatus;
use App\Modules\Order\Domain\Models\Payment;
use App\Modules\Order\Infrastructure\Payments\YooKassaClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

final class YooKassaPaymentSync
{
    public const int SEARCH_WINDOW_MINUTES = 24 * 60 + 2;

    private const int PAGE_LIMIT = 3;

    private const int REQUEST_TIMEOUT_SECONDS = 10;

    public function __construct(private YooKassaClient $provider, private YooKassaPaymentState $state)
    {
    }

    public function sync(Payment $payment): void
    {
        $result = $this->reconcile($payment);
        $reason = match ($result) {
            'pending' => $payment->first_submitted_at?->lte(now()->subDays(7)) ? 'polling_window_elapsed' : null,
            'provider_not_found' => 'provider_state_unverified',
            'succeeded', 'canceled', 'deferred' => null,
            default => $result,
        };

        if ($reason !== null) {
            self::pause($payment->id, $reason);
        }
    }

    public function reconcile(Payment $payment): string
    {
        if (!$payment->test || $payment->merchant_fingerprint === null || !Str::isUuid($payment->idempotency_key)) {
            return 'insufficient_attempt_data';
        }

        if ($payment->submission_locked_until?->isFuture()) {
            return 'deferred';
        }

        $providerId = $payment->provider_payment_id;
        if ($providerId === null) {
            $submittedAt = $payment->first_submitted_at;
            if ($submittedAt === null) {
                return 'missing_first_submitted_at';
            }

            if ($submittedAt->gt(now()->subMinutes(self::SEARCH_WINDOW_MINUTES))) {
                return 'deferred';
            }

            [$providerId, $reason] = $this->findCandidate($payment, $submittedAt);
            if ($providerId === null) {
                return $reason;
            }
        }

        $snapshot = $this->provider->getPayment($providerId, self::REQUEST_TIMEOUT_SECONDS);
        if ($snapshot === null) {
            return 'provider_not_found';
        }

        if (!$this->state->apply($snapshot, expectedPayment: $payment->id)) {
            return 'provider_state_unverified';
        }

        $status = $payment->refresh()->status;

        return $status === ($snapshot['status'] ?? PaymentStatus::PENDING)
            ? $status->value
            : 'provider_state_unverified';
    }

    public static function pause(int $paymentId, string $reason, ?string $reservation = null, ?string $error = null): void
    {
        $query = Payment::query()->whereKey($paymentId)->where('status', PaymentStatus::PENDING)
            ->whereNull('sync_stopped_at');

        if ($reservation !== null) {
            $query->where('sync_queued_at', $reservation);
        }

        $paused = $query->update([
            'sync_stopped_at' => now(),
            'sync_stop_reason' => $reason,
            'sync_stop_error' => $error,
            'sync_queued_at' => null,
        ]);

        if ($paused > 0) {
            Log::warning('YooKassa payment needs manual review.', ['payment_id' => $paymentId, 'reason' => $reason]);
        }
    }

    /** @return array{string, null}|array{null, string} */
    private function findCandidate(Payment $payment, Carbon $submittedAt): array
    {
        $from = $submittedAt->copy()->subMinutes(2)->utc()->toISOString();
        $until = $submittedAt->copy()->addMinutes(self::SEARCH_WINDOW_MINUTES)->utc()->toISOString();
        $cursor = null;
        $seen = [];
        $candidate = null;

        for ($pageNumber = 0; $pageNumber < self::PAGE_LIMIT; ++$pageNumber) {
            $page = $this->provider->listPayments($from, $until, $cursor, self::REQUEST_TIMEOUT_SECONDS);
            foreach ($page['items'] as $item) {
                if (
                    $item['attempt_id'] !== $payment->idempotency_key
                    || $item['payment_id'] !== (string) $payment->id
                    || $item['order_id'] !== (string) $payment->order_id
                ) {
                    continue;
                }

                if ($candidate !== null && $candidate !== $item['id']) {
                    return [null, 'multiple_candidates'];
                }

                $candidate = $item['id'];
            }

            $cursor = $page['cursor'];
            if ($cursor === null) {
                return $candidate === null ? [null, 'candidate_missing'] : [$candidate, null];
            }

            if (isset($seen[$cursor])) {
                break;
            }

            $seen[$cursor] = true;
        }

        return [null, 'search_incomplete'];
    }
}
