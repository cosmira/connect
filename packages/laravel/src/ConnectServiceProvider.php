<?php

namespace Cosmira\Connect\Laravel;

use Cosmira\Connect\Laravel\Console\ServeCommand;
use Cosmira\Connect\Laravel\Server\ConnectManager;
use Cosmira\Connect\Listener;
use Cosmira\Connect\Protocol\Configuration;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\ServiceProvider;

class ConnectServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/connect.php', 'connect');

        $this->app->singleton(
            ConnectManager::class,
            fn (Container $app) => new ConnectManager($app, $app->make('config')),
        );

        $this->app->singleton(
            Configuration::class,
            fn (Container $app) => $app->make(ConnectManager::class)->configuration(),
        );

        $this->app->singleton(
            Listener::class,
            fn (Container $app) => $app->make(ConnectManager::class)->listener(),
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
