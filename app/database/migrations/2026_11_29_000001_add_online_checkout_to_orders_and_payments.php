<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('orders', static function (Blueprint $table): void {
            $table->boolean('requires_online_payment')->default(false);
            $table->uuid('checkout_key')->nullable();
            $table->unique(['user_id', 'checkout_key']);
        });

        Schema::table('payments', static function (Blueprint $table): void {
            $table->foreignId('replaces_payment_id')->nullable()->unique()->constrained('payments');
            $table->text('creation_body')->nullable();
            $table->string('merchant_fingerprint', 64)->nullable();
            $table->text('confirmation_url')->nullable();
            $table->timestamp('first_submitted_at')->nullable();
            $table->timestamp('submission_locked_until')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payments', static function (Blueprint $table): void {
            $table->dropForeign(['replaces_payment_id']);
            $table->dropUnique(['replaces_payment_id']);
            $table->dropColumn(['replaces_payment_id', 'creation_body', 'merchant_fingerprint', 'confirmation_url', 'first_submitted_at', 'submission_locked_until']);
        });

        Schema::table('orders', static function (Blueprint $table): void {
            $table->dropUnique(['user_id', 'checkout_key']);
            $table->dropColumn(['requires_online_payment', 'checkout_key']);
        });
    }
};
