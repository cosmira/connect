<?php

namespace Cosmira\Connect\Laravel\Server;

use Closure;
use Cosmira\Connect\Configuration;
use Cosmira\Connect\Laravel\Contracts\AuthenticationHandler;
use Cosmira\Connect\Laravel\Contracts\MessageHandler;
use Cosmira\Connect\Laravel\Contracts\RecipientHandler;
use Cosmira\Connect\Laravel\Handlers\LogMessageHandler;
use Cosmira\Connect\Listener;
use Cosmira\Connect\Tls;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

class ConnectManager
{
    public function __construct(
        private Container $container,
        private Repository $config,
    ) {}

    public function configuration(array $overrides = []): Configuration
    {
        $config = array_replace_recursive($this->config->get('connect', []), $overrides);
        $handlers = $config['handlers'] ?? [];
        $logging = $config['logging'] ?? [];
        $level = (string) ($logging['level'] ?? 'info');

        return new Configuration(
            onMessage: $this->messageHandler($handlers, $level),
            acceptRecipient: $this->recipientHandler($handlers),
            authenticate: $this->authenticationHandler($handlers),
            hostname: (string) $config['hostname'],
            tls: $this->tls($config['tls'] ?? []),
            address: (string) $config['address'],
            port: (int) $config['port'],
            maxConnections: (int) $config['max_connections'],
            maxConnectionsPerIp: (int) $config['max_connections_per_ip'],
            maxRecipients: (int) $config['max_recipients'],
            maxMessageBytes: (int) $config['max_message_bytes'],
            bufferMemoryBytes: (int) $config['buffer_memory_bytes'],
            maxPendingBytes: (int) $config['max_pending_bytes'],
            idleTimeout: (int) $config['idle_timeout'],
            tlsHandshakeTimeout: (int) $config['tls_handshake_timeout'],
            closeTimeout: (int) $config['close_timeout'],
            connectionTimeout: (int) $config['connection_timeout'],
            maxAuthAttempts: (int) $config['max_auth_attempts'],
            authWindow: (int) $config['auth_window'],
        );
    }

    public function listener(array $overrides = []): Listener
    {
        return new Listener($this->configuration($overrides));
    }

    public function logger(): LoggerInterface
    {
        if (! $this->config->get('connect.logging.enabled', true)) {
            return new NullLogger;
        }

        $channel = $this->config->get('connect.logging.channel');

        if (is_string($channel) && $channel !== '' && $this->container->bound('log')) {
            return $this->container->make('log')->channel($channel);
        }

        return $this->container->make(LoggerInterface::class);
    }

    private function tls(array $tls): ?Tls
    {
        $certificate = $tls['certificate'] ?? null;
        $privateKey = $tls['private_key'] ?? null;

        if (! $certificate && ! $privateKey) {
            return null;
        }

        if (! $certificate || ! $privateKey) {
            throw new InvalidArgumentException(
                'Both the TLS certificate and private key are required.',
            );
        }

        return new Tls($certificate, $privateKey, $tls['passphrase'] ?? '');
    }

    private function messageHandler(array $handlers, string $level): Closure
    {
        if (! array_key_exists('message', $handlers)) {
            return $this->resolveHandler(
                new LogMessageHandler($this->logger(), $level),
                MessageHandler::class,
                'handle',
            );
        }

        $handler = $handlers['message'];

        if ($handler === null) {
            throw new InvalidArgumentException(
                'Configure a message handler in connect.handlers.message.',
            );
        }

        if ($handler === LogMessageHandler::class) {
            $handler = new LogMessageHandler($this->logger(), $level);
        }

        return $this->resolveHandler($handler, MessageHandler::class, 'handle');
    }

    private function recipientHandler(array $handlers): ?Closure
    {
        $handler = $handlers['recipient'] ?? null;

        if ($handler === null) {
            return null;
        }

        return $this->resolveHandler($handler, RecipientHandler::class, 'accept');
    }

    private function authenticationHandler(array $handlers): ?Closure
    {
        $handler = $handlers['authenticate'] ?? null;

        if ($handler === null) {
            return null;
        }

        return $this->resolveHandler($handler, AuthenticationHandler::class, 'authenticate');
    }

    private function resolveHandler(mixed $handler, string $contract, string $method): Closure
    {
        $resolved = is_string($handler) && class_exists($handler)
            ? $this->container->make($handler)
            : $handler;

        if ($resolved instanceof $contract) {
            return Closure::fromCallable([$resolved, $method]);
        }

        if (is_callable($resolved)) {
            return Closure::fromCallable($resolved);
        }

        throw new InvalidArgumentException(sprintf(
            'Handler [%s] must be callable or implement [%s].',
            get_debug_type($resolved),
            $contract,
        ));
    }
}
