<?php

declare(strict_types=1);

namespace App\Modules\Order\Application\Services;

use App\Modules\Auth\Domain\Models\User;
use App\Modules\Cart\Application\Services\CartService;
use App\Modules\Cart\Domain\Models\Cart;
use App\Modules\Cart\Domain\Models\CartItem;
use App\Modules\Order\Domain\Enums\OrderStatus;
use App\Modules\Order\Domain\Enums\PaymentStatus;
use App\Modules\Order\Domain\Models\DTO\AddressDto;
use App\Modules\Order\Domain\Models\Order;
use App\Modules\Order\Domain\Models\OrderItem;
use App\Modules\Order\Domain\TestPaymentEnvironment;
use App\Shared\Application\Exceptions\TranslatableException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderService
{
    public function create(User $user, AddressDto $address, ?string $expectedCart = null, bool $holdCart = false): Order
    {
        return DB::transaction(function () use ($user, $address, $expectedCart, $holdCart): Order {
            $cart = Cart::query()
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();

            if ($cart === null || $cart->items->isEmpty()) {
                throw ValidationException::withMessages([
                    'cart' => [
                        __('api.cart.empty'),
                    ],
                ]);
            }

            if ($cart->checkout_order_id !== null) {
                throw ValidationException::withMessages(['cart' => [__('api.order.checkout_cart_reserved')]]);
            }

            $cart->items->load(['product' => static fn ($query) => $query->sharedLock()]);
            CartService::validateQuantities($cart->items, checkout: true);

            if ($expectedCart !== null) {
                $signature = $cart->items->sortBy('id')->values()->map(static fn (CartItem $item): array => [
                    $item->id, $item->quantity, (int) round((float) $item->product->price * 100),
                ])->toJson();

                if ($signature !== $expectedCart) {
                    throw ValidationException::withMessages(['cart' => [__('api.order.checkout_cart_changed')]]);
                }
            }

            $totalPrice = 0.0;

            foreach ($cart->items as $item) {
                $totalPrice += (float) $item->product->price * $item->quantity;
            }

            if ($totalPrice > 99_999_999.99) {
                throw ValidationException::withMessages(['cart' => ['Order total exceeds the supported amount.']]);
            }

            $order = Order::query()->create([
                'user_id' => $user->id,
                'status' => OrderStatus::CREATED,
                'total_price' => $totalPrice,
                'delivery_method' => $address->deliveryMethod,
                'region' => $address->region,
                'city' => $address->city,
                'street' => $address->street,
                'house' => $address->house,
                'entrance' => $address->entrance,
                'apartment' => $address->apartment,
                'postal_code' => $address->postalCode,
            ]);

            foreach ($cart->items as $item) {
                OrderItem::query()->create([
                    'order_id' => $order->id,
                    'product_id' => $item->product_id,
                    'product_name' => $item->product->name,
                    'quantity' => $item->quantity,
                    'price' => $item->product->price,
                ]);
            }

            if ($holdCart) {
                $cart->checkout_order_id = $order->id;
                $cart->save();
            } else {
                $cart->items()->delete();
            }

            return $order->load('items.product');
        });
    }

    /**
     * @return Collection<int, Order>|LengthAwarePaginator<int, Order>
     */
    public function getOrders(User $user, ?int $page = null): Collection|LengthAwarePaginator
    {
        $query = Order::query()->where('user_id', $user->id)
            ->with('items.product')
            ->latest()
            ->orderByDesc('id');

        if (!TestPaymentEnvironment::allowsReconciliation()) {
            $query->where('test_order', false);
        }

        // Explicit pagination is opt-in; preserve the legacy unpaginated response.
        return $page === null ? $query->get() : $query->paginate(perPage: 30, page: $page);
    }

    public function getOrder(User $user, int $orderId): Order
    {
        return Order::query()
            ->where('user_id', $user->id)
            ->with('items.product')
            ->findOrFail($orderId);
    }

    /**
     * @return LengthAwarePaginator<int, Order>
     */
    public function getAdminOrders(int $page): LengthAwarePaginator
    {
        return $this->storefrontOrders($this->adminOrderQuery())
            ->orderByDesc('id')->paginate(perPage: 30, page: $page);
    }

    public function getAdminOrder(int $orderId): Order
    {
        return $this->adminOrderQuery()->findOrFail($orderId);
    }

    public function updateStatus(
        int $orderId,
        OrderStatus $status,
    ): Order {
        return DB::transaction(function () use ($orderId, $status): Order {
            /** @var Order $order */
            $order = Order::query()
                ->lockForUpdate()
                ->findOrFail($orderId);

            if (
                $order->status === OrderStatus::CANCELLED
                || $order->status === OrderStatus::COMPLETED
            ) {
                throw new TranslatableException(
                    'api.order.invalid_status',
                    [
                        'status' => $order->status->value,
                    ],
                );
            }

            if (!$order->paymentAllowsStatusChange($status)) {
                throw new TranslatableException('api.order.payment_controls_status');
            }

            $order->status = $status;

            if (
                $status === OrderStatus::PAID
                && $order->paid_at === null
            ) {
                $order->paid_at = now();
            }

            $order->save();

            return $order->refresh()->load('items.product');
        });
    }

    /**
     * @param Builder<Order> $query
     * @return Builder<Order>
     */
    private function storefrontOrders(Builder $query): Builder
    {
        return TestPaymentEnvironment::allowsIsolatedTestPayments() ? $query : $query->where('test_order', false);
    }

    /**
     * @return Builder<Order>
     */
    private function adminOrderQuery(): Builder
    {
        return Order::query()
            ->with(['user:id,name,email', 'items.product'])
            ->withExists([
                'payments',
                'payments as pending_payment_exists' => static fn (Builder $query) => $query->where('status', PaymentStatus::PENDING),
            ]);
    }
}
