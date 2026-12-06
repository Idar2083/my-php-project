<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('carts', static function (Blueprint $table): void {
            $table->boolean('checkout_modified')->default(false);
        });
        Schema::table('payments', static function (Blueprint $table): void {
            $table->string('absence_confirmation', 80)->nullable();
        });
        DB::statement(<<<'SQL'
            ALTER TABLE payments DROP CONSTRAINT payments_terminal_provider_id,
            ADD CONSTRAINT payments_terminal_provider_id CHECK (
                (absence_confirmation IS NULL AND (status = 'pending' OR provider_payment_id IS NOT NULL))
                OR (absence_confirmation IS NOT NULL AND test AND status = 'canceled' AND provider_payment_id IS NULL)
            )
            SQL);
    }

    public function down(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE payments DROP CONSTRAINT payments_terminal_provider_id,
            ADD CONSTRAINT payments_terminal_provider_id CHECK (status = 'pending' OR provider_payment_id IS NOT NULL)
            SQL);
        Schema::table('payments', static function (Blueprint $table): void {
            $table->dropColumn('absence_confirmation');
        });
        Schema::table('carts', static function (Blueprint $table): void {
            $table->dropColumn('checkout_modified');
        });
    }
};
