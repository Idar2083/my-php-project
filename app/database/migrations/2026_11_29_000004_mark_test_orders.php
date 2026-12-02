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
            $table->boolean('test_order')->default(false);
        });

        DB::table('orders')
            ->whereIn('id', DB::table('payments')->where('test', true)->select('order_id'))
            ->update(['test_order' => true]);
    }

    public function down(): void
    {
        Schema::table('orders', static function (Blueprint $table): void {
            $table->dropColumn('test_order');
        });
    }
};
