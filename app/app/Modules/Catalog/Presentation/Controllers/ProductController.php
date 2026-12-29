<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Presentation\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Catalog\Application\Contracts\ProductSearch;
use App\Modules\Catalog\Application\Services\ProductService;
use App\Modules\Catalog\Domain\Models\Product;
use App\Modules\Catalog\Infrastructure\Storage\ProductImageStorage;
use App\Modules\Catalog\Presentation\Requests\StoreProductRequest;
use App\Modules\Catalog\Presentation\Requests\UpdateProductRequest;
use App\Modules\Catalog\Presentation\Resources\ProductResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

class ProductController extends Controller
{
    public function __construct(
        private ProductService $productService,
        private ProductImageStorage $productImageStorage,
    ) {
    }

    public function index(Request $request): AnonymousResourceCollection
    {
        $searchRules = ['nullable', 'string', 'between:2,100', 'regex:/^\s*(?:\S+\s+){0,7}\S+\s*$/uD'];
        $request->validate([
            'search' => $searchRules,
            'q' => $searchRules,
            'page' => ['sometimes', 'integer', 'between:1,333'],
            'category' => ['sometimes', 'string', 'in:pizza,drink,snack,dessert'],
            'sort' => ['sometimes', 'string', 'in:default,price-asc,price-desc'],
        ]);

        $query = (string) $request->string($request->has('search') ? 'search' : 'q')->trim();
        $page = $request->integer('page', 1);
        $category = (string) $request->string('category');
        $sort = (string) $request->string('sort', 'default');

        return ProductResource::collection($query === ''
            ? $this->productService->paginate(page: $page, category: $category, sort: $sort)
            : app(ProductSearch::class)->search($query, $category, $sort, $page));
    }

    public function store(StoreProductRequest $request): Response
    {
        $validate = $request->validated();
        $image = $request->file('image');
        unset($validate['image']);
        $imagePath = $image === null ? null : $this->productImageStorage->store($image);

        try {
            $product = DB::transaction(static function () use ($validate, $imagePath): Product {
                if ($imagePath !== null) {
                    $validate['image_path'] = $imagePath;
                }

                return Product::create($validate);
            });
        } catch (\Throwable $exception) {
            if ($imagePath !== null) {
                $this->deleteImageOrLog($imagePath, null);
            }

            throw $exception;
        }

        return (new ProductResource($product))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function show(string $id): ProductResource
    {
        $product = Product::findOrFail($id);

        return new ProductResource($product);
    }

    public function update(UpdateProductRequest $request, string $id): ProductResource
    {
        $validate = $request->validated();
        $image = $request->file('image');
        unset($validate['image']);
        $imagePath = $image === null ? null : $this->productImageStorage->store($image);

        try {
            [$product, $oldImagePath] = DB::transaction(static function () use ($id, $validate, $imagePath): array {
                $product = Product::query()->lockForUpdate()->findOrFail($id);
                $oldImagePath = $imagePath === null ? null : $product->image_path;

                if ($imagePath !== null) {
                    $validate['image_path'] = $imagePath;
                }

                $dimensions = $validate + $product->only(['category', 'weight', 'weight_g', 'volume_ml']);
                Validator::make($dimensions, StoreProductRequest::measurementRules($dimensions['category']))->validate();
                $product->update($validate);

                return [$product, $oldImagePath];
            });
        } catch (\Throwable $exception) {
            if ($imagePath !== null) {
                $this->deleteImageOrLog($imagePath, (int) $id);
            }

            throw $exception;
        }

        if ($oldImagePath !== null) {
            $this->deleteImageOrLog($oldImagePath, (int) $id);
        }

        return new ProductResource($product);
    }

    public function destroy(string $id): Response
    {
        $product = Product::findOrFail($id);
        $imagePath = $product->image_path;
        $product->delete();

        if ($imagePath !== null) {
            $this->deleteImageOrLog($imagePath, (int) $id);
        }

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }

    private function deleteImageOrLog(string $imagePath, ?int $productId): void
    {
        try {
            $deleted = $this->productImageStorage->delete($imagePath);
        } catch (\Throwable $exception) {
            Log::warning('Unable to delete product image object.', [
                'product_id' => $productId,
                'exception_class' => $exception::class,
            ]);

            return;
        }

        if (!$deleted) {
            Log::warning('Unable to delete product image object.', [
                'product_id' => $productId,
            ]);
        }
    }
}
