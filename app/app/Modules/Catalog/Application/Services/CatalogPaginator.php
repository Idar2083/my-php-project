<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Application\Services;

use App\Modules\Catalog\Domain\Models\Product;
use Illuminate\Pagination\LengthAwarePaginator;

/** @extends LengthAwarePaginator<int, Product> */
final class CatalogPaginator extends LengthAwarePaginator
{
    public function lastPage(): int
    {
        return min(333, parent::lastPage());
    }
}
