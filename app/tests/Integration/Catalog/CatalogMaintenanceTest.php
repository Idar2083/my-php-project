<?php

declare(strict_types=1);

namespace Tests\Integration\Catalog;

use Elastic\Elasticsearch\Client;
use Elastic\Elasticsearch\ClientBuilder;
use GuzzleHttp\Client as HttpClient;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

final class CatalogMaintenanceTest extends CatalogFixtureTestCase
{
    public function test_reconcile_rebuilds_an_index_with_an_orphan(): void
    {
        $client = app(Client::class);
        $alias = config('elasticsearch.write_alias');
        $key = ['index' => $alias, 'id' => 'orphan'];
        $source = $client->index($key + ['body' => ['name' => 'Orphan']])->asArray()['_index'];
        $this->artisan('catalog:search-reconcile')->assertSuccessful();
        self::assertFalse($client->exists($key)->asBool());
        self::assertNotSame([$source], array_keys($client->indices()->getAlias(['name' => $alias])->asArray()));
    }

    /** @return list<array{string}> */
    public static function outcomes(): array
    {
        return [['before'], ['after']];
    }

    #[DataProvider('outcomes')]
    public function test_disconnected_publication_and_rollback(string $outcome): void
    {
        $port = getenv('PIZZA_CATALOG_FIXTURE_PORT');
        $dsn = 'pgsql:host=127.0.0.1;dbname=pizza_provision_fixture;port=' . $port;
        $writer = new \PDO($dsn, 'pizza_runtime', 'fixture-runtime');
        $monitor = new \PDO($dsn, 'pizza_migrator', 'fixture-migrator');
        $worker = new \PDO($dsn, 'pizza_catalog_worker', 'fixture-worker');
        $pid = (int) DB::scalar('SELECT pg_backend_pid()');
        $alias = config('elasticsearch.write_alias');
        $source = DB::table('catalog_search_control')->where('id', 1)->value('active');
        $id = (int) $writer->query("INSERT INTO products(name,category,price) VALUES ('Cutover','pizza',100) RETURNING id")->fetchColumn();
        $deleted = (int) $writer->query("INSERT INTO products(name,category,price) VALUES ('Removed','pizza',100) RETURNING id")->fetchColumn();
        $client = app(Client::class);
        $transport = new HttpClient();
        $changed = false;
        $interrupted = false;
        $cutover = null;
        $intercept = static function (RequestInterface $request) use ($transport, $writer, $monitor, $worker, $pid, $id, $deleted, $outcome, &$changed, &$interrupted, &$cutover): ResponseInterface {
            $path = $request->getUri()->getPath();
            if (str_ends_with($path, '/_aliases')) {
                $cutover = $request;
                self::assertTrue($worker->query('SELECT paused FROM catalog_search_control')->fetchColumn());
                self::assertFalse($worker->query('SELECT pg_try_advisory_lock_shared(155,1)')->fetchColumn());
                if ($outcome === 'after') {
                    self::assertSame(200, $transport->sendRequest($request)->getStatusCode());
                }
                $monitor->query('SELECT pg_terminate_backend(' . $pid . ')');
                $interrupted = true;

                throw new \RuntimeException('Simulated lost alias response.');
            }
            $result = $transport->sendRequest($request);
            if (!$changed && str_ends_with($path, '/_bulk')) {
                $writer->beginTransaction();
                $writer->exec('UPDATE products SET price=200 WHERE id=' . $id);
                $writer->exec('DELETE FROM products WHERE id=' . $deleted);
                $writer->commit();
                $changed = true;
            }

            return $result;
        };
        $http = new class ($intercept) implements ClientInterface {
            public function __construct(private readonly \Closure $intercept)
            {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return ($this->intercept)($request);
            }
        };
        app()->instance(Client::class, ClientBuilder::create()->setHosts([config('elasticsearch.host')])->setRetries(0)->setHttpClient($http)->build());
        try {
            $this->artisan('catalog:search-reindex')->execute();
            self::fail('Cutover should be interrupted.');
        } catch (\Exception $error) {
            self::assertTrue($interrupted, $error->getMessage());
        } finally {
            app()->instance(Client::class, $client);
            DB::purge('pgsql');
        }

        self::assertTrue($changed);
        $state = DB::table('catalog_search_control')->where('id', 1)->firstOrFail();
        self::assertTrue($state->paused);
        $actual = array_keys($client->indices()->getAlias(['name' => $alias])->asArray());
        self::assertSame([$outcome === 'after' ? $state->target : $source], $actual);
        $writer->exec("SET lock_timeout='150ms'");
        try {
            $writer->exec('UPDATE products SET price=300 WHERE id=' . $id);
            self::fail('Lost PostgreSQL backend released the product lock.');
        } catch (\PDOException $error) {
            self::assertSame('55P03', $error->getCode());
        }
        config(['database.connections.pgsql.username' => 'pizza_catalog_worker', 'database.connections.pgsql.password' => 'fixture-worker']);
        DB::purge('pgsql');
        $this->artisan('catalog:sync-products', ['--once' => true])->assertSuccessful();
        self::assertFalse($worker->query('SELECT processed FROM catalog_search_state WHERE product_id=' . $id)->fetchColumn());
        config(['database.connections.pgsql.username' => 'pizza_migrator', 'database.connections.pgsql.password' => 'fixture-migrator']);
        DB::purge('pgsql');
        $this->artisan('catalog:search-reindex', ['--recover' => true])->assertSuccessful();
        $key = ['index' => $alias, 'id' => (string) $id];
        self::assertSame(200, $client->get($key)->asArray()['_source']['price']);
        self::assertSame([], $client->get(['index' => $alias, 'id' => (string) $deleted])->asArray()['_source']);
        $writer->exec('UPDATE products SET price=300 WHERE id=' . $id);
        $this->artisan('catalog:search-reindex', ['--rollback' => true])->assertSuccessful();
        self::assertSame($source, $client->get($key)->asArray()['_index']);
        self::assertSame(300, $client->get($key)->asArray()['_source']['price']);
        $cutover->getBody()->rewind();
        self::assertGreaterThanOrEqual(400, $transport->sendRequest($cutover)->getStatusCode());
        self::assertSame([$source], array_keys($client->indices()->getAlias(['name' => $alias])->asArray()));
        self::assertFalse($worker->query('SELECT paused FROM catalog_search_control')->fetchColumn());
    }
}
