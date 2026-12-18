<?php

declare(strict_types=1);

use App\Modules\Auth\Application\Handlers\RegisterUserHandler;
use App\Modules\Auth\Infrastructure\Mail\WelcomeEmailStub;
use App\Modules\Cart\Application\Services\CartService;
use App\Modules\Catalog\Domain\Models\Product;
use App\Modules\Order\Application\Services\OrderService;
use App\Modules\Order\Application\Services\PaymentService;
use App\Modules\Order\Domain\Enums\PaymentStatus;
use App\Modules\Order\Domain\Models\DTO\AddressDto;
use App\Modules\Report\Application\Handlers\CreateReportHandler;
use App\Modules\Report\Infrastructure\Persistence\ReportOrderItemQuery;
use App\Shared\Infrastructure\Outbox\Repositories\DatabaseOutboxEventRepository;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Symfony\Component\Console\Input\ArrayInput;

$base = dirname(__DIR__, 3) . '/app';
require $base . '/vendor/autoload.php';
$app = require $base . '/bootstrap/app.php';
$app->useEnvironmentPath($argv[2]); // Empty fixture directory; never load the checkout's .env.

function check(bool $result, string $message): void
{
    if (!$result) {
        throw new RuntimeException($message);
    }
}

if ($argv[1] === 'migrate-legacy') {
    // Reproduce a pre-catalog installation before the first role preparation.
    $paths = array_filter(glob($base . '/database/migrations/*.php'), static fn (string $path): bool =>
        basename($path) <= '2026_12_15_000000_grant_split_database_access.php');
    exit($app->handleCommand(new ArrayInput(['command' => 'migrate', '--force' => true, '--realpath' => true, '--path' => array_values($paths)])));
}

if ($argv[1] === 'migrate') {
    exit($app->handleCommand(new ArrayInput(['command' => 'migrate', '--force' => true, '--isolated' => '75', '--no-ansi' => true])));
}

$app->make(Kernel::class)->bootstrap();
if ($argv[1] === 'reconnect') {
    $identify = static fn () => DB::connection()->getPdo()->query('SELECT session_user, current_user, pg_backend_pid() AS pid')->fetch(PDO::FETCH_ASSOC);
    $before = $identify();
    DB::reconnect();
    $after = $identify();
    foreach ([$before, $after] as $session) {
        check($session['session_user'] === 'pizza_migrator' && $session['current_user'] === 'pizza_schema_owner', 'Wrong migration role');
    }
    check($before['pid'] !== $after['pid'], 'Expected a new PostgreSQL connection');
    exit(0);
}

check($argv[1] === 'runtime' && DB::scalar('SELECT current_user') === 'pizza_runtime', 'Expected runtime login');
DB::beginTransaction();
try {
    $user = app(RegisterUserHandler::class)->handle('Fixture', 'test@example.invalid', 'fixture-login');
    $outbox = app(DatabaseOutboxEventRepository::class);
    $event = $outbox->claimPending(1)[0];
    app(WelcomeEmailStub::class)->send($event->event_id, $user->name, $user->email);
    $outbox->markPublished($event);

    $session = Session::driver('database')->getHandler();
    $session->read('initial');
    check($session->write('rotated', 'fixture') && $session->read('rotated') === 'fixture', 'Session create/read');
    check($session->write('rotated', 'updated') && $session->destroy('rotated'), 'Session update/logout');
    $product = Product::create(['name' => 'Fixture', 'category' => 'pizza', 'price' => 100]);
    app(CartService::class)->addItem($user, $product->id, 1);
    $order = app(OrderService::class)->create($user, AddressDto::fromArray(['delivery_method' => 'pickup']));
    $payments = app(PaymentService::class);
    $payment = $payments->startAttempt($order->id, false);
    $payments->recordProviderState($payment->id, 'fixture-provider-id', PaymentStatus::SUCCEEDED, $payment->amount, $payment->currency, false);
    app(CreateReportHandler::class)->handle(today(), today());
    check(app(ReportOrderItemQuery::class)->between(today(), today())->count() === 1, 'Report aggregation');

    Cache::put('provision-test', 1, 60);
    check(Cache::increment('provision-test') === 2, 'Database cache');
    $lock = Cache::lock('provision-test-lock', 30);
    check($lock->get() && $lock->release(), 'Database lock');
    $payload = json_encode(['uuid' => (string) Str::uuid(), 'attempts' => 0], JSON_THROW_ON_ERROR);
    $queue = Queue::connection('database');
    $queue->pushRaw($payload, 'fixture');
    $job = $queue->pop('fixture');
    check($job !== null, 'Database queue reservation');
    $job->delete();
    $failed = app('queue.failer');
    $id = $failed->log('database', 'fixture', $payload, new RuntimeException('fixture'));
    check($failed->find($id) !== null && $failed->forget($id), 'Failed job');
} finally {
    DB::rollBack();
}
