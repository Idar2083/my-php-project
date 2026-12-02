<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Presentation\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Modules\Catalog\Domain\Models\Product
 */
class ProductResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'price' => $this->price,
            'category' => $this->category,
            'description' => $this->description,
            'weight' => $this->weight,
            'weight_g' => $this->weight_g,
            'volume_ml' => $this->volume_ml,
            'image_url' => $this->image_path === null
                ? null
                : rtrim((string) config('app.url'), '/') . route('products.image', [
                    'product' => $this->id,
                    'version' => substr(hash('sha256', $this->image_path), 0, 16),
                ], absolute: false),
        ];
    }
}
