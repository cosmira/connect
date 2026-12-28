<?php

namespace Cosmira\Connect;

use Cosmira\Connect\Protocol\AuthLimiter;
use Cosmira\Connect\Protocol\AuthLimiterInterface;
use Cosmira\Connect\Protocol\Configuration;
use Cosmira\Connect\Protocol\ProxyProtocol;
use LogicException;
use React\EventLoop\Loop;
use React\EventLoop\TimerInterface;
use React\Socket\ConnectionInterface;
use React\Socket\LimitingServer;
use React\Socket\SecureServer;
use React\Socket\SocketServer;
use SensitiveParameter;

class Listener
{
    private const EVENT_CONNECTION = 'connection';
    private const EVENT_DATA = 'data';
    private const LISTENER_ERROR = 'SMTP listener error.';
    private const HANDSHAKE_ERROR = 'SMTP TLS handshake failed.';
    private const TRANSPORT_ERROR = 'SMTP transport error.';
    private const EVENT_ERROR = 'error';
    private const EVENT_CLOSE = 'close';

    private AuthLimiterInterface $authLimiter;

    /** @var array<string, int> */
    private array $connectionsPerIp = [];
    /** @var array<int, Server> */
    private array $servers = [];
    /** @var array<int, TimerInterface> */
    private array $idleTimers = [];
    /** @var array<int, ConnectionInterface> */
    private array $pending = [];
    private LimitingServer|SecureServer|null $socket = null;
    private bool $shuttingDown = false;

    public function __construct(private Configuration $config)
    {
        if ($config->authenticate !== null && $config->tls === null) {
            throw new LogicException('The TCP listener requires TLS for authentication.');
        }

        if ($config->implicitTls && $config->tls === null) {
            throw new LogicException('Implicit TLS requires a TLS configuration.');
        }

        $this->authLimiter = $config->limiter
            ?? new AuthLimiter($config->maxAuthAttempts, $config->authWindow);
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

    public function listen(): LimitingServer|SecureServer
    {
        $config = $this->config;
        $host = str_contains($config->address, ':')
            ? '['.$config->address.']'
            : $config->address;
        $socket = new LimitingServer(
            new SocketServer($host.':'.$config->port),
            $config->maxConnections,
        );
        $socket->on(
            self::EVENT_ERROR,
            fn () => $this->reportError(self::LISTENER_ERROR, 'listener error'),
        );

        $server = $config->implicitTls
            ? new SecureServer($socket, null, $config->tls?->context() ?? [])
            : $socket;

        if ($config->implicitTls) {
            $server->on(
                self::EVENT_ERROR,
                fn () => $this->reportError(self::HANDSHAKE_ERROR, 'TLS handshake failed'),
            );
        }

        $server->on(
            self::EVENT_CONNECTION,
            fn (ConnectionInterface $connection) => $this->connect($connection),
        );
        $this->socket = $server;
        $this->shuttingDown = false;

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

        $this->shuttingDown = true;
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
        $trusted = $config->trustedProxies !== []
            && $peer !== null
            && ProxyProtocol::trusts($peer, $config->trustedProxies);

        if ($trusted) {
            $this->readProxyHeader($connection);

            return;
        }

        $session = new ReactSession(
            $connection,
            $config->tls,
            $config->closeTimeout,
            $config->tlsTimeout,
        );
        $this->startSession($connection, $session);
    }

    private function readProxyHeader(ConnectionInterface $connection): void
    {
        $config = $this->config;
        $id = spl_object_id($connection);
        $parser = new ProxyProtocol;
        $this->pending[$id] = $connection;
        $handshake = new ProxyHandshake(
            $connection,
            $parser,
            $config->tlsTimeout,
            function (string $remainder) use ($config, $connection, $id, $parser): void {
                unset($this->pending[$id]);
                $session = new ReactSession(
                    $connection,
                    $config->tls,
                    $config->closeTimeout,
                    $config->tlsTimeout,
                    $parser->address(),
                );
                $this->startSession($connection, $session, $remainder);
            },
            function () use ($id): void {
                unset($this->pending[$id]);
                $this->finishShutdown();
            },
        );
        $handshake->start();
    }

    private function startSession(
        ConnectionInterface $connection,
        ReactSession $session,
        string $prefetched = '',
    ): void {
        $peer = $session->getPeerAddress();

        if ($peer === null || ($this->connectionsPerIp[$peer] ?? 0) >= $this->config->maxPerIp) {
            $session->abort();
            $this->finishShutdown();

            return;
        }

        $this->connectionsPerIp[$peer] = ($this->connectionsPerIp[$peer] ?? 0) + 1;
        $server = $this->createServer($session);
        $serverId = spl_object_id($server);
        $this->servers[$serverId] = $server;
        $this->scheduleIdleTimer($serverId, $server);
        $deadline = Loop::addTimer(
            $this->config->sessionTimeout,
            fn () => $server->timeout('Connection time limit exceeded'),
        );
        $connection->on(
            self::EVENT_DATA,
            fn (string $chunk) => $this->onData($serverId, $server, $session, $chunk),
        );
        $connection->on(
            self::EVENT_ERROR,
            fn () => $this->reportError(self::TRANSPORT_ERROR, 'transport error', $session),
        );
        $connection->on(
            self::EVENT_CLOSE,
            fn () => $this->closeSession($serverId, $peer, $deadline, $session),
        );
        $session->write($server->greeting());

        if ($prefetched !== '') {
            $this->onData($serverId, $server, $session, $prefetched);
        }
    }

    private function createServer(ReactSession $session): Server
    {
        $config = $this->config;
        $server = new Server($session, $config, $this->authLimiter);

        if ($config->authenticate !== null) {
            $server->requireAuthentication();
        }

        $context = $config->context($session, ['reason' => 'connection accepted']);
        $config->emit(Configuration::EVENT_CONNECT, $context);
        $config->log('info', 'SMTP connection accepted.', $context);

        return $server;
    }

    private function reportError(
        string $message,
        string $reason,
        ?ReactSession $session = null,
    ): void {
        $config = $this->config;
        $context = $session === null
            ? [
                'peer'         => null,
                'sessionId'    => null,
                'authIdentity' => null,
                'reason'       => $reason,
            ]
            : $config->context($session, ['reason' => $reason]);
        $config->emit(Configuration::EVENT_ERROR, $context);
        $config->log('error', $message, $context);
    }

    private function onData(
        int $serverId,
        Server $server,
        ReactSession $session,
        #[SensitiveParameter] string $chunk,
    ): void {
        $this->cancelIdleTimer($serverId);
        $server->receive($chunk);

        if (! $session->closed) {
            $this->scheduleIdleTimer($serverId, $server);
        }
    }

    private function scheduleIdleTimer(int $serverId, Server $server): void
    {
        $this->idleTimers[$serverId] = Loop::addTimer(
            $this->config->idleTimeout,
            fn () => $server->timeout(),
        );
    }

    private function closeSession(
        int $serverId,
        string $peer,
        TimerInterface $deadline,
        ReactSession $session,
    ): void {
        if (! isset($this->servers[$serverId])) {
            return;
        }

        Loop::cancelTimer($deadline);
        $this->cancelIdleTimer($serverId);
        unset($this->servers[$serverId]);
        $remaining = ($this->connectionsPerIp[$peer] ?? 0) - 1;

        if ($remaining > 0) {
            $this->connectionsPerIp[$peer] = $remaining;
        } else {
            unset($this->connectionsPerIp[$peer]);
        }

        $config = $this->config;
        $reason = $this->shuttingDown ? 'server shutdown' : 'connection closed';
        $context = $config->context($session, ['peer' => $peer, 'reason' => $reason]);
        $config->emit(Configuration::EVENT_CLOSE, $context);
        $config->log('info', 'SMTP connection closed.', $context);
        $this->finishShutdown();
    }

    private function cancelIdleTimer(int $serverId): void
    {
        $timer = $this->idleTimers[$serverId] ?? null;

        if ($timer === null) {
            return;
        }

        Loop::cancelTimer($timer);
        unset($this->idleTimers[$serverId]);
    }

    private function finishShutdown(): void
    {
        if ($this->socket === null && $this->servers === [] && $this->pending === []) {
            Loop::stop();
        }
    }
}
