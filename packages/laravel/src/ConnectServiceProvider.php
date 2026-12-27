<?php

namespace Cosmira\Connect\Laravel;

use Cosmira\Connect\Configuration;
use Cosmira\Connect\Laravel\Console\ServeCommand;
use Cosmira\Connect\Listener;
use Illuminate\Support\ServiceProvider;

class ConnectServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/connect.php', 'connect');

        $this->app->singleton(
            ConnectManager::class,
            fn ($app) => new ConnectManager($app, $app['config']),
        );

        $this->app->singleton(
            Configuration::class,
            fn ($app) => $app->make(ConnectManager::class)->configuration(),
        );

        $this->app->singleton(
            Listener::class,
            fn ($app) => $app->make(ConnectManager::class)->listener(),
        );
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/connect.php' => config_path('connect.php'),
        ], 'connect-config');

        if ($this->app->runningInConsole()) {
            $this->commands([ServeCommand::class]);
        }
    }
}
