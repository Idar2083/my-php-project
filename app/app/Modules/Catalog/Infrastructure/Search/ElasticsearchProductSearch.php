<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Infrastructure\Search;

use App\Modules\Catalog\Application\Contracts\ProductSearch;
use App\Modules\Catalog\Application\Services\CatalogPaginator;
use App\Modules\Catalog\Domain\Models\Product;
use Elastic\Elasticsearch\Client;

final readonly class ElasticsearchProductSearch implements ProductSearch
{
    public function __construct(private Client $client)
    {
    }

    public function search(string $query, string $category, string $sort, int $page): CatalogPaginator
    {
        $filters = [['exists' => ['field' => 'id']]];
        if ($category !== '') {
            $filters[] = ['regexp' => ['category' => ['value' => ' *' . $category . ' *', 'case_insensitive' => true]]];
        }
        // At the two-character n-gram minimum, match word starts instead of arbitrary infixes.
        $matches = mb_strlen($query) === 2
            ? [['multi_match' => ['query' => $query, 'type' => 'bool_prefix', 'fields' => ['name.fuzzy^3', 'description.fuzzy']]]]
            : [
                ['multi_match' => ['query' => $query, 'fields' => config('elasticsearch.search_fields')]],
                ['multi_match' => ['query' => $query, 'fields' => ['name.partial^3', 'description.partial']]],
                ['multi_match' => ['query' => $query, 'fields' => ['name.fuzzy^3', 'description.fuzzy'], 'fuzziness' => 'AUTO']],
            ];
        $body = [
            'from' => ($page - 1) * 30, 'size' => 30, 'track_total_hits' => true, '_source' => false,
            'query' => ['bool' => [
                'filter' => $filters,
                'minimum_should_match' => 1,
                'should' => $matches,
            ]],
            'sort' => [$sort === 'default' ? ['_score' => 'desc'] : ['price' => $sort === 'price-desc' ? 'desc' : 'asc'], ['id' => 'asc']],
        ];
        try {
            $response = $this->client->search(['index' => config('elasticsearch.write_alias'), 'allow_partial_search_results' => false, 'body' => $body])->asArray();
        } catch (\Exception) {
            throw new SearchUnavailable();
        }
        if ($response['timed_out'] || $response['hits']['total']['relation'] !== 'eq') {
            throw new SearchUnavailable();
        }
        $ids = array_column($response['hits']['hits'], '_id');
        $products = Product::query()->findMany($ids)->keyBy('id');
        $items = [];
        foreach ($ids as $id) {
            if (!isset($products[$id])) {
                throw new SearchUnavailable();
            }
            $items[] = $products[$id];
        }

        return new CatalogPaginator($items, $response['hits']['total']['value'], 30, $page, ['path' => request()->url(), 'query' => request()->query()]);
    }
}
