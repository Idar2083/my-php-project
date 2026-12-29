<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class () extends Migration {
    public function up(): void
    {
        $connection = DB::connection();

        if ($connection->getDriverName() === 'pgsql' && $connection->getConfig('username') === 'pizza_migrator') {
            $sql = file_get_contents(database_path('postgresql/table-access.sql'));

            if ($sql === false) {
                throw new RuntimeException('Missing PostgreSQL access policy.');
            }

            $connection->unprepared($sql);
        }
    }

    public function down(): void
    {
        // Earlier migrations still need their runtime ACLs until their tables are removed.
    }
};
