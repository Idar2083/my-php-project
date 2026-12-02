<?php

declare(strict_types=1);

namespace Tests\Feature\Order;

use App\Modules\Auth\Domain\Models\User;
use App\Modules\Order\Application\Jobs\SyncYooKassaPayment;
use App\Modules\Order\Application\Services\OnlinePaymentService;
use App\Modules\Order\Application\Services\PaymentService;
use App\Modules\Order\Application\Services\YooKassaPaymentSync;
use App\Modules\Order\Domain\Enums\OrderStatus;
use App\Modules\Order\Domain\Enums\PaymentStatus;
use App\Modules\Order\Domain\Models\Order;
use App\Modules\Order\Domain\Models\Payment;
use App\Modules\Order\Infrastructure\Payments\YooKassaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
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
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('payments', 1);
        Http::assertNothingSent();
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
        yield ['missing_uuid', 'provider_payment_not_found', 1];
        yield ['invalid_uuid', 'provider_payment_not_found', 1];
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
        YooKassaPaymentSync::pause($payment->id, 'retries_exhausted');
        Http::fakeSequence(self::LIST_URL . '/provider-1')
            ->push($this->snapshot($payment, 'pending'))
            ->pushStatus(404);

        $this->reconcile($payment, 'pending');
        $this->reconcile($payment, 'provider_payment_not_found', 1);

        self::assertSame(PaymentStatus::PENDING, $payment->refresh()->status);
        self::assertSame('retries_exhausted', $payment->sync_stop_reason);
        self::assertNull($payment->order->paid_at);
        Http::assertSentCount(2);
        Http::assertNotSent(static fn (Request $request): bool => $request->method() !== 'GET');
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
