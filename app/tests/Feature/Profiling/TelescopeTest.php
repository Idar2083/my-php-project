<?php

declare(strict_types=1);

namespace Tests\Feature\Profiling;

use App\Modules\Auth\Domain\Enums\UserRole;
use App\Modules\Auth\Domain\Models\User;
use App\Modules\Catalog\Domain\Models\Product;
use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\Telescope;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

final class TelescopeTest extends TestCase
{
    use RefreshDatabase;

    private const string PRIVATE_SAMPLE = 'telescope-private-test-value';

    private string $environment = 'testing';

    private bool $enabled = true;

    #[\Override]
    public function createApplication(): Application
    {
        $app = require __DIR__ . '/../../../bootstrap/app.php';

        $app->afterBootstrapping(LoadConfiguration::class, function (Application $app): void {
            $app->instance('env', $this->environment);
            $app['config']->set([
                'cache.default' => 'array',
                'session.driver' => 'array',
                'telescope.enabled' => $this->enabled,
            ]);
        });

        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    public function test_routes_and_pruning_require_an_allowed_environment_and_explicit_opt_in(): void
    {
        self::assertTrue(Route::has('telescope'));
        self::assertStringContainsString('telescope:prune --hours=24', $this->scheduledCommands());

        $this->environment = 'local';
        $this->refreshApplication();
        self::assertTrue(Route::has('telescope'));

        $this->enabled = false;
        $this->refreshApplication();
        $this->getJson('/telescope')->assertNotFound();
        $this->postJson('/telescope/telescope-api/requests')->assertNotFound();
        self::assertStringNotContainsString('telescope:prune', $this->scheduledCommands());

        $this->environment = 'production';
        $this->enabled = true;
        $this->refreshApplication();
        $this->getJson('/')->assertOk();
        $this->getJson('/telescope')->assertNotFound();
        self::assertStringNotContainsString('telescope:prune', $this->scheduledCommands());
    }

    public function test_dashboard_and_its_api_require_an_administrator_session(): void
    {
        $this->migrateTelescope();
        $admin = $this->useUserFixtures();
        $this->withCredentials();
        $api = '/telescope/telescope-api/requests';

        $this->getJson('/telescope')->assertUnauthorized();
        $this->postJson($api)->assertUnauthorized();

        $this->withToken(JWTAuth::fromUser($admin));
        $this->getJson('/api/me')->assertOk()->assertJsonPath('role', 'admin');
        $this->getJson('/telescope')->assertUnauthorized();
        $this->postJson($api)->assertUnauthorized();
        $this->withoutHeader('Authorization');

        $this->useSessionFor(101);
        $this->getJson('/telescope')->assertForbidden();
        $this->postJson($api)->assertForbidden();

        $csrfToken = $this->useSessionFor(102);
        $this->get('/telescope')->assertOk()->assertSee('Telescope');

        // Exercise CSRF validation, which Laravel normally skips in testing.
        $this->app->instance('env', 'local');
        $this->postJson($api)->assertStatus(419);
        $this->withHeader('X-CSRF-TOKEN', $csrfToken)->postJson($api)->assertOk();
    }

    public function test_only_catalog_get_batches_are_stored_with_diagnostic_metadata(): void
    {
        $this->migrateTelescope();
        $product = Product::factory()->create(['description' => self::PRIVATE_SAMPLE]);
        Auth::guard('web')->setUser($this->useUserFixtures());
        config(['logging.default' => 'null']);

        $this->app->instance('telescope-fixture', new class () {
            public function handle(Request $request, \Closure $next): Response
            {
                $sample = $request->header('X-Private-Sample');

                DB::select('select cast(? as text) as telescope_fixture', [$sample]);
                Cache::put('products.attributes.v999.page.999', $sample, 60);
                Cache::put('private:' . $sample, $sample, 60);
                Log::error('Diagnostic fixture', [
                    'exception' => new \RuntimeException($sample),
                    'private' => $sample,
                    'telescope' => [$sample],
                ]);

                $response = $next($request);
                $response->headers->set('Set-Cookie', 'private=' . $sample);

                return $response;
            }
        });

        foreach (['/api/products', '/api/products/' . $product->id] as $path) {
            Route::getRoutes()->match(Request::create($path))->middleware('telescope-fixture');
        }

        $headers = [
            'X-Private-Sample' => self::PRIVATE_SAMPLE,
            'Authorization' => 'Bearer ' . self::PRIVATE_SAMPLE,
            'Cookie' => 'private=' . self::PRIVATE_SAMPLE,
            'X-CSRF-TOKEN' => self::PRIVATE_SAMPLE,
        ];
        $this->withServerVariables(['REQUEST_TIME_FLOAT' => microtime(true)])
            ->json('GET', '/api/products?page=1&private=' . self::PRIVATE_SAMPLE, ['password' => self::PRIVATE_SAMPLE], $headers)
            ->assertOk()
            ->assertJsonPath('data.0.description', self::PRIVATE_SAMPLE);

        $entries = DB::table('telescope_entries')->get()->groupBy('type');
        self::assertEqualsCanonicalizing(['request', 'query', 'cache', 'exception'], $entries->keys()->all());
        self::assertCount(1, $entries['request']);
        $request = json_decode($entries['request']->first()->content, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('/api/products', $request['uri']);
        self::assertSame(200, $request['response_status']);
        self::assertIsNumeric($request['duration']);
        self::assertIsNumeric($request['memory']);
        self::assertSame([], $request['headers']);
        self::assertSame([], $request['payload']);
        self::assertSame([], $request['session']);
        self::assertSame([], $request['response_headers']);
        self::assertNull($request['response']);

        $queries = $entries['query']->pluck('content')->implode("\n");
        self::assertStringContainsString('select cast(? as text) as telescope_fixture', $queries);
        self::assertStringContainsString('select count(*)', $queries);
        self::assertStringContainsString('order by', $queries);

        $payloads = $entries->collapse()->pluck('content')->implode("\n");
        self::assertStringNotContainsString(self::PRIVATE_SAMPLE, $payloads);
        self::assertStringNotContainsString('"user"', $payloads);
        self::assertFalse(DB::table('telescope_entries_tags')->where('tag', 'like', 'Auth:%')->exists());
        $total = DB::table('telescope_entries')->count();

        $this->json('HEAD', '/api/products', [], $headers)->assertOk();
        $this->getJson('/api/products/' . $product->id, $headers)->assertOk();
        self::assertSame($total, DB::table('telescope_entries')->count());

        $this->getJson('/api/products', $headers)->assertOk();
        $total = DB::table('telescope_entries')->count();
        DB::select('select cast(? as text) as telescope_orphan', [self::PRIVATE_SAMPLE]);
        self::assertNotEmpty(Telescope::$entriesQueue);
        Telescope::store($this->app->make(EntriesRepository::class));
        self::assertSame($total, DB::table('telescope_entries')->count());
    }

    public function test_pruning_removes_old_entries_and_their_tags(): void
    {
        $this->migrateTelescope();
        $old = Str::orderedUuid()->toString();
        $current = Str::orderedUuid()->toString();
        foreach ([$old => now()->subHours(25), $current => now()->subHours(23)] as $uuid => $createdAt) {
            DB::table('telescope_entries')->insert([
                'uuid' => $uuid,
                'batch_id' => $uuid,
                'type' => 'request',
                'content' => '{}',
                'created_at' => $createdAt,
            ]);
            DB::table('telescope_entries_tags')->insert(['entry_uuid' => $uuid, 'tag' => 'fixture']);
        }

        $this->artisan('telescope:prune', ['--hours' => 24])->assertSuccessful();
        $this->assertDatabaseMissing('telescope_entries', ['uuid' => $old]);
        $this->assertDatabaseMissing('telescope_entries_tags', ['entry_uuid' => $old]);
        $this->assertDatabaseHas('telescope_entries', ['uuid' => $current]);
        $this->assertDatabaseHas('telescope_entries_tags', ['entry_uuid' => $current]);
    }

    #[\Override]
    protected function tearDown(): void
    {
        Telescope::stopRecording();
        Telescope::flushEntries();
        Telescope::$filterUsing = [];
        Telescope::$filterBatchUsing = [];

        parent::tearDown();
    }

    private function migrateTelescope(): void
    {
        $this->artisan('migrate', [
            '--path' => 'vendor/laravel/telescope/database/migrations',
        ])->assertSuccessful();
    }

    private function scheduledCommands(): string
    {
        self::assertSame(0, Artisan::call('schedule:list', ['--json' => true]));

        return Artisan::output();
    }

    private function useUserFixtures(): User
    {
        $customer = new User(['name' => self::PRIVATE_SAMPLE, 'email' => self::PRIVATE_SAMPLE . '@example.test']);
        $customer->forceFill(['id' => 101, 'role' => UserRole::USER]);
        $admin = clone $customer;
        $admin->forceFill(['id' => 102, 'role' => UserRole::ADMIN]);

        $provider = \Mockery::mock(UserProvider::class);
        $provider->allows('retrieveById')->andReturnUsing(
            static fn ($id): ?User => [101 => $customer, 102 => $admin][(int) $id] ?? null,
        );
        Auth::provider('telescope-fixtures', static fn () => $provider);
        config(['auth.providers.users.driver' => 'telescope-fixtures']);
        Auth::forgetGuards();

        return $admin;
    }

    private function useSessionFor(int $id): string
    {
        Auth::forgetGuards();
        $session = $this->app['session']->driver();
        $session->setId(Str::random(40));
        $session->start();
        $session->put(Auth::guard('web')->getName(), $id);
        $csrfToken = $session->token();
        $session->save();
        $this->withCookie($session->getName(), $session->getId());

        return $csrfToken;
    }
}
