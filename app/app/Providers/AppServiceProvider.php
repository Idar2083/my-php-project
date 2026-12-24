<?php

declare(strict_types=1);

namespace App\Providers;

use App\Modules\Auth\Application\Contracts\WelcomeEmailSender;
use App\Modules\Auth\Application\Listeners\SendWelcomeEmail;
use App\Modules\Auth\Domain\Events\UserRegisteredEvent;
use App\Modules\Auth\Infrastructure\Mail\WelcomeEmailStub;
use App\Modules\Auth\Infrastructure\Session\DatabaseSessionHandler;
use App\Modules\Auth\Presentation\Middleware\StartSession;
use App\Modules\Catalog\Application\Contracts\ProductSearch;
use App\Modules\Catalog\Domain\Models\Product;
use App\Modules\Catalog\Infrastructure\Search\ElasticsearchProductSearch;
use App\Modules\Catalog\Presentation\Observers\ProductObserver;
use App\Modules\Report\Application\Contracts\ReportCompletionPublisher;
use App\Modules\Report\Application\Contracts\ReportOrderItemReader;
use App\Modules\Report\Application\Contracts\ReportStorage;
use App\Modules\Report\Domain\Events\ReportRequestedEvent;
use App\Modules\Report\Infrastructure\Messaging\PublishReportJob;
use App\Modules\Report\Infrastructure\Messaging\RabbitMqPublisher;
use App\Modules\Report\Infrastructure\Persistence\ReportOrderItemQuery;
use App\Modules\Report\Infrastructure\Storage\ReportStorage as InfrastructureReportStorage;
use App\Shared\Application\Outbox\Contracts\OutboxEventRepository;
use App\Shared\Application\Outbox\Contracts\OutboxRepository;
use App\Shared\Infrastructure\Database\MigrationPostgresConnector;
use App\Shared\Infrastructure\Outbox\Repositories\DatabaseOutboxEventRepository;
use App\Shared\Infrastructure\Outbox\Repositories\DatabaseOutboxRepository;
use Elastic\Elasticsearch\Client;
use Elastic\Elasticsearch\ClientBuilder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession as LaravelStartSession;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\ServiceProvider;
use Laravel\Telescope\TelescopeServiceProvider as PackageTelescopeServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(ProductSearch::class, ElasticsearchProductSearch::class);
        $this->app->singleton(Client::class, static function (): Client {
            $builder = ClientBuilder::create()->setHosts([config()->string('elasticsearch.host')]);
            $key = config('elasticsearch.api_key');
            if (is_string($key) && $key !== '') {
                $builder->setApiKey($key);
            } elseif (is_string($username = config('elasticsearch.username'))) {
                $builder->setBasicAuthentication($username, config()->string('elasticsearch.user_password'));
            }

            return $builder->build();
        });
        $this->app->bind('db.connector.pgsql', MigrationPostgresConnector::class);

        if ($this->app->environment(['local', 'testing'])
            && config('telescope.enabled') === true
            && class_exists(PackageTelescopeServiceProvider::class)
        ) {
            $this->app->register(TelescopeServiceProvider::class);
            $this->app->register(PackageTelescopeServiceProvider::class);
        }

        $this->app->singleton(LaravelStartSession::class, static fn (Application $app): StartSession => new StartSession(
            $app->make(SessionManager::class),
            static fn (): CacheFactory => $app->make(CacheFactory::class),
        ));

        $this->app->bind(
            ReportOrderItemReader::class,
            ReportOrderItemQuery::class,
        );

        $this->app->bind(
            ReportStorage::class,
            InfrastructureReportStorage::class,
        );

        $this->app->bind(
            ReportCompletionPublisher::class,
            RabbitMqPublisher::class,
        );

        $this->app->bind(
            OutboxRepository::class,
            DatabaseOutboxRepository::class,
        );

        $this->app->bind(
            OutboxEventRepository::class,
            DatabaseOutboxEventRepository::class,
        );

        $this->app->bind(
            WelcomeEmailSender::class,
            WelcomeEmailStub::class,
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Session::extend('database', static fn (Application $app): DatabaseSessionHandler => new DatabaseSessionHandler(
            DB::connection(config('session.connection')),
            config('session.table'),
            config('session.lifetime'),
            $app,
        ));

        RateLimiter::for('login', static function (Request $request): array {
            $email = $request->input('email');
            $identity = is_string($email) ? mb_strtolower(trim($email)) : '';

            return [
                Limit::perMinute(30)->by('login-ip:' . $request->ip()),
                Limit::perMinute(5)->by('login-account:' . hash('sha256', $identity . '|' . $request->ip())),
            ];
        });
        RateLimiter::for('yookassa-webhook', static fn (Request $request): Limit => Limit::perMinute(
            (int) config('yookassa.webhook_requests_per_minute'),
        )->by('yookassa-webhook:' . $request->ip()));

        RateLimiter::for('register', static fn (Request $request): Limit => Limit::perMinute(5)->by('register:' . $request->ip()));

        Product::observe(ProductObserver::class);
        Event::listen(ReportRequestedEvent::class, PublishReportJob::class);

        Event::listen(
            UserRegisteredEvent::class,
            SendWelcomeEmail::class,
        );
    }
}
