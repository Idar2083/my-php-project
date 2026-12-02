<?php

declare(strict_types=1);

namespace Tests\Feature\Report;

use App\Modules\Auth\Domain\Models\User;
use App\Modules\Catalog\Domain\Models\Product;
use App\Modules\Order\Domain\Enums\OrderStatus;
use App\Modules\Order\Domain\Models\Order;
use App\Modules\Report\Infrastructure\Persistence\ReportOrderItemQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class ReportOrderItemQueryTest extends TestCase
{
    use RefreshDatabase;

    public function test_sales_report_excludes_test_orders(): void
    {
        $user = User::factory()->create();
        $product = Product::factory()->create();
        $today = now()->startOfDay();
        $itemIds = [];

        foreach ([false, true] as $testOrder) {
            $order = new Order([
                'user_id' => $user->id,
                'status' => OrderStatus::PAID,
                'total_price' => $product->price,
                'delivery_method' => 'pickup',
                'paid_at' => $today,
            ]);
            $order->test_order = $testOrder;
            $order->save();

            $itemIds[] = $order->items()->create([
                'product_id' => $product->id,
                'product_name' => $product->name,
                'price' => $product->price,
                'quantity' => 1,
            ])->id;
        }

        $reportedIds = (new ReportOrderItemQuery())->between($today, $today)->pluck('order_item_id')->all();

        self::assertSame([$itemIds[0]], $reportedIds);
    }
}
