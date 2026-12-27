<?php

namespace Cosmira\Connect\Tests;

use Cosmira\Connect\Configuration;
use Cosmira\Connect\Connections\ReactSession;
use Cosmira\Connect\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use RuntimeException;

class ProductionSafetyTest extends TestCase
{
    public function test_disconnect_discards_incomplete_data_without_delivery(): void
    {
        $connection = new SlowConnection;
        $connection->writeResults = [];
        $session = new ReactSession($connection);
        $server = new Server($session, new Configuration(function () {
            $this->fail('A disconnected transaction must never reach storage.');
        }, bufferMemoryBytes: 1));
        $server->receive("EHLO client.example\r\nMAIL FROM:<>\r\nRCPT TO:<user@example.com>\r\nDATA\r\nbody\r\n");
        $this->assertSame("body\r\n", $session->getMessage());
        $connection->close();
        $this->assertTrue($session->isClosed());
        $this->assertSame('', $session->getMessage());
        $this->assertNull($session->getSender());
        $this->assertSame([], $session->getRecipients());
        $server->receive(".\r\nNOOP\r\n");
        $this->assertCount(4, $connection->writes);
    }

    public function test_post_data_rejection_preserves_a_backpressured_acceptance_reply(): void
    {
        $connection = new SlowConnection;
        $connection->writeResults = [true, true, true, true, false];
        $session = new ReactSession($connection);
        $delivered = 0;
        $server = new Server($session, new Configuration(function () use (&$delivered) {
            $delivered++;
        }));

        try {
            $server->receive("EHLO client.example\r\nMAIL FROM:<>\r\nRCPT TO:<user@example.com>\r\nDATA\r\nbody\r\n.\r\nNOOP\r\n");
            $this->assertSame(1, $delivered);
            $this->assertSame("250 2.0.0 Message received\r\n", $connection->writes[4]);
            $this->assertCount(5, $connection->writes);
            $this->assertTrue($connection->paused);
            $this->assertFalse($connection->ended);
            $connection->drain();
            $this->assertSame("250 2.0.0 OK\r\n", $connection->writes[5]);
            $this->assertCount(6, $connection->writes);
            $this->assertFalse($connection->paused);
        } finally {
            $connection->close();
        }
    }

    public function test_backpressure_stops_parsing_and_drain_resumes_without_losing_commands(): void
    {
        $connection = new SlowConnection;
        $server = new Server(new ReactSession($connection), new Configuration(fn () => null));
        $server->receive("NOOP\r\nNOOP\r\nQUIT\r\n");
        $this->assertSame(["250 2.0.0 OK\r\n"], $connection->writes);
        $this->assertTrue($connection->paused);
        $connection->drain();
        $this->assertSame(["250 2.0.0 OK\r\n", "250 2.0.0 OK\r\n", "221 2.0.0 Bye\r\n"], $connection->writes);
        $this->assertTrue($connection->ended);
        $connection->close();
    }

    public function test_drain_does_not_resume_input_if_buffered_commands_block_output_again(): void
    {
        $connection = new SlowConnection;
        $connection->writeResults = [false, false, true];
        $server = new Server(new ReactSession($connection), new Configuration(fn () => null));
        $server->receive(str_repeat("NOOP\r\n", 3));
        $connection->drain();
        $this->assertCount(2, $connection->writes);
        $this->assertTrue($connection->paused);
        $connection->drain();
        $this->assertCount(3, $connection->writes);
        $this->assertFalse($connection->paused);
        $connection->close();
    }

    public function test_excess_input_while_backpressured_is_aborted(): void
    {
        $connection = new SlowConnection;
        $server = new Server(new ReactSession($connection), new Configuration(fn () => null));
        $server->receive("NOOP\r\n");
        $server->receive(str_repeat("NOOP\r\n", 12000));
        $this->assertTrue($connection->closed);
        $this->assertCount(1, $connection->writes);
    }

    public function test_configured_pending_input_limit_is_enforced(): void
    {
        $connection = new SlowConnection;
        $server = new Server(new ReactSession($connection), new Configuration(fn () => null, maxPendingBytes: 12));
        $server->receive("NOOP\r\n");
        $server->receive(str_repeat("NOOP\r\n", 3));
        $this->assertTrue($connection->closed);
        $this->assertCount(1, $connection->writes);
    }

    #[Group('integration')]
    public function test_graceful_close_has_a_deadline_for_a_non_reading_peer(): void
    {
        $connection = new SlowConnection;
        $connection->on('close', fn () => Loop::stop());
        $session = new ReactSession($connection, closeTimeout: 1);
        $session->close();
        $session->write('221 Bye');
        $this->assertFalse($connection->closed);
        $guard = Loop::addTimer(10, function () use ($connection) {
            Loop::stop();
            $this->assertTrue($connection->closed, 'Graceful close did not abort after its deadline.');
        });

        try {
            Loop::run();
            $this->assertTrue($connection->closed);
        } finally {
            Loop::cancelTimer($guard);
        }
    }

    #[DataProvider('failingCallbacks')]
    public function test_pipelined_auth_credentials_never_appear_in_callback_error_logs(string $failure): void
    {
        $path = tempnam(sys_get_temp_dir(), 'connect-log-');
        $previousLog = ini_set('error_log', $path);
        $previousArgs = ini_set('zend.exception_ignore_args', '0');
        $previousLength = ini_set('zend.exception_string_param_max_len', '1000');

        try {
            $session = new TlsSession;
            $fail = fn () => throw new RuntimeException('provider disclosed test-secret');
            $server = new Server($session, new Configuration($failure === 'storage' ? $fail : fn () => null, acceptRecipient: $failure === 'recipient' ? $fail : null, authenticate: fn () => true));
            $server->handle('EHLO before.example');
            $server->handle('STARTTLS');
            $session->completeHandshake();
            $server->handle('EHLO after.example');
            $server->handle('AUTH LOGIN');
            $server->handle(base64_encode('user@example.com'));
            $incoming = function (string $chunk) use ($server): void {
                $server->receive($chunk);
            };
            $incoming(base64_encode('test-secret')."\r\nMAIL FROM:<>\r\nRCPT TO:<user@example.com>\r\nDATA\r\n.\r\n");
            $log = file_get_contents($path);
            $this->assertNotSame('', $log);
            $this->assertStringNotContainsString('test-secret', $log);
            $this->assertStringNotContainsString(base64_encode('test-secret'), $log);
            $this->assertStringNotContainsString('Stack trace', $log);
        } finally {
            ini_set('error_log', $previousLog);
            ini_set('zend.exception_ignore_args', $previousArgs);
            ini_set('zend.exception_string_param_max_len', $previousLength);
            unlink($path);
        }
    }

    public static function failingCallbacks(): array
    {
        return [['recipient'], ['storage']];
    }

    public function test_parallel_valid_data_does_not_exhaust_a_32_mib_process(): void
    {
        $process = proc_open([PHP_BINARY, '-d', 'memory_limit=32M', __DIR__.'/fixtures/buffered-messages.php'],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $error);
        $this->assertSame('4 buffered messages', trim($output));
    }
}
