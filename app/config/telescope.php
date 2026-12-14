<?php

declare(strict_types=1);

use App\Shared\Infrastructure\Diagnostics\QueryTemplateWatcher;
use Laravel\Telescope\Watchers\CacheWatcher;
use Laravel\Telescope\Watchers\ExceptionWatcher;
use Laravel\Telescope\Watchers\RequestWatcher;

return [
    'enabled' => env('TELESCOPE_ENABLED', false),
    'path' => 'telescope',
    'driver' => 'database',
    'storage' => [
        'database' => [
            'connection' => 'pgsql',
            'chunk' => 1_000,
        ],
    ],
    'middleware' => ['web', 'auth.api', 'admin'],
    'only_paths' => ['api/products'],
    'watchers' => [
        RequestWatcher::class => true,
        QueryTemplateWatcher::class => ['slow' => 100],
        ExceptionWatcher::class => true,
        CacheWatcher::class => ['hidden' => ['*']],
    ],
];
