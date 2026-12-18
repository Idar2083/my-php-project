<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Application\Contracts;

use App\Modules\Catalog\Domain\Models\Product;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface ProductSearch
{
    /** @return LengthAwarePaginator<int, Product> */
    public function search(string $query, string $category, string $sort, int $page): LengthAwarePaginator;
}
