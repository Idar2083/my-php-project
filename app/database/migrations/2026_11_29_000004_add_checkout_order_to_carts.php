<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('carts', static function (Blueprint $table): void {
            $table->foreignId('checkout_order_id')->nullable()->unique()->constrained('orders')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('carts', static function (Blueprint $table): void {
            $table->dropConstrainedForeignId('checkout_order_id');
        });
    }
};
