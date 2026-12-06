<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Presentation\Requests;

use App\Modules\Catalog\Domain\Enums\ProductCategory;
use App\Modules\Catalog\Domain\Models\Product;
use App\Modules\Catalog\Presentation\Rules\SupportedProductCategory;
use Illuminate\Foundation\Http\FormRequest;

class StoreProductRequest extends FormRequest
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
        return [
            'name' => ['required', 'string', 'max:255'],
            'price' => ['required', 'numeric', 'min:0', 'max:' . Product::MAX_PRICE, 'regex:/^\d+(?:\.\d{1,2})?$/D'],
            'category' => ['required', 'string', 'max:255', new SupportedProductCategory()],
            'description' => ['nullable', 'string', 'max:1000'],
            ...self::measurementRules($this->input('category')),
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'extensions:jpg,jpeg,png,webp', 'max:5120'],
        ];
    }

    /** @return array<string, list<string>> */
    public static function measurementRules(mixed $category): array
    {
        $isDrink = ProductCategory::fromLabel(is_string($category) ? $category : '') === ProductCategory::DRINK;

        $weightRules = $isDrink
            ? ['nullable', 'numeric', 'min:0.001', 'max:99.999', 'decimal:0,3']
            : ['nullable', 'numeric', 'min:0.001', 'max:99.999', 'decimal:0,3', 'prohibits:weight_g'];
        $weightGramsRules = $isDrink
            ? ['prohibited']
            : ['nullable', 'required_without:weight', 'integer', 'min:1', 'max:2147483647', 'prohibits:weight'];
        $volumeRules = $isDrink
            ? ['nullable', 'required_without:weight', 'integer', 'min:1', 'max:2147483647']
            : ['prohibited', 'nullable', 'integer', 'min:1', 'max:2147483647'];

        return [
            'weight' => $weightRules,
            'weight_g' => $weightGramsRules,
            'volume_ml' => $volumeRules,
        ];
    }
}
