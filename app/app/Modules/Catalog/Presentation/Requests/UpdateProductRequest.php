<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Presentation\Requests;

use App\Modules\Catalog\Domain\Enums\ProductCategory;
use App\Modules\Catalog\Domain\Models\Product;
use App\Modules\Catalog\Presentation\Rules\SupportedProductCategory;
use Illuminate\Foundation\Http\FormRequest;

class UpdateProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $category = ProductCategory::fromLabel((string) $this->input('category'));
        if (!$category instanceof \App\Modules\Catalog\Domain\Enums\ProductCategory && $this->route('id') !== null) {
            $category = ProductCategory::fromLabel((string) Product::query()->whereKey($this->route('id'))->value('category'));
        }
        $isDrink = $category === ProductCategory::DRINK;

        $weightGramsRules = ['sometimes', 'integer', 'min:1', 'max:2147483647', 'prohibits:weight'];
        $volumeRules = ['sometimes', 'nullable', 'integer', 'min:1', 'max:2147483647'];
        $weightRules = ['sometimes', 'numeric', 'min:0.001', 'max:99.999', 'decimal:0,3', 'prohibits:weight_g'];
        if ($isDrink) {
            $weightGramsRules[] = 'prohibited';
            $weightRules[] = 'nullable';
        } else {
            $volumeRules[] = 'prohibited';
        }

        return [
            'name' => ['sometimes', 'string', 'max:255'],
            'price' => ['sometimes', 'numeric', 'min:0', 'max:' . Product::MAX_PRICE, 'regex:/^\d+(?:\.\d{1,2})?$/D'],
            'category' => ['sometimes', 'string', 'max:255', new SupportedProductCategory()],
            'description' => ['nullable', 'string', 'max:1000'],
            'weight' => $weightRules,
            'weight_g' => $weightGramsRules,
            'volume_ml' => $volumeRules,
            'image' => ['sometimes', 'nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'extensions:jpg,jpeg,png,webp', 'max:5120'],
        ];
    }
}
