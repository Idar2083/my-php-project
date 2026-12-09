<?php

declare(strict_types=1);

namespace App\Modules\Cart\Domain\Models;

use App\Modules\Auth\Domain\Models\User;
use Database\Factories\CartFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int|null $checkout_order_id
 * @property bool $checkout_modified
 */
class Cart extends Model
{
    /** @use HasFactory<CartFactory> */
    use HasFactory;

    public const int MAX_PIZZAS = 10;

    public const int MAX_DRINKS = 20;

    public const int MAX_ITEMS = 30;

    protected $fillable = [
        'user_id',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<CartItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(CartItem::class);
    }

    public function markCheckoutModified(): void
    {
        if ($this->checkout_order_id !== null && !$this->checkout_modified) {
            $this->checkout_modified = true;
            $this->save();
        }
    }

    public function releaseCheckout(): void
    {
        if ($this->checkout_order_id !== null) {
            $this->checkout_order_id = null;
            $this->checkout_modified = false;
            $this->save();
        }
    }

    protected static function newFactory(): CartFactory
    {
        return CartFactory::new();
    }
}
