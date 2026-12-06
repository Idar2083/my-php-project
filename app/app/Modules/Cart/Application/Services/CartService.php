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

            if ($quantity > $item->quantity) {
                $product = Product::query()->sharedLock()->findOrFail($item->product_id);
                $this->validateItemChange($cart, $product, $quantity, $item->id);
            }

            $item->update(['quantity' => $quantity]);
            if ($item->wasChanged('quantity')) {
                $cart->markCheckoutModified();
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
            $cart->markCheckoutModified();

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
            $cart->markCheckoutModified();

            return $cart->load('items.product');
        }, self::TRANSACTION_ATTEMPTS);
    }

    /** @param iterable<CartItem> $items */
    public static function validateQuantities(iterable $items, bool $checkout = false): void
    {
        $counts = [];
        $total = 0;
        $field = $checkout ? 'cart' : 'quantity';

        foreach ($items as $item) {
            $product = $item->product;
            if (!$product instanceof Product) {
                throw ValidationException::withMessages([$field => [__('api.order.checkout_cart_changed')]]);
            }

            $category = ProductCategory::fromLabel($product->category);
            if (!$category instanceof ProductCategory) {
                throw ValidationException::withMessages([
                    $checkout ? 'cart' : 'product_id' => [__('api.cart.unsupported_category')],
                ]);
            }

            $total += $item->quantity;
            $counts[$category->value] = ($counts[$category->value] ?? 0) + $item->quantity;
        }

        if ($total > Cart::MAX_ITEMS) {
            throw ValidationException::withMessages([
                $field => [__($checkout ? 'api.order.max_items' : 'api.cart.max_total_items', ['max' => Cart::MAX_ITEMS])],
            ]);
        }

        foreach ([ProductCategory::PIZZA->value => Cart::MAX_PIZZAS, ProductCategory::DRINK->value => Cart::MAX_DRINKS] as $category => $limit) {
            if (($counts[$category] ?? 0) > $limit) {
                throw ValidationException::withMessages([
                    $field => [__('api.cart.max_items', [
                        'category' => __('api.categories.' . $category),
                        'limit' => $limit,
                    ])],
                ]);
            }
        }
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

        $this->validateItemChange(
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
            $cart->markCheckoutModified();
        } elseif ($currentQuantity !== $newQuantity) {
            $item->update(['quantity' => $newQuantity]);
            $cart->markCheckoutModified();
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

    private function validateItemChange(Cart $cart, Product $product, int $quantity, ?int $excludedId = null): void
    {
        $items = $cart->items()
            ->when($excludedId !== null, static fn ($query) => $query->whereKeyNot($excludedId))
            ->with('product')
            ->get();
        $items->push((new CartItem(['quantity' => $quantity]))->setRelation('product', $product));

        self::validateQuantities($items);
    }
}
