<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->decimal('weight', total: 5, places: 3)->nullable()->change();
            $table->unsignedInteger('weight_g')->nullable();
            $table->unsignedInteger('volume_ml')->nullable();
            $table->string('image_path')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('products')->whereNull('weight')->orWhereNotNull('weight_g')->orWhereNotNull('volume_ml')->orWhereNotNull('image_path')->exists()) {
            throw new RuntimeException('Cannot roll back catalog media and measurements while new product data exists.');
        }

        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn(['weight_g', 'volume_ml', 'image_path']);
            $table->decimal('weight', total: 5, places: 3)->nullable(false)->change();
        });
    }
};
