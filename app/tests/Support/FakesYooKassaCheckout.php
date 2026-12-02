<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

trait FakesYooKassaCheckout
{
    private function fakeYooKassaCheckout(): void
    {
        config([
            'yookassa.mode' => 'test',
            'yookassa.shop_id' => '12345',
            'yookassa.secret_key' => 'test_fixture_secret',
            'yookassa.public_base_url' => 'https://pizza.example',
            'yookassa.return_url' => 'https://pizza.example/orders',
        ]);

        $this->withHeader('Idempotency-Key', (string) Str::uuid());
        Http::preventStrayRequests();
        Http::fake([
            'https://api.yookassa.ru/v3/payments' => static fn (Request $request) => Http::response([
                'id' => (string) Str::uuid(),
                'status' => 'pending',
                'paid' => false,
                'test' => true,
                'amount' => $request->data()['amount'],
                'metadata' => $request->data()['metadata'],
                'confirmation' => ['type' => 'redirect', 'confirmation_url' => 'https://yoomoney.ru/confirm'],
            ]),
        ]);
    }
}
