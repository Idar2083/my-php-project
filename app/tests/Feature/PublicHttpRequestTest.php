<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Auth\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class PublicHttpRequestTest extends TestCase
{
    use RefreshDatabase;

    public function test_catalog_accepts_client_cache_control_directives(): void
    {
        $this->getJson('/api/products?page=1', ['Cache-Control' => 'no-cache, max-age=0'])
            ->assertOk()
            ->assertJsonPath('meta.current_page', 1);
    }

    public function test_login_returns_validation_errors_for_malformed_json(): void
    {
        $this->call('POST', '/api/login', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], content: '{')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'password']);
    }

    public function test_login_accepts_an_internationalized_email_domain(): void
    {
        $password = bin2hex(random_bytes(16)) . '!Aa1';
        $user = User::factory()->create([
            'email' => 'buyer@bücher.example',
            'password' => $password,
        ]);

        $this->postJson('/api/login', ['email' => $user->email, 'password' => $password])
            ->assertOk()
            ->assertJsonStructure(['token', 'token_type']);
    }
}
