<?php

namespace Cosmira\Connect\Tests;

use Cosmira\Connect\Listener;
use Cosmira\Connect\Protocol\Configuration;
use Cosmira\Connect\Protocol\IncomingMessage;
use Cosmira\Connect\Server;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('integration')]
class ObservabilityTest extends TestCase
{
    public function test_listener_logs_and_counts_connection_lifecycle(): void
    {
        $logger = new RecordingLogger;
        $events = [];
        $config = new Configuration(
            fn () => null,
            logger: $logger,
            onEvent: function (string $event, array $context) use (&$events): void {
                $events[] = [$event, $context];
            },
            port: 0,
        );
        $listener = new Listener($config);
        $socket = $listener->listen();
        $connection = $this->connection('tcp://192.0.2.10:40000');

        try {
            $socket->emit('connection', [$connection]);
            $this->assertCount(1, $connection->writes);
            $this->assertSame(['connect'], array_column($events, 0));
            $this->assertSame('info', $logger->records[0]['level']);
            $this->assertSame('SMTP connection accepted.', $logger->records[0]['message']);
            $this->assertSame('192.0.2.10', $logger->records[0]['context']['peer']);
            $this->assertNull($logger->records[0]['context']['authIdentity']);
            $this->assertSame('connection accepted', $logger->records[0]['context']['reason']);
            $this->assertIsInt($logger->records[0]['context']['sessionId']);
            $this->assertSame(1, $config->metrics()->snapshot()['connectionsAccepted']);
            $this->assertSame(1, $config->metrics()->snapshot()['activeConnections']);

            $connection->close();

            $snapshot = $config->metrics()->snapshot();
            $this->assertSame(['connect', 'close'], array_column($events, 0));
            $this->assertSame(1, $snapshot['connectionsAccepted']);
            $this->assertSame(1, $snapshot['connectionsClosed']);
            $this->assertSame(0, $snapshot['activeConnections']);
            $close = $logger->records[1];
            $this->assertSame('info', $close['level']);
            $this->assertSame('SMTP connection closed.', $close['message']);
            $this->assertSame('192.0.2.10', $close['context']['peer']);
            $this->assertNull($close['context']['authIdentity']);
            $this->assertSame('connection closed', $close['context']['reason']);
        } finally {
            $connection->close();
            $socket->close();
        }
    }

    public function test_session_events_logs_and_metrics_never_expose_credentials(): void
    {
        $logger = new RecordingLogger;
        $events = [];
        $messages = [];
        $config = new Configuration(
            function (IncomingMessage $message) use (&$messages): void {
                $messages[] = $message;
            },
            acceptRecipient: fn (string $recipient): bool => $recipient === 'recipient@example.com',
            authenticate: fn (string $username, string $password): bool => $username === 'user@example.com'
                && $password === 'secret',
            logger: $logger,
            onEvent: function (string $event, array $context) use (&$events): void {
                $events[] = [$event, $context];
            },
        );
        $session = new TlsSession;
        $server = new Server($session, $config);
        $server->handle('EHLO before.example');
        $server->handle('STARTTLS');
        $session->completeHandshake();
        $server->handle('EHLO after.example');

        $this->assertStringStartsWith(
            '535 ',
            $server->handle('AUTH PLAIN '.base64_encode("\0user@example.com\0wrong-secret")),
        );
        $this->assertStringStartsWith(
            '235 ',
            $server->handle('AUTH PLAIN '.base64_encode("\0user@example.com\0secret")),
        );

        $server->handle('MAIL FROM:<sender@example.com>');
        $this->assertStringStartsWith('550 ', $server->handle('RCPT TO:<blocked@example.com>'));
        $server->handle('RCPT TO:<recipient@example.com>');
        $server->handle('DATA');
        $server->handle('Body');
        $server->handle('.');
        $server->timeout('Idle timeout');

        $this->assertCount(1, $messages);
        $snapshot = $config->metrics()->snapshot();
        $this->assertSame(1, $snapshot['messagesAccepted']);
        $this->assertSame(1, $snapshot['recipientsRejected']);
        $this->assertSame(1, $snapshot['authFailures']);
        $this->assertSame(1, $snapshot['authSuccesses']);
        $this->assertSame(1, $snapshot['timeouts']);
        $this->assertSame(
            ['auth', 'auth', 'recipient.rejected', 'message', 'timeout'],
            array_column($events, 0),
        );

        $failure = $logger->records[0]['context'];
        $this->assertSame('warning', $logger->records[0]['level']);
        $this->assertFalse($failure['success']);
        $this->assertSame('user@example.com', $failure['username']);
        $this->assertSame('invalid credentials', $failure['reason']);
        $this->assertArrayHasKey('peer', $failure);
        $this->assertArrayHasKey('sessionId', $failure);
        $this->assertArrayHasKey('authIdentity', $failure);

        $success = $logger->records[1]['context'];
        $this->assertSame('info', $logger->records[1]['level']);
        $this->assertTrue($success['success']);
        $this->assertSame('user@example.com', $success['authIdentity']);
        $this->assertSame('user@example.com', $success['username']);

        $rejected = $logger->records[2]['context'];
        $this->assertSame('blocked@example.com', $rejected['recipient']);
        $this->assertSame('rejected by recipient policy', $rejected['reason']);

        $accepted = $logger->records[3]['context'];
        $this->assertSame('sender@example.com', $accepted['sender']);
        $this->assertSame(1, $accepted['recipients']);

        $timeout = $logger->records[4]['context'];
        $this->assertSame('info', $logger->records[4]['level']);
        $this->assertSame('Idle timeout', $timeout['reason']);

        foreach ($logger->records as $record) {
            $this->assertStringNotContainsString('secret', json_encode($record) ?: '');
        }
    }

    public function test_event_callback_must_be_callable(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Configuration(fn () => null, onEvent: 'not-a-callable');
    }

    private function connection(string $remoteAddress): SlowConnection
    {
        $connection = new class($remoteAddress) extends SlowConnection
        {
            public function __construct(private string $remoteAddress) {}

            public function getRemoteAddress(): ?string
            {
                return $this->remoteAddress;
            }
        };
        $connection->writeResults = [];

        return $connection;
    }
}
