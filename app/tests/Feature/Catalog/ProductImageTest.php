<?php

declare(strict_types=1);

namespace Tests\Feature\Catalog;

use App\Modules\Auth\Domain\Enums\UserRole;
use App\Modules\Auth\Domain\Models\User;
use App\Modules\Catalog\Domain\Models\Product;
use Aws\Command;
use Aws\S3\Exception\S3Exception;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\UnableToReadFile;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

final class ProductImageTest extends TestCase
{
    use RefreshDatabase;

    public function test_migration_adds_nullable_volume_and_image_key_without_changing_legacy_weight(): void
    {
        Storage::fake('s3');
        $product = Product::factory()->create();

        $this->assertTrue(Schema::hasColumn('products', 'volume_ml'));
        $this->assertTrue(Schema::hasColumn('products', 'weight_g'));
        $this->assertTrue(Schema::hasColumn('products', 'image_path'));
        $this->assertNull($product->volume_ml);
        $this->assertNull($product->weight_g);
        $this->assertNull($product->image_path);
        $this->assertSame('0.550', $product->weight);
        $weightColumn = DB::selectOne("SELECT is_nullable FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'products' AND column_name = 'weight'");
        $this->assertSame('YES', $weightColumn->is_nullable);
    }

    public function test_admin_can_upload_a_private_image_and_resource_returns_application_url(): void
    {
        Storage::fake('s3');
        config(['app.url' => 'https://shop.example.test:8443']);

        $response = $this->withAdmin()->post('/api/products', [
            ...$this->validProductData(),
            'image' => $this->image('pepperoni.png'),
            'volume_ml' => null,
        ]);

        $response->assertCreated();
        $productId = $response->json('data.id');
        $product = Product::findOrFail($productId);
        $this->assertMatchesRegularExpression('#\Aproduct-images/[0-9a-f-]+\.png\z#', $product->image_path);
        Storage::disk('s3')->assertExists($product->image_path);
        $imageUrl = rtrim((string) config('app.url'), '/') . route('products.image', [
            'product' => $productId,
            'version' => substr(hash('sha256', $product->image_path), 0, 16),
        ], absolute: false);
        $response->assertJsonPath('data.image_url', $imageUrl);

        $this->get($imageUrl)
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_admin_image_replacement_keeps_new_object_and_removes_old_object(): void
    {
        Storage::fake('s3');
        $headers = $this->adminHeaders();
        $created = $this->withHeaders($headers)->post('/api/products', [
            ...$this->validProductData(),
            'image' => $this->image('first.png'),
        ])->assertCreated();
        $productId = $created->json('data.id');
        $oldPath = Product::findOrFail($productId)->image_path;
        $oldUrl = $created->json('data.image_url');

        $updated = $this->withHeaders($headers)->put('/api/products/' . $productId, [
            'image' => $this->image('second.png'),
        ])->assertOk();

        $product = Product::findOrFail($productId);
        $this->assertNotSame($oldPath, $product->image_path);
        Storage::disk('s3')->assertMissing($oldPath);
        Storage::disk('s3')->assertExists($product->image_path);
        $this->assertNotSame($oldUrl, $updated->json('data.image_url'));
    }

    public function test_invalid_replacement_does_not_change_product_or_existing_image(): void
    {
        Storage::fake('s3');
        $headers = $this->adminHeaders();
        $created = $this->withHeaders($headers)->post('/api/products', [
            ...$this->validProductData(),
            'image' => $this->image('first.png'),
        ])->assertCreated();
        $productId = $created->json('data.id');
        $oldPath = Product::findOrFail($productId)->image_path;

        $this->withHeaders([...$headers, 'Accept' => 'application/json'])->put('/api/products/' . $productId, [
            'name' => 'Must not be saved',
            'image' => UploadedFile::fake()->create('not-an-image.txt', 1, 'text/plain'),
        ])->assertUnprocessable()->assertJsonValidationErrors('image');

        $this->assertSame('Pepperoni', Product::findOrFail($productId)->name);
        $this->assertSame($oldPath, Product::findOrFail($productId)->image_path);
        Storage::disk('s3')->assertExists($oldPath);
    }

    public function test_guest_cannot_upload_a_product_image(): void
    {
        Storage::fake('s3');

        $this->withHeader('Accept', 'application/json')->post('/api/products', [
            ...$this->validProductData(),
            'image' => $this->image('photo.png'),
        ])->assertUnauthorized();

        $this->assertDatabaseCount('products', 0);
        $this->assertSame([], Storage::disk('s3')->allFiles('product-images'));
    }

    public function test_regular_user_cannot_upload_a_product_image(): void
    {
        Storage::fake('s3');
        $user = User::factory()->create(['role' => UserRole::USER]);

        $this->withHeaders([
            'Authorization' => 'Bearer ' . JWTAuth::fromUser($user),
            'Accept' => 'application/json',
        ])->post('/api/products', [
            ...$this->validProductData(),
            'image' => $this->image('photo.png'),
        ])->assertForbidden();

        $this->assertDatabaseCount('products', 0);
        $this->assertSame([], Storage::disk('s3')->allFiles('product-images'));
    }

    public function test_drink_volume_is_separate_from_legacy_weight(): void
    {
        $drink = Product::factory()->create([
            'category' => 'drink',
            'volume_ml' => 330,
            'weight' => '0.500',
        ]);

        $this->getJson('/api/products/' . $drink->id)
            ->assertOk()
            ->assertJsonPath('data.volume_ml', 330)
            ->assertJsonPath('data.weight_g', null);
    }

    public function test_admin_can_write_food_mass_in_grams_without_converting_the_legacy_field(): void
    {
        $productId = $this->withAdmin()->postJson('/api/products', [
            'name' => 'Fries',
            'category' => 'snack',
            'price' => 199,
            'weight_g' => 180,
        ])->assertCreated()
            ->assertJsonPath('data.weight_g', 180)
            ->json('data.id');

        $this->assertDatabaseHas('products', [
            'id' => $productId,
            'weight' => null,
            'weight_g' => 180,
        ]);
    }

    public function test_admin_can_create_drink_with_volume_without_legacy_weight(): void
    {
        $productId = $this->withAdmin()->postJson('/api/products', [
            'name' => 'Drink fixture',
            'category' => 'drink',
            'price' => 199,
            'volume_ml' => 330,
        ])->assertCreated()
            ->assertJsonPath('data.weight', null)
            ->assertJsonPath('data.weight_g', null)
            ->assertJsonPath('data.volume_ml', 330)
            ->json('data.id');

        $this->assertDatabaseHas('products', [
            'id' => $productId,
            'weight' => null,
            'volume_ml' => 330,
        ]);
    }

    #[DataProvider('storageErrors')]
    public function test_image_read_distinguishes_missing_key_from_failed_get(?string $code, int $status): void
    {
        $path = 'product-images/550e8400-e29b-41d4-a716-446655440000.png';
        $product = Product::factory()->create(['image_path' => $path]);
        $driver = $this->createMock(FilesystemOperator::class);
        $cause = $code === null ? new \RuntimeException('private detail')
            : new S3Exception('private detail', new Command('GetObject'), ['code' => $code]);
        $driver->expects(self::once())->method('readStream')->with($path)
            ->willThrowException(UnableToReadFile::fromLocation($path, '', $cause));
        $driver->expects(self::never())->method('fileExists');
        $disk = $this->createMock(FilesystemAdapter::class);
        $disk->method('getDriver')->willReturn($driver);
        Storage::shouldReceive('disk')->once()->with('s3')->andReturn($disk);
        $this->getJson(route('products.image', [$product->id, substr(hash('sha256', $path), 0, 16)]))
            ->assertStatus($status)->assertDontSee('private detail');
    }

    public static function storageErrors(): iterable
    {
        yield 'missing object' => ['NoSuchKey', 404];
        yield 'bucket unavailable' => ['NoSuchBucket', 503];
        yield 'access denied' => ['AccessDenied', 503];
        yield 'network failure' => [null, 503];
    }

    /** @return array<string, string|float> */
    private function validProductData(): array
    {
        return [
            'name' => 'Pepperoni',
            'category' => 'pizza',
            'description' => 'Test product',
            'price' => 799,
            'weight' => 0.55,
        ];
    }

    private function withAdmin(): self
    {
        return $this->withHeaders($this->adminHeaders());
    }

    private function image(string $name): UploadedFile
    {
        $content = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j+3sAAAAASUVORK5CYII=',
            true,
        );

        if ($content === false) {
            throw new \RuntimeException('Unable to create image test fixture.');
        }

        return UploadedFile::fake()->createWithContent($name, $content);
    }

    /** @return array{Authorization: string} */
    private function adminHeaders(): array
    {
        $admin = User::factory()->create(['role' => UserRole::ADMIN]);

        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($admin)];
    }
}
