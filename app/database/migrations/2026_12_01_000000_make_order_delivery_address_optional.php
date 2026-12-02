<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    private const array FIELDS = ['region', 'city', 'street', 'house', 'postal_code'];

    public function up(): void
    {
        Schema::table('orders', static function (Blueprint $table): void {
            foreach (self::FIELDS as $field) {
                $table->string($field)->nullable()->change();
            }
        });
    }

    public function down(): void
    {
        $missing = DB::table('orders')->where(static function ($query): void {
            foreach (self::FIELDS as $field) {
                $query->orWhereNull($field);
            }
        })->exists();

        if ($missing) {
            throw new \RuntimeException('Cannot restore mandatory delivery addresses while addressless orders exist.');
        }

        Schema::table('orders', static function (Blueprint $table): void {
            foreach (self::FIELDS as $field) {
                $table->string($field)->nullable(false)->change();
            }
        });
    }
};
