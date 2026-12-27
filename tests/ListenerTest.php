<?php

namespace Cosmira\Connect\Tests;

use Cosmira\Connect\Configuration;
use Cosmira\Connect\IncomingMessage;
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

    public function test_trusted_proxy_header_supplies_the_client_address_for_limits_and_trace_headers(): void
    {
        $messages = [];
        $listener = new Listener(new Configuration(
            function (IncomingMessage $message) use (&$messages): void {
                $messages[] = $message;
            },
            port: 0,
            maxConnectionsPerIp: 1,
            trustedProxies: ['127.0.0.1'],
        ));
        $socket = $listener->listen();
        $connections = [];

        try {
            $first = $this->proxyConnection('tcp://127.0.0.1:40000');
            $connections[] = $first;
            $socket->emit('connection', [$first]);
            $this->assertSame([], $first->writes, 'The greeting must wait for the PROXY header.');
            $first->emit('data', ["PROXY TCP4 203.0.113.7 127.0.0.1 5555 2525\r\nEHLO client.example\r\n"]);

            $this->assertCount(2, $first->writes);
            $this->assertStringStartsWith('220 ', $first->writes[0]);
            $this->assertStringStartsWith('250-', $first->writes[1]);

            $first->emit('data', ["MAIL FROM:<sender@example.com>\r\nRCPT TO:<recipient@example.com>\r\nDATA\r\n"]);
            $this->assertSame("250 2.1.0 Ok\r\n", $first->writes[2]);
            $this->assertSame("250 2.1.5 Ok\r\n", $first->writes[3]);
            $this->assertStringStartsWith('354 3.0.0 ', $first->writes[4]);
            $first->emit('data', ["Subject: Proxy\r\n\r\nbody\r\n.\r\nQUIT\r\n"]);
            $this->assertSame("250 2.0.0 Message received\r\n", $first->writes[5]);
            $this->assertSame("221 2.0.0 Bye\r\n", $first->writes[6]);

            $this->assertCount(1, $messages);
            $this->assertSame('203.0.113.7', $messages[0]->peerAddress);
            $this->assertStringStartsWith("Received: from client.example ([203.0.113.7])\r\n", $messages[0]->content);

            $blocked = $this->proxyConnection('tcp://127.0.0.1:40001');
            $connections[] = $blocked;
            $socket->emit('connection', [$blocked]);
            $blocked->emit('data', ["PROXY TCP4 203.0.113.7 127.0.0.1 5556 2525\r\nEHLO blocked.example\r\n"]);
            $this->assertTrue($blocked->closed);
            $this->assertSame([], $blocked->writes);

            $other = $this->proxyConnection('tcp://127.0.0.1:40002');
            $connections[] = $other;
            $socket->emit('connection', [$other]);
            $other->emit('data', ["PROXY TCP4 203.0.113.8 127.0.0.1 5557 2525\r\nEHLO other.example\r\n"]);
            $this->assertFalse($other->closed);
            $this->assertCount(2, $other->writes);
        } finally {
            foreach ($connections as $connection) {
                if (! $connection->closed) {
                    $connection->close();
                }
            }
            $socket->close();
        }
    }

    public function test_trusted_proxy_v2_and_unknown_headers_are_handled_before_smtp(): void
    {
        $listener = new Listener(new Configuration(fn () => null, port: 0, maxConnectionsPerIp: 1, trustedProxies: ['127.0.0.1']));
        $socket = $listener->listen();
        $connections = [];

        try {
            $v2 = "\r\n\r\n\x00\r\nQUIT\n".chr(0x21).chr(0x11).pack('n', 12)
                .inet_pton('203.0.113.9').inet_pton('127.0.0.1').pack('nn', 5555, 2525);
            $first = $this->proxyConnection('tcp://127.0.0.1:40000');
            $connections[] = $first;
            $socket->emit('connection', [$first]);
            $first->emit('data', [$v2."EHLO v2.example\r\n"]);
            $this->assertCount(2, $first->writes);
            $this->assertStringStartsWith('220 ', $first->writes[0]);
            $this->assertStringStartsWith('250-', $first->writes[1]);

            $sameClient = $this->proxyConnection('tcp://127.0.0.1:40001');
            $connections[] = $sameClient;
            $socket->emit('connection', [$sameClient]);
            $sameClient->emit('data', [$v2."EHLO duplicate.example\r\n"]);
            $this->assertTrue($sameClient->closed);
            $this->assertSame([], $sameClient->writes);

            $unknown = $this->proxyConnection('tcp://127.0.0.1:40002');
            $connections[] = $unknown;
            $socket->emit('connection', [$unknown]);
            $unknown->emit('data', ["PROXY UNKNOWN\r\nEHLO unknown.example\r\n"]);
            $this->assertFalse($unknown->closed);
            $this->assertCount(2, $unknown->writes);

            $unknownDuplicate = $this->proxyConnection('tcp://127.0.0.1:40003');
            $connections[] = $unknownDuplicate;
            $socket->emit('connection', [$unknownDuplicate]);
            $unknownDuplicate->emit('data', ["PROXY UNKNOWN\r\nEHLO duplicate-unknown.example\r\n"]);
            $this->assertTrue($unknownDuplicate->closed);
            $this->assertSame([], $unknownDuplicate->writes, 'UNKNOWN must fall back to the real peer address for limits.');
        } finally {
            foreach ($connections as $connection) {
                if (! $connection->closed) {
                    $connection->close();
                }
            }
            $socket->close();
        }
    }

    public function test_malformed_proxy_header_closes_without_a_greeting(): void
    {
        $listener = new Listener(new Configuration(fn () => null, port: 0, trustedProxies: ['127.0.0.1']));
        $socket = $listener->listen();
        $connection = $this->proxyConnection('tcp://127.0.0.1:40000');

        try {
            $socket->emit('connection', [$connection]);
            $connection->emit('data', ["PROXY TCP4 broken\r\n"]);
            $this->assertTrue($connection->closed);
            $this->assertSame([], $connection->writes);
        } finally {
            $socket->close();
        }
    }

    public function test_untrusted_peer_cannot_spoof_the_client_address(): void
    {
        $listener = new Listener(new Configuration(fn () => null, port: 0, maxConnectionsPerIp: 1, trustedProxies: ['127.0.0.1']));
        $socket = $listener->listen();
        $connections = [];

        try {
            $first = $this->proxyConnection('tcp://198.51.100.20:40000');
            $connections[] = $first;
            $socket->emit('connection', [$first]);
            $this->assertCount(1, $first->writes);
            $first->emit('data', ["PROXY TCP4 203.0.113.7 127.0.0.1 5555 2525\r\n"]);
            $this->assertCount(2, $first->writes);
            $this->assertStringStartsWith('500 5.5.2 ', $first->writes[1]);
            $this->assertFalse($first->closed);

            $second = $this->proxyConnection('tcp://198.51.100.20:40001');
            $connections[] = $second;
            $socket->emit('connection', [$second]);
            $this->assertTrue($second->closed);
            $this->assertSame([], $second->writes);
        } finally {
            foreach ($connections as $connection) {
                if (! $connection->closed) {
                    $connection->close();
                }
            }
            $socket->close();
        }
    }

    public function test_disabled_proxy_protocol_never_parses_a_header(): void
    {
        $listener = new Listener(new Configuration(fn () => null, port: 0));
        $socket = $listener->listen();
        $connection = $this->proxyConnection('tcp://127.0.0.1:40000');

        try {
            $socket->emit('connection', [$connection]);
            $this->assertCount(1, $connection->writes);
            $connection->emit('data', ["PROXY TCP4 203.0.113.7 127.0.0.1 5555 2525\r\n"]);
            $this->assertCount(2, $connection->writes);
            $this->assertStringStartsWith('500 5.5.2 ', $connection->writes[1]);
            $this->assertFalse($connection->closed);
        } finally {
            $connection->close();
            $socket->close();
        }
    }

    public function test_graceful_shutdown_notifies_active_and_pending_connections(): void
    {
        $listener = new Listener(new Configuration(fn () => null, port: 0, maxConnectionsPerIp: 10, trustedProxies: ['127.0.0.1']));
        $this->assertFalse($listener->isRunning());
        $listener->stop();
        $this->assertFalse($listener->isRunning());
        $socket = $listener->listen();
        $this->assertTrue($listener->isRunning());

        $active = $this->proxyConnection('tcp://127.0.0.1:40000');
        $pending = $this->proxyConnection('tcp://127.0.0.1:40001');

        try {
            $socket->emit('connection', [$active]);
            $active->emit('data', ["PROXY TCP4 203.0.113.7 127.0.0.1 5555 2525\r\nEHLO active.example\r\n"]);
            $socket->emit('connection', [$pending]);
            $this->assertCount(2, $active->writes);
            $this->assertSame([], $pending->writes);

            $listener->stop();

            $this->assertFalse($listener->isRunning());
            $this->assertTrue($active->ended);
            $this->assertStringEndsWith("421 4.3.2 Server shutting down\r\n", $active->writes[2]);
            $this->assertTrue($pending->closed);
            $this->assertSame([], $pending->writes);

            $active->close();
            $listener->stop();
            $this->assertFalse($listener->isRunning());
        } finally {
            if (! $pending->closed) {
                $pending->close();
            }
            if (! $active->closed) {
                $active->close();
            }
        }
    }

    public function test_sigterm_drains_active_session_with_421_and_stops_the_process(): void
    {
        if (! function_exists('proc_open') || ! function_exists('posix_kill') || ! function_exists('pcntl_signal')) {
            $this->markTestSkipped('proc_open, posix and pcntl are required for the signal test.');
        }

        $configPath = sys_get_temp_dir().'/connect-shutdown-'.bin2hex(random_bytes(8)).'.php';
        file_put_contents($configPath, '<?php return new \\Cosmira\\Connect\\Configuration(port: 0, onMessage: fn () => null);');
        $process = proc_open(
            [PHP_BINARY, __DIR__.'/fixtures/listen.php', dirname(__DIR__).'/vendor/autoload.php', $configPath],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
        );

        $this->assertIsResource($process);
        $client = null;

        try {
            $read = [$pipes[1]];
            $write = $except = [];
            $this->assertSame(1, stream_select($read, $write, $except, 5), 'SMTP listener did not start.');
            $line = fgets($pipes[1]);
            $this->assertStringStartsWith('SMTP listening on tcp://127.0.0.1:', $line);
            $address = trim(substr($line, strlen('SMTP listening on ')));

            $client = stream_socket_client($address, $error, $message, 5);
            $this->assertIsResource($client, $message);
            stream_set_timeout($client, 5);
            $this->assertStringStartsWith('220 ', fgets($client, 16384));
            $this->assertSame(strlen("EHLO shutdown.example\r\n"), fwrite($client, "EHLO shutdown.example\r\n"));
            $ehlo = '';

            do {
                $line = fgets($client, 16384);
                $ehlo .= $line;
            } while (str_starts_with($line, '250-'));

            $this->assertStringStartsWith('250-', $ehlo);

            posix_kill(proc_get_status($process)['pid'], SIGTERM);

            $this->assertSame("421 4.3.2 Server shutting down\r\n", fgets($client, 16384));
            $this->assertFalse(fgets($client, 16384));
            fclose($client);
            $client = null;

            $deadline = microtime(true) + 5;
            while (proc_get_status($process)['running'] && microtime(true) < $deadline) {
                usleep(50_000);
            }

            $status = proc_get_status($process);
            $this->assertFalse($status['running'], 'Listener did not stop after SIGTERM.');
            $this->assertSame(0, $status['exitcode']);
        } finally {
            if (is_resource($client)) {
                fclose($client);
            }
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            if (is_resource($process)) {
                if (proc_get_status($process)['running']) {
                    proc_terminate($process);
                }
                proc_close($process);
            }
            @unlink($configPath);
        }
    }

    private function proxyConnection(string $remoteAddress): SlowConnection
    {
        $connection = new class($remoteAddress) extends SlowConnection
        {
            public function __construct(private ?string $address) {}

            public function getRemoteAddress(): ?string
            {
                return $this->address;
            }
        };
        $connection->writeResults = [];

        return $connection;
    }
}
