<?php

declare(strict_types=1);

namespace Tests\Feature\Order;

use App\Modules\Auth\Domain\Models\User;
use App\Modules\Cart\Domain\Models\Cart;
use App\Modules\Cart\Domain\Models\CartItem;
use App\Modules\Catalog\Domain\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakesYooKassaCheckout;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

final class CreateOrderTest extends TestCase
{
    use FakesYooKassaCheckout;
    use RefreshDatabase;

    private User $user;

    public function test_can_create_order(): void
    {
        $product = $this->addProductToCart(
            quantity: 2,
            price: 500,
        );

        $item = CartItem::query()->sole();
        $response = $this->createOrder()
            ->assertCreated()
            ->assertJsonPath('payment.status', 'pending');

        $this->assertDatabaseHas('orders', [
            'user_id' => $this->user->id,
            'status' => 'created',
            'total_price' => 1_000,
            'region' => 'Moscow Region',
            'city' => 'Moscow',
            'street' => 'Tverskaya',
            'house' => '1',
            'entrance' => '2',
            'apartment' => '10',
            'postal_code' => '125009',
        ]);

        $this->assertDatabaseHas('order_items', [
            'product_id' => $product->id,
            'product_name' => 'Pepperoni',
            'quantity' => 2,
            'price' => 500,
        ]);

        $this->withHeader('Idempotency-Key', (string) Str::uuid());
        $this->createOrder()->assertUnprocessable()
            ->assertJsonPath('errors.cart.0', __('api.order.checkout_cart_reserved'));

        $this->assertDatabaseHas('carts', ['id' => $item->cart_id, 'checkout_order_id' => $response->json('data.id')]);
        $this->assertDatabaseCount('cart_items', 1);
        $this->assertDatabaseHas('cart_items', ['id' => $item->id, 'cart_id' => $item->cart_id, 'product_id' => $product->id, 'quantity' => 2]);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_order_total_is_calculated_from_multiple_products(): void
    {
        $this->addProductToCart(
            name: 'Pepperoni',
            quantity: 2,
            price: 500,
        );

        $this->addProductToCart(
            name: 'Cola',
            quantity: 3,
            price: 200,
        );

        $this->createOrder()
            ->assertCreated();

        $this->assertDatabaseHas('orders', [
            'user_id' => $this->user->id,
            'total_price' => 1_600,
        ]);

        $this->assertDatabaseCount('order_items', 2);
    }

    public function test_snacks_and_desserts_can_be_added_to_cart_and_snapshotted_in_order(): void
    {
        $snack = Product::factory()->create(['name' => 'Картофель фри', 'category' => 'snack', 'price' => 250]);
        $dessert = Product::factory()->create(['name' => 'Чизкейк', 'category' => 'dessert', 'price' => 400]);

        $this->postJson('/api/cart/items', ['product_id' => $snack->id, 'quantity' => 2])->assertOk();
        $this->postJson('/api/cart/items', ['product_id' => $dessert->id, 'quantity' => 1])->assertOk();
        $this->createOrder()->assertCreated()->assertJsonPath('data.total_price', '900.00');

        $this->assertDatabaseHas('order_items', [
            'product_id' => $snack->id,
            'product_name' => 'Картофель фри',
            'quantity' => 2,
            'price' => 250,
        ]);
        $this->assertDatabaseHas('order_items', [
            'product_id' => $dessert->id,
            'product_name' => 'Чизкейк',
            'quantity' => 1,
            'price' => 400,
        ]);
    }

    public function test_cannot_create_order_without_cart(): void
    {
        $this->createOrder()
            ->assertUnprocessable()
            ->assertJsonValidationErrors('cart');

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_cannot_create_order_with_empty_cart(): void
    {
        Cart::factory()
            ->for($this->user)
            ->create();

        $this->createOrder()
            ->assertUnprocessable()
            ->assertJsonValidationErrors('cart');

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_cannot_create_order_with_invalid_address(): void
    {
        $this->addProductToCart();

        $this->postJson('/api/orders', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'region',
                'city',
                'street',
                'house',
                'postal_code',
            ]);

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_total_overflow_is_rejected_without_consuming_cart(): void
    {
        $this->addProductToCart(quantity: 5, price: 21_474_836);
        $this->createOrder()->assertUnprocessable()->assertJsonValidationErrors('cart');
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('cart_items', 1);
    }

    public function test_client_cannot_override_order_owner_price_or_status(): void
    {
        $this->addProductToCart(quantity: 2, price: 500);
        $other = User::factory()->create();
        $this->postJson('/api/orders', array_merge($this->address(), [
            'user_id' => $other->id, 'total_price' => 0, 'status' => 'paid',
            'items' => [['price' => 0, 'quantity' => 100]],
        ]))->assertCreated()->assertJsonPath('data.status', 'created');
        $this->assertDatabaseHas('orders', ['user_id' => $this->user->id, 'total_price' => 1_000, 'status' => 'created']);
        $this->assertDatabaseHas('order_items', ['price' => 500, 'quantity' => 2]);
    }

    public function test_pickup_needs_no_delivery_address_and_exposes_configured_location(): void
    {
        config(['orders.pickup_address' => 'Pickup location']);
        $this->addProductToCart();

        $this->postJson('/api/orders', ['delivery_method' => 'pickup'])
            ->assertCreated()
            ->assertJsonPath('data.address', null)
            ->assertJsonPath('data.pickup_address', 'Pickup location')
            ->assertJsonPath('data.payment_method', 'online')
            ->assertJsonPath('data.paid_at', null);
    }

    public function test_legacy_courier_still_requires_and_preserves_a_delivery_address(): void
    {
        $this->addProductToCart();

        $this->postJson('/api/orders', ['delivery_method' => 'courier'])
            ->assertUnprocessable()->assertJsonValidationErrors(['region', 'city', 'street', 'house', 'postal_code']);
        $this->postJson('/api/orders', array_replace($this->address(), ['delivery_method' => 'courier']))
            ->assertCreated()
            ->assertJsonPath('data.delivery_method', 'courier')
            ->assertJsonPath('data.address.city', $this->address()['city']);
    }

    public function test_checkout_rejects_saved_cart_above_category_limit(): void
    {
        $this->addProductToCart(quantity: 11);

        $this->createOrder()->assertUnprocessable()->assertJsonValidationErrors('cart');
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('cart_items', 1);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeYooKassaCheckout();

        $this->user = User::factory()->create();

        $this->withHeader(
            'Authorization',
            'Bearer ' . JWTAuth::fromUser($this->user),
        );
    }

    /**
     * @return array<string, string>
     */
    private function address(): array
    {
        return [
            'delivery_method' => 'delivery',
            'region' => 'Moscow Region',
            'city' => 'Moscow',
            'street' => 'Tverskaya',
            'house' => '1',
            'entrance' => '2',
            'apartment' => '10',
            'postal_code' => '125009',
        ];
    }

    private function addProductToCart(
        string $name = 'Pepperoni',
        int $quantity = 2,
        int $price = 500,
    ): Product {
        $product = Product::factory()->create([
            'name' => $name,
            'price' => $price,
        ]);

        $cart = Cart::query()->firstOrCreate([
            'user_id' => $this->user->id,
        ]);

        CartItem::factory()
            ->for($cart)
            ->for($product)
            ->create([
                'quantity' => $quantity,
            ]);

        return $product;
    }

    private function createOrder(): TestResponse
    {
        return $this->postJson(
            '/api/orders',
            $this->address(),
        );
    }
}
