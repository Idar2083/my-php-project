<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Infrastructure\Console;

use App\Modules\Catalog\Infrastructure\Search\CatalogMaintenance;
use Illuminate\Console\Command;

final class SearchReconcile extends Command
{
    protected $signature = 'catalog:search-reconcile {--recover}';

    protected $description = 'Finalize pending catalog maintenance or reconcile the active catalog generation';

    public function handle(CatalogMaintenance $maintenance): int
    {
        $maintenance->run(false, (bool) $this->option('recover'));

        return self::SUCCESS;
    }
}
