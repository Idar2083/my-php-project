<?php

declare(strict_types=1);

namespace App\Modules\Order\Domain;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class TestPaymentEnvironment
{
    public static function allowsTestPayments(): bool
    {
        if (app()->environment('testing')) {
            return true;
        }

        if (!app()->environment('local') || config('yookassa.isolated_test_environment') !== true) {
            return false;
        }

        $marker = config('yookassa.test_database_marker');
        if (!is_string($marker) || !Str::isUuid($marker)) {
            return false;
        }

        try {
            $connection = DB::connection();
            if ($connection->getDriverName() !== 'pgsql' || $connection->getRawReadPdo() !== null) {
                return false;
            }

            $actualMarker = $connection->scalar(<<<'SQL'
                SELECT pg_catalog.shobj_description(oid, 'pg_database')
                FROM pg_catalog.pg_database
                WHERE datname = pg_catalog.current_database()
                SQL, useReadPdo: false);

            return $actualMarker === 'pizza-yookassa-test:' . $marker;
        } catch (\PDOException|\InvalidArgumentException) {
            return false;
        }
    }
}
