<?php

declare(strict_types=1);

namespace Tests\Feature\Catalog;

use App\Modules\Auth\Domain\Models\User;
use App\Modules\Catalog\Domain\Models\Product;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Support\FakesYooKassaCheckout;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

final class CatalogSeederTest extends TestCase
{
    use FakesYooKassaCheckout;
    use RefreshDatabase;

    public function test_seed_is_idempotent_and_catalog_values_are_available_through_api_cart_and_order(): void
    {
        $this->seed(CatalogSeeder::class);
        $this->seed(CatalogSeeder::class);

        $this->assertDatabaseCount('products', 14);
        $this->assertSame([
            'dessert' => 2,
            'drink' => 4,
            'pizza' => 4,
            'snack' => 4,
        ], Product::query()->selectRaw('category, count(*) as product_count')
            ->groupBy('category')->orderBy('category')->pluck('product_count', 'category')->map(static fn ($count): int => (int) $count)->all());

        $expected = $this->approvedProducts();
        foreach ($expected as $name => $attributes) {
            $product = Product::query()->where('name', $name)->sole();
            $this->assertSame($attributes['category'], $product->category, $name);
            $this->assertEquals($attributes['price'], $product->price, $name);
            $this->assertEquals($attributes['price'] * 100, $product->getRawOriginal('price'), $name);
            $this->assertSame($attributes['weight_g'], $product->weight_g, $name);
            $this->assertSame($attributes['volume_ml'], $product->volume_ml, $name);
            $this->assertNull($product->image_path, $name);
            $this->assertSame($this->neutralDescription($attributes['category']), $product->description, $name);
        }

        $apiProducts = collect($this->getJson('/api/products')->assertOk()->json('data'))->keyBy('name');
        $this->assertCount(14, $apiProducts);
        foreach ($expected as $name => $attributes) {
            $apiProduct = $apiProducts->get($name);
            $this->assertNotNull($apiProduct, $name);
            $this->assertSame($attributes['category'], $apiProduct['category'], $name);
            $this->assertEquals($attributes['price'], $apiProduct['price'], $name);
            $this->assertSame($attributes['weight_g'], $apiProduct['weight_g'], $name);
            $this->assertSame($attributes['volume_ml'], $apiProduct['volume_ml'], $name);
            $this->assertNull($apiProduct['image_url'], $name);
        }

        $this->assertCatalogFlowsThroughCartAndOrder();
    }

    public function test_conflicting_existing_name_is_not_duplicated_or_modified_and_aborts_seed(): void
    {
        $existing = Product::factory()->create([
            'name' => '  ПЕППЕРОНИ  ',
            'category' => 'Pizza',
            'description' => 'Existing catalog entry',
            'price' => 111,
            'weight' => '0.750',
        ]);

        foreach ([1, 2] as $attempt) {
            try {
                $this->seed(CatalogSeeder::class);
                self::fail('A conflicting existing product must stop catalog seeding.');
            } catch (\RuntimeException $exception) {
                $this->assertStringContainsString('conflicts with the approved starter catalog', $exception->getMessage());
            }

            $this->assertDatabaseCount('products', 1);
        }

        $existing->refresh();
        $this->assertSame('  ПЕППЕРОНИ  ', $existing->name);
        $this->assertSame('Pizza', $existing->category);
        $this->assertSame('Existing catalog entry', $existing->description);
        $this->assertEquals(111, $existing->price);
        $this->assertSame('0.750', $existing->weight);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    /** @return array<string, array{category: string, price: int, weight_g: ?int, volume_ml: ?int}> */
    private function approvedProducts(): array
    {
        return [
            'Пепперони' => ['category' => 'pizza', 'price' => 599, 'weight_g' => 500, 'volume_ml' => null],
            'Четыре сыра' => ['category' => 'pizza', 'price' => 649, 'weight_g' => 500, 'volume_ml' => null],
            'Маргарита' => ['category' => 'pizza', 'price' => 549, 'weight_g' => 480, 'volume_ml' => null],
            'Гавайская' => ['category' => 'pizza', 'price' => 599, 'weight_g' => 500, 'volume_ml' => null],
            'Картофель фри' => ['category' => 'snack', 'price' => 199, 'weight_g' => 150, 'volume_ml' => null],
            'Куриные наггетсы' => ['category' => 'snack', 'price' => 249, 'weight_g' => 150, 'volume_ml' => null],
            'Луковые кольца' => ['category' => 'snack', 'price' => 199, 'weight_g' => 150, 'volume_ml' => null],
            'Сырные палочки' => ['category' => 'snack', 'price' => 279, 'weight_g' => 150, 'volume_ml' => null],
            'Добрый Кола' => ['category' => 'drink', 'price' => 149, 'weight_g' => null, 'volume_ml' => 500],
            'Добрый Апельсин' => ['category' => 'drink', 'price' => 149, 'weight_g' => null, 'volume_ml' => 500],
            'Черноголовка Байкал' => ['category' => 'drink', 'price' => 149, 'weight_g' => null, 'volume_ml' => 500],
            'Добрый Яблоко' => ['category' => 'drink', 'price' => 199, 'weight_g' => null, 'volume_ml' => 1_000],
            'Чизкейк' => ['category' => 'dessert', 'price' => 249, 'weight_g' => 120, 'volume_ml' => null],
            'Шоколадный брауни' => ['category' => 'dessert', 'price' => 249, 'weight_g' => 120, 'volume_ml' => null],
        ];
    }

    private function neutralDescription(string $category): string
    {
        return match ($category) {
            'pizza' => 'Пицца из меню Pizza & Drinks.',
            'snack' => 'Закуска из меню Pizza & Drinks.',
            'drink' => 'Напиток из меню Pizza & Drinks.',
            'dessert' => 'Десерт из меню Pizza & Drinks.',
        };
    }

    private function assertCatalogFlowsThroughCartAndOrder(): void
    {
        $this->fakeYooKassaCheckout();
        $user = User::factory()->create();
        $this->withHeader('Authorization', 'Bearer ' . JWTAuth::fromUser($user));

        $names = ['Пепперони', 'Картофель фри', 'Добрый Кола', 'Чизкейк'];
        $productIds = [];
        foreach ($names as $name) {
            $product = Product::query()->where('name', $name)->sole();
            $productIds[] = $product->id;
            $this->postJson('/api/cart/items', [
                'product_id' => $product->id,
                'quantity' => 1,
            ])->assertOk();
        }

        $cartCategories = collect($this->getJson('/api/cart')->assertOk()->json('data.items'))
            ->map(static fn (array $item): string => $item['product']['category'])
            ->sort()->values()->all();
        $this->assertSame(['dessert', 'drink', 'pizza', 'snack'], $cartCategories);

        $order = $this->postJson('/api/orders', [
            'delivery_method' => 'delivery',
            'region' => 'Moscow Region',
            'city' => 'Moscow',
            'street' => 'Tverskaya',
            'house' => '1',
            'entrance' => '2',
            'apartment' => '10',
            'postal_code' => '125009',
        ])->assertCreated()->assertJsonPath('data.total_price', '1196.00');

        $orderCategories = collect($order->json('data.items'))
            ->map(static fn (array $item): string => $item['product']['category'])
            ->sort()->values()->all();
        $this->assertSame(['dessert', 'drink', 'pizza', 'snack'], $orderCategories);
        $this->assertDatabaseCount('order_items', count($productIds));
    }
}
