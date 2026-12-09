<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Modules\Catalog\Domain\Enums\ProductCategory;
use App\Modules\Catalog\Domain\Models\Product;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class CatalogSeeder extends Seeder
{
    /** @var list<array{name: string, category: string, description: string, price: int, weight_g: ?int, volume_ml: ?int, image_path: null}> */
    private const PRODUCTS = [
        ['name' => 'Пепперони', 'category' => 'pizza', 'description' => 'Пицца из меню Pizza & Drinks.', 'price' => 599, 'weight_g' => 500, 'volume_ml' => null, 'image_path' => null],
        ['name' => 'Четыре сыра', 'category' => 'pizza', 'description' => 'Пицца из меню Pizza & Drinks.', 'price' => 649, 'weight_g' => 500, 'volume_ml' => null, 'image_path' => null],
        ['name' => 'Маргарита', 'category' => 'pizza', 'description' => 'Пицца из меню Pizza & Drinks.', 'price' => 549, 'weight_g' => 480, 'volume_ml' => null, 'image_path' => null],
        ['name' => 'Гавайская', 'category' => 'pizza', 'description' => 'Пицца из меню Pizza & Drinks.', 'price' => 599, 'weight_g' => 500, 'volume_ml' => null, 'image_path' => null],
        ['name' => 'Картофель фри', 'category' => 'snack', 'description' => 'Закуска из меню Pizza & Drinks.', 'price' => 199, 'weight_g' => 150, 'volume_ml' => null, 'image_path' => null],
        ['name' => 'Куриные наггетсы', 'category' => 'snack', 'description' => 'Закуска из меню Pizza & Drinks.', 'price' => 249, 'weight_g' => 150, 'volume_ml' => null, 'image_path' => null],
        ['name' => 'Луковые кольца', 'category' => 'snack', 'description' => 'Закуска из меню Pizza & Drinks.', 'price' => 199, 'weight_g' => 150, 'volume_ml' => null, 'image_path' => null],
        ['name' => 'Сырные палочки', 'category' => 'snack', 'description' => 'Закуска из меню Pizza & Drinks.', 'price' => 279, 'weight_g' => 150, 'volume_ml' => null, 'image_path' => null],
        ['name' => 'Добрый Кола', 'category' => 'drink', 'description' => 'Напиток из меню Pizza & Drinks.', 'price' => 149, 'weight_g' => null, 'volume_ml' => 500, 'image_path' => null],
        ['name' => 'Добрый Апельсин', 'category' => 'drink', 'description' => 'Напиток из меню Pizza & Drinks.', 'price' => 149, 'weight_g' => null, 'volume_ml' => 500, 'image_path' => null],
        ['name' => 'Черноголовка Байкал', 'category' => 'drink', 'description' => 'Напиток из меню Pizza & Drinks.', 'price' => 149, 'weight_g' => null, 'volume_ml' => 500, 'image_path' => null],
        ['name' => 'Добрый Яблоко', 'category' => 'drink', 'description' => 'Напиток из меню Pizza & Drinks.', 'price' => 199, 'weight_g' => null, 'volume_ml' => 1_000, 'image_path' => null],
        ['name' => 'Чизкейк', 'category' => 'dessert', 'description' => 'Десерт из меню Pizza & Drinks.', 'price' => 249, 'weight_g' => 120, 'volume_ml' => null, 'image_path' => null],
        ['name' => 'Шоколадный брауни', 'category' => 'dessert', 'description' => 'Десерт из меню Pizza & Drinks.', 'price' => 249, 'weight_g' => 120, 'volume_ml' => null, 'image_path' => null],
    ];

    public function run(): void
    {
        if (!app()->environment(['local', 'testing'])) {
            throw new \RuntimeException('The catalog seeder is restricted to local and testing environments.');
        }

        DB::transaction(function (): void {
            $existingProducts = Product::query()->get()->keyBy(
                fn (Product $product): string => $this->normalizedName($product->name),
            );

            foreach (self::PRODUCTS as $attributes) {
                $normalizedName = $this->normalizedName($attributes['name']);
                $existingProduct = $existingProducts->get($normalizedName);

                if ($existingProduct !== null) {
                    if (
                        ProductCategory::fromLabel($existingProduct->category) !== ProductCategory::fromLabel($attributes['category'])
                        || (int) $existingProduct->getRawOriginal('price') !== $attributes['price'] * 100
                        || $existingProduct->weight_g !== $attributes['weight_g']
                        || $existingProduct->volume_ml !== $attributes['volume_ml']
                    ) {
                        throw new \RuntimeException(sprintf(
                            'Existing product "%s" conflicts with the approved starter catalog; no records were changed.',
                            $attributes['name'],
                        ));
                    }

                    continue;
                }

                $existingProducts->put($normalizedName, Product::query()->create($attributes));
            }
        });
    }

    private function normalizedName(string $name): string
    {
        return mb_strtolower(preg_replace('/\s+/u', ' ', trim($name)) ?? trim($name), 'UTF-8');
    }
}
