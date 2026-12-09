<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Presentation\Requests;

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
        return [
            'name' => ['sometimes', 'string', 'max:255'],
            'price' => ['sometimes', 'numeric', 'min:0', 'max:' . Product::MAX_PRICE, 'regex:/^\d+(?:\.\d{1,2})?$/D'],
            'category' => ['sometimes', 'string', 'max:255', new SupportedProductCategory()],
            'description' => ['nullable', 'string', 'max:1000'],
            'weight' => ['sometimes', 'nullable', 'numeric'],
            'weight_g' => ['sometimes', 'nullable', 'integer'],
            'volume_ml' => ['sometimes', 'nullable', 'integer'],
            'image' => ['sometimes', 'nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'extensions:jpg,jpeg,png,webp', 'max:5120'],
        ];
    }
}
