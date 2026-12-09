<?php

declare(strict_types=1);

namespace App\Modules\Order\Application\Services;

use App\Modules\Cart\Domain\Models\Cart;
use App\Modules\Order\Domain\Enums\OrderStatus;
use App\Modules\Order\Domain\Enums\PaymentStatus;
use App\Modules\Order\Domain\Models\Order;
use App\Modules\Order\Domain\Models\Payment;
use App\Modules\Order\Infrastructure\Payments\YooKassaClient;
use App\Modules\Order\Infrastructure\Payments\YooKassaPaymentSnapshot;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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

    public function reconcile(Payment $payment, ?string $absenceConfirmation = null): string
    {
        if ($payment->absence_confirmation !== null) {
            return $payment->sync_stop_reason === 'unsubmitted_confirmed' ? 'closed_unsubmitted' : 'closed_absent';
        }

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

            if ($absenceConfirmation !== null) {
                // Administrative closure requires the original request and merchant identity.
                $this->provider->submissionTimeout($payment);
            }

            [$providerId, $reason] = $this->findCandidate($payment, $submittedAt);
            if ($reason === 'candidate_missing' && $absenceConfirmation !== null) {
                return $this->closeAbsent($payment, $absenceConfirmation);
            }

            if ($providerId === null) {
                return $reason;
            }
        }

        $snapshot = $this->provider->getPayment($providerId, self::REQUEST_TIMEOUT_SECONDS);
        if (!$snapshot instanceof YooKassaPaymentSnapshot) {
            return 'provider_not_found';
        }

        if (!$this->state->apply($snapshot, expectedPayment: $payment->id)) {
            return 'provider_state_unverified';
        }

        $status = $payment->refresh()->status;

        return $status === ($snapshot->status ?? PaymentStatus::PENDING)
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

    public function closeUnsubmitted(Payment $payment): string
    {
        return $this->closeAbsent($payment, null);
    }

    private function closeAbsent(Payment $searched, ?string $confirmation): string
    {
        // Submission records its intent under the same payment lock before making a POST.
        return DB::transaction(static function () use ($searched, $confirmation): string {
            $order = Order::query()->lockForUpdate()->findOrFail($searched->order_id);
            $current = $order->payments()->lockForUpdate()->findOrFail($searched->id);
            if ($current->absence_confirmation !== null) {
                return $current->sync_stop_reason === 'unsubmitted_confirmed' ? 'closed_unsubmitted' : 'closed_absent';
            }

            if (
                !$order->test_order || !$order->requires_online_payment || $order->paid_at !== null || $order->status !== OrderStatus::CREATED
                || $current->status !== PaymentStatus::PENDING || !$current->test || $current->provider_payment_id !== null
                || $current->submission_locked_until?->isFuture()
                || $current->merchant_fingerprint !== $searched->merchant_fingerprint || $current->idempotency_key !== $searched->idempotency_key
                || $order->payments()->whereKeyNot($current->id)->whereIn('status', [PaymentStatus::PENDING, PaymentStatus::SUCCEEDED])->exists()
            ) {
                return 'provider_state_unverified';
            }

            if ($confirmation === null) {
                if (
                    $current->submission_started !== false || $current->first_submitted_at !== null
                    || $current->submission_locked_until !== null || $current->creation_body === null
                    || $current->merchant_fingerprint === null || !Str::isUuid($current->idempotency_key)
                ) {
                    return 'submission_unverified';
                }
            } elseif (!$current->first_submitted_at?->equalTo($searched->first_submitted_at)) {
                return 'provider_state_unverified';
            }

            $current->status = PaymentStatus::CANCELED;
            $current->absence_confirmation = $confirmation ?? 'local_unsubmitted';
            $current->sync_stop_reason = $confirmation === null ? 'unsubmitted_confirmed' : 'absence_confirmed';
            $current->sync_stopped_at = now();
            $current->sync_stop_error = null;
            $current->sync_queued_at = null;
            $current->next_sync_at = null;
            $current->confirmation_url = null;
            $current->save();

            $order->status = OrderStatus::CANCELLED;
            $order->save();
            Cart::query()->where('user_id', $order->user_id)->where('checkout_order_id', $order->id)
                ->lockForUpdate()->first()?->releaseCheckout();

            return $confirmation === null ? 'closed_unsubmitted' : 'closed_absent';
        });
    }

    /** @return array{string, null}|array{null, string} */
    private function findCandidate(Payment $payment, Carbon $submittedAt): array
    {
        $from = $submittedAt->copy()->subMinutes(2)->utc()->toISOString();
        $until = $submittedAt->copy()->addMinutes(self::SEARCH_WINDOW_MINUTES)->utc()->toISOString();
        $cursor = null;
        $seen = [];
        $candidate = null;
        $unidentified = false;

        for ($pageNumber = 0; $pageNumber < self::PAGE_LIMIT; ++$pageNumber) {
            $page = $this->provider->listPayments($payment, $from, $until, $cursor, self::REQUEST_TIMEOUT_SECONDS);
            foreach ($page['items'] as $item) {
                if (
                    $item['attempt_id'] !== $payment->idempotency_key
                    || $item['payment_id'] !== (string) $payment->id
                    || $item['order_id'] !== (string) $payment->order_id
                ) {
                    if ($item['attempt_id'] === $payment->idempotency_key || $item['payment_id'] === (string) $payment->id) {
                        return [null, 'provider_state_unverified'];
                    }

                    $unidentified = $unidentified || !Str::isUuid($item['attempt_id'] ?? '');
                    continue;
                }

                if ($candidate !== null && $candidate !== $item['id']) {
                    return [null, 'multiple_candidates'];
                }

                $candidate = $item['id'];
            }

            $cursor = $page['cursor'];
            if ($cursor === null) {
                return $candidate === null ? [null, $unidentified ? 'search_incomplete' : 'candidate_missing'] : [$candidate, null];
            }

            if (isset($seen[$cursor])) {
                break;
            }

            $seen[$cursor] = true;
        }

        return [null, 'search_incomplete'];
    }
}
