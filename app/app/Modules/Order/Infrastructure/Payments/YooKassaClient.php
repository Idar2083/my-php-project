<?php

declare(strict_types=1);

namespace App\Modules\Order\Infrastructure\Payments;

use App\Modules\Order\Domain\Enums\PaymentStatus;
use App\Modules\Order\Domain\Models\Payment;
use App\Modules\Order\Domain\TestPaymentEnvironment;
use App\Shared\Application\Exceptions\TranslatableException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Uri;

/** @phpstan-type PaymentSnapshot array{id: string, status: ?PaymentStatus, amount: string, currency: string, test: bool, confirmation_url: ?string, order_id: ?string, payment_id: ?string, attempt_id: ?string, merchant_fingerprint: string} */
final class YooKassaClient
{
    public function assertConfigured(): void
    {
        $this->settings();
    }

    /** @return array{body: string, fingerprint: string} */
    public function prepare(Payment $payment): array
    {
        $settings = $this->settings();

        return [
            'body' => json_encode([
                'amount' => ['value' => $payment->amount, 'currency' => $payment->currency],
                'capture' => true,
                'confirmation' => ['type' => 'redirect', 'return_url' => (string) Uri::of($settings['return_url'])->withQuery(['payment_order' => $payment->order_id])],
                'description' => 'Заказ №' . $payment->order_id,
                'metadata' => [
                    'order_id' => (string) $payment->order_id,
                    'payment_id' => (string) $payment->id,
                    'attempt_id' => $payment->idempotency_key,
                ],
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'fingerprint' => $this->fingerprint($settings['shop'], $settings['endpoint']),
        ];
    }

    public function submissionTimeout(Payment $payment): int
    {
        $settings = $this->settings();

        if (
            !$payment->test || $payment->creation_body === null
            || !$this->matchesAttempt(json_decode($payment->creation_body, true), $payment)
            || $payment->merchant_fingerprint !== $this->fingerprint($settings['shop'], $settings['endpoint'])
        ) {
            throw new TranslatableException('api.order.payment_configuration', statusCode: 503);
        }

        return $settings['timeout'];
    }

    /** @return array{id: string, status: PaymentStatus, amount: string, currency: string, test: true, confirmation_url: ?string} */
    public function create(Payment $payment): array
    {
        $this->submissionTimeout($payment);
        $response = $this->request($this->settings(), payment: $payment);
        $data = $response->json();
        $snapshot = $this->snapshot($data);
        $status = $snapshot['status'];
        $confirmation = $snapshot['confirmation_url'];

        if (
            $status === null || $snapshot['test'] !== true || !$this->matchesAttempt($data, $payment)
            || ($status === PaymentStatus::PENDING
                && ($confirmation === null || data_get($data, 'confirmation.type') !== 'redirect'))
        ) {
            throw new TranslatableException('api.order.payment_invalid_response', statusCode: 502);
        }

        return [
            'id' => $snapshot['id'],
            'status' => $status,
            'amount' => $snapshot['amount'],
            'currency' => $snapshot['currency'],
            'test' => true,
            'confirmation_url' => $confirmation,
        ];
    }

    /**
     * @return PaymentSnapshot|null
     */
    public function getPayment(string $id, ?int $timeout = null): ?array
    {
        $settings = $this->settings();
        $response = $this->request($settings, readUrl: $settings['endpoint'] . '/' . rawurlencode($id), timeout: $timeout);

        if ($response->notFound()) {
            return null;
        }

        $data = $response->json();
        $snapshot = $this->snapshot($data);

        if ($snapshot['id'] !== $id) {
            throw new TranslatableException('api.order.payment_invalid_response', statusCode: 502);
        }

        $orderId = data_get($data, 'metadata.order_id');
        $paymentId = data_get($data, 'metadata.payment_id');
        $attemptId = data_get($data, 'metadata.attempt_id');

        return $snapshot + [
            'order_id' => is_string($orderId) ? $orderId : null,
            'payment_id' => is_string($paymentId) ? $paymentId : null,
            'attempt_id' => is_string($attemptId) ? $attemptId : null,
            'merchant_fingerprint' => $this->fingerprint($settings['shop'], $settings['endpoint']),
        ];
    }

    /**
     * @return array{items: list<array{id: string, order_id: mixed, payment_id: mixed, attempt_id: mixed}>, cursor: ?string}
     */
    public function listPayments(string $from, string $until, ?string $cursor, int $timeout): array
    {
        $settings = $this->settings();
        $query = ['created_at.gte' => $from, 'created_at.lt' => $until, 'limit' => 100];

        if ($cursor !== null) {
            $query['cursor'] = $cursor;
        }

        $response = $this->request(
            $settings,
            readUrl: $settings['endpoint'] . '?' . http_build_query($query, encoding_type: PHP_QUERY_RFC3986),
            timeout: $timeout,
        );
        $data = $response->json();
        $items = data_get($data, 'items');
        $next = data_get($data, 'next_cursor');

        if (
            data_get($data, 'type') !== 'list'
            || !is_array($items) || !array_is_list($items) || count($items) > 100
            || ($next !== null && (!is_string($next) || trim($next) === ''))
        ) {
            throw new TranslatableException('api.order.payment_invalid_response', statusCode: 502);
        }

        $matches = [];
        foreach ($items as $item) {
            $id = data_get($item, 'id');
            if (!is_string($id) || preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $id) !== 1) {
                throw new TranslatableException('api.order.payment_invalid_response', statusCode: 502);
            }

            $matches[] = [
                'id' => $id,
                'order_id' => data_get($item, 'metadata.order_id'),
                'payment_id' => data_get($item, 'metadata.payment_id'),
                'attempt_id' => data_get($item, 'metadata.attempt_id'),
            ];
        }

        return ['items' => $matches, 'cursor' => $next];
    }

    /**
     * A null status represents verified waiting_for_capture, which has no local status.
     *
     * @return array{id: string, status: ?PaymentStatus, amount: string, currency: string, test: bool, confirmation_url: ?string}
     */
    private function snapshot(mixed $data): array
    {
        $id = data_get($data, 'id');
        $statusValue = data_get($data, 'status');
        $status = is_string($statusValue) ? PaymentStatus::tryFrom($statusValue) : null;
        $amount = data_get($data, 'amount.value');
        $currency = data_get($data, 'amount.currency');
        $test = data_get($data, 'test');

        if (
            !is_string($id) || trim($id) === '' || strlen($id) > 255
            || ($status === null && $statusValue !== 'waiting_for_capture')
            || !is_string($amount) || !is_string($currency) || !is_bool($test)
            || ($status === PaymentStatus::SUCCEEDED && data_get($data, 'paid') !== true)
        ) {
            throw new TranslatableException('api.order.payment_invalid_response', statusCode: 502);
        }

        return [
            'id' => $id,
            'status' => $status,
            'amount' => $amount,
            'currency' => $currency,
            'test' => $test,
            'confirmation_url' => $this->httpsUrl(data_get($data, 'confirmation.confirmation_url')),
        ];
    }

    /** @param array{shop: string, secret: string, endpoint: string, timeout: int, connect_timeout: int} $settings */
    private function request(array $settings, ?Payment $payment = null, ?string $readUrl = null, ?int $timeout = null): Response
    {
        $context = [
            'operation' => $payment instanceof Payment ? 'create_payment' : (str_contains((string) $readUrl, '?') ? 'list_payments' : 'get_payment'),
            'payment_id' => $payment?->id,
        ];
        $totalTimeout = min($settings['timeout'], $timeout ?? $settings['timeout']);
        $request = Http::withBasicAuth($settings['shop'], $settings['secret'])
            ->acceptJson()
            ->withoutRedirecting()
            ->connectTimeout(min($settings['connect_timeout'], $totalTimeout))
            ->timeout($totalTimeout);

        try {
            $response = $payment instanceof Payment
                ? $request->withHeader('Idempotence-Key', $payment->idempotency_key)
                    ->withBody((string) $payment->creation_body, 'application/json')
                    ->post($settings['endpoint'])
                : $request->get((string) $readUrl);
        } catch (ConnectionException $exception) {
            preg_match('/\bcURL error (\d{1,3})\b/i', $exception->getMessage(), $matches);
            Log::warning('YooKassa transport failure.', $context + [
                'transport_error' => 'connection',
                'curl_code' => isset($matches[1]) ? (int) $matches[1] : null,
            ]);

            throw new TranslatableException('api.order.payment_provider_unavailable', statusCode: 503);
        }

        if (!$response->successful() && !(!$payment instanceof Payment && $response->notFound())) {
            $providerCode = $response->json('code');
            Log::warning('YooKassa HTTP failure.', $context + [
                'http_status' => $response->status(),
                'provider_code' => match ($providerCode) {
                    'invalid_request', 'invalid_credentials', 'forbidden', 'not_found',
                    'too_many_requests', 'internal_server_error' => $providerCode,
                    default => null,
                },
            ]);

            throw $response->clientError() && $response->status() !== 429
                ? new TranslatableException('api.order.payment_provider_rejected', statusCode: 502)
                : new TranslatableException('api.order.payment_provider_unavailable', statusCode: 503);
        }

        return $response;
    }

    /** @return array{shop: string, secret: string, endpoint: string, return_url: string, timeout: int, connect_timeout: int} */
    private function settings(): array
    {
        $shop = config('yookassa.shop_id');
        $secret = config('yookassa.secret_key');
        $base = $this->httpsUrl(config('yookassa.api_base_url'));
        $public = $this->httpsUrl(config('yookassa.public_base_url'));
        $return = $this->httpsUrl(config('yookassa.return_url'));
        $timeout = filter_var(config('yookassa.timeout'), FILTER_VALIDATE_INT);
        $connect = filter_var(config('yookassa.connect_timeout'), FILTER_VALIDATE_INT);

        if (
            !TestPaymentEnvironment::allowsTestPayments() || config('yookassa.mode') !== 'test'
            || (!is_string($shop) && !is_int($shop))
            || !ctype_digit((string) $shop)
            || !is_string($secret) || preg_match('/^test_[a-zA-Z0-9_-]+$/D', $secret) !== 1
            || $base === null || rtrim($base, '/') !== config('yookassa.official_api_base_url')
            || $public === null || $return === null
            || $this->origin($public) !== $this->origin($return)
            || $timeout === false || $connect === false || $connect < 1 || $timeout < $connect || $timeout > 300
        ) {
            throw new TranslatableException('api.order.payment_configuration', statusCode: 503);
        }

        return [
            'shop' => (string) $shop,
            'secret' => $secret,
            'endpoint' => rtrim($base, '/') . '/v3/payments',
            'return_url' => $return,
            'timeout' => $timeout,
            'connect_timeout' => $connect,
        ];
    }

    private function matchesAttempt(mixed $data, Payment $payment): bool
    {
        return data_get($data, 'metadata.attempt_id') === $payment->idempotency_key
            && data_get($data, 'metadata.payment_id') === (string) $payment->id
            && data_get($data, 'metadata.order_id') === (string) $payment->order_id;
    }

    private function fingerprint(string $shop, string $endpoint): string
    {
        return hash('sha256', $shop . '|' . $endpoint);
    }

    private function httpsUrl(mixed $value): ?string
    {
        return is_string($value) && filter_var($value, FILTER_VALIDATE_URL) !== false
            && parse_url($value, PHP_URL_SCHEME) === 'https'
            && parse_url($value, PHP_URL_USER) === null
            && parse_url($value, PHP_URL_PASS) === null
            ? $value
            : null;
    }

    private function origin(string $url): string
    {
        return strtolower((string) parse_url($url, PHP_URL_HOST)) . ':' . (parse_url($url, PHP_URL_PORT) ?? 443);
    }
}
