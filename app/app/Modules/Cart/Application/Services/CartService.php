<?php

declare(strict_types=1);

namespace App\Modules\Cart\Application\Services;

use App\Modules\Auth\Domain\Models\User;
use App\Modules\Cart\Domain\Models\Cart;
use App\Modules\Cart\Domain\Models\CartItem;
use App\Modules\Catalog\Domain\Enums\ProductCategory;
use App\Modules\Catalog\Domain\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CartService
{
    private const int TRANSACTION_ATTEMPTS = 3;

    public function getCart(User $user): Cart
    {
        $cart = Cart::query()->firstOrCreate([
            'user_id' => $user->id,
        ]);

        $cart->wasRecentlyCreated = false;

        return $cart->load('items.product');
    }

    public function addItem(User $user, int $productId, int $quantity): Cart
    {
        return DB::transaction(function () use ($user, $productId, $quantity): Cart {
            $cart = $this->getOrCreateCart($user);

            $this->saveItem($cart, $productId, $quantity, additive: true);

            return $cart->load('items.product');
        }, self::TRANSACTION_ATTEMPTS);
    }

    /** @param list<array{product_id: int|numeric-string, quantity: int|numeric-string}> $items */
    public function importItems(User $user, array $items): Cart
    {
        return DB::transaction(function () use ($user, $items): Cart {
            $cart = $this->getOrCreateCart($user);

            foreach ($items as $item) {
                $this->saveItem($cart, (int) $item['product_id'], (int) $item['quantity'], additive: false);
            }

            return $cart->load('items.product');
        }, self::TRANSACTION_ATTEMPTS);
    }

    public function updateItem(User $user, int $itemId, int $quantity): Cart
    {
        return DB::transaction(function () use ($user, $itemId, $quantity): Cart {
            $cart = Cart::query()
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->firstOrFail();

            $item = CartItem::query()
                ->where('id', $itemId)
                ->where('cart_id', $cart->id)
                ->lockForUpdate()
                ->firstOrFail();

            $product = Product::query()->findOrFail($item->product_id);

            $this->validateCategoryLimit(
                $cart,
                $product,
                $quantity,
                $item->id,
            );

            $item->update(['quantity' => $quantity]);
            if ($item->wasChanged('quantity')) {
                $cart->releaseCheckout();
            }

            return $cart->load('items.product');
        }, self::TRANSACTION_ATTEMPTS);
    }

    public function removeItem(User $user, int $itemId): Cart
    {
        return DB::transaction(function () use ($user, $itemId): Cart {
            $cart = Cart::query()
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->firstOrFail();

            $item = CartItem::query()
                ->where('id', $itemId)
                ->where('cart_id', $cart->id)
                ->lockForUpdate()
                ->firstOrFail();

            $item->delete();
            $cart->releaseCheckout();

            return $cart->load('items.product');
        }, self::TRANSACTION_ATTEMPTS);
    }

    public function clear(User $user): Cart
    {
        return DB::transaction(function () use ($user): Cart {
            $cart = Cart::query()
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->firstOrFail();

            CartItem::query()
                ->where('cart_id', $cart->id)
                ->delete();
            $cart->releaseCheckout();

            return $cart->load('items.product');
        }, self::TRANSACTION_ATTEMPTS);
    }

    private function saveItem(Cart $cart, int $productId, int $quantity, bool $additive): void
    {
        // Keep a catalog update or delete from changing this line during the cart write.
        $product = Product::query()->sharedLock()->findOrFail($productId);

        $item = CartItem::query()
            ->where('cart_id', $cart->id)
            ->where('product_id', $product->id)
            ->lockForUpdate()
            ->first();

        $currentQuantity = $item === null ? 0 : (int) $item->quantity;
        // Import is a minimum target so a retry after a lost response does not add twice.
        $newQuantity = $additive ? $currentQuantity + $quantity : max($currentQuantity, $quantity);

        $this->validateCategoryLimit(
            $cart,
            $product,
            $newQuantity,
            $item?->id,
        );

        if ($item === null) {
            CartItem::query()->create([
                'cart_id' => $cart->id,
                'product_id' => $product->id,
                'quantity' => $newQuantity,
            ]);
            $cart->releaseCheckout();
        } elseif ($currentQuantity !== $newQuantity) {
            $item->update(['quantity' => $newQuantity]);
            $cart->releaseCheckout();
        }
    }

    private function getOrCreateCart(User $user): Cart
    {
        $cart = Cart::query()
            ->where('user_id', $user->id)
            ->lockForUpdate()
            ->first();

        if ($cart !== null) {
            $cart->wasRecentlyCreated = false;

            return $cart;
        }

        // Laravel creates inside a savepoint when already in a transaction.
        // A competing insert can fail without aborting our outer transaction.
        Cart::query()->createOrFirst(['user_id' => $user->id]);

        $cart = Cart::query()
            ->where('user_id', $user->id)
            ->lockForUpdate()
            ->firstOrFail();

        $cart->wasRecentlyCreated = false;

        return $cart;
    }

    private function validateCategoryLimit(
        Cart $cart,
        Product $product,
        int $newQuantity,
        ?int $excludedItemId = null,
    ): void {
        // The existing category caps remain unchanged. New categories share the
        // order's existing 30-item ceiling instead of receiving invented caps.
        $category = ProductCategory::fromLabel($product->category);
        if (!$category instanceof \App\Modules\Catalog\Domain\Enums\ProductCategory) {
            throw ValidationException::withMessages([
                'product_id' => [__('api.cart.unsupported_category')],
            ]);
        }

        $categoryQuery = CartItem::query()
            ->where('cart_id', $cart->id)
            ->whereHas('product', static function ($query) use ($category): void {
                $query->whereRaw('LOWER(TRIM(category)) = ?', [$category->value]);
            });

        if ($excludedItemId !== null) {
            $categoryQuery->where('id', '!=', $excludedItemId);
        }

        $categoryLimit = match ($category) {
            ProductCategory::PIZZA => Cart::MAX_PIZZAS,
            ProductCategory::DRINK => Cart::MAX_DRINKS,
            ProductCategory::SNACK, ProductCategory::DESSERT => null,
        };

        if ($categoryLimit !== null && (int) $categoryQuery->sum('quantity') + $newQuantity > $categoryLimit) {
            throw ValidationException::withMessages([
                'quantity' => [
                    __('api.cart.max_items', [
                        'category' => __('api.categories.' . $product->category),
                        'limit' => $categoryLimit,
                    ]),
                ],
            ]);
        }

        $cartItems = CartItem::query()->where('cart_id', $cart->id);
        if ($excludedItemId !== null) {
            $cartItems->where('id', '!=', $excludedItemId);
        }

        if ((int) $cartItems->sum('quantity') + $newQuantity > Cart::MAX_ITEMS) {
            throw ValidationException::withMessages([
                'quantity' => [__('api.cart.max_total_items', ['max' => Cart::MAX_ITEMS])],
            ]);
        }
    }
}
