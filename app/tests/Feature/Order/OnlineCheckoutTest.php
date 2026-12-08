<?php

declare(strict_types=1);

namespace Tests\Feature\Order;

use App\Modules\Auth\Domain\Models\User;
use App\Modules\Cart\Domain\Models\Cart;
use App\Modules\Cart\Domain\Models\CartItem;
use App\Modules\Catalog\Domain\Models\Product;
use App\Modules\Order\Domain\Models\Order;
use App\Modules\Order\Domain\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

final class OnlineCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private const array ADDRESS = [
        'delivery_method' => 'delivery',
        'region' => 'Moscow',
        'city' => 'Moscow',
        'street' => 'Tverskaya',
        'house' => '1',
        'postal_code' => '125009',
    ];

    private const string PROVIDER_URL = 'https://api.yookassa.ru/v3/payments';

    private const string CONFIRMATION_URL = 'https://yoomoney.ru/confirm/test-payment';

    private User $buyer;

    private string $checkoutKey;

    public function test_checkout_uses_local_snapshot_and_stores_redirect_before_returning_it(): void
    {
        Http::fake([self::PROVIDER_URL => static fn (Request $request) => self::creationResponse($request, self::providerPayment())]);

        $response = $this->checkout(['requires_online_payment' => false, 'amount' => '0.01', 'checkout_key' => (string) Str::uuid()])
            ->assertCreated()
            ->assertJsonPath('data.status', 'created')
            ->assertJsonPath('payment.status', 'pending')
            ->assertJsonPath('payment.confirmation_url', self::CONFIRMATION_URL)
            ->assertJsonPath('payment.error', null);

        $payment = Payment::query()->sole();
        self::assertSame('provider-payment', $payment->provider_payment_id);
        self::assertTrue($payment->order->requires_online_payment);
        self::assertSame($this->checkoutKey, $payment->order->checkout_key);
        self::assertSame($payment->id, $response->json('payment.id'));
        self::assertSame($payment->order_id, $response->json('payment.order_id'));
        self::assertSame($payment->order_id, Cart::query()->sole()->checkout_order_id);
        self::assertSame(2, CartItem::query()->sole()->quantity);

        $this->postJson('/api/orders', self::ADDRESS, ['Idempotency-Key' => (string) Str::uuid()])
            ->assertUnprocessable()->assertJsonValidationErrors('cart');

        Http::assertSent(function (Request $request) use ($payment): bool {
            self::assertSame('POST', $request->method());
            self::assertTrue($request->hasHeader('Authorization', 'Basic ' . base64_encode('12345:test_fixture_secret')));
            self::assertTrue($request->hasHeader('Idempotence-Key', $payment->idempotency_key));
            self::assertTrue($request->hasHeader('Content-Type', 'application/json'));
            self::assertSame([
                'amount' => ['value' => '44.50', 'currency' => 'RUB'],
                'capture' => true,
                'confirmation' => ['type' => 'redirect', 'return_url' => 'https://pizza.example/orders?payment_order=' . $payment->order_id],
                'description' => 'Заказ №' . $payment->order_id,
                'metadata' => ['order_id' => (string) $payment->order_id, 'payment_id' => (string) $payment->id, 'attempt_id' => $payment->idempotency_key],
            ], json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR));
            self::assertSame($payment->creation_body, $request->body());

            return true;
        });

        $this->checkout()->assertOk()->assertJsonPath('payment.id', $payment->id);
        $this->postJson($response->json('payment.resume_url'))->assertOk()
            ->assertJsonPath('data.confirmation_url', self::CONFIRMATION_URL);
        Http::assertSentCount(1);
    }

    #[DataProvider('uncertainFailures')]
    public function test_uncertain_checkout_resumes_exactly_the_same_attempt(bool $timeout): void
    {
        $requests = [];
        Http::fake(function (Request $request) use (&$requests, $timeout) {
            $requests[] = [$request->header('Idempotence-Key'), $request->body()];

            if (count($requests) === 1) {
                return $timeout ? (Http::failedConnection('fixture timeout'))($request) : Http::response('internal detail', 500);
            }

            return self::creationResponse($request, self::providerPayment());
        });

        $result = $this->checkout()->assertCreated()
            ->assertJsonPath('data.status', 'created')
            ->assertJsonPath('data.paid_at', null)
            ->assertJsonPath('payment.status', 'pending')
            ->assertJsonPath('payment.confirmation_url', null)
            ->assertJsonPath('payment.error.code', 'api.order.payment_provider_unavailable');
        $payment = Payment::query()->sole();
        self::assertNull($payment->provider_payment_id);
        self::assertNotNull($payment->first_submitted_at);
        self::assertNull($payment->submission_locked_until);
        self::assertSame($payment->order_id, Cart::query()->sole()->checkout_order_id);
        $this->assertDatabaseCount('cart_items', 1);
        self::assertSame(2, CartItem::query()->sole()->quantity);
        $this->assertDatabaseCount('order_items', 1);

        config(['yookassa.return_url' => 'https://pizza.example/changed']);
        $this->checkout()->assertOk()
            ->assertJsonPath('data.id', $result->json('data.id'))
            ->assertJsonPath('payment.id', $result->json('payment.id'))
            ->assertJsonPath('payment.confirmation_url', self::CONFIRMATION_URL);
        self::assertCount(2, $requests);
        self::assertSame($requests[0], $requests[1]);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('payments', 1);
        self::assertSame($payment->order_id, Cart::query()->sole()->checkout_order_id);
        self::assertSame(2, CartItem::query()->sole()->quantity);
    }

    public static function uncertainFailures(): iterable
    {
        yield 'timeout' => [true];
        yield 'HTTP 500' => [false];
    }

    public function test_overlapping_requests_share_the_attempt_and_only_one_sends_to_provider(): void
    {
        $transactions = DB::transactionLevel();

        Http::fake(function (Request $request) use ($transactions) {
            self::assertSame($transactions, DB::transactionLevel());
            $payment = Payment::query()->sole();

            $this->postJson('/api/orders/' . $payment->order_id . '/payments/' . $payment->id)
                ->assertOk()
                ->assertJsonPath('data.id', $payment->id)
                ->assertJsonPath('data.error.code', 'api.order.payment_in_progress');
            $this->checkout()->assertOk()
                ->assertJsonPath('payment.id', $payment->id)
                ->assertJsonPath('payment.error.code', 'api.order.payment_in_progress');
            $this->postJson('/api/orders', self::ADDRESS + ['payment_method' => 'online'], ['Idempotency-Key' => (string) Str::uuid()])
                ->assertUnprocessable()->assertJsonValidationErrors('cart');
            $this->assertDatabaseCount('cart_items', 1);

            return self::creationResponse($request, self::providerPayment());
        });

        $this->checkout()->assertCreated()->assertJsonPath('payment.confirmation_url', self::CONFIRMATION_URL);
        Http::assertSentCount(1);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_changes_to_the_retained_cart_survive_payment_recovery(): void
    {
        $requests = 0;
        Http::fake([
            self::PROVIDER_URL => static function (Request $request) use (&$requests) {
                return ++$requests === 1 ? Http::response([], 503) : self::creationResponse($request, self::providerPayment());
            },
            self::PROVIDER_URL . '/provider-payment' => static function () {
                $payment = Payment::query()->sole();

                return Http::response(self::providerPayment([
                    'status' => 'succeeded',
                    'paid' => true,
                    'metadata' => json_decode($payment->creation_body, true, flags: JSON_THROW_ON_ERROR)['metadata'],
                ]));
            },
        ]);
        $result = $this->checkout()->assertCreated();
        $original = CartItem::query()->sole();
        $newProduct = Product::factory()->create(['category' => $original->product->category]);

        $this->putJson('/api/cart/items/' . $original->id, ['quantity' => 3])->assertOk();
        $this->postJson('/api/cart/items', ['product_id' => $newProduct->id, 'quantity' => 1])->assertSuccessful();

        $this->postJson('/api/orders', self::ADDRESS, ['Idempotency-Key' => (string) Str::uuid()])
            ->assertUnprocessable()->assertJsonValidationErrors('cart');
        $this->checkout()->assertOk()
            ->assertJsonPath('data.id', $result->json('data.id'))
            ->assertJsonPath('payment.id', $result->json('payment.id'))
            ->assertJsonPath('payment.confirmation_url', self::CONFIRMATION_URL);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('cart_items', 2);
        self::assertSame(3, $original->refresh()->quantity);
        self::assertSame(2, Order::query()->sole()->items()->sole()->quantity);
        self::assertSame($result->json('data.id'), Cart::query()->sole()->checkout_order_id);
        $this->postJson('/api/orders', self::ADDRESS, ['Idempotency-Key' => (string) Str::uuid()])
            ->assertUnprocessable()->assertJsonValidationErrors('cart');
        Http::assertSentCount(2);

        $this->postJson('/api/webhooks/yookassa', [
            'type' => 'notification', 'event' => 'payment.succeeded', 'object' => ['id' => 'provider-payment'],
        ])->assertOk();
        self::assertNull(Cart::query()->sole()->checkout_order_id);
        $this->assertDatabaseCount('cart_items', 2);
        self::assertSame(3, $original->refresh()->quantity);
        self::assertNotNull(Order::query()->sole()->paid_at);
        Http::assertSentCount(3);
    }

    public function test_first_verified_webhook_completes_the_checkout_and_duplicates_preserve_new_cart_items(): void
    {
        Http::fake([
            self::PROVIDER_URL => Http::response([], 503),
            self::PROVIDER_URL . '/provider-payment' => static function () {
                $payment = Payment::query()->sole();

                return Http::response(self::providerPayment([
                    'status' => 'succeeded',
                    'paid' => true,
                    'metadata' => [
                        'order_id' => (string) $payment->order_id,
                        'payment_id' => (string) $payment->id,
                        'attempt_id' => $payment->idempotency_key,
                    ],
                ]));
            },
        ]);
        $this->checkout()->assertCreated();
        $this->assertDatabaseCount('cart_items', 1);
        $notification = ['type' => 'notification', 'event' => 'payment.succeeded', 'object' => ['id' => 'provider-payment']];

        $this->postJson('/api/webhooks/yookassa', $notification)->assertOk();
        $this->assertDatabaseCount('cart_items', 0);
        $paidAt = Order::query()->sole()->paid_at;
        self::assertNotNull($paidAt);

        $this->fillCart();
        $this->travel(1)->minute();
        $this->postJson('/api/webhooks/yookassa', $notification)->assertOk();
        $this->checkout()->assertOk()->assertJsonPath('payment.status', 'succeeded');
        $this->assertDatabaseCount('cart_items', 1);
        self::assertEquals($paidAt, Order::query()->sole()->paid_at);
        Http::assertSentCount(3);
    }

    public function test_expired_provider_window_cannot_send_or_create_a_replacement(): void
    {
        Http::fake([self::PROVIDER_URL => Http::response([], 500)]);
        $response = $this->checkout()->assertCreated();
        $this->travel(24)->hours();

        $this->postJson($response->json('payment.resume_url'))->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.error.code', 'api.order.payment_retry_expired');

        $this->postJson($response->json('payment.resume_url') . '/retry')->assertConflict();
        Http::assertSentCount(1);
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_crashed_submission_can_be_resumed_after_its_lease_expires(): void
    {
        $requests = 0;
        Http::fake([self::PROVIDER_URL => static function (Request $request) use (&$requests) {
            return ++$requests === 1 ? Http::response([], 500) : self::creationResponse($request, self::providerPayment());
        }]);
        $result = $this->checkout()->assertCreated();
        $payment = Payment::query()->sole();

        $payment->submission_locked_until = now()->addMinute();
        $payment->save();
        $this->postJson($result->json('payment.resume_url'))->assertOk()
            ->assertJsonPath('data.error.code', 'api.order.payment_in_progress');

        $this->travel(2)->minutes();
        $this->postJson($result->json('payment.resume_url'))->assertOk()
            ->assertJsonPath('data.confirmation_url', self::CONFIRMATION_URL);
        Http::assertSentCount(2);
        foreach (Http::recorded() as [$request]) {
            self::assertTrue($request->hasHeader('Idempotence-Key', $payment->idempotency_key));
        }
    }

    public function test_confirmed_canceled_can_be_replaced_once_by_explicit_retry(): void
    {
        $requests = 0;
        Http::fake([self::PROVIDER_URL => static function (Request $request) use (&$requests) {
            $overrides = ++$requests === 1 ? ['status' => 'canceled'] : ['id' => 'provider-replacement'];

            return self::creationResponse($request, self::providerPayment($overrides));
        }]);
        $checkout = $this->checkout()->assertCreated()->assertJsonPath('payment.status', 'canceled');
        $first = Payment::query()->sole();
        self::assertNull(Cart::query()->sole()->checkout_order_id);

        $firstRetry = $this->postJson($checkout->json('payment.retry_url'))->assertOk()
            ->assertJsonPath('data.confirmation_url', self::CONFIRMATION_URL);
        $replacement = Payment::query()->findOrFail($firstRetry->json('data.id'));
        self::assertSame($first->id, $replacement->replaces_payment_id);
        self::assertNotSame($first->idempotency_key, $replacement->idempotency_key);

        $this->postJson($checkout->json('payment.retry_url'))->assertOk()
            ->assertJsonPath('data.id', $replacement->id);
        $this->assertDatabaseCount('payments', 2);
        Http::assertSentCount(2);
    }

    public function test_succeeded_marks_order_paid_once(): void
    {
        Http::fake([self::PROVIDER_URL => static fn (Request $request) => self::creationResponse($request, self::providerPayment(['status' => 'succeeded', 'paid' => true]))]);
        $this->checkout()->assertCreated()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('payment.status', 'succeeded')
            ->assertJsonPath('payment.confirmation_url', null);

        $order = Order::query()->sole();
        $paidAt = $order->paid_at;
        self::assertNotNull($paidAt);
        $this->travel(2)->minutes();
        $this->checkout()->assertOk()->assertJsonPath('data.status', 'paid');
        self::assertEquals($paidAt, $order->refresh()->paid_at);
        Http::assertSentCount(1);
    }

    #[DataProvider('invalidProviderResponses')]
    public function test_invalid_or_rejected_provider_response_preserves_attempt(array|string $body, int $status, string $error): void
    {
        Http::fake([self::PROVIDER_URL => static fn (Request $request) => self::creationResponse($request, $body, $status)]);

        $this->checkout()->assertCreated()
            ->assertJsonPath('data.status', 'created')
            ->assertJsonPath('payment.status', 'pending')
            ->assertJsonPath('payment.error.code', 'api.order.' . $error);
        $payment = Payment::query()->sole();
        self::assertNull($payment->provider_payment_id);
        self::assertNull($payment->order->paid_at);
    }

    public static function invalidProviderResponses(): iterable
    {
        $error = 'payment_invalid_response';
        yield 'malformed JSON' => ['{"not":"closed"', 200, $error];
        yield 'missing id' => [self::providerPayment(['id' => null]), 200, $error];
        yield 'unexpected status' => [self::providerPayment(['status' => 'waiting_for_capture']), 200, $error];
        yield 'missing redirect' => [self::providerPayment(['confirmation' => null]), 200, $error];
        yield 'unsafe redirect' => [self::providerPayment(['confirmation' => ['type' => 'redirect', 'confirmation_url' => 'http://example.test']]), 200, $error];
        yield 'unconfirmed success' => [self::providerPayment(['status' => 'succeeded']), 200, $error];
        $success = ['status' => 'succeeded', 'paid' => true];
        yield 'wrong amount' => [self::providerPayment($success + ['amount' => ['value' => '44.51', 'currency' => 'RUB']]), 200, $error];
        yield 'wrong currency' => [self::providerPayment($success + ['amount' => ['value' => '44.50', 'currency' => 'USD']]), 200, $error];
        yield 'non-test payment' => [self::providerPayment($success + ['test' => false]), 200, $error];
        yield 'wrong attempt UUID' => [self::providerPayment($success + ['metadata' => ['attempt_id' => 'wrong-attempt']]), 200, $error];
        yield 'missing attempt UUID' => [self::providerPayment($success + ['metadata' => ['attempt_id' => null]]), 200, $error];
        yield 'missing test flag' => [self::providerPayment($success + ['test' => null]), 200, $error];
        yield 'HTTP rejection' => ['untrusted detail', 401, 'payment_provider_rejected'];
    }

    #[DataProvider('invalidConfiguration')]
    public function test_invalid_configuration_leaves_cart_untouched(string $setting, string $value): void
    {
        Http::fake();
        config(['yookassa.' . $setting => $value]);

        $this->getJson('/api/orders/checkout-options')->assertOk()
            ->assertJsonPath('online_payment_available', false);
        $this->checkout()->assertServiceUnavailable();
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('cart_items', 1);
        Http::assertNothingSent();
    }

    public function test_disabled_checkout_preserves_legacy_contract_and_creates_no_payment(): void
    {
        config(['yookassa.mode' => 'disabled']);
        $this->app->instance('env', 'production');
        $this->getJson('/api/orders/checkout-options')->assertOk()
            ->assertJsonPath('online_payment_available', false)->assertJsonPath('manual_checkout_available', true);
        $this->postJson('/api/orders', self::ADDRESS + ['payment_method' => 'online'])
            ->assertUnprocessable()->assertJsonValidationErrors('checkout_key');
        $this->checkout(['payment_method' => 'online'])->assertServiceUnavailable();

        $this->postJson('/api/orders', self::ADDRESS)->assertCreated()
            ->assertJsonPath('data.payment_method', 'manual')->assertJsonPath('data.status', 'created')
            ->assertJsonPath('data.test_order', false)->assertJsonPath('data.paid_at', null)->assertJsonMissingPath('payment');
        $this->assertDatabaseCount('cart_items', 0);
        $this->assertDatabaseCount('payments', 0);
        Http::assertNothingSent();
    }

    public function test_manual_checkout_with_a_key_replays_the_order_even_after_the_cart_changes(): void
    {
        config(['yookassa.mode' => 'disabled']);
        $id = $this->checkout(['payment_method' => 'manual'])->assertCreated()->json('data.id');
        $this->fillCart();
        $this->checkout(['payment_method' => 'manual'])->assertOk()->assertJsonPath('data.id', $id)
            ->assertJsonMissingPath('payment');
        $this->checkout(['payment_method' => 'online'])->assertConflict();
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('cart_items', 1);
        Http::assertNothingSent();
    }

    public static function invalidConfiguration(): iterable
    {
        yield 'disabled provider' => ['mode', 'disabled'];
        yield 'missing credentials' => ['shop_id', ''];
        yield 'live key' => ['secret_key', 'live_fixture'];
        yield 'cross-origin return' => ['return_url', 'https://other.example/orders'];
        yield 'untrusted HTTPS API' => ['api_base_url', 'https://other.example'];
        yield 'non-HTTPS API' => ['api_base_url', 'http://api.yookassa.ru'];
        yield 'invalid timeout' => ['timeout', '0'];
        yield 'unsupported mode' => ['mode', 'live'];
    }

    public function test_production_cannot_enable_sandbox_even_with_opt_in_and_test_credentials(): void
    {
        $marker = (string) Str::uuid();
        $this->markConnectedTestDatabase($marker);
        $this->app->instance('env', 'production');
        config(['yookassa.isolated_test_environment' => true, 'yookassa.test_database_marker' => $marker]);
        Http::fake();

        $this->getJson('/api/orders/checkout-options')->assertOk()
            ->assertJsonPath('online_payment_available', false);
        $this->checkout(['payment_method' => 'online'])->assertServiceUnavailable();
        $this->assertDatabaseCount('cart_items', 1);
        $this->assertDatabaseCount('payments', 0);
        $this->checkout()->assertServiceUnavailable();
        $this->assertDatabaseCount('orders', 0);
        Http::assertNothingSent();
    }

    public function test_existing_test_redirect_is_hidden_in_production(): void
    {
        Http::fake([self::PROVIDER_URL => static fn (Request $request) => self::creationResponse($request, self::providerPayment())]);
        $result = $this->checkout()->assertCreated()->assertJsonPath('payment.confirmation_url', self::CONFIRMATION_URL);

        $this->app->instance('env', 'production');
        $this->getJson('/api/orders/' . $result->json('data.id'))->assertOk()
            ->assertJsonPath('payment.confirmation_url', null)
            ->assertJsonPath('payment.resume_url', null);
        $this->postJson($result->json('payment.resume_url'))->assertServiceUnavailable();
        Http::assertSentCount(1);
    }

    public function test_demo_checkout_is_scoped_to_the_configured_origin_and_buyer_and_preserves_replays(): void
    {
        $this->app->instance('env', 'production');
        config(['app.debug' => false, 'app.url' => 'https://pizza.example', 'yookassa.mode' => 'disabled']);
        $manualKey = $this->checkoutKey;
        $manualId = $this->checkout(['payment_method' => 'manual'])->assertCreated()->json('data.id');
        $this->fillCart();

        config(['yookassa.mode' => 'test', 'yookassa.demo_test_user_ids' => (string) $this->buyer->id]);
        $this->checkout(['payment_method' => 'online'])->assertConflict();
        $this->checkoutKey = (string) Str::uuid();
        $this->checkout(['payment_method' => 'online'])->assertServiceUnavailable();
        config(['yookassa.demo_test_checkout' => true, 'app.url' => 'https://other.example']);
        $this->checkout(['payment_method' => 'online'])->assertServiceUnavailable();
        Http::assertNothingSent();
        config(['app.url' => 'https://pizza.example']);

        $this->getJson('/api/orders/checkout-options')->assertOk()
            ->assertJsonPath('online_payment_available', true)->assertJsonPath('manual_checkout_available', false);
        $onlineKey = $this->checkoutKey;
        $this->checkoutKey = $manualKey;
        $this->checkout(['payment_method' => 'manual'])->assertOk()
            ->assertJsonPath('data.id', $manualId)->assertJsonMissingPath('payment');
        $this->checkoutKey = $onlineKey;
        $this->checkout(['payment_method' => 'manual'])->assertServiceUnavailable();
        $this->postJson('/api/orders', self::ADDRESS + ['payment_method' => 'manual'])
            ->assertUnprocessable()->assertJsonValidationErrors('checkout_key');
        $this->postJson('/api/orders', self::ADDRESS + ['payment_method' => 'online'])
            ->assertUnprocessable()->assertJsonValidationErrors('checkout_key');

        Http::fake([self::PROVIDER_URL => static fn (Request $request) => self::creationResponse($request, self::providerPayment())]);
        $checkout = $this->checkout(['payment_method' => 'online'])->assertCreated()
            ->assertJsonPath('data.test_order', true)->assertJsonPath('payment.test', true);
        $orderId = $checkout->json('data.id');
        $paymentId = $checkout->json('payment.id');
        $resume = $checkout->json('payment.resume_url');
        $retry = $resume . '/retry';
        $this->getJson('/api/orders')->assertJsonFragment(['id' => $orderId, 'test_order' => true]);

        $this->asApiUser(User::factory()->create());
        $this->getJson('/api/orders/checkout-options')->assertOk()
            ->assertJsonPath('online_payment_available', false)->assertJsonPath('manual_checkout_available', true);
        $this->checkout(['payment_method' => 'online'])->assertServiceUnavailable();
        $this->getJson('/api/orders/' . $orderId)->assertNotFound();
        $this->postJson($resume)->assertNotFound();
        $this->postJson($retry)->assertNotFound();

        $this->asApiUser($this->buyer);
        config(['yookassa.demo_test_user_ids' => '']);
        $this->postJson($resume)->assertServiceUnavailable();
        $this->postJson($retry)->assertServiceUnavailable();
        $this->checkout(['payment_method' => 'online'])->assertOk()->assertJsonPath('data.id', $orderId)
            ->assertJsonPath('payment.id', $paymentId)->assertJsonPath('payment.confirmation_url', null);
        $this->checkoutKey = (string) Str::uuid();
        $this->checkout(['payment_method' => 'online'])->assertServiceUnavailable();
        $this->assertDatabaseCount('payments', 1);
        Http::assertSentCount(1);
    }

    public function test_ordinary_buyer_can_place_an_unpaid_order_during_demo_checkout(): void
    {
        $this->app->instance('env', 'production');
        config([
            'app.debug' => false, 'app.url' => 'https://pizza.example',
            'yookassa.demo_test_checkout' => true, 'yookassa.demo_test_user_ids' => (string) User::factory()->create()->id,
        ]);

        $this->getJson('/api/orders/checkout-options')->assertOk()
            ->assertJsonPath('online_payment_available', false)->assertJsonPath('manual_checkout_available', true);
        $this->checkout(['payment_method' => 'online'])->assertServiceUnavailable();
        $this->postJson('/api/orders', self::ADDRESS)->assertCreated()->assertJsonPath('data.payment_method', 'manual')
            ->assertJsonPath('data.test_order', false)->assertJsonMissingPath('payment');
        $this->assertDatabaseCount('payments', 0);
        Http::assertNothingSent();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_invalid_demo_origin_preserves_manual_checkout_without_sending_a_payment(bool $listed): void
    {
        $this->app->instance('env', 'production');
        config([
            'app.debug' => false, 'app.url' => 'https://other.example',
            'yookassa.demo_test_checkout' => true, 'yookassa.demo_test_user_ids' => $listed ? (string) $this->buyer->id : '',
        ]);

        $this->getJson('/api/orders/checkout-options')->assertOk()
            ->assertJsonPath('online_payment_available', false)->assertJsonPath('manual_checkout_available', true);
        $this->checkout(['payment_method' => 'online'])->assertServiceUnavailable();
        $this->assertDatabaseCount('orders', 0);

        $this->postJson('/api/orders', self::ADDRESS)->assertCreated()
            ->assertJsonPath('data.payment_method', 'manual')->assertJsonMissingPath('payment');
        $this->fillCart();
        $this->postJson('/api/orders', self::ADDRESS + ['payment_method' => 'manual'])->assertCreated()
            ->assertJsonPath('data.payment_method', 'manual')->assertJsonMissingPath('payment');
        $this->fillCart();
        $orderId = $this->checkout(['payment_method' => 'manual'])->assertCreated()
            ->assertJsonPath('data.payment_method', 'manual')->assertJsonMissingPath('payment')->json('data.id');
        $this->checkout(['payment_method' => 'manual'])->assertOk()
            ->assertJsonPath('data.id', $orderId)->assertJsonMissingPath('payment');
        $this->assertDatabaseCount('orders', 3);
        $this->assertDatabaseCount('payments', 0);
        Http::assertNothingSent();
    }

    public function test_local_environment_requires_explicit_isolation_opt_in(): void
    {
        $this->app->instance('env', 'local');
        config(['yookassa.isolated_test_environment' => false]);
        $this->getJson('/api/orders/checkout-options')->assertOk()
            ->assertJsonPath('online_payment_available', false);

        $marker = (string) Str::uuid();
        $this->markConnectedTestDatabase($marker);
        config(['yookassa.isolated_test_environment' => true, 'yookassa.test_database_marker' => $marker]);
        $this->getJson('/api/orders/checkout-options')->assertOk()
            ->assertJsonPath('online_payment_available', true);
        Http::fake([self::PROVIDER_URL => static fn (Request $request) => self::creationResponse(
            $request,
            self::providerPayment(['status' => 'succeeded', 'paid' => true]),
        )]);
        $this->checkout(['payment_method' => 'online'])->assertCreated()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('payment.status', 'succeeded');
    }

    #[DataProvider('unapprovedDatabases')]
    public function test_local_checkout_requires_the_marker_on_the_connected_database(?string $configured, ?string $actual): void
    {
        $this->app->instance('env', 'local');
        config(['yookassa.isolated_test_environment' => true, 'yookassa.test_database_marker' => $configured]);
        $this->markConnectedTestDatabase($actual);
        Http::fake();

        $this->getJson('/api/orders/checkout-options')->assertOk()
            ->assertJsonPath('online_payment_available', false);
        $this->checkout(['payment_method' => 'online'])->assertServiceUnavailable();
        $this->assertDatabaseCount('payments', 0);
        $this->checkout(['payment_method' => 'manual'])->assertUnprocessable()->assertJsonValidationErrors('payment_method');
        Http::assertNothingSent();
    }

    public static function unapprovedDatabases(): iterable
    {
        $marker = (string) Str::uuid();

        yield 'unmarked database' => [$marker, null];
        yield 'marker belongs to a different database' => [$marker, (string) Str::uuid()];
        yield 'missing parameter' => [null, $marker];
        yield 'malformed marker' => ['not-a-uuid', $marker];
    }

    public function test_local_check_uses_the_live_connection_and_does_not_cache_approval(): void
    {
        $marker = (string) Str::uuid();
        $this->app->instance('env', 'local');
        $this->markConnectedTestDatabase($marker);
        config(['yookassa.isolated_test_environment' => true, 'yookassa.test_database_marker' => $marker]);
        $this->getJson('/api/orders/checkout-options')->assertOk()
            ->assertJsonPath('online_payment_available', true);

        $this->markConnectedTestDatabase(null);
        config(['database.connections.' . DB::getDefaultConnection() . '.database' => 'approved-looking-name']);
        $this->getJson('/api/orders/checkout-options')->assertOk()
            ->assertJsonPath('online_payment_available', false);

        $this->markConnectedTestDatabase($marker);
        $default = DB::getDefaultConnection();
        try {
            config(['database.default' => 'sqlite']);
            $this->getJson('/api/orders/checkout-options')->assertOk()
                ->assertJsonPath('online_payment_available', false);
        } finally {
            config(['database.default' => $default]);
        }
    }

    #[DataProvider('stoppedProviderIds')]
    public function test_stopped_attempt_only_exposes_resume_when_the_provider_id_is_known(bool $known): void
    {
        Http::fake([self::PROVIDER_URL => $known
            ? static fn (Request $request) => self::creationResponse($request, self::providerPayment())
            : Http::response([], 503)]);
        $result = $this->checkout()->assertCreated();
        $payment = Payment::query()->sole();
        $path = $result->json('payment.resume_url');
        self::assertIsString($path);
        $result->assertJsonPath('payment.manual_review_required', false);

        $payment->sync_stopped_at = now();
        $payment->save();

        $this->getJson('/api/orders/' . $payment->order_id)->assertOk()
            ->assertJsonPath('payment.status', 'pending')
            ->assertJsonPath('payment.manual_review_required', !$known)
            ->assertJsonPath('payment.resume_url', $known ? $path : null)
            ->assertJsonPath('payment.confirmation_url', $known ? self::CONFIRMATION_URL : null)
            ->assertJsonPath('payment.retry_url', null);

        $this->postJson($path)->assertOk()
            ->assertJsonPath('data.error.code', $known ? null : 'api.order.payment_retry_expired')
            ->assertJsonPath('data.manual_review_required', !$known);
        $this->assertDatabaseCount('payments', 1);
        Http::assertSentCount(1);
    }

    public static function stoppedProviderIds(): iterable
    {
        yield 'unknown provider ID' => [false];
        yield 'known provider ID' => [true];
    }

    public function test_checkout_requires_online_key_and_resume_rejects_non_owner(): void
    {
        Http::fake([self::PROVIDER_URL => Http::response([], 500)]);
        $this->postJson('/api/orders', self::ADDRESS + ['checkout_key' => $this->checkoutKey])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('checkout_key');
        $this->assertDatabaseCount('cart_items', 1);
        Http::assertNothingSent();

        $response = $this->checkout()->assertCreated();
        $this->asApiUser(User::factory()->create());
        $this->postJson($response->json('payment.resume_url'))->assertNotFound();
        Http::assertSentCount(1);
    }

    public function test_checkout_rejects_manual_and_other_offline_methods_even_with_a_key(): void
    {
        Http::fake();

        foreach (['manual', 'cash', 'card_on_delivery'] as $method) {
            $this->checkout(['payment_method' => $method])
                ->assertUnprocessable()->assertJsonValidationErrors('payment_method');
        }

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('cart_items', 1);
        Http::assertNothingSent();
    }

    public function test_checkout_snapshot_protects_a_changed_cart_but_does_not_block_replay_of_saved_order(): void
    {
        Http::fake([self::PROVIDER_URL => static fn (Request $request) => self::creationResponse($request, self::providerPayment())]);
        $this->withHeader('X-Pizza-Checkout-Cart', '[[0,1,2225]]');
        $this->checkout(['payment_method' => 'online'])->assertUnprocessable()->assertJsonValidationErrors('cart');
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('cart_items', 1);
        Http::assertNothingSent();

        $item = CartItem::query()->sole();
        $this->withHeader('X-Pizza-Checkout-Cart', json_encode([[$item->id, 2, 2_225]], JSON_THROW_ON_ERROR));
        $result = $this->checkout(['payment_method' => 'online'])->assertCreated();
        $this->fillCart();
        $this->checkout(['payment_method' => 'online'])->assertOk()->assertJsonPath('data.id', $result->json('data.id'));
        $this->assertDatabaseCount('cart_items', 2);
        self::assertSame(2, $item->refresh()->quantity);
        self::assertSame($result->json('data.id'), Cart::query()->sole()->checkout_order_id);
        Http::assertSentCount(1);
    }

    public function test_order_details_expose_latest_payment_to_owner_without_calling_provider(): void
    {
        Http::fake([self::PROVIDER_URL => static fn (Request $request) => self::creationResponse($request, self::providerPayment(['status' => 'canceled']))]);
        $checkout = $this->checkout(['payment_method' => 'online'])->assertCreated();
        $orderId = $checkout->json('data.id');
        $this->getJson('/api/orders/' . $orderId)->assertOk()
            ->assertJsonPath('data.status', 'created')
            ->assertJsonPath('payment.status', 'canceled')
            ->assertJsonPath('payment.retry_url', $checkout->json('payment.retry_url'))
            ->assertJsonMissingPath('payment.idempotency_key');

        $this->asApiUser(User::factory()->create());
        $this->getJson('/api/orders/' . $orderId)->assertNotFound()->assertJsonMissingPath('payment');
        Http::assertSentCount(1);
    }

    public function test_admin_can_mark_manual_order_paid_but_cannot_mark_online_order_paid_without_attempt(): void
    {
        Http::fake();
        $historicalOrder = Order::query()->create(['user_id' => $this->buyer->id, 'total_price' => '44.50'] + self::ADDRESS);
        $secondOrder = Order::query()->create(['user_id' => $this->buyer->id, 'total_price' => '44.50'] + self::ADDRESS);
        $secondOrder->requires_online_payment = true;
        $secondOrder->save();

        $this->getJson('/api/orders/' . $historicalOrder->id)->assertOk()
            ->assertJsonPath('data.payment_method', 'manual')->assertJsonMissingPath('payment');

        $this->asApiUser(User::factory()->admin()->create());
        $this->putJson('/api/orders/' . $historicalOrder->id . '/status', ['status' => 'paid'])
            ->assertOk()->assertJsonPath('data.status', 'paid');
        $this->putJson('/api/orders/' . $secondOrder->id . '/status', ['status' => 'paid'])->assertConflict();
        $this->assertDatabaseCount('payments', 0);
        Http::assertNothingSent();
    }

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'yookassa.mode' => 'test',
            'yookassa.shop_id' => '12345',
            'yookassa.secret_key' => 'test_fixture_secret',
            'yookassa.public_base_url' => 'https://pizza.example',
            'yookassa.return_url' => 'https://pizza.example/orders',
        ]);

        Http::preventStrayRequests();
        $this->buyer = User::factory()->create();
        $this->asApiUser($this->buyer);
        $this->checkoutKey = (string) Str::uuid();
        $this->fillCart();
    }

    private function markConnectedTestDatabase(?string $marker): void
    {
        $database = '"' . str_replace('"', '""', DB::scalar('SELECT current_database()')) . '"';
        $comment = $marker === null ? 'NULL' : DB::connection()->getPdo()->quote('pizza-yookassa-test:' . $marker);
        DB::statement('COMMENT ON DATABASE ' . $database . ' IS ' . $comment);
    }

    private function asApiUser(User $user): void
    {
        $token = JWTAuth::fromUser($user);
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();
        $this->withToken($token);
    }

    private function fillCart(): void
    {
        $cart = Cart::query()->where('user_id', $this->buyer->id)->first()
            ?? Cart::factory()->for($this->buyer)->create();
        $product = Product::factory()->create(['price' => '22.25']);
        CartItem::factory()->for($cart)->for($product)->create(['quantity' => 2]);
    }

    private function checkout(array $extra = []): TestResponse
    {
        return $this->postJson('/api/orders', array_replace(self::ADDRESS, $extra), ['Idempotency-Key' => $this->checkoutKey]);
    }

    private static function creationResponse(Request $request, array|string $body, int $status = 200): \GuzzleHttp\Promise\PromiseInterface
    {
        if (is_array($body)) {
            $body['metadata'] = ($body['metadata'] ?? []) + $request->data()['metadata'];
        }

        return Http::response($body, $status);
    }

    private static function providerPayment(array $overrides = []): array
    {
        return $overrides + [
            'id' => 'provider-payment',
            'status' => 'pending',
            'paid' => false,
            'amount' => ['value' => '44.50', 'currency' => 'RUB'],
            'test' => true,
            'confirmation' => ['type' => 'redirect', 'confirmation_url' => self::CONFIRMATION_URL],
        ];
    }
}
