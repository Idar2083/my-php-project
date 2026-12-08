<?php

declare(strict_types=1);

namespace App\Modules\Order\Domain\Models;

use App\Modules\Order\Domain\Enums\PaymentStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $order_id
 * @property string|null $provider_payment_id
 * @property string $amount
 * @property string $currency
 * @property PaymentStatus $status
 * @property bool $test
 * @property string $idempotency_key
 * @property int|null $replaces_payment_id
 * @property string|null $creation_body
 * @property string|null $merchant_fingerprint
 * @property string|null $confirmation_url
 * @property string|null $absence_confirmation
 * @property bool|null $submission_started
 * @property Carbon|null $first_submitted_at
 * @property Carbon|null $submission_locked_until
 * @property Carbon|null $last_synced_at
 * @property Carbon|null $next_sync_at
 * @property Carbon|null $sync_stopped_at
 * @property string|null $sync_stop_reason
 * @property string|null $sync_stop_error
 * @property Carbon|null $sync_queued_at
 */
class Payment extends Model
{
    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function needsReviewBeforeSubmission(): bool
    {
        return $this->status === PaymentStatus::PENDING
            && $this->provider_payment_id === null
            && $this->sync_stopped_at !== null;
    }

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'status' => PaymentStatus::class,
            'test' => 'boolean',
            'submission_started' => 'boolean',
            'last_synced_at' => 'datetime',
            'first_submitted_at' => 'datetime',
            'submission_locked_until' => 'datetime',
            'next_sync_at' => 'datetime',
            'sync_stopped_at' => 'datetime',
            'sync_queued_at' => 'datetime',
        ];
    }
}
