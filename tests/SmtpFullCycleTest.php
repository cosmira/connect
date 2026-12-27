<?php

namespace Cosmira\Connect\Tests;

use Cosmira\Connect\Configuration;
use Cosmira\Connect\Connections\LocalSession;
use Cosmira\Connect\IncomingMessage;
use Cosmira\Connect\Server;
use PHPUnit\Framework\TestCase;

class SmtpFullCycleTest extends TestCase
{
    private const EHLO = "250-localhost\r\n250-PIPELINING\r\n250-SIZE 10485760\r\n250-ENHANCEDSTATUSCODES\r\n250-8BITMIME\r\n250 SMTPUTF8";

    use ReadsReceivedMessages;

    public function test_every_tcp_split_preserves_the_same_protocol_conversation(): void
    {
        $wire = "EHLO client.example\r\nMAIL FROM:<>\r\nRCPT TO:<user@example.com>\r\nDATA\r\nSubject: Test\r\n\r\n..dot\r\nlast.\r\n.\r\n";
        for ($split = 0; $split <= strlen($wire); $split++) {
            $session = new LocalSession;
            $messages = [];
            $server = new Server($session, new Configuration(function (IncomingMessage $message) use (&$messages) {
                $messages[] = [$message->sender, $message->recipients, $this->originalContent($message)];
            }));
            $server->receive(substr($wire, 0, $split));
            $server->receive(substr($wire, $split));
            $server->receive("QUIT\r\nNOOP\r\n");
            $this->assertSame([
                self::EHLO, '250 2.1.0 Ok', '250 2.1.5 Ok',
                '354 3.0.0 Start mail input; end with <CRLF>.<CRLF>',
                '250 2.0.0 Message received', '221 2.0.0 Bye',
            ], $session->responses, "Split $split");
            $this->assertSame([['', ['user@example.com'], "Subject: Test\r\n\r\n.dot\r\nlast.\r\n"]], $messages);
        }
    }

    public function test_one_byte_chunks_and_two_messages_on_one_connection(): void
    {
        $session = new LocalSession;
        $messages = [];
        $server = new Server($session, new Configuration(function (IncomingMessage $message) use (&$messages) {
            $messages[] = $this->originalContent($message);
        }));
        $wire = "HELO client.example\r\n".str_repeat("MAIL FROM:<>\r\nRCPT TO:<user@example.com>\r\nDATA\r\n\r\n.\r\n", 2);
        foreach (str_split($wire) as $byte) {
            $server->receive($byte);
        }
        $this->assertSame(["\r\n", "\r\n"], $messages);
        $this->assertCount(9, $session->responses);
    }

    public function test_incomplete_command_is_not_executed(): void
    {
        $session = new LocalSession;
        $server = new Server($session, new Configuration(fn () => null));
        $server->receive('HELO client.example');
        $this->assertSame([], $session->responses);
        $server->receive("\r");
        $this->assertSame([], $session->responses);
        $server->receive("\n");
        $this->assertSame(['250 localhost'], $session->responses);
    }

    public function test_a_command_at_the_exact_line_limit_is_accepted(): void
    {
        $session = new LocalSession;
        $server = new Server($session, new Configuration(fn () => null));
        $server->receive('NOOP '.str_repeat('a', 505)."\r");
        $this->assertSame([], $session->responses);
        $server->receive("\n");
        $this->assertSame(['250 2.0.0 OK'], $session->responses);
        $this->assertFalse($session->isClosed());
    }

    public function test_nul_in_data_is_rejected_without_calling_the_application(): void
    {
        $session = new LocalSession;
        $server = new Server($session, new Configuration(function () {
            $this->fail('NUL is not allowed in SMTP DATA.');
        }));
        $server->receive("HELO client.example\r\nMAIL FROM:<>\r\nRCPT TO:<user@example.com>\r\nDATA\r\nbody\0smuggled\r\n.\r\n");
        $this->assertTrue($session->isClosed());
        $this->assertSame('', $session->getMessage());
        $this->assertStringStartsWith('554 ', $session->responses[4]);
    }

    public function test_overlong_unterminated_command_closes_the_connection(): void
    {
        $session = new LocalSession;
        $server = new Server($session, new Configuration(fn () => null));
        $server->receive(str_repeat('x', 511));
        $this->assertTrue($session->isClosed());
        $this->assertStringStartsWith('500 ', $session->responses[0]);
    }

    public function test_bare_lf_is_rejected_rather_than_interpreted_as_a_second_command(): void
    {
        $session = new LocalSession;
        $server = new Server($session, new Configuration(fn () => null));
        $server->receive("HELO client.example\nMAIL FROM:<>\r\n");
        $this->assertTrue($session->isClosed());
        $this->assertNull($session->getSender());
        $this->assertStringStartsWith('554 ', $session->responses[0]);
    }

    public function test_data_line_limit_excludes_the_transparency_dot(): void
    {
        $session = new LocalSession;
        $messages = [];
        $server = new Server($session, new Configuration(function (IncomingMessage $message) use (&$messages) {
            $messages[] = $this->originalContent($message);
        }));
        $server->receive("HELO client.example\r\nMAIL FROM:<>\r\nRCPT TO:<user@example.com>\r\nDATA\r\n");
        $line = '..'.str_repeat('a', 997);
        $server->receive($line."\r");
        $this->assertFalse($session->isClosed());
        $server->receive("\n.\r\n");
        $this->assertSame([substr($line, 1)."\r\n"], $messages);
    }

    public function test_overlong_data_line_does_not_reach_the_application(): void
    {
        $session = new LocalSession;
        $server = new Server($session, new Configuration(function () {
            $this->fail('Invalid DATA must never be accepted.');
        }));
        $server->receive("HELO client.example\r\nMAIL FROM:<>\r\nRCPT TO:<user@example.com>\r\nDATA\r\n");
        $server->receive(str_repeat('a', 999)."\r\n.\r\n");
        $this->assertTrue($session->isClosed());
        $this->assertSame('', $session->getMessage());
        $this->assertStringStartsWith('552 ', $session->responses[4]);
    }
}
