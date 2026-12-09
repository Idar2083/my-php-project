<?php

declare(strict_types=1);

namespace App\Modules\Order\Infrastructure\Console;

use App\Modules\Order\Application\Jobs\SyncYooKassaPayment;
use App\Modules\Order\Application\Services\YooKassaPaymentSync;
use App\Modules\Order\Domain\Enums\PaymentStatus;
use App\Modules\Order\Domain\Models\Payment;
use App\Modules\Order\Domain\TestPaymentEnvironment;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

final class DispatchYooKassaSync extends Command
{
    protected $signature = 'payments:sync';

    protected $description = 'Queue bounded reconciliation of pending YooKassa payments';

    public function handle(YooKassaPaymentSync $sync): int
    {
        if (!TestPaymentEnvironment::allowsReconciliation() || config('yookassa.mode') !== 'test') {
            return self::SUCCESS;
        }

        $this->recoverUnsubmittedAttempts($sync);

        $capacity = max(0, 24 - Queue::connection('database')->size(SyncYooKassaPayment::QUEUE));
        $unknown = $this->dispatchBatch(true, min(2, $capacity));
        $this->dispatchBatch(false, min(10, $capacity - $unknown));

        return self::SUCCESS;
    }

    private function recoverUnsubmittedAttempts(YooKassaPaymentSync $sync): void
    {
        $payments = DB::transaction(static function (): array {
            $now = now();
            $payments = Payment::query()
                ->where('status', PaymentStatus::PENDING)
                ->where('test', true)
                ->whereRelation('order', 'requires_online_payment', true)
                ->whereRelation('order', 'test_order', true)
                ->whereNull('first_submitted_at')
                ->where(static fn (Builder $query) => $query->whereNull('sync_stopped_at')
                    ->orWhere(static fn (Builder $stopped) => $stopped->where('sync_stop_reason', 'missing_first_submitted_at')
                        ->where('submission_started', false)
                        ->whereNull('provider_payment_id')
                        ->whereNull('submission_locked_until')
                        ->whereNotNull('creation_body')
                        ->whereNotNull('merchant_fingerprint')))
                ->where('created_at', '<=', $now->copy()->subMinutes(YooKassaPaymentSync::SEARCH_WINDOW_MINUTES))
                ->where(static fn (Builder $query) => $query->whereNull('submission_locked_until')->orWhere('submission_locked_until', '<=', $now))
                ->orderBy('id')
                ->limit(10)
                ->lock('FOR UPDATE SKIP LOCKED')
                ->get();

            foreach ($payments as $payment) {
                if ($payment->sync_stopped_at === null) {
                    YooKassaPaymentSync::pause($payment->id, 'missing_first_submitted_at');
                }
            }

            return $payments->all();
        });

        // Closing locks the order before the payment. Release the batch's payment locks first.
        foreach ($payments as $payment) {
            if ($payment->submission_started === false) {
                $sync->closeUnsubmitted($payment);
            }
        }
    }

    private function dispatchBatch(bool $unknown, int $limit): int
    {
        if ($limit === 0) {
            return 0;
        }

        return DB::transaction(static function () use ($unknown, $limit): int {
            $now = now();
            $due = Payment::query()
                ->where('status', PaymentStatus::PENDING)
                ->where('test', true)
                ->whereRelation('order', 'requires_online_payment', true)
                ->whereRelation('order', 'test_order', true)
                ->whereNotNull('merchant_fingerprint')
                ->whereNull('sync_stopped_at')
                ->where(static fn (Builder $query) => $query->whereNull('sync_queued_at')->orWhere('sync_queued_at', '<=', $now->copy()->subDay()))
                ->where(static fn (Builder $query) => $query->whereNull('next_sync_at')->orWhere('next_sync_at', '<=', $now))
                ->where(static fn (Builder $query) => $query->whereNull('submission_locked_until')->orWhere('submission_locked_until', '<=', $now))
                ->where('first_submitted_at', '<=', $now->copy()->subMinutes($unknown ? YooKassaPaymentSync::SEARCH_WINDOW_MINUTES : 1))
                ->orderByRaw('next_sync_at ASC NULLS FIRST')
                ->orderBy('id')
                ->limit($limit)
                ->lock('FOR UPDATE SKIP LOCKED');

            $unknown ? $due->whereNull('provider_payment_id') : $due->whereNotNull('provider_payment_id');

            $payments = $due->get();
            foreach ($payments as $payment) {
                $payment->sync_queued_at = $now;
                $payment->save();
                $job = new SyncYooKassaPayment($payment->id, $now->toDateTimeString());
                Queue::connection('database')->push($job->beforeCommit(), queue: SyncYooKassaPayment::QUEUE);
            }

            return $payments->count();
        });
    }
}
