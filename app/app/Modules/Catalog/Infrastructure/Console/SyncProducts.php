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

        $session = DB::connection()->getPdo();
        $session->exec('LISTEN catalog_reconcile');
        $retryAt = null;
        $stopping = false;
        if (!$this->option('once')) {
            $this->trap([SIGTERM, SIGINT, SIGQUIT], static function () use (&$stopping): void {
                $stopping = true;
            });
        }
        do {
            for ($count = 0; !$stopping && $count < 50 && $sync->processOne(); ++$count) {
            }
            $requested = false;
            while (($session->pgsqlGetNotify(\PDO::FETCH_ASSOC)['message'] ?? null) === 'catalog_reconcile') {
                $requested = true;
            }
            if (!$stopping && ($requested || ($retryAt !== null && time() >= $retryAt))) {
                try {
                    $this->call('catalog:search-reconcile');
                    $retryAt = null;
                } catch (\Throwable) {
                    // Retry once after ES's deletion retention window, without blocking events.
                    $retryAt = $requested ? time() + 90 : null;
                    if ($this->option('once')) {
                        return self::FAILURE;
                    }
                    $this->error($retryAt === null ? 'Reconciliation deferred until next schedule.' : 'Reconciliation retry in 90 seconds.');
                }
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
