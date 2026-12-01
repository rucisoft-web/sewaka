<?php

namespace Sewaka\Core;

use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Sewaka\Core\Access\RbacAuthorizer;
use Sewaka\Core\Access\RoleAssignmentApprovalHandler;
use Sewaka\Core\Addons\AddonAutoloader;
use Sewaka\Core\Addons\AddonRepository;
use Sewaka\Core\Addons\InstalledAddons;
use Sewaka\Core\Approval\ApprovalHandlers;
use Sewaka\Core\Approval\DatabaseApprovalService;
use Sewaka\Core\Audit\DatabaseAuditLogger;
use Sewaka\Core\Console\AddonCommands;
use Sewaka\Core\Contracts\Access\Authorizer;
use Sewaka\Core\Contracts\Approval\ApprovalService;
use Sewaka\Core\Contracts\Audit\AuditLogger;
use Sewaka\Core\Contracts\Inbox\IdempotentConsumer;
use Sewaka\Core\Contracts\Numbering\DocumentNumberGenerator;
use Sewaka\Core\Contracts\Organization\DepartmentDirectory;
use Sewaka\Core\Contracts\Outbox\OutboxPublisher;
use Sewaka\Core\Contracts\Tenancy\HotelContext;
use Sewaka\Core\Http\Middleware\CorrelationId;
use Sewaka\Core\Http\Middleware\EnsureIdempotency;
use Sewaka\Core\Http\Middleware\EnsureUserActive;
use Sewaka\Core\Http\Middleware\RequirePermission;
use Sewaka\Core\Http\Middleware\RequireRecentMfa;
use Sewaka\Core\Http\Middleware\ResolveHotelContext;
use Sewaka\Core\Inbox\DatabaseIdempotentConsumer;
use Sewaka\Core\Numbering\DatabaseDocumentNumberGenerator;
use Sewaka\Core\Organization\DatabaseDepartmentDirectory;
use Sewaka\Core\Outbox\DatabaseOutboxPublisher;
use Sewaka\Core\Outbox\EventSubscriptions;
use Sewaka\Core\Support\Correlation;
use Sewaka\Core\Tenancy\CurrentHotel;

/**
 * Service provider addon 'core' (M01). Selalu terdaftar; ia juga yang
 * mendaftarkan service provider semua addon lain yang berstate terpasang.
 */
class CoreServiceProvider extends ServiceProvider
{
    /** @var array<class-string, class-string> */
    public array $singletons = [
        HotelContext::class => CurrentHotel::class,
        Correlation::class => Correlation::class,
        EventSubscriptions::class => EventSubscriptions::class,
        AuditLogger::class => DatabaseAuditLogger::class,
        OutboxPublisher::class => DatabaseOutboxPublisher::class,
        IdempotentConsumer::class => DatabaseIdempotentConsumer::class,
        DocumentNumberGenerator::class => DatabaseDocumentNumberGenerator::class,
        DepartmentDirectory::class => DatabaseDepartmentDirectory::class,
        ApprovalHandlers::class => ApprovalHandlers::class,
        ApprovalService::class => DatabaseApprovalService::class,
    ];

    public function register(): void
    {
        $this->mergeConfigFrom(base_path('config/sewaka.php'), 'sewaka');

        // Mesin RBAC (§5.3): default deny, tanpa jalan pintas untuk peran apa pun.
        $this->app->singleton(Authorizer::class, RbacAuthorizer::class);

        $this->app->singleton(AddonRepository::class, fn ($app) => new AddonRepository($app['config']->get('sewaka.addons_paths')));
        $this->app->singleton(InstalledAddons::class, fn ($app) => new InstalledAddons($app['config']->get('sewaka.addons_cache')));

        $this->registerInstalledAddons();
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(dirname(__DIR__).'/database/migrations');

        /** @var Router $router */
        $router = $this->app['router'];
        $router->aliasMiddleware('sewaka.hotel', ResolveHotelContext::class);
        $router->aliasMiddleware('sewaka.idempotent', EnsureIdempotency::class);
        $router->aliasMiddleware('sewaka.correlation', CorrelationId::class);
        $router->aliasMiddleware('sewaka.active', EnsureUserActive::class);
        $router->aliasMiddleware('sewaka.can', RequirePermission::class);
        $router->aliasMiddleware('sewaka.mfa', RequireRecentMfa::class);

        // Token API milik akun yang tidak aktif langsung ditolak, meski belum terhapus (§9.4).
        Sanctum::authenticateAccessTokensUsing(
            fn (PersonalAccessToken $token, bool $isValid) => $isValid && ($token->tokenable?->status ?? null) === 'active',
        );

        Route::middleware('api')->prefix('api/v1')->group(dirname(__DIR__).'/routes/api.php');

        $this->app->make(ApprovalHandlers::class)->register(RoleAssignmentApprovalHandler::ACTION, RoleAssignmentApprovalHandler::class);

        if ($this->app->runningInConsole()) {
            $this->commands(AddonCommands::all());
        }

        // Hotel aktif tidak boleh bocor antar-job pada worker yang sama.
        $this->app['events']->listen(JobProcessing::class, function () {
            $this->app->make(HotelContext::class)->clear();
            $this->app->make(Correlation::class)->reset();
        });
    }

    /** Daftarkan autoloader + service provider addon terpasang (§2.8). */
    private function registerInstalledAddons(): void
    {
        foreach ($this->app->make(InstalledAddons::class)->load() as $addon) {
            if ($addon['namespace'] !== null) {
                AddonAutoloader::add($addon['namespace'], $addon['path'].'/src');
            }
            if ($addon['provider'] !== null && class_exists($addon['provider'])) {
                $this->app->register($addon['provider']);
            }
        }
    }
}
