<?php

namespace Cosmira\Connect\Tests;

use Cosmira\Connect\Connections\ReactSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use React\Socket\ConnectionInterface;

class ReactSessionTest extends TestCase
{
    public function test_normal_replies_have_one_crlf_and_empty_data_replies_are_not_written(): void
    {
        $connection = $this->createMock(ConnectionInterface::class);
        $connection->expects($this->once())->method('write')->with("250 OK\r\n")->willReturn(true);
        $connection->expects($this->never())->method('end');
        $session = new ReactSession($connection);
        $this->assertTrue($session->write('250 OK'));
        $session->write('');
        $session->write(null);
    }

    public function test_closing_reply_ends_the_connection_without_a_second_write(): void
    {
        $connection = $this->createMock(ConnectionInterface::class);
        $connection->expects($this->once())->method('pause');
        $connection->expects($this->once())->method('end')->with("221 Bye\r\n");
        $connection->expects($this->never())->method('write');
        $session = new ReactSession($connection);
        $session->close();
        $session->write('221 Bye');
        $session->abort();
    }

    public function test_abort_clears_identity_and_restores_the_reader_before_closing(): void
    {
        $events = [];
        $connection = $this->createMock(ConnectionInterface::class);
        $connection->expects($this->once())->method('resume')->willReturnCallback(function () use (&$events) {
            $events[] = 'resume';
        });
        $connection->expects($this->once())->method('close')->willReturnCallback(function () use (&$events) {
            $events[] = 'close';
        });
        $connection->expects($this->never())->method('write');
        $session = new ReactSession($connection);
        $session->authenticate('user@example.com');
        $session->setClientHostname('client.example');
        $session->abort();
        $this->assertTrue($session->isClosed());
        $this->assertNull($session->getAuthenticatedIdentity());
        $this->assertNull($session->getClientHostname());
        $this->assertSame(['resume', 'close'], $events);
    }

    #[DataProvider('remoteAddresses')]
    public function test_peer_address_is_extracted_and_normalised(?string $remote, ?string $expected): void
    {
        $connection = $this->createMock(ConnectionInterface::class);
        $connection->method('getRemoteAddress')->willReturn($remote);
        $session = new ReactSession($connection);
        $this->assertSame($expected, $session->getPeerAddress());
    }

    public static function remoteAddresses(): array
    {
        return [
            'ipv4'        => ['tcp://192.0.2.1:40001', '192.0.2.1'],
            'ipv6'        => ['tcp://[2001:db8::1]:40001', '2001:db8::1'],
            'ipv4 mapped' => ['tcp://[::ffff:192.0.2.1]:40001', '192.0.2.1'],
            'domain'      => ['tcp://localhost:2525', null],
            'missing'     => [null, null],
            'unix socket' => ['unix:///tmp/connect.sock', null],
        ];
    }

    public function test_an_explicit_peer_address_overrides_the_transport_address(): void
    {
        $connection = $this->createMock(ConnectionInterface::class);
        $connection->method('getRemoteAddress')->willReturn('tcp://127.0.0.1:40001');
        $session = new ReactSession($connection, peerAddress: '203.0.113.7');
        $this->assertSame('203.0.113.7', $session->getPeerAddress());
    }
}
