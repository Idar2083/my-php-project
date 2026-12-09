<?php

declare(strict_types=1);

namespace Tests\Feature\Order;

use App\Modules\Auth\Domain\Models\User;
use App\Modules\Cart\Domain\Models\Cart;
use App\Modules\Cart\Domain\Models\CartItem;
use App\Modules\Catalog\Domain\Models\Product;
use App\Modules\Order\Domain\Enums\OrderStatus;
use App\Modules\Order\Domain\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\FakesYooKassaCheckout;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

final class OrderReplayTest extends TestCase
{
    use FakesYooKassaCheckout;
    use RefreshDatabase;

    public function test_replaying_checkout_without_refilling_cart_does_not_create_another_order(): void
    {
        $this->fakeYooKassaCheckout();
        $buyer = User::factory()->create();
        $cart = Cart::factory()->for($buyer)->create();
        $product = Product::factory()->create(['price' => '12.50']);
        $item = CartItem::factory()->for($cart)->for($product)->create(['quantity' => 2]);
        $this->withToken(JWTAuth::fromUser($buyer));
        $body = ['region' => 'Region', 'city' => 'City', 'street' => 'Street', 'house' => '1', 'postal_code' => '123456', 'delivery_method' => 'delivery'];
        $checkout = $this->postJson('/api/orders', $body)->assertCreated()
            ->assertJsonPath('data.total_price', '25.00')
            ->assertJsonPath('payment.status', 'pending');
        $id = $checkout->json('data.id');
        $this->postJson('/api/orders', $body)->assertOk()
            ->assertJsonPath('data.id', $id)
            ->assertJsonPath('payment.id', $checkout->json('payment.id'));
        $this->withHeader('Idempotency-Key', (string) Str::uuid());
        $this->postJson('/api/orders', $body)->assertUnprocessable()->assertJsonValidationErrors('cart')
            ->assertJsonPath('errors.cart.0', __('api.order.checkout_cart_reserved'))
            ->assertJsonMissingPath('trace')->assertJsonMissingPath('exception');
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('order_items', 1);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('cart_items', 1);
        $this->assertDatabaseHas('carts', ['id' => $cart->id, 'checkout_order_id' => $id]);
        $this->assertDatabaseHas('cart_items', ['id' => $item->id, 'cart_id' => $cart->id, 'product_id' => $product->id, 'quantity' => 2]);
        $this->getJson('/api/orders/' . $id)->assertOk()->assertJsonPath('data.items.0.quantity', 2);
        Http::assertSentCount(1);
    }

    public function test_terminal_orders_reject_every_transition_including_repeat_completion_and_cancellation(): void
    {
        $admin = User::factory()->admin()->create();
        $order = Order::query()->create([
            'user_id' => $admin->id, 'total_price' => '25.00', 'delivery_method' => 'delivery',
            'region' => 'Region', 'city' => 'City', 'street' => 'Street', 'house' => '1', 'postal_code' => '123456',
        ]);
        $this->withToken(JWTAuth::fromUser($admin));
        foreach ([OrderStatus::COMPLETED, OrderStatus::CANCELLED] as $terminal) {
            $order->status = $terminal;
            $order->save();
            foreach (OrderStatus::cases() as $target) {
                $this->putJson('/api/orders/' . $order->id . '/status', ['status' => $target->value])->assertConflict()
                    ->assertJsonMissingPath('trace')->assertJsonMissingPath('exception');
                self::assertSame($terminal, $order->refresh()->status);
            }
        }
    }
}
