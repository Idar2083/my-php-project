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
            $table->string('sync_stop_reason')->nullable();
            $table->string('sync_stop_error')->nullable();
        });

        DB::statement(<<<'SQL'
            CREATE INDEX payments_unsubmitted_for_sync ON payments (id)
            WHERE status = 'pending' AND test AND sync_stopped_at IS NULL AND first_submitted_at IS NULL
            SQL);
    }

    public function down(): void
    {
        DB::statement('DROP INDEX payments_unsubmitted_for_sync');

        Schema::table('payments', static function (Blueprint $table): void {
            $table->dropColumn(['sync_stop_reason', 'sync_stop_error']);
        });
    }
};
