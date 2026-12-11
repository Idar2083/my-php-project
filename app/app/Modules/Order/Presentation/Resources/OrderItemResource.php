<?php

declare(strict_types=1);

namespace App\Modules\Order\Presentation\Resources;

use App\Modules\Catalog\Presentation\Resources\ProductResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OrderItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'product_id' => $this->resource->product_id,
            'product_name' => $this->resource->product_name,
            'quantity' => $this->resource->quantity,
            'price' => $this->resource->price,
            'product' => new ProductResource($this->whenLoaded('product')),
        ];
    }
}
