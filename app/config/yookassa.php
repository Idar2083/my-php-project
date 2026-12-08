<?php

declare(strict_types=1);

$officialApiBaseUrl = 'https://api.yookassa.ru';

return [
    'webhook_requests_per_minute' => 120,
    'mode' => env('YOOKASSA_MODE', 'disabled'),
    'demo_test_checkout' => env('YOOKASSA_DEMO_TEST_CHECKOUT', false),
    'demo_test_user_ids' => env('YOOKASSA_DEMO_TEST_USER_IDS', ''),
    'shop_id' => env('YOOKASSA_SHOP_ID', ''),
    'secret_key' => env('YOOKASSA_SECRET_KEY', ''),
    'isolated_test_environment' => env('YOOKASSA_ISOLATED_TEST_ENVIRONMENT', false),
    'test_database_marker' => env('YOOKASSA_TEST_DATABASE_MARKER'),
    'official_api_base_url' => $officialApiBaseUrl,
    'api_base_url' => env('YOOKASSA_API_BASE_URL', $officialApiBaseUrl),
    'timeout' => env('YOOKASSA_TIMEOUT', 35),
    'connect_timeout' => env('YOOKASSA_CONNECT_TIMEOUT', 5),
    'public_base_url' => env('YOOKASSA_PUBLIC_BASE_URL', ''),
    'return_url' => env('YOOKASSA_RETURN_URL', ''),
];
