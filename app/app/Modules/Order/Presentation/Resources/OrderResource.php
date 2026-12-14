<?php

declare(strict_types=1);

namespace App\Modules\Order\Presentation\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OrderResource extends JsonResource
{
    /**
     * @return array<string,mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'status' => $this->resource->status,
            'total_price' => $this->resource->total_price,
            'delivery_method' => $this->resource->delivery_method,
            'payment_method' => $this->resource->requires_online_payment ? 'online' : 'manual',
            'test_order' => $this->resource->test_order,
            'paid_at' => $this->resource->paid_at,
            'pickup_address' => $this->resource->delivery_method === 'pickup' ? config('orders.pickup_address') : null,
            'address' => $this->resource->region === null ? null : [
                'region' => $this->resource->region,
                'city' => $this->resource->city,
                'street' => $this->resource->street,
                'house' => $this->resource->house,
                'entrance' => $this->resource->entrance,
                'apartment' => $this->resource->apartment,
                'postal_code' => $this->resource->postal_code,
            ],
            'items' => OrderItemResource::collection(
                $this->whenLoaded('items'),
            ),
            'created_at' => $this->resource->created_at,
        ];
    }
}
