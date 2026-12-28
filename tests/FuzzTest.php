<?php

namespace Cosmira\Connect\Tests;

use Cosmira\Connect\Protocol\AuthLimiter;
use Cosmira\Connect\Protocol\Configuration;
use Cosmira\Connect\Protocol\EnvelopePath;
use Cosmira\Connect\Protocol\LocalSession;
use Cosmira\Connect\Protocol\ProxyProtocol;
use Cosmira\Connect\Server;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class FuzzTest extends TestCase
{
    private const PRINTABLE = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789.,;:+-_/()[]@<>"\\ ';

    public function test_envelope_path_fuzz_keeps_ascii_and_utf8_results_safe(): void
    {
        $alphabet = self::PRINTABLE."\0\t\r\n\x7f\x80\xc0\xe2\x82\xac\xed\xa0\x80\xf0\x9f\x98\x80\xff";
        $structured = "abcXYZ012.-@_\xc3\xa9\xd0\xb0\xe2\x82\xac\x80\xed\xa0\x80\xff";
        $this->assertNotNull(EnvelopePath::parse('<user@example.com>')?->mailbox());
        $this->assertNotNull(EnvelopePath::parse('<юзер@пример.рф>')?->mailbox(true));

        for ($seed = 1; $seed <= 300; $seed++) {
            mt_srand($seed, MT_RAND_MT19937);
            $input = mt_rand(0, 2) === 0
                ? $this->randomString(mt_rand(0, 50), $alphabet)
                : '<'.$this->randomString(mt_rand(0, 30), $structured).'>';
            $path = EnvelopePath::parse($input);

            if ($path === null) {
                continue;
            }

            $this->assertMailboxInvariants($path->mailbox(), $path->mailbox(true));
        }
    }

    public function test_smtp_utf8_paths_require_the_extension_and_reject_invalid_sequences(): void
    {
        foreach (['<юзер@пример.рф>', '<"юзер"@example.com>', '<test@пример.рф>'] as $path) {
            $envelope = EnvelopePath::parse($path);
            $this->assertNotNull($envelope);
            $this->assertNull($envelope->mailbox());
            $this->assertNotNull($envelope->mailbox(true));
        }

        foreach (["<\xc3\x28@example.com>", "<user@\xed\xa0\x80.example>", "<user@\xff.example>"] as $path) {
            $this->assertNull(EnvelopePath::parse($path)?->mailbox(true));
        }

        $this->assertSame('юзер@example.com', EnvelopePath::parse('<"юзер"@EXAMPLE.com>')?->mailbox(true));
    }

    public function test_random_smtp_sessions_never_throw_and_reply_well_formed(): void
    {
        $commands = [
            '', 'NOOP', 'NOOP extra', 'HELO', 'HELO localhost', 'EHLO', 'EHLO fuzz.example',
            'MAIL FROM:<>', 'MAIL FROM:<user@example.com>', 'RCPT TO:<postmaster@example.com>',
            'DATA', '.', '..', 'RSET', 'QUIT', 'HELP', 'VRFY user', 'EXPN list', 'AUTH', 'AUTH PLAIN',
            "AUTH PLAIN \0user\0pass", 'STARTTLS', 'MAIL FROM:<юзер@пример.рф>',
            'MAIL FROM:<user@example.com> SMTPUTF8', 'MAIL FROM:<user@example.com> SIZE=100',
            'MAIL FROM:<user@example.com> BODY=8BITMIME', 'MAIL FROM:<user@example.com> BODY=7BIT',
            'BODY=8BITMIME', "NOOP\rINJECT", "RCPT TO:<a@b>\0", str_repeat('A', 600),
        ];
        $random = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789 <:>@.-_\r\n\0";

        for ($seed = 1; $seed <= 80; $seed++) {
            mt_srand($seed, MT_RAND_MT19937);
            $session = new LocalSession;
            $config = new Configuration(
                fn () => null,
                acceptRecipient: fn (): bool => true,
                maxRecipients: 5,
                maxMessageBytes: 512,
                maxAuthAttempts: 100,
                authWindow: 60,
            );
            $server = new Server($session, $config);
            $this->assertWellFormed($server->greeting());

            for ($step = 0; $step < 30 && ! $session->closed; $step++) {
                $before = count($session->responses);
                $command = mt_rand(0, 3) === 0
                    ? $this->randomString(mt_rand(0, 40), $random)
                    : $commands[mt_rand(0, count($commands) - 1)];
                $chunk = $command."\r\n";

                if (mt_rand(0, 1) === 0) {
                    $server->receive($chunk);
                } else {
                    $split = mt_rand(0, strlen($chunk));
                    $server->receive(substr($chunk, 0, $split));
                    $server->receive(substr($chunk, $split));
                }

                foreach (array_slice($session->responses, $before) as $response) {
                    $this->assertWellFormed($response);
                }

                if ($session->closed) {
                    $count = count($session->responses);
                    $this->assertSame('', $server->handle('NOOP'));
                    $server->receive("NOOP\r\n");
                    $this->assertCount($count, $session->responses);
                }
            }
        }
    }

    public function test_random_auth_responses_fail_closed_without_invalid_identities(): void
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/=*!?_-.\x80\xff';
        for ($seed = 1; $seed <= 120; $seed++) {
            mt_srand($seed, MT_RAND_MT19937);
            $session = new TlsSession;
            $calls = 0;
            $config = new Configuration(
                fn () => null,
                authenticate: function (string $username, string $password) use (&$calls): bool {
                    $calls++;
                    $this->assertSame(1, preg_match('//u', $username));
                    $this->assertSame(1, preg_match('//u', $password));
                    $this->assertNotSame('', $username);
                    $this->assertNotSame('', $password);

                    return false;
                },
                limiter: new AuthLimiter(10_000, 60),
            );
            $server = new Server($session, $config);
            $server->handle('EHLO before.example');
            $server->handle('STARTTLS');
            $session->completeHandshake();
            $server->handle('EHLO after.example');

            $payload = $this->randomString(mt_rand(0, 160), $alphabet);
            $response = $server->handle(mt_rand(0, 1) === 0 ? 'AUTH PLAIN '.$payload : 'AUTH LOGIN '.$payload);
            $this->assertWellFormed($response);
            $this->assertMatchesRegularExpression('/^(?:334|454|501|535) /', $response);
            $this->assertNull($session->authIdentity);
            $this->assertLessThanOrEqual(1, $calls);
        }
    }

    public function test_proxy_protocol_parser_is_chunking_invariant_and_fails_only_with_invalid_argument(): void
    {
        $v4 = inet_pton('192.0.2.200').inet_pton('198.51.100.2').pack('n', 40000).pack('n', 25);
        $v6 = inet_pton('2001:db8::1').inet_pton('2001:db8::2').pack('n', 40000).pack('n', 25);
        $headers = [
            ["PROXY TCP4 192.0.2.200 198.51.100.2 40000 25\r\n", '192.0.2.200'],
            ["PROXY TCP6 2001:db8::1 2001:db8::2 40000 25\r\n", '2001:db8::1'],
            ["PROXY UNKNOWN\r\n", null],
            [$this->v2Header(0x21, 0x11, $v4), '192.0.2.200'],
            [$this->v2Header(0x21, 0x21, $v6."\x01\x00\x02\xab\xcd"), '2001:db8::1'],
            [$this->v2Header(0x20, 0x00, ''), null],
        ];
        $remainder = "EHLO after-proxy.example\r\n";

        foreach ($headers as [$header, $address]) {
            for ($split = 0; $split < strlen($header); $split++) {
                $proxy = new ProxyProtocol;
                $this->assertFalse($proxy->feed(substr($header, 0, $split)));
                $this->assertTrue($proxy->feed(substr($header, $split).$remainder));
                $this->assertSame($address, $proxy->address());
                $this->assertSame($remainder, $proxy->remainder());
                $this->assertTrue($proxy->feed('ignored'));
                $this->assertSame($address, $proxy->address());
            }
        }

        $alphabet = self::PRINTABLE."\r\n\0\xff\x0d\x0a\x00\x11\x21\x20";
        for ($seed = 1; $seed <= 250; $seed++) {
            mt_srand($seed, MT_RAND_MT19937);
            $bytes = $this->randomString(mt_rand(0, 90), $alphabet);
            $proxy = new ProxyProtocol;
            $offset = 0;
            $completed = false;
            $threw = false;

            try {
                while ($offset < strlen($bytes)) {
                    $take = mt_rand(1, min(20, strlen($bytes) - $offset));
                    $completed = $proxy->feed(substr($bytes, $offset, $take));
                    $offset += $take;

                    if ($completed) {
                        break;
                    }
                }
            } catch (InvalidArgumentException) {
                $threw = true;
            }

            if ($threw) {
                continue;
            }

            if ($completed) {
                $address = $proxy->address();
                $this->assertTrue($address === null || filter_var($address, FILTER_VALIDATE_IP) !== false);
                $this->assertTrue($proxy->feed('more'));
                $this->assertSame($address, $proxy->address());
            } else {
                $this->assertNull($proxy->address());
                $this->assertSame('', $proxy->remainder());
            }
        }
    }

    private function assertMailboxInvariants(?string $ascii, ?string $utf8): void
    {
        if ($ascii !== null) {
            $this->assertSame(1, preg_match('/^[\x20-\x7e]*$/D', $ascii));
            $this->assertSame($ascii, $utf8);
        }

        if ($utf8 !== null) {
            $this->assertSame(1, preg_match('//u', $utf8));
            $this->assertSame(0, preg_match('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $utf8));
        }
    }

    private function assertWellFormed(string $response): void
    {
        $this->assertNotSame('', $response);
        $this->assertStringNotContainsString("\n", str_replace("\r\n", '', $response));
        foreach (explode("\r\n", $response) as $line) {
            $this->assertMatchesRegularExpression(
                '/^[2-5]\d\d[ -](?:(?:\d\.\d{1,3}\.\d{1,3} )?[ -~]*)$/D',
                $line,
            );
        }
    }

    private function v2Header(int $command, int $family, string $payload): string
    {
        return "\r\n\r\n\0\r\nQUIT\n".chr($command).chr($family).pack('n', strlen($payload)).$payload;
    }

    private function randomString(int $length, string $alphabet): string
    {
        $result = '';
        $max = strlen($alphabet) - 1;

        for ($index = 0; $index < $length; $index++) {
            $result .= $alphabet[mt_rand(0, $max)];
        }

        return $result;
    }
}
