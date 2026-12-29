<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Infrastructure\Search;

use Elastic\Elasticsearch\Client;
use Elastic\Elasticsearch\Exception\ClientResponseException;
use Illuminate\Support\Facades\DB;

final readonly class CatalogMaintenance
{
    public function __construct(private Client $client, private CatalogProjection $projection, private ProductIndex $indices)
    {
    }

    public function run(bool $reindex, bool $recover, bool $rollback = false): ReconciliationStats
    {
        $stats = new ReconciliationStats();
        // Pin a single backend. Laravel's transparent reconnect must never substitute a lock owner.
        $db = DB::connection()->getPdo();
        if (!$db->query('SELECT pg_try_advisory_lock(155, 2)')->fetchColumn()) {
            throw new \RuntimeException('Catalog maintenance already running.');
        }
        try {
            if ((int) $db->query('SHOW max_prepared_transactions')->fetchColumn() < 1) {
                throw new \RuntimeException('Catalog cutover requires max_prepared_transactions >= 1.');
            }
            $state = $this->state($db);
            $alias = config()->string('elasticsearch.write_alias');
            if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,180}$/D', $alias) || $alias === config()->string('elasticsearch.index')) {
                throw new \RuntimeException('Invalid catalog write alias.');
            }
            if ($state->phase === 'initialize') {
                $this->initialize($db, $alias, $state);
                $state = $this->state($db);
            }
            if ($state->alias_name !== $alias) {
                throw new \RuntimeException('Catalog write alias configuration changed.');
            }
            if ($state->phase === 'idle') {
                $this->assertActive($state->active, $state->active_uuid, $alias, $state->generation);
                if ($recover && !$state->paused) {
                    return $stats;
                }
                $token = bin2hex(random_bytes(16));
                $target = $reindex ? $alias . '-' . $token : $state->active;
                if ($rollback) {
                    $target = $state->previous_index ?? throw new \RuntimeException('No previous catalog generation.');
                }
                $db->prepare("UPDATE public.catalog_search_control SET operation=?, target=?, target_uuid=?, phase='scan', cursor_id=NULL WHERE id=1")
                    ->execute([$token, $target, $rollback ? $state->previous_uuid : ($reindex ? null : $state->active_uuid)]);
                $state = $this->state($db);
            }
            if ($state->phase === 'scan') {
                $this->assertActive($state->active, $state->active_uuid, $alias, $state->generation);
                if ($state->target_uuid === null) {
                    $this->indices->create($state->target);
                } else {
                    $this->indices->verify($state->target);
                }
                $uuid = $this->uuid($state->target);
                if ($state->target_uuid !== null && $state->target_uuid !== $uuid) {
                    throw new \RuntimeException('Catalog candidate replaced.');
                }
                $db->prepare('UPDATE public.catalog_search_control SET target_uuid=? WHERE id=1')->execute([$uuid]);
                if ($state->target === $state->previous_index) {
                    $this->client->indices()->putSettings(['index' => $state->target, 'body' => ['index.blocks.write' => false]])->asArray();
                }
                $progress = $db->prepare('UPDATE public.catalog_search_control SET cursor_id=? WHERE id=1');
                $this->projection->scan($db, $state->target, $state->cursor_id, static function (int $id) use ($progress): void {
                    $progress->execute([$id]);
                }, false, $stats);
                $db->exec("UPDATE public.catalog_search_control SET paused=true, phase='cutover' WHERE id=1");
            }
            // A killed backend releases this session lock; the committed pause remains.
            $db->query('SELECT pg_advisory_lock(155, 1)');
            try {
                $this->finish($db, $stats);
            } finally {
                $db->query('SELECT pg_advisory_unlock(155, 1)');
            }
        } catch (\Throwable $error) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $error;
        } finally {
            $db->query('SELECT pg_advisory_unlock(155, 2)');
        }

        return $stats;
    }

    private function finish(\PDO $db, ReconciliationStats $stats): void
    {
        $s = $this->state($db);
        if ($s->phase !== 'cutover' || !$s->paused) {
            throw new \RuntimeException('Missing catalog cutover intent.');
        }
        $moving = $s->target !== $s->active;
        $gid = 'catalog-search-' . $s->operation;
        $prepared = $db->prepare('SELECT EXISTS (SELECT FROM pg_prepared_xacts WHERE gid=? AND database=current_database() AND owner=current_user)');
        $prepared->execute([$gid]);
        if ($prepared->fetchColumn()) {
            $this->publishPrepared($db, $s, $gid);

            return;
        }
        // A lost response can leave the alias on the target after ROLLBACK PREPARED.
        // Recheck the same generation and rescan writes made while the worker was paused.
        if ($moving && $this->owner($s->alias_name, true) === $s->target) {
            $this->assertPublished($s);
        } else {
            $this->assertActive($s->active, $s->active_uuid, $s->alias_name, $s->generation);
        }
        if ($moving) {
            $this->blockSource($s);
        }
        $db->beginTransaction();
        $db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $db->exec("SET LOCAL lock_timeout='5s'");
        $db->exec('LOCK TABLE public.products IN SHARE MODE');
        if ($this->uuid($s->target) !== $s->target_uuid) {
            throw new \RuntimeException('Catalog target UUID changed.');
        }
        $this->indices->verify($s->target);
        try {
            $this->verify($db, $s->target, $stats);
        } catch (CatalogGenerationMismatch $error) {
            if ($moving) {
                throw $error;
            }
            // A higher external version or an orphan cannot be removed in place without
            // potentially fencing a future version 0/1. Rebuild into a clean generation.
            $db->rollBack();
            $token = bin2hex(random_bytes(16));
            $db->prepare("UPDATE public.catalog_search_control SET phase='scan', operation=?, target=?, target_uuid=NULL, cursor_id=NULL WHERE id=1")
                ->execute([$token, $s->alias_name . '-' . $token]);
            $this->indices->create($s->alias_name . '-' . $token);
            $db->prepare("UPDATE public.catalog_search_control SET phase='cutover', target_uuid=? WHERE id=1")
                ->execute([$this->uuid($s->alias_name . '-' . $token)]);
            $stats->checked = 0;
            $this->finish($db, $stats);

            return;
        }
        $generation = $moving ? $s->operation : $s->generation;
        $db->prepare("UPDATE public.catalog_search_control SET phase='idle', active=?, active_uuid=?, generation=?,
            previous_index=?, previous_uuid=?, operation=NULL, target=NULL, target_uuid=NULL, cursor_id=NULL, paused=false WHERE id=1")
            ->execute([$s->target, $s->target_uuid, $generation, $moving ? $s->active : $s->previous_index,
                $moving ? $s->active_uuid : $s->previous_uuid]);
        if (!$moving) {
            $this->assertActive($s->active, $s->active_uuid, $s->alias_name, $generation);
            $db->commit();

            return;
        }
        // Both SHARE and the pending worker resume survive loss of this backend.
        $db->exec('PREPARE TRANSACTION ' . $db->quote($gid));
        $this->publishPrepared($db, $s, $gid);
    }

    private function blockSource(object $s): void
    {
        $info = $this->client->indices()->getSettings(['index' => $s->active])->asArray();
        $settings = $info[$s->active]['settings']['index'] ?? [];
        if (($settings['uuid'] ?? null) !== $s->active_uuid) {
            throw new \RuntimeException('Catalog source replaced during cutover.');
        }
        // Repeating addBlock on a verified block does not acknowledge shards again.
        if (($settings['blocks']['write'] ?? null) === 'true' && ($settings['verified_read_only'] ?? null) === 'true') {
            return;
        }
        $block = $this->client->indices()->addBlock(['index' => $s->active, 'block' => 'write'])->asArray();
        if (!$block['acknowledged'] || !$block['shards_acknowledged']) {
            throw new \RuntimeException('Catalog source write block is unconfirmed.');
        }
    }

    private function publishPrepared(\PDO $db, object $s, string $gid): void
    {
        try {
            $this->publish($s);
        } catch (\Throwable $error) {
            // Only the pending resume is rolled back. The committed cutover intent
            // fences workers even if Elasticsearch already applied the alias change.
            $db->exec('ROLLBACK PREPARED ' . $db->quote($gid));

            throw $error;
        }
        $db->exec('COMMIT PREPARED ' . $db->quote($gid));
    }

    private function publish(object $s): void
    {
        if ($this->uuid($s->target) !== $s->target_uuid || $this->uuid($s->active) !== $s->active_uuid) {
            throw new \RuntimeException('Catalog generation replaced during publication.');
        }
        if ($this->owner($s->alias_name, true) === $s->active) {
            $this->assertActive($s->active, $s->active_uuid, $s->alias_name, $s->generation);
            $this->actions([
                ['remove' => ['index' => $s->active, 'alias' => $s->alias_name, 'must_exist' => true]],
                ['remove' => ['index' => $s->active, 'alias' => $this->marker($s->alias_name, $s->generation), 'must_exist' => true]],
                ['add' => ['index' => $s->target, 'alias' => $s->alias_name, 'is_write_index' => true]],
                ['add' => ['index' => $s->target, 'alias' => $this->marker($s->alias_name, $s->operation)]],
            ]);
        }
        $this->assertPublished($s);
    }

    private function assertPublished(object $s): void
    {
        $this->assertActive($s->target, $s->target_uuid, $s->alias_name, $s->operation);
        if ($this->owner($this->marker($s->alias_name, $s->generation)) !== null) {
            throw new \RuntimeException('Source generation marker is still present.');
        }
    }

    private function verify(\PDO $db, string $index, ReconciliationStats $stats): void
    {
        $this->projection->scan($db, $index, null, static fn (): null => null, true, $stats);
        $this->projection->verifyInventory($db, $index);
    }

    private function initialize(\PDO $db, string $alias, object $state): void
    {
        $physical = config()->string('elasticsearch.index');
        if ($state->generation === null) {
            if ($this->owner($alias) !== null) {
                throw new \RuntimeException('Untracked catalog alias.');
            }
            $this->indices->create($physical);
            $db->prepare('UPDATE public.catalog_search_control SET active=?, active_uuid=?, generation=?, alias_name=? WHERE id=1')
                ->execute([$physical, $this->uuid($physical), bin2hex(random_bytes(16)), $alias]);
            $state = $this->state($db);
        }
        if ($state->active !== $physical || $state->alias_name !== $alias || $state->active_uuid !== $this->uuid($physical)) {
            throw new \RuntimeException('Catalog initialization changed.');
        }
        if ($this->owner($alias) === null) {
            $this->actions([
                ['add' => ['index' => $physical, 'alias' => $alias, 'is_write_index' => true]],
                ['add' => ['index' => $physical, 'alias' => $this->marker($alias, $state->generation)]],
            ]);
        }
        $this->assertActive($physical, $state->active_uuid, $alias, $state->generation);
        $db->exec("UPDATE public.catalog_search_control SET phase='idle' WHERE id=1");
    }

    private function assertActive(string $index, string $uuid, string $alias, string $generation): void
    {
        if ($this->owner($alias, true) !== $index || $this->owner($this->marker($alias, $generation)) !== $index || $this->uuid($index) !== $uuid) {
            throw new \RuntimeException('Catalog alias, UUID or generation mismatch.');
        }
    }

    private function marker(string $alias, string $generation): string
    {
        return $alias . '-epoch-' . $generation;
    }

    private function owner(string $alias, bool $write = false): ?string
    {
        try {
            $indices = $this->client->indices()->getAlias(['name' => $alias])->asArray();
        } catch (ClientResponseException $error) {
            if ($error->getCode() === 404) {
                return null;
            }

            throw $error;
        }
        $name = array_key_first($indices);
        if (count($indices) !== 1 || ($write && ($indices[$name]['aliases'][$alias]['is_write_index'] ?? false) !== true)) {
            throw new \RuntimeException('Ambiguous catalog alias.');
        }

        return $name;
    }

    private function uuid(string $index): string
    {
        $info = $this->client->indices()->getSettings(['index' => $index])->asArray();

        return $info[$index]['settings']['index']['uuid'] ?? throw new \RuntimeException('Missing catalog index.');
    }

    /** @param list<array<string,mixed>> $actions */
    private function actions(array $actions): void
    {
        $result = $this->client->indices()->updateAliases(['body' => ['actions' => $actions]])->asArray();
        if (!$result['acknowledged'] || ($result['errors'] ?? false)) {
            throw new \RuntimeException('Unconfirmed catalog alias update.');
        }
    }

    private function state(\PDO $db): object
    {
        return $db->query('SELECT * FROM public.catalog_search_control WHERE id=1')->fetch(\PDO::FETCH_OBJ)
            ?: throw new \RuntimeException('Missing catalog maintenance state.');
    }
}
