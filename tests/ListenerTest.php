<?php

namespace Cosmira\Connect\Tests;

use Cosmira\Connect\Configuration;
use Cosmira\Connect\Listener;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('integration')]
class ListenerTest extends TestCase
{
    #[DataProvider('peers')]
    public function test_peer_limits_are_independent_and_release_slots_on_close(string $peer, string $otherPeer): void
    {
        $socket = (new Listener(new Configuration(fn () => null, port: 0, maxConnectionsPerIp: 1)))->listen();
        $connections = [];
        $connect = function (?string $address) use ($socket, &$connections): SlowConnection {
            $connection = new class($address) extends SlowConnection
            {
                public function __construct(private ?string $address) {}

                public function getRemoteAddress(): ?string
                {
                    return $this->address;
                }
            };
            $connection->writeResults = [];
            $connections[] = $connection;
            $socket->emit('connection', [$connection]);

            return $connection;
        };

        try {
            $first = $connect($peer);
            $this->assertCount(1, $first->writes);
            $rejected = $connect($peer);
            $this->assertTrue($rejected->closed);
            $this->assertSame([], $rejected->writes, 'Over-limit peers must close before the SMTP greeting.');

            $other = $connect($otherPeer);
            $this->assertFalse($other->closed);
            $this->assertCount(1, $other->writes);

            $first->close();
            $first->close();
            $replacement = $connect($peer);
            $this->assertFalse($replacement->closed);
            $this->assertCount(1, $replacement->writes);
            $this->assertTrue($connect($peer)->closed, 'Repeated close must not free another slot.');

            $unknown = $connect(null);
            $this->assertTrue($unknown->closed);
            $this->assertSame([], $unknown->writes);
        } finally {
            foreach ($connections as $connection) {
                $connection->close();
            }
            $socket->close();
        }
    }

    public static function peers(): array
    {
        return [
            ['tcp://192.0.2.1:40001', 'tcp://192.0.2.2:40002'],
            ['tcp://[2001:db8::1]:40001', 'tcp://[2001:db8::2]:40002'],
        ];
    }
}
