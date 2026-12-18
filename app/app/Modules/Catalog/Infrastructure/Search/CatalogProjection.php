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
    public function scan(\PDO $db, string $index, ?int $after, callable $checkpoint, bool $frozen): void
    {
        $statement = $db->prepare(<<<'SQL'
            SELECT p.*, coalesce(p.id,s.product_id) AS document_id, coalesce(s.revision,0) AS revision, s.tombstone
            FROM public.products p FULL JOIN public.catalog_search_state s ON p.id=s.product_id
            WHERE CAST(? AS bigint) IS NULL OR coalesce(p.id,s.product_id) > ?
            ORDER BY coalesce(p.id,s.product_id) LIMIT 100
            SQL);
        do {
            $statement->execute([$after, $after]);
            $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);
            if ($rows === []) {
                return;
            }
            $documents = [];
            foreach ($rows as $row) {
                if ((bool) $row['tombstone'] !== ($row['id'] === null)) {
                    throw new \RuntimeException('Inconsistent catalog search state.');
                }
                $id = (int) $row['document_id'];
                $body = $row['tombstone'] ? [] : $this->builder->build((new Product())->newFromBuilder($row));
                $documents[$id] = ['version' => (int) $row['revision'], 'body' => $body];
            }
            $seen = $this->read($index, array_keys($documents));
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
                    continue;
                }
                $bulk[] = ['index' => ['_id' => (string) $id, 'version' => $expected['version'], 'version_type' => 'external_gte']];
                $bulk[] = $expected['body'] ?: new \stdClass();
            }
            if ($bulk !== []) {
                $response = $this->client->bulk(['index' => $index, 'body' => $bulk])->asArray();
                if (count($response['items']) * 2 !== count($bulk)) {
                    throw new \RuntimeException('Incomplete catalog bulk response.');
                }
                foreach ($response['items'] as $item) {
                    $result = $item['index'];
                    if ($result['status'] === 409 && !$frozen && ($result['error']['type'] ?? '') === 'version_conflict_engine_exception') {
                        // A later writer won. The final pass will verify its revision under SHARE.
                        continue;
                    }
                    if (!in_array($result['status'], [200, 201], true)) {
                        throw new \RuntimeException('Catalog bulk item failed for ID ' . $result['_id'] . ', status ' . $result['status']);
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
    }

    /** Caller holds SHARE on products and has drained projection writers. */
    public function verifyInventory(\PDO $db, string $index): void
    {
        $refresh = $this->client->indices()->refresh(['index' => $index])->asArray();
        if ($refresh['_shards']['failed'] !== 0) {
            throw new \RuntimeException('Catalog refresh failed.');
        }
        $pit = $this->client->openPointInTime(['index' => $index, 'keep_alive' => '1m', 'allow_partial_search_results' => false])->asArray()['id'];
        $after = null;
        try {
            do {
                $body = ['pit' => ['id' => $pit, 'keep_alive' => '1m'], 'sort' => ['_shard_doc'], 'size' => self::PAGE, '_source' => false];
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
                $ids = array_column($hits, '_id');
                foreach ($ids as $id) {
                    if ((string) (int) $id !== $id) {
                        throw new CatalogGenerationMismatch('Unexpected Elasticsearch document ID.');
                    }
                }
                $params = implode(',', array_fill(0, count($ids), '?'));
                $query = $db->prepare("SELECT id FROM public.products WHERE id IN ({$params}) UNION SELECT product_id FROM public.catalog_search_state WHERE product_id IN ({$params})");
                $query->execute([...$ids, ...$ids]);
                if (count($query->fetchAll(\PDO::FETCH_COLUMN)) !== count($ids)) {
                    throw new CatalogGenerationMismatch('Elasticsearch contains an orphan document.');
                }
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
