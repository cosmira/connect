<?php

namespace Cosmira\Connect\Tests;

use Cosmira\Connect\Connections\ReactSession;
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
}
