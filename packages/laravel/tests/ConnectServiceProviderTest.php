<?php

namespace Cosmira\Connect\Laravel\Tests;

use Cosmira\Connect\Laravel\ConnectServiceProvider;
use Cosmira\Connect\Laravel\Handlers\LogMessageHandler;
use Cosmira\Connect\Laravel\Server\ConnectManager;
use Cosmira\Connect\Listener;
use Cosmira\Connect\Protocol\Configuration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\ServiceProvider;

class ConnectServiceProviderTest extends TestCase
{
    public function test_config_is_merged_with_package_defaults(): void
    {
        $this->assertSame('localhost', config('connect.hostname'));
        $this->assertSame('127.0.0.1', config('connect.address'));
        $this->assertSame(2525, config('connect.port'));
        $this->assertSame(LogMessageHandler::class, config('connect.handlers.message'));
        $this->assertNull(config('connect.handlers.recipient'));
        $this->assertNull(config('connect.handlers.authenticate'));
    }

    public function test_config_is_publishable(): void
    {
        $paths = ServiceProvider::pathsToPublish(ConnectServiceProvider::class, 'connect-config');

        $this->assertContains(config_path('connect.php'), $paths);
        $this->assertSame(
            [realpath(__DIR__.'/../config/connect.php')],
            array_map('realpath', array_keys($paths)),
        );
    }

    public function test_container_resolves_configuration_and_listener(): void
    {
        config()->set('connect.hostname', 'smtp.example.com');
        config()->set('connect.port', 2526);

        $configuration = $this->app->make(Configuration::class);

        $this->assertInstanceOf(Configuration::class, $configuration);
        $this->assertSame('smtp.example.com', $configuration->hostname);
        $this->assertSame(2526, $configuration->port);
        $this->assertSame('127.0.0.1', $configuration->address);
        $this->assertInstanceOf(Listener::class, $this->app->make(Listener::class));
        $this->assertSame($this->app->make(Listener::class), $this->app->make(Listener::class));
        $this->assertSame($configuration->port, $this->app->make(ConnectManager::class)->configuration()->port);
    }

    public function test_serve_command_is_registered(): void
    {
        $command = Artisan::all()['connect:serve'] ?? null;

        $this->assertNotNull($command);
        $this->assertSame('Run the Connect SMTP server', $command->getDescription());
        $this->assertTrue($command->getDefinition()->hasOption('port'));
        $this->assertTrue($command->getDefinition()->hasOption('tls-cert'));
    }

    public function test_serve_command_help_runs(): void
    {
        $this->artisan('connect:serve', ['--help' => true])->assertSuccessful();
    }
}
