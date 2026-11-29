<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schedule;

Schedule::command('reports:generate-daily')
    ->dailyAt('02:00')
    ->withoutOverlapping();

Schedule::command('payments:sync')
    ->everyMinute()
    ->when(static fn (): bool => config('yookassa.mode') === 'test')
    ->onOneServer()
    ->withoutOverlapping(2);
