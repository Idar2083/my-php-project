<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Infrastructure\Storage;

use Aws\S3\Exception\S3Exception;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\UnableToReadFile;

final class ProductImageStorage
{
    private const string DISK = 's3';

    private const string PREFIX = 'product-images/';

    public function store(UploadedFile $image): string
    {
        $extension = match ($image->getMimeType()) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => throw new \InvalidArgumentException('Unsupported product image type.'),
        };

        $path = self::PREFIX . Str::uuid() . '.' . $extension;
        $storedPath = Storage::disk(self::DISK)->putFileAs(
            'product-images',
            $image,
            basename($path),
        );

        if (!is_string($storedPath)) {
            throw new \RuntimeException('Unable to store product image.');
        }

        return $storedPath;
    }

    /** @return resource|null */
    public function readStream(string $path)
    {
        if (!$this->isProductImagePath($path)) {
            return null;
        }

        // Laravel may suppress UnableToReadFile when the disk has throw=false.
        try {
            return Storage::disk(self::DISK)->getDriver()->readStream($path);
        } catch (UnableToReadFile $exception) {
            $cause = $exception->getPrevious();
            if ($cause instanceof S3Exception && $cause->getAwsErrorCode() === 'NoSuchKey') {
                return null;
            }

            throw $exception;
        }
    }

    public function delete(string $path): bool
    {
        if (!$this->isProductImagePath($path)) {
            return false;
        }

        return Storage::disk(self::DISK)->delete($path);
    }

    public function mimeType(string $path): ?string
    {
        if (!$this->isProductImagePath($path)) {
            return null;
        }

        return match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => null,
        };
    }

    public function version(string $path): ?string
    {
        return $this->isProductImagePath($path)
            ? substr(hash('sha256', $path), 0, 16)
            : null;
    }

    private function isProductImagePath(string $path): bool
    {
        return preg_match(
            '#\Aproduct-images/[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\.(?:jpg|png|webp)\z#iD',
            $path,
        ) === 1;
    }
}
