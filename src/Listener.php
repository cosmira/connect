<?php

namespace Cosmira\Connect;

use Cosmira\Connect\Connections\ReactSession;
use InvalidArgumentException;
use LogicException;
use React\EventLoop\Loop;
use React\EventLoop\TimerInterface;
use React\Socket\ConnectionInterface;
use React\Socket\LimitingServer;
use React\Socket\SecureServer;
use React\Socket\ServerInterface;
use React\Socket\SocketServer;
use SensitiveParameter;

class Listener
{
    private AuthLimiter $authLimiter;

    /** @var array<string, int> */
    private array $connectionsPerIp = [];
    /** @var array<int, Server> */
    private array $servers = [];
    /** @var array<int, ConnectionInterface> */
    private array $pending = [];
    private ?ServerInterface $socket = null;

    public function __construct(private Configuration $config)
    {
        if ($config->authenticate !== null && $config->tls === null) {
            throw new LogicException('The TCP listener requires TLS for authentication.');
        }

        if ($config->implicitTls && $config->tls === null) {
            throw new LogicException('Implicit TLS requires a TLS configuration.');
        }

        $this->authLimiter = new AuthLimiter($config->maxAuthAttempts, $config->authWindow);
    }

    public function run(): void
    {
        $socket = $this->listen();
        fwrite(STDOUT, 'SMTP listening on '.$socket->getAddress().PHP_EOL);

        $signals = [];

        if (function_exists('pcntl_signal') && function_exists('pcntl_signal_dispatch')) {
            foreach ([SIGTERM, SIGINT] as $signal) {
                $handler = fn () => $this->stop();
                $signals[$signal] = $handler;
                Loop::addSignal($signal, $handler);
            }
        }

        try {
            Loop::run();
        } finally {
            foreach ($signals as $signal => $handler) {
                Loop::removeSignal($signal, $handler);
            }

            $this->stop();
        }
    }

    public function listen(): ServerInterface
    {
        $config = $this->config;
        $address = str_contains($config->address, ':') ? '['.$config->address.']' : $config->address;
        $socket = new LimitingServer(new SocketServer($address.':'.$config->port), $config->maxConnections);
        $socket->on('error', fn () => error_log('SMTP listener error.'));

        $server = $socket;

        if ($config->implicitTls) {
            $server = new SecureServer($socket, null, $config->tls?->context() ?? []);
            $server->on('error', fn () => error_log('SMTP TLS handshake failed.'));
        }

        $server->on('connection', fn (ConnectionInterface $connection) => $this->connect($connection));

        $this->socket = $server;

        return $server;
    }

    public function isRunning(): bool
    {
        return $this->socket !== null;
    }

    public function stop(): void
    {
        if ($this->socket === null && $this->servers === [] && $this->pending === []) {
            return;
        }

        $this->socket?->close();
        $this->socket = null;

        foreach (array_values($this->servers) as $server) {
            $server->shutdown();
        }

        $pending = $this->pending;
        $this->pending = [];

        foreach ($pending as $connection) {
            $connection->close();
        }

        $this->finishShutdown();
    }

    private function connect(ConnectionInterface $connection): void
    {
        $config = $this->config;
        $peer = ReactSession::peerAddress($connection);

        if ($config->trustedProxies !== [] && $peer !== null && ProxyProtocol::trusts($peer, $config->trustedProxies)) {
            $this->readProxyHeader($connection);

            return;
        }

        $this->startSession($connection, new ReactSession($connection, $config->tls, $config->closeTimeout, $config->tlsHandshakeTimeout));
    }

    private function readProxyHeader(ConnectionInterface $connection): void
    {
        $config = $this->config;
        $id = spl_object_id($connection);
        $parser = new ProxyProtocol;
        $this->pending[$id] = $connection;
        /** @var null|TimerInterface $timer */
        $timer = null;
        /** @var null|callable(string): void $onData */
        $onData = null;
        /** @var null|callable(): void $onClose */
        $onClose = null;

        $cleanup = function () use (&$onData, &$onClose, &$timer, $id, $connection): void {
            if ($timer !== null) {
                Loop::cancelTimer($timer);
                $timer = null;
            }

            if ($onData !== null) {
                $connection->removeListener('data', $onData);
            }

            if ($onClose !== null) {
                $connection->removeListener('close', $onClose);
            }

            unset($this->pending[$id]);
        };

        $fail = function () use ($cleanup, $connection): void {
            $cleanup();
            $connection->close();
            $this->finishShutdown();
        };

        $onClose = function () use ($cleanup): void {
            $cleanup();
            $this->finishShutdown();
        };

        $onData = function (#[SensitiveParameter] string $chunk) use ($parser, $connection, $config, $cleanup, $fail): void {
            try {
                $complete = $parser->feed($chunk);
            } catch (InvalidArgumentException) {
                $fail();

                return;
            }

            if (! $complete) {
                return;
            }

            $cleanup();
            $session = new ReactSession(
                $connection,
                $config->tls,
                $config->closeTimeout,
                $config->tlsHandshakeTimeout,
                $parser->address(),
            );
            $this->startSession($connection, $session, $parser->remainder());
        };

        $connection->pause();
        $connection->on('close', $onClose);
        $connection->on('data', $onData);
        $timer = Loop::addTimer($config->tlsHandshakeTimeout, $fail);
        $connection->resume();
    }

    private function startSession(ConnectionInterface $connection, ReactSession $session, string $prefetched = ''): void
    {
        $config = $this->config;
        $peer = $session->getPeerAddress();

        if ($peer === null || ($this->connectionsPerIp[$peer] ?? 0) >= $config->maxConnectionsPerIp) {
            $session->abort();
            $this->finishShutdown();

            return;
        }

        $this->connectionsPerIp[$peer] = ($this->connectionsPerIp[$peer] ?? 0) + 1;
        $server = new Server($session, $config, $this->authLimiter);

        if ($config->authenticate !== null) {
            $server->requireAuthentication();
        }

        $serverId = spl_object_id($server);
        $this->servers[$serverId] = $server;

        $timeout = fn () => $server->timeout();
        $timer = Loop::addTimer($config->idleTimeout, $timeout);
        $deadline = Loop::addTimer($config->connectionTimeout, fn () => $server->timeout('Connection time limit exceeded'));
        $closed = false;

        $onData = function (#[SensitiveParameter] string $chunk) use ($server, $session, $config, $timeout, &$timer): void {
            Loop::cancelTimer($timer);
            $server->receive($chunk);

            if (! $session->isClosed()) {
                $timer = Loop::addTimer($config->idleTimeout, $timeout);
            }
        };

        $connection->on('data', $onData);
        $connection->on('error', fn () => error_log('SMTP transport error.'));
        $connection->on('close', function () use (&$closed, &$timer, $deadline, $serverId, $peer): void {
            if ($closed) {
                return;
            }

            $closed = true;
            Loop::cancelTimer($timer);
            Loop::cancelTimer($deadline);
            unset($this->servers[$serverId]);

            if (($this->connectionsPerIp[$peer] ?? 0) > 0 && --$this->connectionsPerIp[$peer] === 0) {
                unset($this->connectionsPerIp[$peer]);
            }

            $this->finishShutdown();
        });

        $session->write($server->greeting());

        if ($prefetched !== '') {
            $onData($prefetched);
        }
    }

    private function finishShutdown(): void
    {
        if ($this->socket === null && $this->servers === [] && $this->pending === []) {
            Loop::stop();
        }
    }
}
