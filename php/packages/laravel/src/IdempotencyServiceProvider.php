<?php
declare(strict_types=1);

namespace IdempotencyKit\Laravel;

use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

final class IdempotencyServiceProvider extends ServiceProvider
{
    private const CONFIG = __DIR__.'/../config/idempotencykit.php';

    public function register(): void
    {
        $this->mergeConfigFrom(self::CONFIG, 'idempotencykit');
    }

    public function boot(Router $router): void
    {
        $router->aliasMiddleware('idempotency', IdempotencyMiddleware::class);
        if ($this->app->runningInConsole()) {
            $this->publishes([self::CONFIG => $this->app->configPath('idempotencykit.php')], 'idempotencykit-config');
        }
    }
}
