<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Infrastructure\Console;

use App\Modules\Catalog\Infrastructure\Search\CatalogMaintenance;
use App\Modules\Catalog\Infrastructure\Search\CatalogProjection;
use App\Modules\Catalog\Infrastructure\Search\ProductSync;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class SearchReconcile extends Command
{
    protected $signature = 'catalog:search-reconcile {--recover} {--dispatch}';

    protected $description = 'Finalize pending catalog maintenance or reconcile the active catalog generation';

    public function handle(CatalogMaintenance $maintenance): int
    {
        // The scheduler has runtime credentials only. Never give it maintenance access.
        if ($this->option('dispatch')) {
            DB::statement('NOTIFY catalog_reconcile');
            logger()->info('Catalog reconciliation requested.');

            return self::SUCCESS;
        }

        try {
            $stats = DB::scalar('SELECT current_user') === 'pizza_catalog_worker'
                ? app(ProductSync::class)->reconcile(app(CatalogProjection::class))
                : $maintenance->run(false, (bool) $this->option('recover'));
        } catch (\Throwable $error) {
            logger()->error('Catalog reconciliation failed.', ['error' => $error::class, 'code' => $error->getCode()]);

            throw $error;
        }

        logger()->info('Catalog reconciliation completed.', (array) $stats);
        $this->info(sprintf('Catalog reconciliation completed: checked=%d restored=%d deleted=%d', $stats->checked, $stats->restored, $stats->deleted));

        return self::SUCCESS;
    }
}
