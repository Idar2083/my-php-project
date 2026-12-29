<?php

declare(strict_types=1);

namespace Tests\Feature\Catalog;

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

final class CatalogScheduleTest extends TestCase
{
    public function test_reconciliation_is_scheduled_once_every_fifteen_minutes(): void
    {
        self::assertSame(0, Artisan::call('schedule:list', ['--json' => true]));
        $events = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $event = collect($events)->sole(static fn (array $event): bool => str_contains($event['command'], 'catalog:search-reconcile --dispatch'));
        self::assertSame('*/15 * * * *', $event['expression']);
        self::assertTrue($event['on_one_server']);
    }
}
