<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Infrastructure\Search;

use App\Modules\Catalog\Domain\Models\Product;

final class ProductDocumentBuilder
{
    /** @return array<string, mixed> */
    public function build(Product $product): array
    {
        return [
            'id' => (int) $product->getKey(),
            'name' => $product->name,
            'description' => $product->description,
            'category' => $product->category,
            'price' => (int) $product->getRawOriginal('price'),
            'weight' => $product->weight === null ? null : (float) $product->weight,
            'weight_g' => $product->weight_g,
            'volume_ml' => $product->volume_ml,
            'created_at' => $product->created_at?->toISOString(),
            'updated_at' => $product->updated_at?->toISOString(),
        ];
    }
}
