<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Infrastructure\Search;

use App\Modules\Catalog\Domain\Models\Product;
use Elastic\Elasticsearch\Client;
use Illuminate\Support\Facades\DB;

final readonly class ProductSync
{
    public function __construct(private Client $client, private ProductDocumentBuilder $documents)
    {
    }

    public function processOne(): bool
    {
        $session = DB::connection()->getPdo();
        if (!$session->query('SELECT pg_try_advisory_lock_shared(155, 1)')->fetchColumn()) {
            return false;
        }

        try {
            $gate = $session->query('SELECT * FROM public.catalog_search_control WHERE id=1')->fetch(\PDO::FETCH_OBJ)
                ?: throw new \RuntimeException('Missing catalog maintenance state.');
            if ($gate->paused || $gate->active === null || $gate->alias_name !== config()->string('elasticsearch.write_alias')) {
                return false;
            }

            return $this->deliver($session, $gate);
        } finally {
            $session->query('SELECT pg_advisory_unlock_shared(155, 1)');
        }
    }

    /** Scheduled scans share the maintenance lock but never change the generation. */
    public function reconcile(CatalogProjection $projection): ReconciliationStats
    {
        $session = DB::connection()->getPdo();
        if (!$session->query('SELECT pg_try_advisory_lock(155, 2)')->fetchColumn()) {
            throw new \RuntimeException('Catalog maintenance already running.');
        }

        try {
            $gate = $session->query('SELECT * FROM public.catalog_search_control WHERE id=1')->fetch(\PDO::FETCH_OBJ);
            if (!$gate || $gate->paused || $gate->phase !== 'idle' || $gate->alias_name !== config()->string('elasticsearch.write_alias')) {
                throw new \RuntimeException('Catalog projection is not ready.');
            }
            $this->assertAlias($gate);
            $stats = new ReconciliationStats();
            $projection->scan($session, $gate->alias_name, null, static fn (): null => null, false, $stats, viaAlias: true);
            $projection->removeOrphans($session, $gate->alias_name, $stats);

            return $stats;
        } finally {
            $session->query('SELECT pg_advisory_unlock(155, 2)');
        }
    }

    private function assertAlias(object $gate): void
    {
        $indices = $this->client->indices()->get(['index' => $gate->alias_name])->asArray();
        $active = $indices[$gate->active] ?? [];
        if (count($indices) !== 1 || ($active['settings']['index']['uuid'] ?? null) !== $gate->active_uuid
            || ($active['aliases'][$gate->alias_name]['is_write_index'] ?? false) !== true
            || !isset($active['aliases'][$gate->alias_name . '-epoch-' . $gate->generation])) {
            throw new \RuntimeException('Unexpected catalog write alias.');
        }
    }

    private function deliver(\PDO $session, object $gate): bool
    {
        $session->beginTransaction();
        try {
            $state = $session->query('SELECT * FROM public.catalog_search_state WHERE NOT processed
                AND available_at <= statement_timestamp() ORDER BY available_at, product_id LIMIT 1 FOR UPDATE SKIP LOCKED')->fetch(\PDO::FETCH_OBJ);
            if (!$state) {
                $session->commit();

                return false;
            }
            $product = $session->prepare('SELECT * FROM public.products WHERE id=?');
            $product->execute([$state->product_id]);
            $row = $product->fetch(\PDO::FETCH_ASSOC);
            $body = $row === false ? '{}' : $this->documents->build((new Product())->newFromBuilder($row));
            $session->prepare("UPDATE public.catalog_search_state SET available_at=statement_timestamp() + interval '60 seconds' WHERE product_id=?")
                ->execute([$state->product_id]);
            $session->commit();
        } catch (\Throwable $error) {
            if ($session->inTransaction()) {
                $session->rollBack();
            }
            throw $error;
        }

        try {
            $this->assertAlias($gate);
            // Keep the external version of a deletion indefinitely, beyond Elasticsearch gc_deletes.
            $response = $this->client->index(['index' => $gate->alias_name, 'require_alias' => true, 'id' => $state->product_id,
                'version' => $state->revision, 'version_type' => 'external_gte', 'body' => $body])->asArray();
        } catch (\Exception $exception) {
            $delay = min(300, 2 ** min(9, $state->attempts));
            $session->prepare("UPDATE public.catalog_search_state SET attempts=attempts+1,
                available_at=statement_timestamp() + (? * interval '1 second') WHERE product_id=? AND revision=? AND NOT processed")
                ->execute([$delay, $state->product_id, $state->revision]);
            logger()->warning('Catalog projection write failed.', ['product_id' => $state->product_id,
                'revision' => $state->revision, 'error' => $exception::class]);

            return true;
        }

        if ($response['_index'] !== $gate->active) {
            throw new \RuntimeException('Unexpected catalog write index.');
        }
        $session->prepare('UPDATE public.catalog_search_state SET processed=true WHERE product_id=? AND revision=? AND NOT processed
            AND EXISTS (SELECT FROM public.catalog_search_control WHERE id=1 AND NOT paused AND generation=?)')
            ->execute([$state->product_id, $state->revision, $gate->generation]);

        return true;
    }
}
