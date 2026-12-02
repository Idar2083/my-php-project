<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Presentation\Controllers;

use App\Modules\Catalog\Domain\Models\Product;
use App\Modules\Catalog\Infrastructure\Storage\ProductImageStorage;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ProductImageController
{
    public function __invoke(Product $product, string $version, ProductImageStorage $storage): StreamedResponse
    {
        $path = $product->image_path;
        $mimeType = is_string($path) ? $storage->mimeType($path) : null;

        if ($path === null || $mimeType === null || !hash_equals($storage->version($path) ?? '', $version)) {
            abort(Response::HTTP_NOT_FOUND);
        }

        try {
            $stream = $storage->readStream($path);
        } catch (\Throwable $exception) {
            Log::warning('Product image could not be read.', [
                'product_id' => $product->id,
                'exception_class' => $exception::class,
            ]);

            abort(Response::HTTP_SERVICE_UNAVAILABLE);
        }

        if (!is_resource($stream)) {
            abort(Response::HTTP_NOT_FOUND);
        }

        return response()->stream(
            static function () use ($stream): void {
                try {
                    fpassthru($stream);
                } finally {
                    fclose($stream);
                }
            },
            Response::HTTP_OK,
            [
                'Content-Type' => $mimeType,
                'Cache-Control' => 'public, max-age=31536000, immutable',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }
}
