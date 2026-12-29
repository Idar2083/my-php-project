<?php

declare(strict_types=1);

namespace Tests\Feature\Catalog;

use App\Modules\Catalog\Domain\Models\Product;
use App\Modules\Catalog\Infrastructure\Search\ProductDocumentBuilder;
use App\Modules\Catalog\Infrastructure\Search\ProductIndex;
use Elastic\Elasticsearch\Client;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class ProductSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_search_validation(): void
    {
        foreach (['a', str_repeat('я', 101), 'а б в г д е ж з и'] as $invalid) {
            $this->getJson('/api/products?search=' . urlencode($invalid))->assertUnprocessable()->assertJsonValidationErrors('search');
            $this->getJson('/api/products?q=' . urlencode($invalid))->assertUnprocessable()->assertJsonValidationErrors('q');
        }
        foreach ([0, 334] as $page) {
            $this->getJson('/api/products?q=pizza&page=' . $page)->assertUnprocessable()->assertJsonValidationErrors('page');
        }
    }

    public function test_unavailable_search_does_not_affect_cached_catalog(): void
    {
        config(['elasticsearch.host' => 'http://127.0.0.1:1', 'app.debug' => true]);
        Product::factory()->create();
        $this->getJson('/api/products?q=pizza')->assertStatus(503)->assertExactJson(['message' => 'Поиск временно недоступен.']);
        $this->getJson('/api/products?q=%20')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_alias_search_filters_sorts_and_pages_matching_products(): void
    {
        if (!getenv('TEST_ELASTICSEARCH_URL')) {
            self::markTestSkipped('Requires a test Elasticsearch instance.');
        }
        $index = 'test-search-' . bin2hex(random_bytes(6));
        $alias = $index . '-alias';
        config(['elasticsearch.host' => getenv('TEST_ELASTICSEARCH_URL'), 'elasticsearch.write_alias' => $alias, 'elasticsearch.api_key' => null, 'elasticsearch.username' => null]);
        $client = app(Client::class);
        app(ProductIndex::class)->create($index);
        try {
            $client->indices()->putAlias(['index' => $index, 'name' => $alias]);
            $products = Product::factory()->count(31)->create(['name' => 'Маргарита', 'description' => 'Базилик', 'category' => 'pizza', 'price' => 20]);
            $cheap = $products->last();
            $cheap->update(['price' => 5]);
            $products->push(Product::factory()->create(['name' => 'Маргарита', 'description' => 'Базилик', 'category' => 'drink']));
            $pepperoni = Product::factory()->create(['name' => 'Пепперони', 'description' => 'Пицца с сыром']);
            $orange = Product::factory()->create(['name' => 'Добрый Апельсин', 'description' => 'Сок']);
            $products->push($pepperoni, $orange);
            $bulk = [];
            foreach ($products as $product) {
                $bulk[] = ['index' => ['_id' => $product->id]];
                $bulk[] = app(ProductDocumentBuilder::class)->build($product);
            }
            $result = $client->bulk(['index' => $index, 'refresh' => 'true', 'body' => $bulk])->asArray();
            self::assertFalse($result['errors']);
            foreach (['search=пица', 'q=пица', 'search=пица&q=Базилик'] as $parameters) {
                $this->getJson('/api/products?' . $parameters)->assertOk()
                    ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $pepperoni->id);
            }
            foreach (['ПЕ', 'Пеперони'] as $query) {
                $this->getJson('/api/products?q=' . urlencode($query))->assertOk()
                    ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $pepperoni->id);
            }
            $this->getJson('/api/products?q=' . urlencode('со'))->assertOk()
                ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $orange->id);
            foreach (['аргар', 'Маргорита', 'азил'] as $query) {
                $this->getJson('/api/products?category=pizza&sort=price-asc&q=' . urlencode($query))
                    ->assertOk()->assertJsonPath('data.0.id', $cheap->id)->assertJsonCount(30, 'data')
                    ->assertJsonPath('meta.total', 31)->assertJsonPath('meta.last_page', 2);
            }
            $this->getJson('/api/products?q=' . urlencode('Базилик') . '&category=pizza&sort=price-desc&page=2')
                ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $cheap->id);
            $this->getJson('/api/products?q=zzzz&page=333')->assertOk()->assertJsonCount(0, 'data');
        } finally {
            $client->indices()->delete(['index' => $index]);
        }
    }
}
