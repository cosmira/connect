<?php

namespace Cosmira\Connect\Tests;

use Cosmira\Connect\Configuration;
use Cosmira\Connect\Listener;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ConfigurationTest extends TestCase
{
    #[DataProvider('invalidLimits')]
    public function test_resource_limits_and_timeouts_must_be_positive(string $name, int $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Configuration(...['onMessage' => fn () => null, $name => $value]);
    }

    public static function invalidLimits(): array
    {
        $cases = [];
        foreach (['maxMessageBytes', 'maxConnections', 'maxRecipients', 'bufferMemoryBytes',
            'maxPendingBytes', 'idleTimeout', 'tlsHandshakeTimeout', 'closeTimeout',
            'connectionTimeout', 'maxAuthAttempts', 'authWindow', 'maxConnectionsPerIp'] as $name) {
            $cases[] = [$name, 0];
            $cases[] = [$name, -1];
        }

        return $cases;
    }

    #[DataProvider('invalidAddresses')]
    public function test_invalid_bind_settings_fail_before_listening(string $address, int $port): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Configuration(fn () => null, address: $address, port: $port);
    }

    public static function invalidAddresses(): array
    {
        return [['127.0.0.1', -1], ['127.0.0.1', 65536], ['not-an-ip', 2525]];
    }

    public function test_an_ephemeral_port_and_ipv6_can_be_configured(): void
    {
        $config = new Configuration(fn () => null, address: '::1', port: 0);
        $this->assertSame('::1', $config->address);
        $this->assertSame(0, $config->port);
    }

    public function test_tcp_listener_cannot_enable_password_authentication_without_tls(): void
    {
        $config = new Configuration(fn () => null, authenticate: fn () => true);
        $this->expectException(LogicException::class);
        new Listener($config);
    }
}
