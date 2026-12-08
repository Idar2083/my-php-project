<?php

declare(strict_types=1);

namespace App\Modules\Order\Application\Jobs;

use App\Modules\Order\Application\Services\YooKassaPaymentSync;
use App\Modules\Order\Domain\Enums\PaymentStatus;
use App\Modules\Order\Domain\Models\Payment;
use App\Modules\Order\Domain\TestPaymentEnvironment;
use App\Shared\Application\Exceptions\TranslatableException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;

final class SyncYooKassaPayment implements ShouldQueue
{
    use Queueable;

    public const string QUEUE = 'payments';

    public int $tries = 3;

    public int $timeout = 55;

    public function __construct(private readonly int $paymentId, private readonly string $reservation)
    {
        $this->onConnection('database')->onQueue(self::QUEUE);
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(YooKassaPaymentSync $sync): void
    {
        try {
            $this->run($sync);
        } catch (\PDOException) {
            throw new \RuntimeException('YooKassa sync database operation failed.');
        }
    }

    public function failed(?\Throwable $exception): void
    {
        $error = $exception instanceof TranslatableException ? $exception->translationKey() : get_debug_type($exception);
        YooKassaPaymentSync::pause($this->paymentId, 'retries_exhausted', $this->reservation, $error);
    }

    private function run(YooKassaPaymentSync $sync): void
    {
        $now = now()->startOfSecond();
        $lease = $now->copy()->addSeconds(75);
        $claimed = $this->reservationQuery()
            ->where('status', PaymentStatus::PENDING)
            ->whereNull('sync_stopped_at')
            ->where(static fn (Builder $query) => $query->whereNull('next_sync_at')->orWhere('next_sync_at', '<=', $now))
            ->update(['next_sync_at' => $lease]);

        if ($claimed === 0) {
            return;
        }

        $owned = $this->reservationQuery()->where('next_sync_at', $lease);
        try {
            $payment = $owned->where('status', PaymentStatus::PENDING)->first();
            if ($payment !== null && TestPaymentEnvironment::allowsReconciliation() && config('yookassa.mode') === 'test') {
                $sync->sync($payment);
            }
        } catch (\Throwable $exception) {
            $this->reservationQuery()->where('next_sync_at', $lease)->update(['next_sync_at' => now()]);

            throw $exception;
        }

        $this->reservationQuery()->where('next_sync_at', $lease)
            ->update(['sync_queued_at' => null, 'next_sync_at' => now()->addMinutes(5)]);
    }

    /** @return Builder<Payment> */
    private function reservationQuery(): Builder
    {
        return Payment::query()->whereKey($this->paymentId)->where('sync_queued_at', $this->reservation);
    }
}
