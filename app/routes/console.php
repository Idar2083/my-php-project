<?php

declare(strict_types=1);

use App\Providers\TelescopeServiceProvider;
use Illuminate\Support\Facades\Schedule;

Schedule::command('reports:generate-daily')
    ->dailyAt('02:00')
    ->withoutOverlapping();

Schedule::command('payments:sync')
    ->everyMinute()
    ->when(static fn (): bool => config('yookassa.mode') === 'test')
    ->onOneServer()
    ->withoutOverlapping(2);

Schedule::command('catalog:search-reconcile --dispatch')
    ->everyFifteenMinutes()
    ->onOneServer()
    ->withoutOverlapping(15);

if (app()->providerIsLoaded(TelescopeServiceProvider::class)) {
    Schedule::command('telescope:prune --hours=24')
        ->everyMinute()
        ->withoutOverlapping(5);
}
