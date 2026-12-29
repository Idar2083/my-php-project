<?php

declare(strict_types=1);

namespace Tests\Integration\Catalog;

use App\Modules\Catalog\Infrastructure\Search\ProductIndex;
use Elastic\Elasticsearch\Client;
use Tests\TestCase;

final class ProductIndexTest extends TestCase
{
    public function test_local_products_index_preserves_documents_and_analyzes_russian_terms(): void
    {
        $url = getenv('TEST_ELASTICSEARCH_URL');
        if (!$url) {
            self::markTestSkipped('Requires an isolated local Elasticsearch instance.');
        }
        self::assertMatchesRegularExpression('~^http://127\.0\.0\.1:[0-9]+$~D', $url);
        $name = 'test-products-' . bin2hex(random_bytes(8));
        config(['elasticsearch.host' => $url, 'elasticsearch.api_key' => null, 'elasticsearch.index' => $name]);
        self::assertSame(['name^3', 'description'], config('elasticsearch.search_fields'));
        $client = app(Client::class);
        $this->artisan('catalog:create-product-index')->assertSuccessful();
        $client->index(['index' => $name, 'id' => '1', 'body' => ['name' => 'Пепперони', 'price' => 19_900]]);
        app(ProductIndex::class)->create($name);
        self::assertSame(19_900, $client->get(['index' => $name, 'id' => '1'])->asArray()['_source']['price']);
        foreach (['name.partial' => 'ппер', 'name.fuzzy' => 'пепперони'] as $field => $term) {
            $analysis = $client->indices()->analyze(['index' => $name, 'body' => ['field' => $field, 'text' => 'Пепперони']]);
            self::assertContains($term, array_column($analysis->asArray()['tokens'], 'token'));
        }
    }
}
