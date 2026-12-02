<?php

declare(strict_types=1);

namespace Tests\Feature\Order;

use App\Modules\Auth\Domain\Models\User;
use App\Modules\Cart\Domain\Models\Cart;
use App\Modules\Cart\Domain\Models\CartItem;
use App\Modules\Catalog\Domain\Models\Product;
use App\Modules\Order\Application\Services\PaymentService;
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
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

final class YooKassaWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const string WEBHOOK = '/api/webhooks/yookassa';

    private const string PROVIDER = 'https://api.yookassa.ru/v3/payments';

    private const string EXTERNAL_ID = 'provider-payment';

    public function test_verified_success_is_atomic_and_repeated_delivery_preserves_paid_at(): void
    {
        $payment = $this->attempt();
        Http::fake([self::PROVIDER . '/' . self::EXTERNAL_ID => Http::response($this->snapshot($payment))]);

        $this->notify()->assertOk()->assertContent('');
        $payment->refresh();
        self::assertSame(PaymentStatus::SUCCEEDED, $payment->status);
        $order = $payment->order;
        self::assertSame(OrderStatus::PAID, $order->status);
        $paidAt = $order->paid_at;
        self::assertNotNull($paidAt);

        $this->travel(1)->minute();
        $this->notify()->assertOk();
        self::assertEquals($paidAt, $order->refresh()->paid_at);
        $this->assertDatabaseCount('payments', 1);

        Http::assertSent(static fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === self::PROVIDER . '/' . self::EXTERNAL_ID
            && $request->hasHeader('Authorization', 'Basic ' . base64_encode('12345:test_webhook_fixture'))
            && !$request->hasHeader('Idempotence-Key'));
        Http::assertSentCount(2);
    }

    #[DataProvider('mismatches')]
    public function test_inconsistent_get_snapshot_or_forged_body_cannot_mark_paid(string $field, mixed $value, int $http): void
    {
        $payment = $this->attempt(bind: false);
        Http::fake([self::PROVIDER . '/' . self::EXTERNAL_ID => Http::response($this->snapshot($payment, [$field => $value]))]);

        $this->notify()->assertStatus($http);
        self::assertSame(PaymentStatus::PENDING, $payment->refresh()->status);
        self::assertNull($payment->provider_payment_id);
        self::assertNull($payment->last_synced_at);
        self::assertSame(OrderStatus::CREATED, $payment->order->status);
        self::assertNull($payment->order->paid_at);
    }

    public static function mismatches(): iterable
    {
        yield 'GET pending despite incoming succeeded' => ['status', 'pending', 200];
        yield 'wrong external id' => ['id', 'other-id', 503];
        yield 'wrong amount' => ['amount', ['value' => '13.00', 'currency' => 'RUB'], 200];
        yield 'wrong currency' => ['amount', ['value' => '12.50', 'currency' => 'USD'], 200];
        yield 'live payment' => ['test', false, 200];
        yield 'different order' => ['metadata.order_id', '999999', 200];
        yield 'unknown attempt' => ['metadata.payment_id', '999999', 200];
        yield 'wrong attempt UUID' => ['metadata.attempt_id', (string) Str::uuid(), 200];
        yield 'missing attempt UUID' => ['metadata.attempt_id', null, 200];
        yield 'missing metadata' => ['metadata', null, 200];
        yield 'unsupported status' => ['status', 'unknown', 503];
        yield 'succeeded without paid confirmation' => ['paid', false, 503];
    }

    public function test_external_id_cannot_be_reassigned_to_another_attempt(): void
    {
        $bound = $this->attempt();
        $other = $this->attempt(bind: false);
        Http::fake([self::PROVIDER . '/' . self::EXTERNAL_ID => Http::response($this->snapshot($other))]);

        $this->notify()->assertOk();
        self::assertSame(self::EXTERNAL_ID, $bound->refresh()->provider_payment_id);
        self::assertNull($other->refresh()->provider_payment_id);
        self::assertSame(PaymentStatus::PENDING, $bound->status);
        self::assertSame(PaymentStatus::PENDING, $other->status);
    }

    public function test_attempt_must_already_have_been_submitted_to_the_same_shop(): void
    {
        $payment = $this->attempt(bind: false);
        $payment->first_submitted_at = null;
        $payment->save();
        Http::fake([self::PROVIDER . '/' . self::EXTERNAL_ID => Http::response($this->snapshot($payment))]);

        $this->notify()->assertOk();
        $payment->first_submitted_at = now();
        $payment->save();
        config(['yookassa.shop_id' => '54321']);
        $this->notify()->assertOk();
        self::assertNull($payment->refresh()->provider_payment_id);
        self::assertSame(OrderStatus::CREATED, $payment->order->status);
    }

    public function test_confirmed_cancellation_keeps_order_and_payment_history(): void
    {
        $payment = $this->attempt();
        Http::fake([self::PROVIDER . '/' . self::EXTERNAL_ID => Http::response($this->snapshot($payment, ['status' => 'canceled', 'paid' => false]))]);

        $this->notify('payment.canceled')->assertOk();
        self::assertSame(PaymentStatus::CANCELED, $payment->refresh()->status);
        self::assertSame(OrderStatus::CREATED, $payment->order->status);
        self::assertNull($payment->order->paid_at);
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_late_event_and_conflicting_terminal_snapshot_do_not_revert_success(): void
    {
        Log::spy();
        $payment = $this->attempt();
        Http::fake([self::PROVIDER . '/' . self::EXTERNAL_ID => Http::sequence()
            ->push($this->snapshot($payment))
            ->push($this->snapshot($payment))
            ->push($this->snapshot($payment, ['status' => 'canceled', 'paid' => false]))]);

        $this->notify()->assertOk();
        $paidAt = $payment->order->paid_at;
        $this->travel(1)->minute();
        $this->notify('payment.canceled')->assertOk();
        $this->notify('payment.canceled')->assertOk();

        self::assertSame(PaymentStatus::SUCCEEDED, $payment->refresh()->status);
        self::assertEquals($paidAt, $payment->order->paid_at);
        Log::shouldHaveReceived('warning')->once()->with('YooKassa state conflicts with a terminal local payment.', [
            'payment_id' => $payment->id,
            'local_status' => 'succeeded',
            'provider_status' => 'canceled',
        ]);
    }

    public function test_waiting_for_capture_can_bind_id_but_never_marks_order_paid(): void
    {
        $payment = $this->attempt(bind: false);
        Http::fake([self::PROVIDER . '/' . self::EXTERNAL_ID => Http::response($this->snapshot($payment, ['status' => 'waiting_for_capture']))]);

        $this->notify('payment.waiting_for_capture')->assertOk();
        self::assertSame(self::EXTERNAL_ID, $payment->refresh()->provider_payment_id);
        self::assertSame(PaymentStatus::PENDING, $payment->status);
        self::assertSame(OrderStatus::CREATED, $payment->order->status);
        self::assertNull($payment->order->paid_at);
    }

    public function test_webhook_can_confirm_payment_before_post_response_is_persisted(): void
    {
        $user = User::factory()->create();
        $cart = Cart::factory()->for($user)->create();
        $product = Product::factory()->create(['price' => '12.50']);
        CartItem::factory()->for($cart)->for($product)->create(['quantity' => 1]);

        Http::fake(function (Request $request) {
            $payment = Payment::query()->sole();
            if ($request->method() === 'GET') {
                return Http::response($this->snapshot($payment));
            }

            self::assertNull($payment->provider_payment_id);
            $this->notify()->assertOk();
            self::assertSame(PaymentStatus::SUCCEEDED, $payment->refresh()->status);

            return Http::response($this->snapshot($payment, [
                'status' => 'pending',
                'paid' => false,
                'confirmation' => ['type' => 'redirect', 'confirmation_url' => 'https://yoomoney.ru/confirm'],
            ]));
        });

        $this->postJson('/api/orders', [
            'delivery_method' => 'delivery', 'region' => 'Tomsk', 'city' => 'Tomsk',
            'street' => 'Lenina', 'house' => '1', 'postal_code' => '634000',
        ], ['Authorization' => 'Bearer ' . JWTAuth::fromUser($user), 'Idempotency-Key' => (string) Str::uuid()])
            ->assertCreated()->assertJsonPath('payment.status', 'succeeded')->assertJsonPath('data.status', 'paid');

        $this->assertDatabaseCount('payments', 1);
        Http::assertSentCount(2);
    }

    public function test_production_webhook_cannot_bind_or_confirm_a_test_payment(): void
    {
        $payment = $this->attempt(bind: false);
        $this->app->instance('env', 'production');
        config(['yookassa.isolated_test_environment' => true]);
        Http::fake([self::PROVIDER . '/' . self::EXTERNAL_ID => Http::response($this->snapshot($payment))]);

        $this->notify()->assertServiceUnavailable();
        Http::assertNothingSent();
        self::assertNull($payment->refresh()->provider_payment_id);
        self::assertSame(PaymentStatus::PENDING, $payment->status);
        self::assertSame(OrderStatus::CREATED, $payment->order->status);
        self::assertNull($payment->order->paid_at);
    }

    public function test_valid_webhook_can_reconcile_an_attempt_after_the_post_window(): void
    {
        $payment = $this->attempt(bind: false);
        $this->travel(25)->hours();
        Http::fake([self::PROVIDER . '/' . self::EXTERNAL_ID => Http::response($this->snapshot($payment))]);

        $this->notify()->assertOk();
        self::assertSame(PaymentStatus::SUCCEEDED, $payment->refresh()->status);
        self::assertSame(self::EXTERNAL_ID, $payment->provider_payment_id);
        Http::assertSentCount(1);
        Http::assertNotSent(static fn (Request $request): bool => $request->method() === 'POST');
    }

    public function test_unknown_external_payment_is_acknowledged_without_local_mutation(): void
    {
        $payment = $this->attempt(bind: false);
        Http::fake([self::PROVIDER . '/' . self::EXTERNAL_ID => Http::response([], 404)]);

        $this->notify()->assertOk();
        self::assertNull($payment->refresh()->provider_payment_id);
        self::assertSame(PaymentStatus::PENDING, $payment->status);
        $this->assertDatabaseCount('payments', 1);
    }

    #[DataProvider('providerFailures')]
    public function test_get_failures_are_retryable_and_never_mutate_local_state(int $code, string $body): void
    {
        $payment = $this->attempt(bind: false);
        Http::fake([self::PROVIDER . '/' . self::EXTERNAL_ID => $code === 0
            ? Http::failedConnection('fixture timeout')
            : Http::response($body, $code)]);

        $this->notify()->assertServiceUnavailable()->assertContent('');
        self::assertNull($payment->refresh()->provider_payment_id);
        self::assertSame(PaymentStatus::PENDING, $payment->status);
        self::assertNull($payment->order->paid_at);
    }

    public static function providerFailures(): iterable
    {
        yield 'timeout' => [0, ''];
        yield 'HTTP 500' => [500, 'fixture internal detail'];
        yield 'malformed JSON' => [200, '{'];
    }

    public function test_overlapping_delivery_rechecks_the_terminal_state_before_writing(): void
    {
        $payment = $this->attempt();
        $calls = 0;
        $level = DB::transactionLevel();
        Http::fake(function () use ($payment, $level, &$calls) {
            self::assertSame($level, DB::transactionLevel());
            if (++$calls === 1) {
                $this->notify()->assertOk();
                $this->travel(1)->minute();
            }

            return Http::response($this->snapshot($payment));
        });

        $this->freezeSecond();
        $expected = now();
        $this->notify()->assertOk();
        self::assertSame(PaymentStatus::SUCCEEDED, $payment->refresh()->status);
        self::assertEquals($expected, $payment->order->paid_at);
        $this->assertDatabaseCount('payments', 1);
        Http::assertSentCount(2);
    }

    public function test_database_error_rolls_back_payment_and_returns_retryable_status(): void
    {
        $payment = $this->attempt(bind: false);
        Http::fake([self::PROVIDER . '/' . self::EXTERNAL_ID => Http::response($this->snapshot($payment))]);
        Order::updating(static function (): never {
            throw new \PDOException('fixture database error');
        });

        $this->notify()->assertServiceUnavailable()->assertContent('');
        self::assertSame(PaymentStatus::PENDING, $payment->refresh()->status);
        self::assertNull($payment->provider_payment_id);
        self::assertNull($payment->order->paid_at);
    }

    public function test_bad_envelopes_and_unsupported_events_do_not_call_provider(): void
    {
        Http::fake();
        $this->postJson(self::WEBHOOK, ['type' => 'notification', 'event' => 'payment.succeeded'])->assertBadRequest();
        $this->postJson(self::WEBHOOK, ['type' => 'notification', 'event' => 'payment.succeeded', 'object' => ['id' => '../unsafe']])->assertBadRequest();
        $this->call('POST', self::WEBHOOK, server: ['CONTENT_TYPE' => 'application/json'], content: '{')->assertBadRequest();
        $this->notify('refund.succeeded')->assertOk();
        Http::assertNothingSent();
    }

    public function test_endpoint_is_throttled(): void
    {
        Http::fake();
        config(['yookassa.webhook_requests_per_minute' => 1]);

        $this->notify('refund.succeeded')->assertOk();
        $this->notify('refund.succeeded')->assertTooManyRequests();
        Http::assertNothingSent();
    }

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'yookassa.mode' => 'test',
            'yookassa.shop_id' => '12345',
            'yookassa.secret_key' => 'test_webhook_fixture',
            'yookassa.public_base_url' => 'https://pizza.example',
            'yookassa.return_url' => 'https://pizza.example/orders',
        ]);
        Http::preventStrayRequests();
    }

    private function notify(string $event = 'payment.succeeded'): TestResponse
    {
        return $this->postJson(self::WEBHOOK, [
            'type' => 'notification',
            'event' => $event,
            'object' => [
                'id' => self::EXTERNAL_ID,
                'status' => 'succeeded',
                'amount' => ['value' => '0.01', 'currency' => 'USD'],
                'metadata' => ['payment_id' => '999999', 'order_id' => '999999'],
            ],
        ]);
    }

    private function attempt(bool $bind = true): Payment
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
        $payment->first_submitted_at = now();
        $payment->provider_payment_id = $bind ? self::EXTERNAL_ID : null;
        $payment->save();

        return $payment;
    }

    private function snapshot(Payment $payment, array $overrides = []): array
    {
        $snapshot = [
            'id' => self::EXTERNAL_ID,
            'status' => 'succeeded',
            'paid' => true,
            'amount' => ['value' => $payment->amount, 'currency' => $payment->currency],
            'test' => true,
            'metadata' => ['order_id' => (string) $payment->order_id, 'payment_id' => (string) $payment->id, 'attempt_id' => $payment->idempotency_key],
        ];
        foreach ($overrides as $key => $value) {
            data_set($snapshot, $key, $value);
        }

        return $snapshot;
    }
}
