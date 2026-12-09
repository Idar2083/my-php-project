<?php

declare(strict_types=1);

namespace App\Modules\Order\Domain;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class TestPaymentEnvironment
{
    public static function usesDemoCheckout(): bool
    {
        if (!self::demoCheckoutRequested()) {
            return false;
        }

        $appUrl = rtrim((string) config('app.url'), '/');
        $parts = parse_url($appUrl);

        return is_array($parts) && filter_var($appUrl, FILTER_VALIDATE_URL) !== false
            && ($parts['scheme'] ?? null) === 'https'
            && !isset($parts['user']) && !isset($parts['pass'])
            && !isset($parts['path']) && !isset($parts['query']) && !isset($parts['fragment'])
            && $appUrl === rtrim((string) config('yookassa.public_base_url'), '/');
    }

    public static function allowsSubmissionFor(int $userId): bool
    {
        if (self::usesDemoCheckout()) {
            $ids = array_map(trim(...), explode(',', (string) config('yookassa.demo_test_user_ids')));

            return in_array((string) $userId, $ids, true);
        }

        return self::allowsIsolatedTestPayments();
    }

    public static function allowsManualCheckoutFor(int $userId): bool
    {
        return config('yookassa.mode') === 'disabled'
            || (self::demoCheckoutRequested() && !self::allowsSubmissionFor($userId));
    }

    public static function allowsReconciliation(): bool
    {
        return self::usesDemoCheckout() || self::allowsIsolatedTestPayments();
    }

    public static function allowsIsolatedTestPayments(): bool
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

    private static function demoCheckoutRequested(): bool
    {
        return app()->environment('production') && config('app.debug') === false
            && config('yookassa.demo_test_checkout') === true && config('yookassa.mode') === 'test';
    }
}
