<?php

declare(strict_types=1);

namespace Tests\Feature\Order;

use App\Modules\Auth\Domain\Models\User;
use App\Modules\Order\Application\Services\OrderService;
use App\Modules\Order\Application\Services\PaymentService;
use App\Modules\Order\Domain\Enums\OrderStatus;
use App\Modules\Order\Domain\Enums\PaymentStatus;
use App\Modules\Order\Domain\Models\Order;
use App\Modules\Order\Presentation\Resources\AdminOrderResource;
use App\Shared\Application\Exceptions\TranslatableException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class PaymentTest extends TestCase
{
    use RefreshDatabase;

    public function test_attempt_snapshots_order_and_blocks_a_second_attempt_even_without_provider_id(): void
    {
        $order = $this->createOrder(testOrder: true);
        $service = new PaymentService();
        $payment = $service->startAttempt($order->id, true)->refresh();

        self::assertTrue($payment->order->is($order));
        self::assertTrue($order->payments()->sole()->is($payment));
        self::assertSame('499.90', $payment->amount);
        self::assertSame('RUB', $payment->currency);
        self::assertTrue($payment->test);
        self::assertTrue(Str::isUuid($payment->idempotency_key));
        self::assertSame(PaymentStatus::PENDING, $payment->status);
        self::assertNull($payment->provider_payment_id);
        self::assertNull($payment->last_synced_at);
        self::assertNull($payment->next_sync_at);
        self::assertSame(OrderStatus::CREATED, $order->refresh()->status);

        $this->expectException(\DomainException::class);
        $service->startAttempt($order->id, true);
    }

    public function test_canceled_attempt_allows_retry_and_late_events_cannot_change_terminal_payments(): void
    {
        $order = $this->createOrder(testOrder: true);
        $service = new PaymentService();
        $first = $service->startAttempt($order->id, true);
        $service->recordProviderState($first->id, 'first', PaymentStatus::CANCELED, '499.90', 'RUB', true);
        self::assertSame(OrderStatus::CREATED, $order->refresh()->status);
        self::assertNull($order->paid_at);

        $second = $service->startAttempt($order->id, true);
        self::assertNotSame($first->idempotency_key, $second->idempotency_key);
        self::assertNull($second->provider_payment_id);
        $pending = $service->recordProviderState($second->id, 'second', PaymentStatus::PENDING, '499.90', 'RUB', true);
        self::assertSame($second->idempotency_key, $pending->idempotency_key);
        self::assertSame('second', $pending->provider_payment_id);

        $this->freezeSecond();
        $succeeded = $service->recordProviderState($second->id, 'second', PaymentStatus::SUCCEEDED, '499.90', 'RUB', true);
        self::assertSame(OrderStatus::PAID, $order->refresh()->status);
        self::assertEquals(now(), $order->paid_at);
        self::assertEquals($order->paid_at, $succeeded->last_synced_at);
        $paidAt = $order->paid_at;

        $this->travel(1)->minute();
        foreach (PaymentStatus::cases() as $staleStatus) {
            $service->recordProviderState($second->id, 'second', $staleStatus, '499.90', 'RUB', true);
        }

        $service->recordProviderState($first->id, 'first', PaymentStatus::SUCCEEDED, '499.90', 'RUB', true);
        self::assertSame(PaymentStatus::CANCELED, $first->refresh()->status);
        self::assertSame(PaymentStatus::SUCCEEDED, $second->refresh()->status);
        self::assertSame(OrderStatus::PAID, $order->refresh()->status);
        self::assertEquals($paidAt, $order->paid_at);

        $this->expectException(\DomainException::class);
        $service->startAttempt($order->id, true);
    }

    public function test_production_cannot_apply_test_success_to_existing_attempt(): void
    {
        $order = $this->createOrder(testOrder: true);
        $order->requires_online_payment = true;
        $order->save();
        $service = new PaymentService();
        $payment = $service->startAttempt($order->id, true);

        $this->app->instance('env', 'production');
        config(['yookassa.mode' => 'test', 'yookassa.isolated_test_environment' => true]);
        try {
            $service->recordProviderState($payment->id, 'external', PaymentStatus::SUCCEEDED, '499.90', 'RUB', true);
            self::fail('Expected production to reject the test payment.');
        } catch (\DomainException) {
            self::assertSame(PaymentStatus::PENDING, $payment->refresh()->status);
            self::assertNull($payment->provider_payment_id);
            self::assertSame(OrderStatus::CREATED, $order->refresh()->status);
            self::assertNull($order->paid_at);
        }
    }

    public function test_production_cannot_advance_an_order_with_a_previously_confirmed_test_payment(): void
    {
        $order = $this->createOrder(testOrder: true);
        $order->requires_online_payment = true;
        $order->save();
        $service = new PaymentService();
        $payment = $service->startAttempt($order->id, true);
        $service->recordProviderState($payment->id, 'external', PaymentStatus::SUCCEEDED, '499.90', 'RUB', true);
        $paidAt = $order->refresh()->paid_at;

        $this->app->instance('env', 'production');
        $orders = new OrderService();
        try {
            $orders->updateStatus($order->id, OrderStatus::IN_PROCESS);
            self::fail('Expected production to reject fulfillment.');
        } catch (TranslatableException $exception) {
            self::assertSame('api.order.payment_controls_status', $exception->translationKey());
        }

        $orders->updateStatus($order->id, OrderStatus::CANCELLED);
        $this->app->instance('env', 'testing');
        $service->recordProviderState($payment->id, 'external', PaymentStatus::SUCCEEDED, '499.90', 'RUB', true);

        self::assertSame(OrderStatus::CANCELLED, $order->refresh()->status);
        self::assertEquals($paidAt, $order->paid_at);
        self::assertSame(PaymentStatus::SUCCEEDED, $payment->refresh()->status);
        $this->expectException(\DomainException::class);
        $service->startAttempt($order->id, true);
    }

    public function test_test_order_cannot_be_fulfilled_even_in_the_test_environment(): void
    {
        $order = $this->createOrder(testOrder: true);
        $service = new PaymentService();
        $payment = $service->startAttempt($order->id, true);
        $service->recordProviderState($payment->id, 'external', PaymentStatus::SUCCEEDED, '499.90', 'RUB', true);

        $orders = new OrderService();
        $details = (new AdminOrderResource($orders->getAdminOrder($order->id)))->resolve();
        self::assertTrue($details['test_order']);
        self::assertSame(['cancelled'], $details['allowed_statuses']);

        foreach ([OrderStatus::IN_PROCESS, OrderStatus::DELIVERING, OrderStatus::COMPLETED] as $status) {
            try {
                $orders->updateStatus($order->id, $status);
                self::fail('Expected fulfillment to be blocked.');
            } catch (TranslatableException $exception) {
                self::assertSame('api.order.payment_controls_status', $exception->translationKey());
            }
        }

        self::assertSame(OrderStatus::PAID, $order->refresh()->status);
    }

    public function test_test_attempt_cannot_be_started_for_an_ordinary_order(): void
    {
        $order = $this->createOrder();

        try {
            (new PaymentService())->startAttempt($order->id, true);
            self::fail('Expected the test attempt to be rejected.');
        } catch (\DomainException) {
            self::assertFalse($order->payments()->exists());
            self::assertNull($order->refresh()->paid_at);
        }
    }

    public function test_test_success_cannot_be_applied_to_an_ordinary_order_with_a_mismatched_attempt(): void
    {
        $order = $this->createOrder();
        $service = new PaymentService();
        $payment = $service->startAttempt($order->id, false);
        $payment->test = true;
        $payment->save();

        try {
            $service->recordProviderState($payment->id, 'external', PaymentStatus::SUCCEEDED, '499.90', 'RUB', true);
            self::fail('Expected the test snapshot to be rejected.');
        } catch (\DomainException) {
            self::assertSame(PaymentStatus::PENDING, $payment->refresh()->status);
            self::assertSame(OrderStatus::CREATED, $order->refresh()->status);
            self::assertNull($order->paid_at);
        }
    }

    public function test_verified_success_records_payment_without_reopening_cancelled_order(): void
    {
        $order = $this->createOrder(testOrder: true);
        $service = new PaymentService();
        $payment = $service->startAttempt($order->id, true);
        $order->status = OrderStatus::CANCELLED;
        $order->save();

        $service->recordProviderState($payment->id, 'external', PaymentStatus::SUCCEEDED, '499.90', 'RUB', true);

        self::assertSame(PaymentStatus::SUCCEEDED, $payment->refresh()->status);
        self::assertSame(OrderStatus::CANCELLED, $order->refresh()->status);
        self::assertNotNull($order->paid_at);
    }

    #[DataProvider('invalidSnapshots')]
    public function test_invalid_provider_snapshot_leaves_payment_and_order_pending(
        string $providerId,
        string $amount,
        string $currency,
        bool $test,
    ): void {
        $order = $this->createOrder(testOrder: true);
        $service = new PaymentService();
        $payment = $service->startAttempt($order->id, true);
        $service->recordProviderState($payment->id, 'bound', PaymentStatus::PENDING, '499.90', 'RUB', true);

        try {
            $service->recordProviderState($payment->id, $providerId, PaymentStatus::SUCCEEDED, $amount, $currency, $test);
            self::fail('Expected the mismatched snapshot to be rejected.');
        } catch (\DomainException) {
            self::assertSame(PaymentStatus::PENDING, $payment->refresh()->status);
            self::assertSame('bound', $payment->provider_payment_id);
            self::assertSame(OrderStatus::CREATED, $order->refresh()->status);
            self::assertNull($order->paid_at);
        }
    }

    public static function invalidSnapshots(): iterable
    {
        yield 'external id' => ['other', '499.90', 'RUB', true];
        yield 'amount' => ['bound', '499.91', 'RUB', true];
        yield 'currency' => ['bound', '499.90', 'USD', true];
        yield 'test mode' => ['bound', '499.90', 'RUB', false];
    }

    public function test_order_status_cannot_bypass_active_payment(): void
    {
        $order = $this->createOrder();
        $paymentService = new PaymentService();
        $payment = $paymentService->startAttempt($order->id, false);

        $orders = new OrderService();
        self::assertSame([], (new AdminOrderResource($orders->getAdminOrder($order->id)))->resolve()['allowed_statuses']);

        foreach ([OrderStatus::PAID, OrderStatus::CANCELLED] as $status) {
            try {
                $orders->updateStatus($order->id, $status);
                self::fail('Expected the active payment to block the status change.');
            } catch (TranslatableException $exception) {
                self::assertSame('api.order.payment_controls_status', $exception->translationKey());
            }
        }

        $paymentService->recordProviderState($payment->id, 'canceled', PaymentStatus::CANCELED, '499.90', 'RUB', false);
        $allowedStatuses = (new AdminOrderResource($orders->getAdminOrder($order->id)))->resolve()['allowed_statuses'];
        self::assertContains(OrderStatus::CANCELLED->value, $allowedStatuses);
        self::assertNotContains(OrderStatus::PAID->value, $allowedStatuses);

        $this->expectException(TranslatableException::class);
        $orders->updateStatus($order->id, OrderStatus::PAID);
    }

    #[DataProvider('invalidPaymentRows')]
    public function test_database_rejects_invalid_payment_rows(array $attributes, string $sqlState): void
    {
        $order = $this->createOrder();
        $otherOrder = $this->createOrder();
        $service = new PaymentService();
        $payment = $service->startAttempt($order->id, false);
        $service->recordProviderState($payment->id, 'existing', PaymentStatus::SUCCEEDED, '499.90', 'RUB', false);

        $this->expectException(QueryException::class);
        $this->expectExceptionCode($sqlState);

        DB::transaction(static function () use ($attributes, $order, $otherOrder, $payment): void {
            $attributes = match ($attributes) {
                ['same_order' => true] => ['order_id' => $order->id],
                ['same_key' => true] => ['idempotency_key' => $payment->idempotency_key],
                default => $attributes,
            };

            DB::table('payments')->insert($attributes + [
                'order_id' => $otherOrder->id,
                'status' => PaymentStatus::PENDING->value,
                'amount' => '499.90',
                'currency' => 'RUB',
                'test' => false,
                'idempotency_key' => (string) Str::uuid(),
            ]);
        });
    }

    public static function invalidPaymentRows(): iterable
    {
        yield 'second active payment for paid order' => [['same_order' => true], '23505'];
        yield 'duplicate external id' => [['provider_payment_id' => 'existing'], '23505'];
        yield 'duplicate idempotency key' => [['same_key' => true], '23505'];
        yield 'missing order' => [['order_id' => 0], '23503'];
        yield 'zero amount' => [['amount' => '0.00'], '23514'];
        yield 'unknown status' => [['status' => 'unknown'], '23514'];
        yield 'terminal status without provider id' => [['status' => 'succeeded'], '23514'];
    }

    private function createOrder(bool $testOrder = false): Order
    {
        $order = Order::query()->create([
            'user_id' => User::factory()->create()->id,
            'status' => OrderStatus::CREATED,
            'total_price' => '499.90',
            'delivery_method' => 'delivery',
            'region' => 'Moscow',
            'city' => 'Moscow',
            'street' => 'Tverskaya',
            'house' => '1',
            'postal_code' => '125009',
        ]);
        $order->test_order = $testOrder;
        $order->save();

        return $order;
    }
}
