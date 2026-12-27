<?php

namespace Cosmira\Connect\Laravel;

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

        return new Configuration(
            onMessage: $this->messageHandler($config),
            acceptRecipient: $this->recipientHandler($config),
            authenticate: $this->authenticationHandler($config),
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
            throw new InvalidArgumentException('Both the TLS certificate and private key are required.');
        }

        return new Tls($certificate, $privateKey, $tls['passphrase'] ?? '');
    }

    private function messageHandler(array $config): Closure
    {
        $handler = array_key_exists('message', $config['handlers'] ?? [])
            ? $config['handlers']['message']
            : LogMessageHandler::class;

        if ($handler === null) {
            throw new InvalidArgumentException('Configure a message handler in connect.handlers.message.');
        }

        if ($handler === LogMessageHandler::class) {
            $handler = new LogMessageHandler(
                $this->logger(),
                (string) ($config['logging']['level'] ?? 'info'),
            );
        }

        return $this->resolveHandler($handler, MessageHandler::class, 'handle');
    }

    private function recipientHandler(array $config): ?Closure
    {
        $handler = $config['handlers']['recipient'] ?? null;

        return $handler === null ? null : $this->resolveHandler($handler, RecipientHandler::class, 'accept');
    }

    private function authenticationHandler(array $config): ?Closure
    {
        $handler = $config['handlers']['authenticate'] ?? null;

        return $handler === null ? null : $this->resolveHandler($handler, AuthenticationHandler::class, 'authenticate');
    }

    private function resolveHandler(mixed $handler, string $contract, string $method): Closure
    {
        if (is_string($handler) && class_exists($handler)) {
            $handler = $this->container->make($handler);
        }

        if ($handler instanceof $contract) {
            return Closure::fromCallable([$handler, $method]);
        }

        if (is_callable($handler)) {
            return Closure::fromCallable($handler);
        }

        throw new InvalidArgumentException(sprintf(
            'Handler [%s] must be callable or implement [%s].',
            get_debug_type($handler),
            $contract,
        ));
    }
}
