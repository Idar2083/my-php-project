<?php

declare(strict_types=1);

namespace Tests\Integration\Catalog;

use App\Modules\Catalog\Infrastructure\Search\ProductDocumentBuilder;
use App\Modules\Catalog\Infrastructure\Search\ProductSync;
use Elastic\Elasticsearch\Client;
use Elastic\Elasticsearch\ClientBuilder;
use Elastic\Elasticsearch\Exception\ClientResponseException;
use Illuminate\Support\Facades\DB;

final class ProductSyncTest extends CatalogFixtureTestCase
{
    public function test_revision_retries_concurrent_writers_and_durable_tombstone(): void
    {
        $port = getenv('PIZZA_CATALOG_FIXTURE_PORT');
        $index = DB::table('catalog_search_control')->where('id', 1)->value('active');
        config(['database.connections.pgsql.username' => 'pizza_catalog_worker', 'database.connections.pgsql.password' => 'fixture-worker']);
        DB::purge('pgsql');
        $this->artisan('catalog:sync-products', ['--once' => true])->assertSuccessful();
        $dsn = 'host=127.0.0.1 port=' . $port . ' dbname=pizza_provision_fixture user=pizza_runtime password=fixture-runtime';
        $writer = pg_connect($dsn);
        $other = pg_connect($dsn, PGSQL_CONNECT_FORCE_NEW);
        $id = (int) pg_fetch_result(pg_query($writer, "INSERT INTO products(name, category, price) VALUES ('Pizza','pizza',150) RETURNING id"), 0, 0);
        $state = DB::table('catalog_search_state')->where('product_id', $id);
        $offline = ClientBuilder::create()->setHosts(['http://127.0.0.1:1'])->setRetries(0)->build();
        self::assertTrue((new ProductSync($offline, new ProductDocumentBuilder()))->processOne());
        self::assertEquals(1, $state->value('attempts'));
        self::assertFalse($state->value('processed'));
        self::assertTrue($state->clone()->whereRaw('available_at > statement_timestamp()')->exists());
        $state->clone()->update(['available_at' => DB::raw('statement_timestamp()')]);
        $sync = app(ProductSync::class);
        self::assertTrue($sync->processOne());
        $client = app(Client::class);
        $key = ['index' => $index, 'id' => (string) $id];
        $first = $client->get($key)->asArray();
        self::assertSame(150, $first['_source']['price']);
        $state->clone()->update(['processed' => false, 'available_at' => DB::raw('statement_timestamp()')]);
        self::assertTrue($sync->processOne());
        self::assertSame(1, $client->get($key)->asArray()['_version']);

        pg_query($writer, 'BEGIN');
        pg_query($writer, 'UPDATE products SET price=200 WHERE id=' . $id);
        self::assertTrue(pg_send_query($other, 'UPDATE products SET price=300 WHERE id=' . $id));
        pg_query($writer, 'COMMIT');
        self::assertSame(PGSQL_COMMAND_OK, pg_result_status(pg_get_result($other)));
        self::assertTrue($sync->processOne());
        $latest = $client->get($key)->asArray();
        self::assertSame(3, $latest['_version']);
        self::assertSame(300, $latest['_source']['price']);
        pg_query($writer, 'DELETE FROM products WHERE id=' . $id);
        self::assertTrue($sync->processOne());
        self::assertTrue($state->value('tombstone'));
        self::assertTrue($state->value('processed'));
        self::assertSame([], $client->get($key)->asArray()['_source']);
        try {
            $client->index($key + ['version_type' => 'external_gte', 'version' => 3, 'body' => $latest['_source']]);
            self::fail('Stale update accepted');
        } catch (ClientResponseException $exception) {
            self::assertSame(409, $exception->getCode());
        }
        self::assertFalse($sync->processOne());
    }
}
