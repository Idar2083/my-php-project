<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class () extends Migration {
    public function up(): void
    {
        $sql = file_get_contents(database_path('postgresql/catalog-search-state.sql'));
        if ($sql === false) {
            throw new RuntimeException('Missing catalog search schema.');
        }

        DB::unprepared($sql);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER catalog_product_changed ON public.products; DROP TABLE public.catalog_search_state');
    }
};
