<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Infrastructure\Console;

use App\Modules\Catalog\Infrastructure\Search\CatalogMaintenance;
use Illuminate\Console\Command;

final class SearchReindex extends Command
{
    protected $signature = 'catalog:search-reindex {--recover} {--rollback}';

    protected $description = 'Finalize pending catalog maintenance or rebuild the catalog generation';

    public function handle(CatalogMaintenance $maintenance): int
    {
        $maintenance->run(true, (bool) $this->option('recover'), (bool) $this->option('rollback'));

        return self::SUCCESS;
    }
}
