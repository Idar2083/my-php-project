<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('payments', static function (Blueprint $table): void {
            $table->timestamp('sync_stopped_at')->nullable();
            $table->timestamp('sync_queued_at')->nullable();
        });

        DB::statement(<<<'SQL'
            CREATE INDEX payments_due_for_sync ON payments (next_sync_at ASC NULLS FIRST, id)
            WHERE status = 'pending' AND sync_stopped_at IS NULL AND first_submitted_at IS NOT NULL
            SQL);
    }

    public function down(): void
    {
        DB::statement('DROP INDEX payments_due_for_sync');

        Schema::table('payments', static function (Blueprint $table): void {
            $table->dropColumn(['sync_stopped_at', 'sync_queued_at']);
        });
    }
};
