<?php

namespace Cosmira\Connect\Tests;

use Cosmira\Connect\Configuration;
use Cosmira\Connect\Connections\LocalSession;
use Cosmira\Connect\Connections\Session;
use Cosmira\Connect\IncomingMessage;
use Cosmira\Connect\Server;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class SmtpServerTest extends TestCase
{
    private const EHLO = "250-localhost\r\n250-PIPELINING\r\n250-SIZE 10485760\r\n250-ENHANCEDSTATUSCODES\r\n250-8BITMIME\r\n250 SMTPUTF8";

    use AssertsErrorLogs;
    use ReadsReceivedMessages;

    private LocalSession $session;
    private Server $server;
    private array $messages = [];

    protected function setUp(): void
    {
        $this->session = new LocalSession;
        $this->server = new Server($this->session, new Configuration(function (IncomingMessage $message) {
            $this->messages[] = [$message->sender, $message->recipients, $this->originalContent($message)];
        }));
    }

    private function beginMessage(string $sender = 'sender@example.com'): void
    {
        $this->assertStringStartsWith('250-', $this->server->handle('EHLO client.example'));
        $this->assertSame('250 2.1.0 Ok', $this->server->handle("MAIL FROM:<$sender>"));
        $this->assertSame('250 2.1.5 Ok', $this->server->handle('RCPT TO:<recipient@example.com>'));
        $this->assertStringStartsWith('354 ', $this->server->handle('DATA'));
    }

    public function test_message_is_accepted_only_after_the_terminating_dot(): void
    {
        $this->beginMessage();
        $responses = $this->session->responses;
        $this->assertSame('', $this->server->handle('Subject: A message'));
        $this->assertSame('', $this->server->handle(''));
        $this->assertSame('', $this->server->handle('QUIT'));
        $this->assertSame([], $this->messages);
        $this->assertSame($responses, $this->session->responses);
        $this->assertSame('250 2.0.0 Message received', $this->server->handle('.'));
        $this->assertSame([
            ['sender@example.com', ['recipient@example.com'], "Subject: A message\r\n\r\nQUIT\r\n"],
        ], $this->messages);
        $this->assertNull($this->session->getSender());
        $this->assertSame([], $this->session->getRecipients());
        $this->assertSame('', $this->session->getMessage());
        $this->assertFalse($this->session->isAwaitingData());
        $this->assertSame('client.example', $this->session->getClientHostname());
    }

    public function test_multiple_transactions_and_a_null_reverse_path(): void
    {
        $this->beginMessage('');
        $this->server->handle('.');
        $this->assertSame('250 2.1.0 Ok', $this->server->handle('MAIL FROM:<second@example.com>'));
        $this->server->handle('RCPT TO:<another@example.com>');
        $this->server->handle('DATA');
        $this->server->handle('Second message');
        $this->server->handle('.');
        $this->assertSame([
            ['', ['recipient@example.com'], ''],
            ['second@example.com', ['another@example.com'], "Second message\r\n"],
        ], $this->messages);
    }

    public function test_dot_transparency_and_blank_lines_are_preserved(): void
    {
        $this->beginMessage();
        foreach (['..', '...text', 'last.', '', '.'] as $line) {
            $this->server->handle($line);
        }
        $this->assertSame(".\r\n..text\r\nlast.\r\n\r\n", $this->messages[0][2]);
    }

    #[DataProvider('outOfSequence')]
    public function test_command_sequence_is_enforced(array $commands, string $command): void
    {
        foreach ($commands as $line) {
            $this->server->handle($line);
        }
        $this->assertStringStartsWith('503 ', $this->server->handle($command));
        $this->assertSame([], $this->messages);
    }

    public static function outOfSequence(): array
    {
        return [
            [[], 'MAIL FROM:<sender@example.com>'],
            [[], 'RCPT TO:<recipient@example.com>'],
            [[], 'DATA'],
            [['HELO client.example'], 'DATA'],
            [['HELO client.example', 'MAIL FROM:<>'], 'DATA'],
            [['HELO client.example', 'MAIL FROM:<>'], 'MAIL FROM:<other@example.com>'],
        ];
    }

    #[DataProvider('invalidCommands')]
    public function test_invalid_commands_do_not_mutate_the_envelope(string $command, string $code): void
    {
        $this->server->handle('EHLO client.example');
        $this->assertStringStartsWith($code.' ', $this->server->handle($command));
        $this->assertNull($this->session->getSender());
        $this->assertSame([], $this->session->getRecipients());
    }

    public static function invalidCommands(): array
    {
        return [
            ['HELO', '501'], ['EHLO two words', '501'],
            ['MAIL <sender@example.com>', '501'], ['MAIL TO:<sender@example.com>', '501'],
            ['MAIL FROM:<bad>', '553'], ['MAIL FROM:<a@example.com> garbage', '555'],
            ['MAIL FROM:<a@example.com> SIZE=abc', '501'], ['MAIL FROM:<a@example.com> BODY=BINARYMIME', '555'], ['MAIL FROM:<a@example.com> SIZE=10485761', '552'], ['DATA extra', '501'],
            ['RSET extra', '501'], ['QUIT extra', '501'], ['MESSAGE text', '500'],
            ['AUTH PLAIN abc', '500'], ['STARTTLS', '454'], ['', '500'],
        ];
    }

    public function test_recipient_validation_preserves_previously_accepted_recipients(): void
    {
        $this->server->handle('HELO client.example');
        $this->server->handle('MAIL FROM:<>');
        foreach (['RCPT FROM:<a@example.com>', 'RCPT TO:<>'] as $line) {
            $this->assertStringStartsWith('501 ', $this->server->handle($line));
        }
        $this->assertSame('555 5.5.4 Unsupported option: extra', $this->server->handle('RCPT TO:<a@example.com> extra'));
        $this->assertStringStartsWith('553 ', $this->server->handle('RCPT TO:<bad>'));
        $this->server->handle('RCPT TO:<valid@example.com>');
        $this->server->handle('RCPT TO:<valid@example.com>');
        $this->server->handle('RCPT TO:<hidden@example.com>');
        $this->assertSame(['valid@example.com', 'hidden@example.com'], $this->session->getRecipients());
    }

    public function test_recipient_policy_can_reject_an_unknown_mailbox(): void
    {
        $seen = [];
        $server = new Server($this->session, new Configuration(fn () => null, function (string $email, Session $session) use (&$seen) {
            $seen[] = $session->getSender();

            return $email === 'known@example.com';
        }));
        $server->handle('HELO client.example');
        $server->handle('MAIL FROM:<>');
        $this->assertStringStartsWith('550 ', $server->handle('RCPT TO:<unknown@example.com>'));
        $this->assertSame('250 2.1.5 Ok', $server->handle('RCPT TO:<known@example.com>'));
        $this->assertSame(['known@example.com'], $this->session->getRecipients());
        $this->assertSame(['', ''], $seen);
    }

    public function test_a_failed_recipient_lookup_can_be_retried(): void
    {
        $server = new Server($this->session, new Configuration(fn () => null, fn () => throw new RuntimeException('Lookup unavailable')));
        $server->handle('HELO client.example');
        $server->handle('MAIL FROM:<>');
        $this->assertLogs('SMTP recipient callback failed.', function () use ($server) {
            $this->assertStringStartsWith('451 ', $server->handle('RCPT TO:<user@example.com>'));
        });
        $this->assertSame([], $this->session->getRecipients());
        $this->assertSame('', $this->session->getSender());
    }

    public function test_storage_failure_never_returns_success_and_resets_the_transaction(): void
    {
        $attempts = 0;
        $server = new Server($this->session, new Configuration(function () use (&$attempts) {
            if (++$attempts === 1) {
                throw new RuntimeException('Storage unavailable');
            }
        }));
        $server->handle('EHLO client.example');
        $this->assertLogs('SMTP message processing failed.', function () use ($server) {
            for ($i = 0; $i < 2; $i++) {
                $server->handle('MAIL FROM:<>');
                $server->handle('RCPT TO:<user@example.com>');
                $server->handle('DATA');
                $this->assertStringStartsWith($i === 0 ? '451 ' : '250 ', $server->handle('.'));
                $this->assertNull($this->session->getSender());
                $this->assertFalse($this->session->isAwaitingData());
            }
        });
        $this->assertSame(2, $attempts);
    }

    public function test_message_size_overflow_closes_without_waiting_for_the_final_dot(): void
    {
        $this->server = new Server($this->session, new Configuration(function () {
            $this->fail('Oversized mail must never reach the application.');
        }, maxMessageBytes: 4));
        $this->beginMessage();
        $this->assertSame('552 5.3.4 Message size limit exceeded; closing connection', $this->server->handle('abc'));
        $this->assertSame('', $this->server->handle('QUIT'));
        $this->assertTrue($this->session->isClosed());
        $this->assertSame('', $this->server->handle('.'));
        $this->assertFalse($this->session->isAwaitingData());
        $this->assertSame('', $this->session->getMessage());
        $this->assertSame('', $this->server->handle('NOOP'));
    }

    public function test_message_at_the_size_limit_is_accepted_after_unstuffing(): void
    {
        $captured = null;
        $this->server = new Server($this->session, new Configuration(function (IncomingMessage $message) use (&$captured) {
            $captured = $this->originalContent($message);
        }, maxMessageBytes: 3));
        $this->beginMessage();
        $this->server->handle('..');
        $this->assertStringStartsWith('250 ', $this->server->handle('.'));
        $this->assertSame(".\r\n", $captured);
    }

    #[DataProvider('transactionResets')]
    public function test_reset_preserves_connection_but_clears_transaction(string $command, string $expected): void
    {
        $this->server->handle('HELO client.example');
        $this->server->handle('MAIL FROM:<>');
        $this->server->handle('RCPT TO:<user@example.com>');
        $this->assertSame($expected, $this->server->handle($command));
        $this->assertNull($this->session->getSender());
        $this->assertSame([], $this->session->getRecipients());
        $this->assertNotNull($this->session->getClientHostname());
        $this->assertFalse($this->session->isClosed());
    }

    public static function transactionResets(): array
    {
        return [
            ['RSET', '250 2.0.0 Session reset'],
            ['HELO again.example', '250 localhost'],
            ['EHLO again.example', self::EHLO],
        ];
    }

    public function test_utility_commands_and_case_insensitivity(): void
    {
        $this->assertSame('250 localhost', $this->server->handle('hElO client.example'));
        $this->assertSame(self::EHLO, $this->server->handle('eHlO client.example'));
        $this->assertSame('250 2.0.0 OK', $this->server->handle('nOoP optional text'));
        $this->assertStringStartsWith('214 ', $this->server->handle('HELP'));
        $this->assertStringStartsWith('501 ', $this->server->handle('VRFY'));
        $this->assertStringStartsWith('252 ', $this->server->handle('VRFY user@example.com'));
        $this->assertSame('221 2.0.0 Bye', $this->server->handle('QUIT'));
        $this->assertSame('', $this->server->handle('HELO late.example'));
        $this->server->receive("MAIL FROM:<>\r\n");
        $this->assertSame('221 2.0.0 Bye', $this->session->responses[array_key_last($this->session->responses)]);
    }

    public function test_recipient_limit_allows_one_hundred_and_keeps_duplicates_idempotent(): void
    {
        $this->server->handle('HELO client.example');
        $this->server->handle('MAIL FROM:<>');
        for ($i = 0; $i < 100; $i++) {
            $this->assertSame('250 2.1.5 Ok', $this->server->handle("RCPT TO:<user$i@example.com>"));
        }
        $this->assertSame('250 2.1.5 Ok', $this->server->handle('RCPT TO:<user0@example.com>'));
        $this->assertStringStartsWith('452 ', $this->server->handle('RCPT TO:<overflow@example.com>'));
        $this->assertCount(100, $this->session->getRecipients());
    }

    public function test_the_application_can_retain_an_immutable_snapshot_after_reset(): void
    {
        $messages = [];
        $server = new Server($this->session, new Configuration(function (IncomingMessage $message) use (&$messages) {
            $messages[] = $message;
        }));
        $server->receive("HELO client.example\r\nMAIL FROM:<>\r\nRCPT TO:<hidden@example.com>\r\nDATA\r\nSubject: MIME\r\n\r\nYWJjAA==\r\n.\r\n");
        $server->receive("MAIL FROM:<next@example.com>\r\nRCPT TO:<other@example.com>\r\nDATA\r\n.\r\n");
        $this->assertSame('', $messages[0]->sender);
        $this->assertSame(['hidden@example.com'], $messages[0]->recipients);
        $this->assertSame("Subject: MIME\r\n\r\nYWJjAA==\r\n", $this->originalContent($messages[0]));
        $this->assertSame('client.example', $messages[0]->clientHostname);
        $this->assertSame('next@example.com', $messages[1]->sender);
        $this->expectException(\Error::class);
        $messages[0]->sender = 'changed@example.com';
    }

    public function test_separate_connections_never_share_an_envelope_or_message(): void
    {
        $otherSession = new LocalSession;
        $otherMessages = [];
        $other = new Server($otherSession, new Configuration(function (IncomingMessage $message) use (&$otherMessages) {
            $otherMessages[] = $message;
        }));
        $this->beginMessage();
        $this->server->handle('First connection');
        $other->receive("HELO other.example\r\nMAIL FROM:<>\r\nRCPT TO:<other@example.com>\r\nDATA\r\nSecond connection\r\n.\r\n");
        $this->server->handle('.');
        $this->assertSame("First connection\r\n", $this->messages[0][2]);
        $this->assertSame(['recipient@example.com'], $this->messages[0][1]);
        $this->assertSame("Second connection\r\n", $this->originalContent($otherMessages[0]));
        $this->assertSame(['other@example.com'], $otherMessages[0]->recipients);
    }

    public function test_help_lists_only_registered_commands(): void
    {
        $reply = $this->server->handle('HELP');
        $commands = explode(' ', substr($reply, strpos($reply, 'Commands: ') + strlen('Commands: ')));
        $this->assertNotContains('AUTH', $commands);
        $this->assertContains('STARTTLS', $commands);
        $this->assertSame($commands, array_values(array_unique($commands)));
        foreach ($commands as $command) {
            $server = new Server(new LocalSession, new Configuration(fn () => null));
            $this->assertStringNotContainsString('command unrecognized', $server->handle($command));
        }
        $server = new Server(new LocalSession, new Configuration(fn () => null, authenticate: fn () => true));
        $this->assertContains('AUTH', explode(' ', substr($server->handle('HELP'), strpos($server->handle('HELP'), 'Commands: ') + strlen('Commands: '))));
    }

    public function test_invalid_reset_and_quit_do_not_change_an_active_envelope(): void
    {
        $this->server->handle('HELO client.example');
        $this->server->handle('MAIL FROM:<>');
        $this->server->handle('RCPT TO:<user@example.com>');
        foreach (['RSET extra', 'QUIT extra'] as $command) {
            $this->assertStringStartsWith('501 ', $this->server->handle($command));
            $this->assertSame('', $this->session->getSender());
            $this->assertSame(['user@example.com'], $this->session->getRecipients());
            $this->assertFalse($this->session->isClosed());
        }
    }

    public function test_invalid_size_configuration_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Server($this->session, new Configuration(fn () => null, maxMessageBytes: 0));
    }
}
