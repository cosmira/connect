<?php

namespace Cosmira\Connect;

use Cosmira\Connect\Connections\ReactSession;
use LogicException;
use React\EventLoop\Loop;
use React\Socket\ConnectionInterface;
use React\Socket\LimitingServer;
use React\Socket\ServerInterface;
use React\Socket\SocketServer;
use SensitiveParameter;

class Listener
{
    private AuthLimiter $authLimiter;
    /** @var array<string, int> */
    private array $connectionsPerIp = [];

    public function __construct(private Configuration $config)
    {
        if ($config->authenticate !== null && $config->tls === null) {
            throw new LogicException('The TCP listener requires TLS for authentication.');
        }

        $this->authLimiter = new AuthLimiter($config->maxAuthAttempts, $config->authWindow);
    }

    public function run(): void
    {
        $socket = $this->listen();
        fwrite(STDOUT, 'SMTP listening on '.$socket->getAddress().PHP_EOL);
        Loop::run();
    }

    public function listen(): ServerInterface
    {
        $address = $this->config->address;
        $address = str_contains($address, ':') ? '['.$address.']' : $address;
        $socket = new LimitingServer(new SocketServer($address.':'.$this->config->port), $this->config->maxConnections);
        $socket->on('error', fn () => error_log('SMTP listener error.'));
        $socket->on('connection', fn (ConnectionInterface $connection) => $this->connect($connection));

        return $socket;
    }

    private function connect(ConnectionInterface $connection): void
    {
        $config = $this->config;
        $session = new ReactSession($connection, $config->tls, $config->closeTimeout, $config->tlsHandshakeTimeout);
        $peer = $session->getPeerAddress();
        if ($peer === null || ($this->connectionsPerIp[$peer] ?? 0) >= $config->maxConnectionsPerIp) {
            $session->abort();

            return;
        }

        $this->connectionsPerIp[$peer] = ($this->connectionsPerIp[$peer] ?? 0) + 1;
        $connection->once('close', function () use ($peer) {
            if (--$this->connectionsPerIp[$peer] === 0) {
                unset($this->connectionsPerIp[$peer]);
            }
        });
        $server = new Server($session, $config, $this->authLimiter);

        if ($config->authenticate !== null) {
            $server->requireAuthentication();
        }

        $timeout = fn () => $server->timeout();
        $timer = Loop::addTimer($config->idleTimeout, $timeout);
        $deadline = Loop::addTimer($config->connectionTimeout, fn () => $server->timeout('Connection time limit exceeded'));
        $connection->on('data', function (#[SensitiveParameter] string $chunk) use ($server, $session, $config, $timeout, &$timer) {
            Loop::cancelTimer($timer);
            $server->receive($chunk);

            if (! $session->isClosed()) {
                $timer = Loop::addTimer($config->idleTimeout, $timeout);
            }
        });
        $connection->on('error', fn () => error_log('SMTP transport error.'));
        $connection->on('close', function () use (&$timer, $deadline) {
            Loop::cancelTimer($timer);
            Loop::cancelTimer($deadline);
        });
        $session->write($server->greeting());
    }
}
