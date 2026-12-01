<?php

declare(strict_types=1);

namespace App\Modules\Order\Domain\Models;

use App\Modules\Auth\Domain\Models\User;
use App\Modules\Order\Domain\Enums\OrderStatus;
use App\Modules\Order\Domain\Enums\PaymentStatus;
use App\Modules\Order\Domain\TestPaymentEnvironment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property OrderStatus $status
 * @property string $currency
 * @property string $total_price
 * @property string $delivery_method
 * @property string|null $region
 * @property string|null $city
 * @property string|null $street
 * @property string|null $house
 * @property string|null $entrance
 * @property string|null $apartment
 * @property string|null $postal_code
 * @property string|null $checkout_fingerprint
 * @property Carbon|null $paid_at
 * @property bool $requires_online_payment
 * @property string|null $checkout_key
 * @property bool|null $payments_exists
 * @property bool|null $pending_payment_exists
 */
class Order extends Model
{
    protected $fillable = [
        'user_id',
        'status',
        'total_price',
        'delivery_method',
        'region',
        'city',
        'street',
        'house',
        'entrance',
        'apartment',
        'postal_code',
        'paid_at',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<OrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /**
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function paymentAllowsStatusChange(OrderStatus $status): bool
    {
        if ($status === $this->status) {
            return true;
        }

        if ($status === OrderStatus::PAID) {
            return !$this->requires_online_payment && !($this->payments_exists ?? $this->payments()->exists());
        }

        if (
            $this->requires_online_payment && $status !== OrderStatus::CANCELLED
            && ($this->paid_at === null || (!TestPaymentEnvironment::allowsTestPayments()
                && ($this->succeeded_test_payment_exists ?? $this->payments()
                    ->where('status', PaymentStatus::SUCCEEDED)->where('test', true)->exists())))
        ) {
            return false;
        }

        return !($this->pending_payment_exists ?? $this->payments()->where('status', PaymentStatus::PENDING)->exists());
    }

    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'total_price' => 'decimal:2',
            'paid_at' => 'datetime',
            'requires_online_payment' => 'boolean',
        ];
    }
}
