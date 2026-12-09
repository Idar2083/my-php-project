<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('orders', static function (Blueprint $table): void {
            $table->char('currency', 3)->default('RUB');
        });

        Schema::create('payments', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->index('order_id');
            $table->string('provider_payment_id')->nullable()->unique();
            $table->decimal('amount', 10, 2);
            $table->char('currency', 3);
            $table->string('status');
            $table->boolean('test');
            $table->uuid('idempotency_key')->unique();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamp('next_sync_at')->nullable();
            $table->timestamps();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE payments
                ADD CONSTRAINT payments_positive_amount CHECK (amount > 0),
                ADD CONSTRAINT payments_valid_status CHECK (status IN ('pending', 'succeeded', 'canceled')),
                ADD CONSTRAINT payments_terminal_provider_id CHECK (
                    status = 'pending' OR provider_payment_id IS NOT NULL
                )
            SQL);

        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX payments_one_active_or_succeeded_per_order
                ON payments (order_id) WHERE status IN ('pending', 'succeeded')
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');

        Schema::table('orders', static function (Blueprint $table): void {
            $table->dropColumn('currency');
        });
    }
};
