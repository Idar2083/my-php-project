<?php

declare(strict_types=1);

namespace Tests\Feature\Cart;

use App\Modules\Auth\Domain\Models\User;
use App\Modules\Cart\Domain\Models\CartItem;
use App\Modules\Catalog\Domain\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

final class CartValidationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    public function test_cannot_add_nonexistent_product(): void
    {
        $this->auth()
            ->postJson('/api/cart/items', [
                'product_id' => 999,
                'quantity' => 1,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('product_id');
    }

    public function test_cannot_exceed_pizza_limit(): void
    {
        $product = $this->createProduct();

        $this->auth()
            ->postJson('/api/cart/items', [
                'product_id' => $product->id,
                'quantity' => 11,
            ])
            ->assertUnprocessable();

        $this->assertDatabaseCount('cart_items', 0);
    }

    public function test_cannot_exceed_drink_limit(): void
    {
        $product = $this->createProduct(
            'Cola',
            'drink',
        );

        $this->auth()
            ->postJson('/api/cart/items', [
                'product_id' => $product->id,
                'quantity' => 21,
            ])
            ->assertUnprocessable();

        $this->assertDatabaseCount('cart_items', 0);
    }

    public function test_new_categories_share_the_existing_total_cart_limit(): void
    {
        $snack = $this->createProduct('Картофель фри', 'snack');
        $dessert = $this->createProduct('Чизкейк', 'dessert');

        $this->auth()->postJson('/api/cart/items', ['product_id' => $snack->id, 'quantity' => 20])->assertOk();
        $this->auth()->postJson('/api/cart/items', ['product_id' => $dessert->id, 'quantity' => 10])->assertOk();
        $this->auth()->postJson('/api/cart/items', ['product_id' => $snack->id, 'quantity' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors('quantity');

        $this->assertDatabaseHas('cart_items', ['product_id' => $snack->id, 'quantity' => 20]);
        $this->assertDatabaseHas('cart_items', ['product_id' => $dessert->id, 'quantity' => 10]);
    }

    public function test_cannot_exceed_pizza_limit_with_different_products(): void
    {
        $pepperoni = $this->createProduct(
            'Pepperoni',
            'pizza',
        );

        $margherita = $this->createProduct(
            'Margherita',
            'pizza',
        );

        $this->addProduct($pepperoni, 6);

        $this->auth()
            ->postJson('/api/cart/items', [
                'product_id' => $margherita->id,
                'quantity' => 5,
            ])
            ->assertUnprocessable();

        $this->assertDatabaseHas('cart_items', [
            'product_id' => $pepperoni->id,
            'quantity' => 6,
        ]);

        $this->assertDatabaseMissing('cart_items', [
            'product_id' => $margherita->id,
        ]);
    }

    public function test_guest_cannot_access_cart(): void
    {
        $this->getJson('/api/cart')
            ->assertUnauthorized();
    }

    public function test_cannot_update_pizza_quantity_over_limit(): void
    {
        $item = $this->addProduct(
            $this->createProduct(),
            2,
        );

        $this->auth()
            ->putJson('/api/cart/items/' . $item->id, [
                'quantity' => 11,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('quantity');

        $this->assertDatabaseHas('cart_items', [
            'id' => $item->id,
            'quantity' => 2,
        ]);
    }

    public function test_cannot_update_drink_quantity_over_limit(): void
    {
        $item = $this->addProduct(
            $this->createProduct(
                'Cola',
                'drink',
            ),
            2,
        );

        $this->auth()
            ->putJson('/api/cart/items/' . $item->id, [
                'quantity' => 21,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('quantity');

        $this->assertDatabaseHas('cart_items', [
            'id' => $item->id,
            'quantity' => 2,
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
    }

    private function auth(): self
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . JWTAuth::fromUser($this->user),
        );
    }

    private function createProduct(
        string $name = 'Pepperoni',
        string $category = 'pizza',
    ): Product {
        return Product::create([
            'name' => $name,
            'category' => $category,
            'description' => 'Test product',
            'price' => 799,
            'weight' => 0.55,
        ]);
    }

    private function addProduct(
        Product $product,
        int $quantity = 1,
    ): CartItem {
        $this->auth()
            ->postJson('/api/cart/items', [
                'product_id' => $product->id,
                'quantity' => $quantity,
            ])
            ->assertOk();

        return CartItem::query()
            ->whereHas('cart', function ($query): void {
                $query->where('user_id', $this->user->id);
            })
            ->where('product_id', $product->id)
            ->firstOrFail();
    }
}
