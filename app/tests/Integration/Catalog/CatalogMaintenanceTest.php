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
        $this->interceptRequests($intercept);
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

    /** @return list<array{string}> */
    public static function publicationFailures(): array
    {
        return [['preparation'], ['settings'], ['before'], ['after'], ['verification'], ['recovery']];
    }

    #[DataProvider('publicationFailures')]
    public function test_failed_publication_releases_writers_and_rechecks_changes(string $stage): void
    {
        $dsn = 'host=127.0.0.1 dbname=pizza_provision_fixture port=' . getenv('PIZZA_CATALOG_FIXTURE_PORT');
        $writer = pg_connect($dsn . ' user=pizza_runtime password=fixture-runtime', PGSQL_CONNECT_FORCE_NEW);
        pg_query($writer, "SET lock_timeout='2s'");
        $insert = "INSERT INTO products(name,category,price) VALUES ('Fixture','pizza',100) RETURNING id";
        $updated = (int) pg_fetch_result(pg_query($writer, $insert), 0, 0);
        $removed = (int) pg_fetch_result(pg_query($writer, $insert), 0, 0);
        $monitor = new \PDO('pgsql:' . str_replace(' ', ';', $dsn), 'pizza_migrator', 'fixture-migrator');
        $prepared = static fn (): int => (int) $monitor->query('SELECT count(*) FROM pg_prepared_xacts WHERE database=current_database()')->fetchColumn();
        self::assertSame(0, $prepared());
        $client = app(Client::class);
        $transport = new HttpClient();
        $published = false;
        $waiting = false;
        $pid = (int) DB::scalar('SELECT pg_backend_pid()');
        $disconnected = false;
        $this->interceptRequests(static function (RequestInterface $request) use (
            $transport, $stage, $prepared, $monitor, $pid, $writer, $updated, $removed, $insert, &$published, &$waiting, &$disconnected
        ): ResponseInterface {
            $beforePrepare = $stage === 'preparation' && str_ends_with($request->getUri()->getPath(), '/_refresh');
            if (!$beforePrepare && $prepared() === 0) {
                return $transport->sendRequest($request);
            }
            if ($stage === 'recovery' && !$disconnected) {
                $monitor->query('SELECT pg_terminate_backend(' . $pid . ')');
                $disconnected = true;

                throw new \RuntimeException('Lost PostgreSQL connection.');
            }
            $aliases = str_ends_with($request->getUri()->getPath(), '/_aliases');
            if (!$beforePrepare && !$published && !$aliases && !in_array($stage, ['settings', 'recovery'], true)) {
                return $transport->sendRequest($request);
            }
            if ($aliases && in_array($stage, ['after', 'verification'], true)) {
                $response = $transport->sendRequest($request);
                self::assertSame(200, $response->getStatusCode());
                $published = true;
                if ($stage === 'verification') {
                    return $response;
                }
            }
            self::assertSame($beforePrepare ? 0 : 1, $prepared());
            self::assertTrue(pg_send_query($writer, "WITH changed AS (UPDATE products SET price=450 WHERE id={$updated}),
                removed AS (DELETE FROM products WHERE id={$removed}) {$insert}"));
            $blocked = $monitor->prepare("SELECT EXISTS (SELECT FROM pg_locks
                WHERE pid=? AND relation=(SELECT oid FROM pg_class WHERE relname='products' AND relnamespace='public'::regnamespace) AND mode='RowExclusiveLock' AND NOT granted)");
            $deadline = microtime(true) + 1;
            do {
                $blocked->execute([pg_get_pid($writer)]);
                $waiting = $blocked->fetchColumn();
                if (!$waiting) {
                    usleep(10000);
                }
            } while (!$waiting && microtime(true) < $deadline);

            throw new \RuntimeException('Simulated Elasticsearch outage.');
        });

        try {
            if ($stage === 'recovery') {
                try {
                    $this->artisan('catalog:search-reindex')->execute();
                    self::fail('Expected a lost backend.');
                } catch (\Exception) {
                    self::assertTrue($disconnected);
                }
                DB::purge('pgsql');
                self::assertSame(1, $prepared());
            }
            $this->artisan('catalog:search-reindex', ['--recover' => $disconnected])->execute();
            self::fail('Expected Elasticsearch failure.');
        } catch (\RuntimeException $error) {
            self::assertSame('Simulated Elasticsearch outage.', $error->getMessage());
        } finally {
            app()->instance(Client::class, $client);
        }

        self::assertTrue($waiting);
        self::assertSame(0, $prepared());
        $result = pg_get_result($writer);
        self::assertSame(PGSQL_TUPLES_OK, pg_result_status($result), pg_result_error($result));
        $created = (int) pg_fetch_result($result, 0, 0);
        $state = DB::table('catalog_search_control')->where('id', 1)->firstOrFail();
        self::assertTrue($state->paused);
        self::assertSame('cutover', $state->phase);
        $alias = $state->alias_name;
        self::assertSame([$published ? $state->target : $state->active], array_keys($client->indices()->getAlias(['name' => $alias])->asArray()));

        $this->artisan('catalog:search-reindex', ['--recover' => true])->assertSuccessful();
        self::assertSame(0, $prepared());
        $ready = DB::table('catalog_search_control')->where('id', 1)->firstOrFail();
        self::assertFalse($ready->paused);
        self::assertSame($state->target, $ready->active);
        self::assertSame($state->operation, $ready->generation);
        $document = static fn (int $id): array => $client->get(['index' => $alias, 'id' => $id])->asArray();
        self::assertSame($created, $document($created)['_source']['id']);
        self::assertSame(450, $document($updated)['_source']['price']);
        self::assertSame(2, $document($updated)['_version']);
        self::assertSame([], $document($removed)['_source']);
        self::assertSame(2, $document($removed)['_version']);
    }

    private function interceptRequests(\Closure $intercept): void
    {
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
    }
}
