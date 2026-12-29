<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class () extends Migration {
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE public.catalog_search_control (
                id integer PRIMARY KEY CHECK (id = 1),
                paused boolean NOT NULL DEFAULT true,
                phase text NOT NULL DEFAULT 'initialize',
                alias_name text,
                active text,
                active_uuid text,
                generation text,
                target text,
                target_uuid text,
                operation text,
                previous_index text,
                previous_uuid text,
                cursor_id bigint
            );
            INSERT INTO public.catalog_search_control (id) VALUES (1);
            GRANT SELECT ON public.catalog_search_control TO pizza_catalog_worker;
            SQL);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE public.catalog_search_control');
    }
};
