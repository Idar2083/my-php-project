<?php

declare(strict_types=1);

namespace Tests\Feature\Order;

use App\Modules\Auth\Domain\Models\User;
use App\Modules\Cart\Domain\Models\Cart;
use App\Modules\Cart\Domain\Models\CartItem;
use App\Modules\Order\Application\Jobs\SyncYooKassaPayment;
use App\Modules\Order\Application\Services\OnlinePaymentService;
use App\Modules\Order\Application\Services\PaymentService;
use App\Modules\Order\Application\Services\YooKassaPaymentSync;
use App\Modules\Order\Domain\Enums\OrderStatus;
use App\Modules\Order\Domain\Enums\PaymentStatus;
use App\Modules\Order\Domain\Models\Order;
use App\Modules\Order\Domain\Models\Payment;
use App\Modules\Order\Infrastructure\Payments\YooKassaClient;
use App\Modules\Report\Infrastructure\Persistence\ReportOrderItemQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class YooKassaSyncTest extends TestCase
{
    use RefreshDatabase;

    private const string LIST_URL = 'https://api.yookassa.ru/v3/payments';

    #[DataProvider('providerStatuses')]
    public function test_known_payment_is_checked_and_processed_by_the_database_worker(
        string $remoteStatus,
        PaymentStatus $paymentStatus,
        OrderStatus $orderStatus,
    ): void {
        Log::spy();
        $payment = $this->attempt();
        $cart = $this->reserveCart($payment);
        Http::fake([self::LIST_URL . '/provider-1' => Http::response($this->snapshot($payment, $remoteStatus))]);

        $this->artisan('payments:sync')->assertSuccessful();
        $this->artisan('payments:sync')->assertSuccessful();
        $this->assertDatabaseCount('jobs', 1);
        $this->workerOnce();

        $payment->refresh();
        self::assertSame($paymentStatus, $payment->status);
        self::assertSame($orderStatus, $payment->order->status);
        self::assertEquals(now(), $payment->last_synced_at);
        self::assertEquals($orderStatus === OrderStatus::PAID ? now() : null, $payment->order->paid_at);
        if ($paymentStatus === PaymentStatus::PENDING) {
            self::assertEquals(now()->addMinutes(5), $payment->next_sync_at);
            self::assertSame($payment->order_id, $cart->refresh()->checkout_order_id);
            self::assertSame(2, $cart->items()->sole()->quantity);
        } else {
            self::assertNull($cart->refresh()->checkout_order_id);
            $this->assertDatabaseCount('cart_items', 0);
        }
        if ($remoteStatus === 'waiting_for_capture') {
            Log::shouldHaveReceived('warning')->once()->with(
                'YooKassa payment is waiting for capture.',
                ['payment_id' => $payment->id],
            );
        }

        $this->artisan('payments:sync')->assertSuccessful();
        $this->assertDatabaseCount('jobs', 0);
        Http::assertSentCount(1);
    }

    public static function providerStatuses(): iterable
    {
        yield 'succeeded' => ['succeeded', PaymentStatus::SUCCEEDED, OrderStatus::PAID];
        yield 'canceled' => ['canceled', PaymentStatus::CANCELED, OrderStatus::CREATED];
        yield 'pending' => ['pending', PaymentStatus::PENDING, OrderStatus::CREATED];
        yield 'waiting' => ['waiting_for_capture', PaymentStatus::PENDING, OrderStatus::CREATED];
    }

    #[TestWith(['pending'])]
    #[TestWith(['waiting_for_capture'])]
    public function test_first_nonterminal_snapshot_keeps_the_reservation_until_confirmed_cancellation(string $initialStatus): void
    {
        $payment = $this->attempt(null);
        $cart = $this->reserveCart($payment);
        $initial = $this->snapshot($payment, $initialStatus);
        $canceled = $this->snapshot($payment, 'canceled');
        Http::fake([
            self::LIST_URL . '?*' => Http::response(['type' => 'list', 'items' => [$initial]]),
            self::LIST_URL . '/provider-1' => Http::sequence()->push($initial)->push($canceled)->push($canceled),
        ]);

        $this->reconcile($payment, 'pending');
        self::assertSame('provider-1', $payment->refresh()->provider_payment_id);
        self::assertSame($payment->order_id, $cart->refresh()->checkout_order_id);
        self::assertSame(2, $cart->items()->sole()->quantity);

        $this->reconcile($payment, 'canceled');
        self::assertSame(PaymentStatus::CANCELED, $payment->refresh()->status);
        self::assertSame(OrderStatus::CREATED, $payment->order->status);
        self::assertNull($cart->refresh()->checkout_order_id);
        $this->assertDatabaseCount('cart_items', 0);

        $newItem = CartItem::factory()->for($cart)->create();
        $this->reconcile($payment, 'canceled');
        self::assertTrue($cart->items()->sole()->is($newItem));
    }

    public function test_expired_attempt_is_found_using_all_pages_and_checked_by_id(): void
    {
        $payment = $this->attempt(null);
        $candidate = $this->snapshot($payment, 'succeeded');
        $requested = [];

        Http::fake(static function (Request $request) use (&$requested, $candidate) {
            $requested[] = $request->url();
            if (str_contains($request->url(), '/provider-1')) {
                return Http::response($candidate);
            }
            if (str_contains($request->url(), 'cursor=next-page')) {
                return Http::response(['type' => 'list', 'items' => [$candidate]]);
            }

            return Http::response(['type' => 'list', 'items' => [['id' => 'unrelated']], 'next_cursor' => 'next-page']);
        });

        $this->artisan('payments:sync')->assertSuccessful();
        $this->workerOnce();

        self::assertSame('provider-1', $payment->refresh()->provider_payment_id);
        self::assertSame(PaymentStatus::SUCCEEDED, $payment->status);
        self::assertCount(3, $requested);
        self::assertStringContainsString('created_at.gte=', $requested[0]);
        self::assertStringContainsString('created_at.lt=', $requested[0]);
        self::assertSame($requested[0] . '&cursor=next-page', $requested[1]);
        self::assertSame(self::LIST_URL . '/provider-1', $requested[2]);
        Http::assertNotSent(static fn (Request $request): bool => $request->method() !== 'GET');
    }

    #[DataProvider('unresolvedSearches')]
    public function test_inconclusive_search_is_stopped_without_binding(string $scenario, int $requests): void
    {
        $payment = $this->attempt(null);
        $cart = $this->reserveCart($payment);
        $candidate = $this->snapshot($payment, 'succeeded');
        $calls = 0;
        Http::fake(function () use ($scenario, $candidate, &$calls) {
            ++$calls;

            return match ($scenario) {
                'wrong_attempt' => Http::response(['type' => 'list', 'items' => [array_replace_recursive($candidate, ['metadata' => ['attempt_id' => 'wrong-attempt']])]]),
                'missing' => Http::response(['type' => 'list', 'items' => []]),
                'multiple' => Http::response(['type' => 'list', 'items' => [$candidate, ['id' => 'second'] + $candidate]]),
                default => Http::response(['type' => 'list', 'items' => [$candidate], 'next_cursor' => 'page-' . $calls]),
            };
        });

        $this->artisan('payments:sync')->assertSuccessful();
        $this->workerOnce();

        self::assertNull($payment->refresh()->provider_payment_id);
        self::assertSame(PaymentStatus::PENDING, $payment->status);
        self::assertNotNull($payment->sync_stopped_at);
        self::assertNull($payment->order->paid_at);
        self::assertSame($payment->order_id, $cart->refresh()->checkout_order_id);
        self::assertSame(2, $cart->items()->sole()->quantity);
        $this->assertDatabaseCount('payments', 1);
        Http::assertSentCount($requests);
    }

    public static function unresolvedSearches(): iterable
    {
        yield ['missing', 1];
        yield ['wrong_attempt', 1];
        yield ['multiple', 1];
        yield ['incomplete', 3];
    }

    #[DataProvider('mismatchFields')]
    public function test_detail_snapshot_is_independently_verified(string $field, mixed $wrong): void
    {
        $payment = $this->attempt(null);
        $candidate = $this->snapshot($payment, 'succeeded');
        $detail = $candidate;
        data_set($detail, $field, $wrong);
        Http::fake([
            self::LIST_URL . '/provider-1' => Http::response($detail),
            self::LIST_URL . '?*' => Http::response(['type' => 'list', 'items' => [$candidate]]),
        ]);

        $this->artisan('payments:sync')->assertSuccessful();
        $this->workerOnce();

        self::assertNull($payment->refresh()->provider_payment_id);
        self::assertSame(PaymentStatus::PENDING, $payment->status);
        self::assertNotNull($payment->sync_stopped_at);
        self::assertSame(OrderStatus::CREATED, $payment->order->status);
        Http::assertSentCount(2);
    }

    public static function mismatchFields(): iterable
    {
        yield ['amount.value', '12.51'];
        yield ['amount.currency', 'USD'];
        yield ['test', false];
        yield ['metadata.attempt_id', 'wrong-attempt'];
        yield ['metadata.order_id', '9999999'];
        yield ['metadata.payment_id', '9999999'];
    }

    public function test_provider_timeout_is_requeued_and_then_succeeds_with_database_backoff(): void
    {
        $payment = $this->attempt();
        $calls = 0;
        Http::fake(function (Request $request) use (&$calls, $payment) {
            if (++$calls === 1) {
                return (Http::failedConnection('fixture timeout'))($request);
            }

            return Http::response($this->snapshot($payment, 'succeeded'));
        });

        $this->artisan('payments:sync')->assertSuccessful();
        $this->workerOnce();
        self::assertSame(now()->addSeconds(30)->timestamp, DB::table('jobs')->value('available_at'));
        self::assertSame(PaymentStatus::PENDING, $payment->refresh()->status);
        $this->travel(30)->seconds();
        $this->workerOnce();

        self::assertSame(PaymentStatus::SUCCEEDED, $payment->refresh()->status);
        $this->assertDatabaseCount('jobs', 0);
        self::assertSame(2, $calls);
    }

    public function test_database_error_rolls_back_and_worker_retries(): void
    {
        $payment = $this->attempt();
        $writes = 0;
        Order::updating(static function () use (&$writes): void {
            if (++$writes === 1) {
                throw new \PDOException('fixture database operation failed');
            }
        });
        Http::fake([self::LIST_URL . '/provider-1' => Http::response($this->snapshot($payment, 'succeeded'))]);

        $this->artisan('payments:sync')->assertSuccessful();
        $this->workerOnce();
        self::assertSame(PaymentStatus::PENDING, $payment->refresh()->status);
        self::assertNull($payment->order->paid_at);
        $this->travel(30)->seconds();
        $this->workerOnce();

        self::assertSame(PaymentStatus::SUCCEEDED, $payment->refresh()->status);
        self::assertSame(OrderStatus::PAID, $payment->order->status);
        Http::assertSentCount(2);
    }

    public function test_exhausted_retries_stop_later_scheduled_attempts(): void
    {
        $payment = $this->attempt();
        Http::fake([self::LIST_URL . '/provider-1' => Http::response([], 503)]);

        $this->artisan('payments:sync')->assertSuccessful();
        $this->workerOnce();
        $this->travel(30)->seconds();
        $this->workerOnce();
        self::assertSame(now()->addSeconds(120)->timestamp, DB::table('jobs')->value('available_at'));
        $this->travel(120)->seconds();
        $this->workerOnce();

        self::assertNotNull($payment->refresh()->sync_stopped_at);
        self::assertSame('retries_exhausted', $payment->sync_stop_reason);
        self::assertSame('api.order.payment_provider_unavailable', $payment->sync_stop_error);
        self::assertNull($payment->sync_queued_at);

        Http::assertSentCount(3);
        $this->reconcile($payment, 'provider_error: api.order.payment_provider_unavailable', 1);
        self::assertNull($payment->refresh()->order->paid_at);
        self::assertSame('retries_exhausted', $payment->sync_stop_reason);
        self::assertSame(PaymentStatus::PENDING, $payment->status);
        $this->travel(30)->minutes();
        $this->artisan('payments:sync')->assertSuccessful();
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 1);
        Http::assertSentCount(4);
        $this->assertDatabaseCount('payments', 1);
        Http::assertNotSent(static fn (Request $request): bool => $request->method() !== 'GET');
    }

    public function test_another_worker_cannot_enter_while_the_payment_is_held_and_stale_job_is_ignored(): void
    {
        $payment = $this->attempt();
        $reservation = now()->toDateTimeString();
        $payment->sync_queued_at = now();
        $payment->save();

        $job = new SyncYooKassaPayment($payment->id, $reservation);
        $sync = app(YooKassaPaymentSync::class);
        Http::fake(function () use ($job, $sync, $payment) {
            $job->handle($sync);

            return Http::response($this->snapshot($payment, 'pending'));
        });

        $job->handle($sync);
        $job->handle($sync);
        Http::assertSentCount(1);
        self::assertEquals(now()->addMinutes(5), $payment->refresh()->next_sync_at);
    }

    public function test_queued_job_retains_its_reservation_when_scheduler_revisits_it(): void
    {
        $payment = $this->attempt();
        Http::fake([self::LIST_URL . '/provider-1' => Http::response($this->snapshot($payment, 'succeeded'))]);
        $this->artisan('payments:sync')->assertSuccessful();
        $reserved = $payment->refresh()->sync_queued_at;

        $this->travel(16)->minutes();
        $this->artisan('payments:sync')->assertSuccessful();
        $this->assertDatabaseCount('jobs', 1);
        self::assertEquals($reserved, $payment->refresh()->sync_queued_at);

        $this->workerOnce();
        self::assertSame(PaymentStatus::SUCCEEDED, $payment->refresh()->status);
        Http::assertSentCount(1);
    }

    public function test_scheduler_recovers_an_expired_payment_reservation_after_worker_loss(): void
    {
        $payment = $this->attempt();
        $oldReservation = now()->subDay();
        $payment->sync_queued_at = $oldReservation;
        $payment->next_sync_at = $oldReservation->copy()->addSeconds(75);
        $payment->save();
        Http::fake([self::LIST_URL . '/provider-1' => Http::response($this->snapshot($payment, 'succeeded'))]);

        $this->artisan('payments:sync')->assertSuccessful();
        $this->assertDatabaseCount('jobs', 1);
        self::assertEquals(now(), $payment->refresh()->sync_queued_at);

        $stale = new SyncYooKassaPayment($payment->id, $oldReservation->toDateTimeString());
        $stale->handle(app(YooKassaPaymentSync::class));
        Http::assertNothingSent();

        $this->workerOnce();
        self::assertSame(PaymentStatus::SUCCEEDED, $payment->refresh()->status);
        $this->assertDatabaseCount('jobs', 0);
        Http::assertSentCount(1);
    }

    public function test_scheduler_does_not_enqueue_recent_unbound_attempts_or_terminal_payments(): void
    {
        $unbound = $this->attempt(null);
        $unbound->first_submitted_at = now()->subHour();
        $unbound->save();
        $terminal = $this->attempt();
        app(PaymentService::class)->recordProviderState(
            $terminal->id,
            'provider-1',
            PaymentStatus::CANCELED,
            '12.50',
            'RUB',
            true,
        );

        $this->artisan('payments:sync')->assertSuccessful();
        $this->artisan('payments:sync')->assertSuccessful();
        $this->assertDatabaseCount('jobs', 0);
        Http::assertNothingSent();
    }

    public function test_stale_unsubmitted_attempt_is_stopped_without_a_provider_request_or_resubmission(): void
    {
        $payment = $this->attempt(null);
        $payment->first_submitted_at = null;
        $payment->save();
        $cart = $this->reserveCart($payment);

        $this->artisan('payments:sync')->assertSuccessful();
        self::assertNull($payment->refresh()->sync_stopped_at);

        $this->travel(YooKassaPaymentSync::SEARCH_WINDOW_MINUTES)->minutes();
        $this->artisan('payments:sync')->assertSuccessful();
        $this->artisan('payments:sync')->assertSuccessful();
        $this->reconcile($payment, 'manual_review_required: missing_first_submitted_at', 1);
        $attempt = app(OnlinePaymentService::class)->submit($payment);

        self::assertSame('api.order.payment_retry_expired', $attempt['error']);
        self::assertNotNull($payment->refresh()->sync_stopped_at);
        self::assertSame('missing_first_submitted_at', $payment->sync_stop_reason);
        self::assertNull($payment->first_submitted_at);
        self::assertNull($payment->provider_payment_id);
        self::assertSame(PaymentStatus::PENDING, $payment->status);
        self::assertNull($payment->order->paid_at);
        self::assertSame($payment->order_id, $cart->refresh()->checkout_order_id);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('payments', 1);
        Http::assertNothingSent();
    }

    #[TestWith(['webhook'])]
    #[TestWith(['worker'])]
    public function test_demo_reconciliation_keeps_paid_test_orders_out_of_fulfillment_and_reports(string $source): void
    {
        $payment = $this->attempt();
        $this->reserveCart($payment);
        $this->app->instance('env', 'production');
        config([
            'app.debug' => false, 'app.url' => 'https://pizza.example',
            'yookassa.demo_test_checkout' => true,
        ]);
        Http::fake([self::LIST_URL . '/provider-1' => Http::response($this->snapshot($payment, 'succeeded'))]);

        if ($source === 'webhook') {
            $this->postJson('/api/webhooks/yookassa', [
                'type' => 'notification', 'event' => 'payment.succeeded', 'object' => ['id' => 'provider-1'],
            ])->assertOk();
        } else {
            $this->artisan('payments:sync')->assertSuccessful();
            $this->assertDatabaseCount('jobs', 1);
            $this->workerOnce();
        }

        self::assertSame(PaymentStatus::SUCCEEDED, $payment->refresh()->status);
        self::assertSame(OrderStatus::PAID, $payment->order->status);
        self::assertNotNull($payment->order->paid_at);
        self::assertFalse($payment->order->paymentAllowsStatusChange(OrderStatus::IN_PROCESS));
        self::assertCount(0, (new ReportOrderItemQuery())->between(now()->startOfDay(), now()));
        $this->actingAs(User::factory()->admin()->create(), 'api');
        $this->getJson('/api/admin/orders')->assertOk()->assertJsonCount(0, 'data');
        Http::assertSentCount(1);
    }

    #[TestWith(['operator'])]
    #[TestWith(['background'])]
    #[TestWith(['previously_stopped'])]
    public function test_proven_unsubmitted_attempt_is_closed_and_cannot_be_reopened(string $source): void
    {
        $payment = $this->attempt(null);
        $payment->first_submitted_at = null;
        $payment->submission_started = false;
        $payment->save();
        $cart = $this->reserveCart($payment);
        $items = $cart->items()->pluck('quantity', 'id')->all();

        $arguments = ['payment' => $payment->id, '--close-unsubmitted' => true];
        if ($source === 'operator') {
            $this->artisan('payments:reconcile', $arguments)->expectsOutput('closed_unsubmitted')->assertSuccessful();
        } else {
            $this->artisan('payments:sync')->assertSuccessful();
            self::assertSame(PaymentStatus::PENDING, $payment->refresh()->status);
            $this->travel(YooKassaPaymentSync::SEARCH_WINDOW_MINUTES)->minutes();
            if ($source === 'previously_stopped') {
                YooKassaPaymentSync::pause($payment->id, 'missing_first_submitted_at');
            }
            $this->artisan('payments:sync')->assertSuccessful();
        }

        $closedAt = $payment->refresh()->sync_stopped_at;
        $this->travel(1)->minute();
        $this->artisan('payments:sync')->assertSuccessful();
        $this->artisan('payments:reconcile', $arguments)->expectsOutput('closed_unsubmitted')->assertSuccessful();
        $this->reconcile($payment, 'closed_unsubmitted');
        self::assertSame('local_unsubmitted', $payment->refresh()->absence_confirmation);
        self::assertEquals($closedAt, $payment->sync_stopped_at);
        self::assertSame(PaymentStatus::CANCELED, $payment->status);
        self::assertSame(OrderStatus::CANCELLED, $payment->order->status);
        self::assertNull($cart->refresh()->checkout_order_id);
        self::assertSame($items, $cart->items()->pluck('quantity', 'id')->all());

        app(OnlinePaymentService::class)->submit($payment);
        Http::assertNothingSent();

        Http::fake([self::LIST_URL . '/provider-1' => Http::response($this->snapshot($payment, 'succeeded'))]);
        $this->postJson('/api/webhooks/yookassa', [
            'type' => 'notification', 'event' => 'payment.succeeded', 'object' => ['id' => 'provider-1'],
        ])->assertOk();
        self::assertSame(PaymentStatus::CANCELED, $payment->refresh()->status);
        self::assertNull($payment->provider_payment_id);
        self::assertNull($payment->order->paid_at);
        self::assertNull($cart->refresh()->checkout_order_id);
        Http::assertSentCount(1);
    }

    public function test_expired_lease_and_missing_timestamp_do_not_prove_absence_of_submission(): void
    {
        $payment = $this->attempt(null);
        $payment->first_submitted_at = null;
        $payment->submission_started = false;
        $payment->submission_locked_until = now()->subHour();
        $payment->save();
        $cart = $this->reserveCart($payment);

        $arguments = ['payment' => $payment->id, '--close-unsubmitted' => true];
        $this->artisan('payments:reconcile', $arguments)->expectsOutput('manual_review_required: submission_unverified')->assertFailed();
        $payment->submission_locked_until = null;
        $payment->submission_started = null;
        $payment->save();
        $this->artisan('payments:reconcile', $arguments)->expectsOutput('manual_review_required: submission_unverified')->assertFailed();
        $payment->submission_started = true;
        $payment->save();
        $this->artisan('payments:reconcile', $arguments)->expectsOutput('manual_review_required: submission_unverified')->assertFailed();
        self::assertSame(PaymentStatus::PENDING, $payment->refresh()->status);
        self::assertSame($payment->order_id, $cart->refresh()->checkout_order_id);
        Http::assertNothingSent();
    }

    public function test_operator_cannot_close_an_attempt_after_submit_has_reserved_it(): void
    {
        $payment = $this->attempt(null);
        $payment->first_submitted_at = null;
        $payment->submission_started = false;
        $payment->save();
        $cart = $this->reserveCart($payment);
        Http::fake([self::LIST_URL => function () use ($payment) {
            $this->artisan('payments:reconcile', ['payment' => $payment->id, '--close-unsubmitted' => true])
                ->expectsOutput('manual_review_required: provider_state_unverified')->assertFailed();
            $this->travel(5)->minutes();
            $this->artisan('payments:reconcile', ['payment' => $payment->id, '--close-unsubmitted' => true])
                ->expectsOutput('manual_review_required: submission_unverified')->assertFailed();

            return Http::response($this->snapshot($payment, 'pending') + [
                'confirmation' => ['type' => 'redirect', 'confirmation_url' => 'https://yoomoney.ru/confirm/test'],
            ]);
        }]);

        $result = app(OnlinePaymentService::class)->submit($payment);
        self::assertNull($result['error']);
        self::assertTrue($payment->refresh()->submission_started);
        self::assertNotNull($payment->first_submitted_at);
        self::assertSame('provider-1', $payment->provider_payment_id);
        self::assertSame($payment->order_id, $cart->refresh()->checkout_order_id);
        Http::assertSentCount(1);
    }

    public function test_manual_reconciliation_of_stopped_known_payment_is_idempotent(): void
    {
        $payment = $this->attempt();
        YooKassaPaymentSync::pause($payment->id, 'retries_exhausted');
        Http::fake([self::LIST_URL . '/provider-1' => Http::response($this->snapshot($payment, 'succeeded'))]);

        $this->reconcile($payment, 'succeeded');
        self::assertSame(PaymentStatus::SUCCEEDED, $payment->refresh()->status);
        self::assertEquals(now(), $paidAt = $payment->order->paid_at);
        $this->travel(1)->hour();
        $this->reconcile($payment, 'succeeded');

        self::assertEquals($paidAt, $payment->refresh()->order->paid_at);
        Http::assertSentCount(2);
        Http::assertNotSent(static fn (Request $request): bool => $request->method() !== 'GET');
    }

    public function test_manual_reconciliation_preserves_canceled_status_on_provider_conflict(): void
    {
        $payment = $this->attempt();
        Http::fakeSequence(self::LIST_URL . '/provider-1')
            ->push($this->snapshot($payment, 'canceled'))
            ->push($this->snapshot($payment, 'succeeded'));

        $this->reconcile($payment, 'canceled');
        $this->reconcile($payment, 'manual_review_required: provider_state_unverified', 1);

        self::assertSame(PaymentStatus::CANCELED, $payment->refresh()->status);
        self::assertNull($payment->order->paid_at);
        Http::assertSentCount(2);
        Http::assertNotSent(static fn (Request $request): bool => $request->method() !== 'GET');
    }

    #[DataProvider('manualSearches')]
    public function test_manual_reconciliation_reuses_bounded_correlation(string $scenario, string $result, int $exitCode): void
    {
        $payment = $this->attempt(null);
        $candidate = $this->snapshot($payment, 'succeeded');
        $items = match ($scenario) {
            'multiple' => [$candidate, ['id' => 'second'] + $candidate],
            'missing_uuid' => [array_replace_recursive($candidate, ['metadata' => ['attempt_id' => null]])],
            'invalid_uuid' => [array_replace_recursive($candidate, ['metadata' => ['attempt_id' => 'legacy']])],
            default => [$candidate],
        };
        Http::fake([
            self::LIST_URL . '?*' => Http::response(['type' => 'list', 'items' => $items]),
            self::LIST_URL . '/provider-1' => Http::response($candidate),
        ]);

        $this->reconcile($payment, $result, $exitCode);

        $verified = $exitCode === 0;
        self::assertSame($verified ? 'provider-1' : null, $payment->refresh()->provider_payment_id);
        self::assertSame($verified ? PaymentStatus::SUCCEEDED : PaymentStatus::PENDING, $payment->status);
        self::assertSame($verified ? OrderStatus::PAID : OrderStatus::CREATED, $payment->order->status);
        self::assertEquals($verified ? now() : null, $payment->order->paid_at);
        Http::assertSentCount($verified ? 2 : 1);
        Http::assertNotSent(static fn (Request $request): bool => $request->method() !== 'GET');
    }

    public static function manualSearches(): iterable
    {
        yield ['unique', 'succeeded', 0];
        yield ['multiple', 'manual_review_required: multiple_candidates', 1];
        yield ['missing_uuid', 'manual_review_required: provider_state_unverified', 1];
        yield ['invalid_uuid', 'manual_review_required: provider_state_unverified', 1];
    }

    public function test_known_provider_id_without_submission_timestamp_does_not_override_verification(): void
    {
        $payment = $this->attempt();
        $payment->first_submitted_at = null;
        $payment->save();
        Http::fake([self::LIST_URL . '/provider-1' => Http::response($this->snapshot($payment, 'succeeded'))]);

        $this->reconcile($payment, 'manual_review_required: provider_state_unverified', 1);

        self::assertSame(PaymentStatus::PENDING, $payment->refresh()->status);
        self::assertNull($payment->order->paid_at);
        Http::assertSentCount(1);
        Http::assertSent(static fn (Request $request): bool => $request->method() === 'GET');
    }

    public function test_manual_pending_and_not_found_leave_the_attempt_stopped(): void
    {
        $payment = $this->attempt();
        $cart = $this->reserveCart($payment);
        YooKassaPaymentSync::pause($payment->id, 'retries_exhausted');
        Http::fakeSequence(self::LIST_URL . '/provider-1')
            ->push($this->snapshot($payment, 'pending'))
            ->pushStatus(404);

        $this->reconcile($payment, 'pending');
        $this->reconcile($payment, 'provider_payment_not_found', 1);

        self::assertSame(PaymentStatus::PENDING, $payment->refresh()->status);
        self::assertSame('retries_exhausted', $payment->sync_stop_reason);
        self::assertNull($payment->order->paid_at);
        self::assertSame($payment->order_id, $cart->refresh()->checkout_order_id);
        self::assertSame(2, $cart->items()->sole()->quantity);
        Http::assertSentCount(2);
        Http::assertNotSent(static fn (Request $request): bool => $request->method() !== 'GET');
    }

    public function test_absence_requires_provider_confirmation_and_atomic_closure_preserves_cart_items(): void
    {
        $payment = $this->attempt(null);
        $cart = $this->reserveCart($payment);
        Http::fake([
            self::LIST_URL . '?*' => Http::response(['type' => 'list', 'items' => []]),
            self::LIST_URL . '/provider-1' => Http::response($this->snapshot($payment, 'succeeded')),
        ]);
        $this->artisan('payments:sync')->assertSuccessful();
        $this->workerOnce();
        self::assertSame('candidate_missing', $payment->refresh()->sync_stop_reason);
        self::assertSame($payment->order_id, $cart->refresh()->checkout_order_id);
        self::assertSame(PaymentStatus::PENDING, $payment->status);
        $this->reconcile($payment, 'manual_review_required: candidate_missing', 1);
        $args = ['payment' => $payment->id, '--confirmed-absent' => 'SUPPORT-123'];
        $this->artisan('payments:reconcile', $args)->expectsOutput('closed_absent')->assertSuccessful();
        $this->artisan('payments:reconcile', $args)->expectsOutput('closed_absent')->assertSuccessful();
        self::assertSame('SUPPORT-123', $payment->refresh()->absence_confirmation);
        self::assertNull($cart->refresh()->checkout_order_id);
        $this->assertDatabaseCount('cart_items', 1);

        $this->postJson('/api/webhooks/yookassa', [
            'type' => 'notification', 'event' => 'payment.succeeded', 'object' => ['id' => 'provider-1'],
        ])->assertOk();
        self::assertSame(PaymentStatus::CANCELED, $payment->refresh()->status);
        self::assertSame(OrderStatus::CANCELLED, $payment->order->status);
        self::assertNull($payment->order->paid_at);
        $this->assertDatabaseCount('payments', 1);
        $this->actingAs($payment->order->user, 'api');
        $this->postJson('/api/orders/' . $payment->order_id . '/payments/' . $payment->id . '/retry')->assertConflict();
        $this->getJson('/api/orders/' . $payment->order_id)->assertOk()->assertJsonPath('payment.retry_url', null);
        config(['yookassa.mode' => 'disabled']);
        $this->postJson('/api/orders', ['delivery_method' => 'pickup'])->assertCreated();
        Http::assertNotSent(static fn (Request $request): bool => $request->method() !== 'GET');
    }

    public function test_webhook_that_arrives_during_absence_search_wins_before_closure(): void
    {
        $payment = $this->attempt(null);
        Http::fake([
            self::LIST_URL . '?*' => function () {
                $this->postJson('/api/webhooks/yookassa', [
                    'type' => 'notification', 'event' => 'payment.succeeded', 'object' => ['id' => 'provider-1'],
                ])->assertOk();

                return Http::response(['type' => 'list', 'items' => []]);
            },
            self::LIST_URL . '/provider-1' => Http::response($this->snapshot($payment, 'succeeded')),
        ]);

        $this->artisan('payments:reconcile', ['payment' => $payment->id, '--confirmed-absent' => 'SUPPORT-123'])
            ->expectsOutput('manual_review_required: provider_state_unverified')->assertFailed();
        self::assertSame(PaymentStatus::SUCCEEDED, $payment->refresh()->status);
        self::assertSame(OrderStatus::PAID, $payment->order->status);
        self::assertNull($payment->absence_confirmation);
    }

    public function test_absence_cannot_be_confirmed_using_another_shop_or_incomplete_data(): void
    {
        $payment = $this->attempt(null);
        Http::fake([self::LIST_URL . '?*' => Http::response(['type' => 'list', 'items' => [['id' => 'legacy']]])]);
        $args = ['payment' => $payment->id, '--confirmed-absent' => 'SUPPORT-123'];
        config(['yookassa.shop_id' => '99999']);
        $this->artisan('payments:reconcile', $args)->expectsOutput('provider_error: api.order.payment_configuration')->assertFailed();
        Http::assertNothingSent();

        config(['yookassa.shop_id' => '12345']);
        $this->artisan('payments:reconcile', $args)->expectsOutput('manual_review_required: search_incomplete')->assertFailed();
        self::assertSame(PaymentStatus::PENDING, $payment->refresh()->status);
        self::assertNull($payment->absence_confirmation);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        config([
            'yookassa.mode' => 'test',
            'yookassa.shop_id' => '12345',
            'yookassa.secret_key' => 'test_sync_fixture',
            'yookassa.public_base_url' => 'https://pizza.example',
            'yookassa.return_url' => 'https://pizza.example/orders',
        ]);
        Http::preventStrayRequests();
    }

    private function reconcile(Payment $payment, string $result, int $exitCode = 0): void
    {
        $this->artisan('payments:reconcile', ['payment' => $payment->id])
            ->expectsOutput($result)
            ->assertExitCode($exitCode);
    }

    private function workerOnce(): void
    {
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => SyncYooKassaPayment::QUEUE, '--once' => true])
            ->assertSuccessful();
    }

    private function attempt(?string $externalId = 'provider-1'): Payment
    {
        $order = Order::query()->create([
            'user_id' => User::factory()->create()->id,
            'status' => OrderStatus::CREATED,
            'total_price' => '12.50',
            'delivery_method' => 'delivery',
            'region' => 'Tomsk',
            'city' => 'Tomsk',
            'street' => 'Lenina',
            'house' => '1',
            'postal_code' => '634000',
        ]);
        $order->requires_online_payment = true;
        $order->test_order = true;
        $order->save();

        $payment = app(PaymentService::class)->startAttempt($order->id, true);
        $request = app(YooKassaClient::class)->prepare($payment);
        $payment->creation_body = $request['body'];
        $payment->merchant_fingerprint = $request['fingerprint'];
        $payment->first_submitted_at = $externalId === null ? now()->subHours(25) : now()->subMinutes(2);
        $payment->provider_payment_id = $externalId;
        $payment->save();

        return $payment;
    }

    private function reserveCart(Payment $payment): Cart
    {
        $cart = Cart::factory()->create(['user_id' => $payment->order->user_id, 'checkout_order_id' => $payment->order_id]);
        $item = CartItem::factory()->for($cart)->create();
        $payment->order->items()->create([
            'product_id' => $item->product_id,
            'product_name' => $item->product->name,
            'quantity' => $item->quantity,
            'price' => $item->product->price,
        ]);

        return $cart;
    }

    private function snapshot(Payment $payment, string $status): array
    {
        return [
            'id' => 'provider-1',
            'status' => $status,
            'paid' => $status === 'succeeded',
            'amount' => ['value' => $payment->amount, 'currency' => $payment->currency],
            'test' => true,
            'metadata' => ['order_id' => (string) $payment->order_id, 'payment_id' => (string) $payment->id, 'attempt_id' => $payment->idempotency_key],
        ];
    }
}
