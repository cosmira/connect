<?php

namespace Cosmira\Connect\Laravel\Tests;

use Cosmira\Connect\Laravel\Server\ConnectManager;
use React\EventLoop\Loop;
use React\Socket\ConnectionInterface;
use React\Socket\Connector;
use Throwable;

class ListenerSmokeTest extends TestCase
{
    public function test_listener_greets_and_answers_ehlo_and_quit(): void
    {
        $server = $this->app->make(ConnectManager::class)->listener([
            'port'     => 0,
            'hostname' => 'smtp.example.com',
        ])->listen();

        $response = '';
        $failure = null;
        $sentQuit = false;

        (new Connector)->connect($server->getAddress())->then(
            function (ConnectionInterface $connection) use (&$response, &$sentQuit): void {
                $connection->write("EHLO localhost\r\n");

                $connection->on('data', function (string $chunk) use (&$response, &$sentQuit, $connection): void {
                    $response .= $chunk;

                    if (! $sentQuit && str_contains($response, '250 ')) {
                        $sentQuit = true;
                        $connection->write("QUIT\r\n");
                    }

                    if ($sentQuit && str_contains($response, '221 ')) {
                        $connection->close();
                        Loop::stop();
                    }
                });
            },
            function (Throwable $exception) use (&$failure): void {
                $failure = $exception;
                Loop::stop();
            },
        );

        $timeout = Loop::addTimer(5, fn () => Loop::stop());
        Loop::run();
        Loop::cancelTimer($timeout);
        $server->close();

        if ($failure !== null) {
            $this->fail('Could not connect to the SMTP listener: '.$failure->getMessage());
        }

        $this->assertStringContainsString('220 smtp.example.com ESMTP Connect', $response);
        $this->assertStringContainsString('250 ', $response);
        $this->assertStringContainsString('221 ', $response);
    }
}
