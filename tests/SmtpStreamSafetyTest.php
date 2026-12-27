<?php

namespace Cosmira\Connect\Tests;

use Cosmira\Connect\Configuration;
use Cosmira\Connect\Connections\LocalSession;
use Cosmira\Connect\IncomingMessage;
use Cosmira\Connect\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class SmtpStreamSafetyTest extends TestCase
{
    use AssertsErrorLogs;
    use ReadsReceivedMessages;

    private const ENVELOPE = "EHLO client.example\r\nMAIL FROM:<>\r\nRCPT TO:<user@example.com>\r\nDATA\r\n";

    #[DataProvider('postDataCommands')]
    public function test_commands_buffered_after_data_cannot_start_another_transaction(string $tail): void
    {
        $session = new LocalSession;
        $messages = [];
        $server = new Server($session, new Configuration(function (IncomingMessage $message) use (&$messages) {
            $messages[] = $this->originalContent($message);
        }));
        $server->receive(self::ENVELOPE."Subject: First\r\n\r\nbody\r\n.\r\n".$tail);

        $this->assertSame(["Subject: First\r\n\r\nbody\r\n"], $messages);
        $this->assertCount(6, $session->responses);
        $this->assertSame('250 Message received', $session->responses[4]);
        $this->assertStringStartsWith('421 ', $session->responses[5]);
        $this->assertTrue($session->isClosed());
        $this->assertNull($session->getSender());
        $server->receive("OP\r\nMAIL FROM:<>\r\n");
        $this->assertCount(6, $session->responses);
    }

    public static function postDataCommands(): array
    {
        return [
            'forged transaction' => ["MAIL FROM:<forged@example.com>\r\nRCPT TO:<victim@example.com>\r\nDATA\r\nforged\r\n.\r\n"],
            'reset and mail'     => ["RSET\r\nMAIL FROM:<next@example.com>\r\n"],
            'quit'               => ["QUIT\r\n"],
            'partial command'    => ['NO'],
            'overlong command'   => [str_repeat('a', 5000)."\r\n"],
        ];
    }

    public function test_post_data_commands_do_not_turn_a_storage_failure_into_success(): void
    {
        $session = new LocalSession;
        $server = new Server($session, new Configuration(fn () => throw new RuntimeException('Storage unavailable')));
        $this->assertLogs('SMTP message processing failed.', function () use ($server) {
            $server->receive(self::ENVELOPE."body\r\n.\r\nNOOP\r\n");
        });
        $this->assertStringStartsWith('451 ', $session->responses[4]);
        $this->assertStringStartsWith('421 ', $session->responses[5]);
        $this->assertTrue($session->isClosed());
    }

    #[DataProvider('invalidDataEndings')]
    public function test_ambiguous_data_endings_cannot_inject_commands_at_any_tcp_split(string $ending): void
    {
        $attack = 'body'.$ending."MAIL FROM:<forged@example.com>\r\nRCPT TO:<victim@example.com>\r\nDATA\r\nforged\r\n.\r\n";

        for ($split = 0; $split <= strlen($attack); $split++) {
            $session = new LocalSession;
            $server = new Server($session, new Configuration(function () {
                $this->fail('Ambiguous DATA must never reach storage.');
            }));
            $server->receive(self::ENVELOPE);
            $server->receive(substr($attack, 0, $split));
            $server->receive(substr($attack, $split));

            $this->assertTrue($session->isClosed(), "Split $split");
            $this->assertCount(5, $session->responses);
            $this->assertStringStartsWith('554 ', $session->responses[4]);
            $this->assertNull($session->getSender());
            $this->assertSame('', $session->getMessage());
        }
    }

    public static function invalidDataEndings(): array
    {
        return [
            'LF dot CRLF' => ["\n.\r\n"],
            'CR dot CRLF' => ["\r.\r\n"],
            'LF dot LF'   => ["\n.\n"],
            'CR dot CR'   => ["\r.\r"],
        ];
    }

    #[DataProvider('rawMessages')]
    public function test_raw_content_survives_fragmentation_and_spilling_to_disk(string $content): void
    {
        foreach ([1, 7, 64, 4096] as $chunkSize) {
            $session = new LocalSession;
            $messages = [];
            $server = new Server($session, new Configuration(function (IncomingMessage $message) use (&$messages) {
                $messages[] = [$message->sender, $message->recipients, $this->originalContent($message)];
            }, bufferMemoryBytes: 16));
            $server->receive(self::ENVELOPE);
            $stuffed = preg_replace('/^\./m', '..', $content);
            foreach (str_split($stuffed.".\r\n", $chunkSize) as $chunk) {
                $server->receive($chunk);
            }

            $this->assertSame([['', ['user@example.com'], $content]], $messages, "Chunk size $chunkSize");
            $this->assertSame('250 Message received', $session->responses[4]);
            $this->assertSame('', $session->getMessage());
            $this->assertFalse($session->isClosed());
        }
    }

    public static function rawMessages(): array
    {
        return [
            'non-UTF-8'                          => ["Content-Type: text/plain; charset=iso-8859-2\r\n\r\nP\xf8\xedli\xb9 \xbelu\xbbou\xe8k\xfd\r\n"],
            'missing header separator'           => ["Subject: Unseparated\r\n..literal\r\n.\r\nlast\r\n"],
            'folded headers and MIME attachment' => ["To: First <first@example.com>,\r\n\tSecond <second@example.com>\r\nContent-Type: multipart/mixed; boundary=connect-test\r\n\r\n--connect-test\r\nContent-Type: text/plain\r\n\r\n.line\r\n--connect-test\r\nContent-Type: application/octet-stream\r\nContent-Transfer-Encoding: base64\r\n\r\n".chunk_split(base64_encode(str_repeat("\x00\xff\x80\r\n", 40)), 17, "\r\n")."--connect-test--\r\n"],
            'empty message'                      => [''],
        ];
    }

    public function test_two_quit_commands_produce_only_one_closing_reply(): void
    {
        $session = new LocalSession;
        $server = new Server($session, new Configuration(fn () => null));
        $server->receive("QUIT\r\nQUIT\r\nNOOP\r\n");
        $this->assertSame(['221 Bye'], $session->responses);
        $this->assertTrue($session->isClosed());
    }
}
