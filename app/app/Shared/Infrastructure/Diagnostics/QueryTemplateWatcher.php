<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Diagnostics;

use Illuminate\Database\Events\QueryExecuted;
use Laravel\Telescope\Watchers\QueryWatcher;

final class QueryTemplateWatcher extends QueryWatcher
{
    /** @param QueryExecuted $event */
    #[\Override]
    public function replaceBindings($event): string
    {
        return $event->sql;
    }
}
