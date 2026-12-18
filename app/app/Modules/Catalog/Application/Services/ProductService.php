<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Application\Services;

use App\Modules\Catalog\Domain\Models\Product;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;

class ProductService
{
    private const string CACHE_VERSION_KEY = 'products.version';

    private const string CACHE_KEY_PREFIX = 'products.attributes';

    /**
     * @return LengthAwarePaginator<int, Product>
     */
    public function paginate(int $page, int $perPage = 30, string $category = '', string $sort = 'default'): LengthAwarePaginator
    {
        $cacheKey = $this->buildCacheKey($page);
        if ($category !== '' || $sort !== 'default' || $perPage !== 30) {
            $cacheKey .= sprintf('.%s.%s.%d', $category, $sort, $perPage);
        }

        /** @var array{
         *      items: array<int, array<string, mixed>>,
         *      total: int,
         *      current_page: int,
         *      per_page: int
         * } $cached
         */
        $cached = Cache::remember(
            $cacheKey,
            now()->addSeconds(
                (int) config('cache.products_ttl'),
            ),
            static function () use ($page, $perPage, $category, $sort): array {
                $query = Product::query();
                if ($category !== '') {
                    $query->whereRaw('LOWER(TRIM(category)) = ?', [$category]);
                }
                if ($sort !== 'default') {
                    $query->orderBy('price', $sort === 'price-desc' ? 'desc' : 'asc');
                }
                $paginator = $query
                    ->orderBy('id')
                    ->paginate(
                        perPage: $perPage,
                        page: $page,
                    );

                return [
                    'items' => array_map(
                        static fn (Product $product): array => $product->getAttributes(),
                        $paginator->items(),
                    ),
                    'total' => $paginator->total(),
                    'current_page' => $paginator->currentPage(),
                    'per_page' => $paginator->perPage(),
                ];
            },
        );

        return new CatalogPaginator(
            items: Product::hydrate($cached['items']),
            total: $cached['total'],
            perPage: $cached['per_page'],
            currentPage: $cached['current_page'],
            options: [
                'path' => request()->url(),
                'query' => request()->query(),
            ],
        );
    }

    public function bumpCacheVersion(): void
    {
        Cache::add(
            self::CACHE_VERSION_KEY,
            1,
        );

        Cache::increment(
            self::CACHE_VERSION_KEY,
        );
    }

    private function buildCacheKey(int $page): string
    {
        return sprintf(
            '%s.v%d.page.%d',
            self::CACHE_KEY_PREFIX,
            $this->getCacheVersion(),
            $page,
        );
    }

    private function getCacheVersion(): int
    {
        return (int) Cache::get(
            self::CACHE_VERSION_KEY,
            1,
        );
    }
}
