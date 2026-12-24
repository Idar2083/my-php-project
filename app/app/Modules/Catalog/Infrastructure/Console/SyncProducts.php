<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Infrastructure\Console;

use App\Modules\Catalog\Infrastructure\Search\ProductSync;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class SyncProducts extends Command
{
    protected $signature = 'catalog:sync-products {--once}';

    protected $description = 'Process pending product search revisions';

    public function handle(ProductSync $sync): int
    {
        if (DB::scalar('SELECT current_user') !== 'pizza_catalog_worker') {
            $this->error('Expected a dedicated catalog worker database connection.');

            return self::FAILURE;
        }

        $stopping = false;
        if (!$this->option('once')) {
            $this->trap([SIGTERM, SIGINT, SIGQUIT], static function () use (&$stopping): void {
                $stopping = true;
            });
        }
        do {
            for ($count = 0; !$stopping && $count < 50 && $sync->processOne(); ++$count) {
            }
            if ($this->option('once')) {
                return self::SUCCESS;
            }
            if (!$stopping && $count < 50) {
                sleep(1);
            }
        } while (!$stopping);

        return self::SUCCESS;
    }
}
