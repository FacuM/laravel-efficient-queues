<?php

namespace FacuM\EfficientQueues;

use FacuM\EfficientQueues\Compatibility\WorkerOptionsFactory;
use FacuM\EfficientQueues\Console\CowWorkCommand;
use FacuM\EfficientQueues\Console\PruneCommand;
use FacuM\EfficientQueues\Forking\ForkSafetyGuard;
use FacuM\EfficientQueues\Forking\PreloadManager;
use FacuM\EfficientQueues\Http\Middleware\AuthorizeDashboard;
use FacuM\EfficientQueues\Memory\ProcessGroupMemorySampler;
use FacuM\EfficientQueues\Memory\ProcessMemoryReader;
use FacuM\EfficientQueues\Process\CowMaster;
use FacuM\EfficientQueues\Process\ObserverRunner;
use FacuM\EfficientQueues\Process\PoolTopology;
use FacuM\EfficientQueues\Process\WorkerChildRunner;
use FacuM\EfficientQueues\Telemetry\TelemetryStoreFactory;
use Illuminate\Support\ServiceProvider;

class EfficientQueuesServiceProvider extends ServiceProvider
{
    public function register()
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/efficient-queues.php', 'efficient-queues');

        $this->app->singleton(ProcessMemoryReader::class, function () {
            return new ProcessMemoryReader();
        });
        $this->app->singleton(ProcessGroupMemorySampler::class, function ($app) {
            return new ProcessGroupMemorySampler($app->make(ProcessMemoryReader::class));
        });
        $this->app->singleton(PreloadManager::class, function ($app) {
            return new PreloadManager($app);
        });
        $this->app->singleton(ForkSafetyGuard::class, function ($app) {
            return new ForkSafetyGuard($app);
        });
        $this->app->singleton(TelemetryStoreFactory::class, function ($app) {
            return new TelemetryStoreFactory($app);
        });
        $this->app->singleton(PoolTopology::class, function () {
            return new PoolTopology();
        });
        $this->app->bind(WorkerChildRunner::class, function ($app) {
            return new WorkerChildRunner($app, $app->make(WorkerOptionsFactory::class));
        });
        $this->app->bind(ObserverRunner::class, function ($app) {
            $resolverClass = $app['config']->get('efficient-queues.pools.resolver');
            $resolver = $resolverClass ? $app->make($resolverClass) : null;

            return new ObserverRunner(
                $app,
                $app->make(TelemetryStoreFactory::class),
                $resolver,
                $app->make(PoolTopology::class)
            );
        });
        $this->app->bind(CowMaster::class, function ($app) {
            return new CowMaster(
                $app,
                $app->make('FacuM\\EfficientQueues\\Forking\\RuntimeRequirements'),
                $app->make(PreloadManager::class),
                $app->make(ForkSafetyGuard::class),
                $app->make(ProcessGroupMemorySampler::class),
                $app->make(ProcessMemoryReader::class)
            );
        });
    }

    public function boot()
    {
        if ($this->app->runningInConsole()) {
            $this->commands(array(CowWorkCommand::class, PruneCommand::class));
            $this->publishes(array(
                __DIR__ . '/../config/efficient-queues.php' => config_path('efficient-queues.php'),
            ), 'efficient-queues-config');
            $this->publishes(array(
                __DIR__ . '/../database/migrations' => database_path('migrations'),
            ), 'efficient-queues-migrations');
        }

        if (method_exists($this, 'loadMigrationsFrom') &&
            $this->app['config']->get('efficient-queues.telemetry.load_migrations', true)) {
            $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');
        }
        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'efficient-queues');

        if ($this->app['config']->get('efficient-queues.dashboard.enabled', true)) {
            $this->registerDashboardRoutes();
        }
    }

    private function registerDashboardRoutes()
    {
        $router = $this->app->make('router');
        $middleware = (array) $this->app['config']->get('efficient-queues.dashboard.middleware', array('web'));
        $middleware[] = AuthorizeDashboard::class;
        $path = trim($this->app['config']->get('efficient-queues.dashboard.path', 'efficient-queues'), '/');

        $router->group(array('prefix' => $path, 'middleware' => $middleware), function ($router) {
            $controller = 'FacuM\\EfficientQueues\\Http\\Controllers\\DashboardController';
            $router->get('/', $controller . '@index')->name('efficient-queues.dashboard');
            $router->get('/api/snapshot', $controller . '@snapshot')->name('efficient-queues.snapshot');
        });
    }
}
