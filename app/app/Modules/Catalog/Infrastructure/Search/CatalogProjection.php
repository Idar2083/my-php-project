<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Infrastructure\Search;

use App\Modules\Catalog\Domain\Models\Product;
use Elastic\Elasticsearch\Client;

final readonly class CatalogProjection
{
    private const int PAGE = 100;

    public function __construct(private Client $client, private ProductDocumentBuilder $builder)
    {
    }

    /** @param callable(int): void $checkpoint */
    public function scan(\PDO $db, string $index, ?int $after, callable $checkpoint, bool $frozen, ReconciliationStats $stats, bool $viaAlias = false): void
    {
        $conflict = false;
        $statement = $db->prepare(<<<'SQL'
            SELECT p.*, coalesce(p.id,s.product_id) AS document_id, coalesce(s.revision,0) AS revision
            FROM public.products p FULL JOIN public.catalog_search_state s ON p.id=s.product_id
            WHERE CAST(? AS bigint) IS NULL OR coalesce(p.id,s.product_id) > ?
            ORDER BY coalesce(p.id,s.product_id) LIMIT 100
            SQL);
        do {
            $statement->execute([$after, $after]);
            $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);
            if ($rows === []) {
                break;
            }
            $documents = [];
            foreach ($rows as $row) {
                // An absent product keeps its external revision as an empty tombstone.
                $id = (int) $row['document_id'];
                $body = $row['id'] === null ? [] : $this->builder->build((new Product())->newFromBuilder($row));
                $documents[$id] = ['version' => (int) $row['revision'], 'body' => $body];
            }
            $seen = $this->read($index, array_keys($documents));
            // Maintenance scans twice. Count the authoritative pass only.
            if ($frozen || $viaAlias) {
                $stats->checked += count($documents);
            }
            $bulk = [];
            foreach ($documents as $id => $expected) {
                $actual = $seen[$id];
                if ($this->matches($expected, $actual)) {
                    continue;
                }
                if (($actual['_version'] ?? -1) > $expected['version']) {
                    if ($frozen) {
                        throw new CatalogGenerationMismatch('Index revision exceeds PostgreSQL revision.');
                    }
                    $conflict = true;
                    continue;
                }
                $bulk[] = ['index' => ['_id' => (string) $id, 'version' => $expected['version'], 'version_type' => 'external_gte']];
                $bulk[] = $expected['body'] ?: new \stdClass();
            }
            if ($bulk !== []) {
                $response = $this->client->bulk(['index' => $index, 'require_alias' => $viaAlias, 'body' => $bulk,
                    'refresh' => $viaAlias ? 'wait_for' : 'false'])->asArray();
                if (count($response['items']) * 2 !== count($bulk)) {
                    throw new \RuntimeException('Incomplete catalog bulk response.');
                }
                foreach ($response['items'] as $item) {
                    $result = $item['index'];
                    if ($result['status'] === 409 && ($result['error']['type'] ?? '') === 'version_conflict_engine_exception') {
                        if ($frozen) {
                            // Direct deletion can retain a higher version until gc_deletes expires.
                            throw new CatalogGenerationMismatch('Elasticsearch rejected the PostgreSQL revision.');
                        }
                        // Finish the other pages before retrying or verifying under SHARE.
                        $conflict = true;
                        continue;
                    }
                    if (!in_array($result['status'], [200, 201], true)) {
                        throw new \RuntimeException('Catalog bulk item failed for ID ' . $result['_id'] . ', status ' . $result['status']);
                    }
                    $id = (int) $result['_id'];
                    if ($documents[$id]['body'] !== []) {
                        ++$stats->restored;
                    } elseif (!empty($seen[$id]['_source'])) {
                        ++$stats->deleted;
                    }
                }
                if ($frozen) {
                    $verified = $this->read($index, array_keys($documents));
                    foreach ($documents as $id => $expected) {
                        if (!$this->matches($expected, $verified[$id])) {
                            throw new \RuntimeException('Catalog document verification failed.');
                        }
                    }
                }
            }
            $after = array_key_last($documents);
            $checkpoint($after);
        } while (count($rows) === self::PAGE);

        if ($viaAlias && $conflict) {
            throw new CatalogGenerationMismatch('Catalog revision conflict, retry reconciliation.');
        }
    }

    /** Caller holds SHARE on products and has drained projection writers. */
    public function verifyInventory(\PDO $db, string $index): void
    {
        $refresh = $this->client->indices()->refresh(['index' => $index])->asArray();
        if ($refresh['_shards']['failed'] !== 0) {
            throw new \RuntimeException('Catalog refresh failed.');
        }
        foreach ($this->inventory($index, false) as $hits) {
            if ($this->orphanHits($db, $hits) !== []) {
                throw new CatalogGenerationMismatch('Elasticsearch contains an orphan document.');
            }
        }
    }

    public function removeOrphans(\PDO $db, string $alias, ReconciliationStats $stats): void
    {
        foreach ($this->inventory($alias, true) as $hits) {
            // Recheck both tables after reading the ES snapshot. Normal tombstones
            // still have a state row and must retain their external version.
            $missing = $this->orphanHits($db, $hits);
            if ($missing === []) {
                continue;
            }
            $stats->checked += count($missing);
            $bulk = [];
            foreach ($missing as $hit) {
                // The worker can update through the alias. Match the exact operation
                // even when a concurrent external_gte write reused the same revision.
                $bulk[] = ['update' => ['_id' => $hit['_id'], 'if_seq_no' => $hit['_seq_no'], 'if_primary_term' => $hit['_primary_term']]];
                $bulk[] = ['script' => [
                    'source' => "ctx.op = ctx._version == params.version ? 'delete' : 'noop'",
                    'params' => ['version' => $hit['_version']],
                ]];
            }
            $response = $this->client->bulk(['index' => $alias, 'require_alias' => true, 'refresh' => 'wait_for', 'body' => $bulk])->asArray();
            if (count($response['items']) !== count($missing)) {
                throw new \RuntimeException('Incomplete catalog orphan response.');
            }
            foreach ($response['items'] as $item) {
                $result = $item['update'];
                $error = $result['error']['type'] ?? null;
                if (($result['status'] === 409 && $error === 'version_conflict_engine_exception')
                    || ($result['status'] === 404 && $error === 'document_missing_exception')) {
                    continue;
                }
                if ($result['status'] !== 200 || !in_array($result['result'], ['deleted', 'noop'], true)) {
                    throw new \RuntimeException('Catalog orphan removal failed for ID ' . $result['_id']);
                }
                if ($result['result'] === 'deleted') {
                    ++$stats->deleted;
                }
            }
        }
    }

    /** @param list<array<string, mixed>> $hits
     * @return list<array<string, mixed>>
     */
    private function orphanHits(\PDO $db, array $hits): array
    {
        $ids = array_column($hits, '_id');
        foreach ($ids as $id) {
            if ((string) (int) $id !== $id) {
                throw new CatalogGenerationMismatch('Unexpected Elasticsearch document ID.');
            }
        }
        $params = implode(',', array_fill(0, count($ids), '?'));
        $query = $db->prepare("SELECT id FROM public.products WHERE id IN ({$params}) UNION SELECT product_id FROM public.catalog_search_state WHERE product_id IN ({$params})");
        $query->execute([...$ids, ...$ids]);
        $known = array_flip($query->fetchAll(\PDO::FETCH_COLUMN));

        return array_values(array_filter($hits, static fn (array $hit): bool => !isset($known[$hit['_id']])));
    }

    /** @return \Generator<int, list<array<string, mixed>>> */
    private function inventory(string $index, bool $productsOnly): \Generator
    {
        $pit = $this->client->openPointInTime(['index' => $index, 'keep_alive' => '1m', 'allow_partial_search_results' => false])->asArray()['id'];
        $after = null;
        try {
            do {
                $body = ['pit' => ['id' => $pit, 'keep_alive' => '1m'], 'sort' => ['_shard_doc'], 'size' => self::PAGE, '_source' => false];
                if ($productsOnly) {
                    $body['query'] = ['exists' => ['field' => 'id']];
                    $body['version'] = true;
                    $body['seq_no_primary_term'] = true;
                }
                if ($after !== null) {
                    $body['search_after'] = $after;
                }
                $page = $this->client->search(['allow_partial_search_results' => false, 'body' => $body])->asArray();
                $pit = $page['pit_id'] ?? $pit;
                if ($page['timed_out'] || $page['_shards']['failed'] !== 0) {
                    throw new \RuntimeException('Incomplete catalog PIT search.');
                }
                $hits = $page['hits']['hits'];
                if ($hits === []) {
                    break;
                }
                yield $hits;
                $after = end($hits)['sort'];
            } while (count($hits) === self::PAGE);
        } finally {
            $this->client->closePointInTime(['body' => ['id' => $pit]])->asArray();
        }
    }

    /** @param list<int> $ids
     * @return array<int, array<string, mixed>>
     */
    private function read(string $index, array $ids): array
    {
        $docs = $this->client->mget(['index' => $index, 'body' => ['ids' => $ids]])->asArray()['docs'];
        $seen = [];
        foreach ($docs as $doc) {
            if (isset($doc['error'])) {
                throw new \RuntimeException('Catalog multi-get failed.');
            }
            $seen[(int) $doc['_id']] = $doc;
        }
        if (array_keys($seen) !== $ids) {
            throw new \RuntimeException('Incomplete catalog multi-get.');
        }

        return $seen;
    }

    /** @param array{version:int, body:array<string,mixed>} $expected
     * @param array<string,mixed> $actual
     */
    private function matches(array $expected, array $actual): bool
    {
        $body = $expected['body'];
        $source = $actual['_source'] ?? null;
        if (!is_array($source) || ($actual['_version'] ?? null) !== $expected['version']) {
            return false;
        }
        ksort($source);
        ksort($body);

        return json_encode($body, JSON_THROW_ON_ERROR) === json_encode($source, JSON_THROW_ON_ERROR);
    }
}
