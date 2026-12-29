<?php

declare(strict_types=1);

namespace Tests\Integration\Catalog;

use App\Modules\Catalog\Application\Contracts\ProductSearch;
use Elastic\Elasticsearch\Client;
use Elastic\Elasticsearch\ClientBuilder;
use GuzzleHttp\Client as HttpClient;
use Illuminate\Support\Facades\DB;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

final class CatalogReconciliationTest extends CatalogFixtureTestCase
{
    public function test_missed_insert_and_update_are_repaired_without_changing_revision(): void
    {
        $id = $this->withoutTrigger(fn (): int => $this->insert());
        self::assertFalse(DB::table('catalog_search_state')->where('product_id', $id)->exists());
        $this->artisan('catalog:search-reconcile')->assertSuccessful();
        self::assertSame(100, $this->document($id)['_source']['price']);

        DB::table('products')->where('id', $id)->update(['price' => 200]);
        $this->artisan('catalog:search-reconcile')->assertSuccessful();
        $revision = $this->document($id)['_version'];
        $this->withoutTrigger(fn () => DB::table('products')->where('id', $id)->update(['price' => 300]));
        $this->artisan('catalog:search-reconcile')->assertSuccessful();
        self::assertSame(300, $this->document($id)['_source']['price']);
        self::assertSame($revision, $this->document($id)['_version']);
    }

    public function test_missed_delete_preserves_the_version_fence_and_other_products(): void
    {
        $id = $this->insert();
        $other = $this->insert();
        $this->artisan('catalog:search-reconcile')->assertSuccessful();
        $revision = $this->document($id)['_version'];
        $this->withoutTrigger(fn () => DB::table('products')->where('id', $id)->delete());
        self::assertFalse(DB::table('catalog_search_state')->where('product_id', $id)->value('tombstone'));
        $this->artisan('catalog:search-reconcile')->expectsOutputToContain('deleted=1')->assertSuccessful();
        self::assertSame([], $this->document($id)['_source']);
        self::assertSame($revision, $this->document($id)['_version']);
        self::assertSame($other, $this->document($other)['_source']['id']);
        $this->artisan('catalog:search-reindex')->assertSuccessful();
        self::assertSame([], $this->document($id)['_source']);
    }

    public function test_direct_elasticsearch_deletion_is_repaired_and_repeat_is_a_no_op(): void
    {
        $id = $this->insert();
        $this->artisan('catalog:search-reconcile')->assertSuccessful();
        $document = $this->document($id);
        app(Client::class)->delete(['index' => config('elasticsearch.write_alias'), 'id' => $id])->asArray();
        $this->artisan('catalog:search-reconcile')->assertSuccessful();
        $restored = $this->document($id);
        self::assertSame($document['_source'], $restored['_source']);
        $this->artisan('catalog:search-reconcile')->expectsOutputToContain('restored=0 deleted=0')->assertSuccessful();
        self::assertSame($restored, $this->document($id));
    }

    public function test_scheduler_signal_reaches_worker_without_a_pending_event(): void
    {
        $removed = $this->insert();
        $updated = $this->insert();
        $this->artisan('catalog:search-reconcile')->assertSuccessful();
        DB::table('catalog_search_state')->whereIn('product_id', [$removed, $updated])->update(['processed' => true]);
        $this->withoutTrigger(fn () => DB::table('products')->where('id', $removed)->delete());
        $this->withoutTrigger(fn () => DB::table('products')->where('id', $updated)->update(['price' => 350]));
        $id = $this->withoutTrigger(fn (): int => $this->insert());
        config(['database.connections.pgsql.username' => 'pizza_catalog_worker', 'database.connections.pgsql.password' => 'fixture-worker']);
        DB::purge('pgsql');
        DB::statement('LISTEN catalog_reconcile');
        config(['database.connections.scheduler' => array_replace(config('database.connections.pgsql'), [
            'username' => 'pizza_runtime', 'password' => 'fixture-runtime',
        ])]);
        DB::setDefaultConnection('scheduler');
        $this->artisan('catalog:search-reconcile --dispatch')->assertSuccessful();
        DB::setDefaultConnection('pgsql');
        $this->artisan('catalog:sync-products --once')->assertSuccessful();
        self::assertSame($id, $this->document($id)['_source']['id']);
        self::assertSame(350, $this->document($updated)['_source']['price']);
        self::assertSame([], $this->document($removed)['_source']);
    }

    public function test_scheduled_reconciliation_removes_orphan_after_two_missed_events(): void
    {
        $name = 'Orphan' . bin2hex(random_bytes(8));
        $id = $this->withoutTrigger(fn (): int => DB::table('products')->insertGetId(['name' => $name, 'category' => 'pizza', 'price' => 100]));
        $key = ['index' => config('elasticsearch.write_alias'), 'id' => $id];
        $this->artisan('catalog:search-reconcile')->assertSuccessful();
        self::assertSame(0, $this->document($id)['_version']);
        self::assertSame(1, app(ProductSearch::class)->search($name, '', 'default', 1)->total());

        $this->withoutTrigger(fn () => DB::table('products')->where('id', $id)->delete());
        self::assertFalse(DB::table('products')->where('id', $id)->exists());
        self::assertFalse(DB::table('catalog_search_state')->where('product_id', $id)->exists());
        $this->useWorker();
        $this->artisan('catalog:search-reconcile')->expectsOutputToContain('deleted=1')->assertSuccessful();
        self::assertFalse(app(Client::class)->exists($key)->asBool());
        self::assertSame(0, app(ProductSearch::class)->search($name, '', 'default', 1)->total());
        $this->artisan('catalog:search-reconcile')->expectsOutputToContain('restored=0 deleted=0')->assertSuccessful();
        self::assertFalse(app(Client::class)->exists($key)->asBool());
    }

    public function test_orphan_cleanup_preserves_concurrent_recreation_at_the_same_external_version(): void
    {
        $id = $this->withoutTrigger(fn (): int => $this->insert());
        $this->artisan('catalog:search-reconcile')->assertSuccessful();
        $old = $this->document($id);
        $this->withoutTrigger(fn () => DB::table('products')->where('id', $id)->delete());
        $client = app(Client::class);
        $transport = new HttpClient();
        $recreated = false;
        $intercept = function (RequestInterface $request) use ($client, $transport, $id, $old, &$recreated): ResponseInterface {
            if (!$recreated && str_ends_with($request->getUri()->getPath(), '/_bulk')) {
                // Another session recreates and indexes the product after the orphan check.
                $this->withoutTrigger(fn (): int => DB::connection('pgsql')->table('products')->insertGetId([
                    'id' => $id, 'name' => 'Recreated', 'category' => 'pizza', 'price' => 100,
                ]));
                $client->index(['index' => config('elasticsearch.write_alias'), 'id' => $id,
                    'version_type' => 'external_gte', 'version' => $old['_version'],
                    'body' => array_replace($old['_source'], ['name' => 'Recreated'])])->asArray();
                $recreated = true;
            }

            return $transport->sendRequest($request);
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
        $this->useWorker();
        app()->instance(Client::class, ClientBuilder::create()->setHosts([config('elasticsearch.host')])->setRetries(0)->setHttpClient($http)->build());
        try {
            $this->artisan('catalog:search-reconcile')->expectsOutputToContain('deleted=0')->assertSuccessful();
        } finally {
            app()->instance(Client::class, $client);
        }
        self::assertTrue($recreated);
        self::assertSame('Recreated', $this->document($id)['_source']['name']);
        self::assertSame($old['_version'], $this->document($id)['_version']);
    }

    private function useWorker(): void
    {
        config(['database.connections.worker' => array_replace(config('database.connections.pgsql'), [
            'username' => 'pizza_catalog_worker', 'password' => 'fixture-worker',
        ])]);
        DB::setDefaultConnection('worker');
    }

    private function insert(): int
    {
        return DB::table('products')->insertGetId(['name' => 'Fixture', 'category' => 'pizza', 'price' => 100]);
    }

    /** @return array<string, mixed> */
    private function document(int $id): array
    {
        return app(Client::class)->get(['index' => config('elasticsearch.write_alias'), 'id' => $id])->asArray();
    }

    private function withoutTrigger(\Closure $change): int
    {
        return DB::connection('pgsql')->transaction(static function () use ($change): int {
            DB::connection('pgsql')->statement('ALTER TABLE public.products DISABLE TRIGGER catalog_product_changed');
            $result = $change();
            DB::connection('pgsql')->statement('ALTER TABLE public.products ENABLE TRIGGER catalog_product_changed');

            return $result;
        });
    }
}
