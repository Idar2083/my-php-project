<?php

declare(strict_types=1);

namespace Tests\Integration\Catalog;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

abstract class CatalogFixtureTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $port = getenv('PIZZA_CATALOG_FIXTURE_PORT');
        $url = getenv('TEST_ELASTICSEARCH_URL');
        if (!$port || !$url) {
            self::markTestSkipped('Requires the dedicated catalog PostgreSQL fixture and loopback Elasticsearch.');
        }
        self::assertMatchesRegularExpression('/^[0-9]+$/D', $port);
        self::assertMatchesRegularExpression('~^http://127\.0\.0\.1:[0-9]+$~D', $url);
        $index = 'test-sync-' . bin2hex(random_bytes(8));
        config(['elasticsearch.host' => $url, 'elasticsearch.index' => $index, 'elasticsearch.write_alias' => $index . '-write', 'elasticsearch.api_key' => null,
            'database.connections.pgsql.host' => '127.0.0.1', 'database.connections.pgsql.port' => $port,
            'database.connections.pgsql.database' => 'pizza_provision_fixture', 'database.connections.pgsql.url' => null,
            'database.connections.pgsql.username' => 'pizza_migrator', 'database.connections.pgsql.password' => 'fixture-migrator']);
        DB::purge('pgsql');
        $state = DB::table('catalog_search_control')->where('id', 1)->firstOrFail();
        if ($state->alias_name !== null) {
            config(['elasticsearch.write_alias' => $state->alias_name, 'elasticsearch.index' => $state->active]);
            // A reindex keeps the configured bootstrap physical name distinct from its write alias.
        }
        $this->artisan('catalog:search-reconcile', ['--recover' => true])->assertSuccessful();
    }
}
