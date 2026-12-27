<?php

namespace Cosmira\Connect\Tests;

use Cosmira\Connect\Configuration;
use Cosmira\Connect\Connections\LocalSession;
use Cosmira\Connect\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

class SmtpEnvelopeTest extends TestCase
{
    use AssertsErrorLogs;

    #[DataProvider('validAddresses')]
    public function test_mail_and_rcpt_share_smtp_address_parsing(string $wire, string $expected): void
    {
        $session = new LocalSession;
        $seen = [];
        $server = new Server($session, new Configuration(fn () => null, acceptRecipient: function (string $email) use (&$seen): bool {
            $seen[] = $email;

            return true;
        }));
        $server->handle('EHLO client.example');
        $this->assertSame('250 2.1.0 Ok', $server->handle('MAIL FROM:<'.$wire.'>'));
        $this->assertSame($expected, $session->getSender());
        $this->assertSame('250 2.1.5 Ok', $server->handle('RCPT TO:<'.$wire.'>'));
        $this->assertSame([$expected], $seen);
        $this->assertSame([$expected], $session->getRecipients());
    }

    public static function validAddresses(): array
    {
        $long = str_repeat('a', 64).'@'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 61);

        return [
            ['User+tag@EXAMPLE.COM', 'User+tag@example.com'],
            ['!#$%&\'*+-/=?^_`{|}~@example.com', '!#$%&\'*+-/=?^_`{|}~@example.com'],
            ['"a<b"@example.com', '"a<b"@example.com'],
            ['"a>b"@example.com', '"a>b"@example.com'],
            ['"a b"@example.com', '"a b"@example.com'],
            ['"a\\"b"@example.com', '"a\\"b"@example.com'],
            ['"a\\\\b"@example.com', '"a\\\\b"@example.com'],
            ['"a> AUTH=other"@example.com', '"a> AUTH=other"@example.com'],
            ['"User"@example.com', 'User@example.com'],
            ['"a\\b"@example.com', 'ab@example.com'],
            ['""@example.com', '""@example.com'],
            ['user@[127.0.0.1]', 'user@[127.0.0.1]'],
            ['user@[IPv6:2001:DB8::1]', 'user@[ipv6:2001:db8::1]'],
            ['user@[ipv6:::1]', 'user@[ipv6:::1]'],
            ['@relay.example,@second.example:User@EXAMPLE.COM', 'User@example.com'],
            [$long, $long],
        ];
    }

    #[DataProvider('invalidAddresses')]
    public function test_invalid_addresses_never_reach_recipient_policy_or_change_the_envelope(string $address): void
    {
        $session = new LocalSession;
        $calls = 0;
        $server = new Server($session, new Configuration(fn () => null, acceptRecipient: function () use (&$calls): bool {
            $calls++;

            return true;
        }));
        $server->handle('EHLO client.example');
        $this->assertStringStartsWith('5', $server->handle('MAIL FROM:<'.$address.'>'));
        $this->assertNull($session->getSender());

        $server->handle('MAIL FROM:<>');
        $this->assertStringStartsWith('5', $server->handle('RCPT TO:<'.$address.'>'));
        $this->assertSame([], $session->getRecipients());
        $this->assertSame(0, $calls);
    }

    public static function invalidAddresses(): array
    {
        return array_map(fn (string $address) => [$address], [
            'a..b@example.com', '.a@example.com', 'a.@example.com',
            '"unterminated@example.com', 'a"b@example.com', 'a\\b@example.com',
            '"a"b@example.com', 'a b@example.com', 'a<b@example.com', 'a>b@example.com',
            'user@-example.com', 'user@example-.com', 'user@example..com', 'user@exa_mple.com',
            'user@example.com.', 'user@'.str_repeat('a', 64).'.com',
            'user@[999.1.1.1]', 'user@[IPv6:bogus::xyz]', 'user@[IPv6:127.0.0.1]',
            'user@[127.0.0.1', 'user@[127.0.0.1]extra', 'user@[IPv6:::1]]',
            str_repeat('a', 65).'@example.com', '"'.str_repeat('a', 63).'"@example.com',
            str_repeat('a', 64).'@'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 62),
            'тест@example.com', 'user@пример.рф',
            '@relay:<>', '@relay.example:user@example.com:extra', '@bad_route:user@example.com',
            '@relay.example,second.example:user@example.com',
        ]);
    }

    public function test_every_control_byte_is_rejected_in_quoted_addresses_before_policy(): void
    {
        foreach (array_merge(range(0, 31), [127]) as $byte) {
            foreach (['MAIL FROM:', 'RCPT TO:'] as $command) {
                foreach (['"a'.chr($byte).'b"@example.com', '"a\\'.chr($byte).'b"@example.com', 'user@exam'.chr($byte).'ple.com'] as $address) {
                    $session = new LocalSession;
                    $calls = 0;
                    $server = new Server($session, new Configuration(fn () => null, acceptRecipient: function () use (&$calls): bool {
                        $calls++;

                        return true;
                    }));
                    $server->handle('EHLO client.example');
                    if ($command === 'RCPT TO:') {
                        $server->handle('MAIL FROM:<>');
                    }
                    $this->assertStringStartsWith('5', $server->handle($command.'<'.$address.'>'), "Byte $byte");
                    $this->assertSame(0, $calls);
                    $this->assertSame([], $session->getRecipients());
                }
            }
        }
    }

    public function test_vertical_tab_and_form_feed_cannot_separate_rcpt_path(): void
    {
        foreach (["\v", "\f"] as $separator) {
            $session = new LocalSession;
            $server = new Server($session, new Configuration(fn () => null));
            $server->handle('EHLO client.example');
            $server->handle('MAIL FROM:<>');
            $this->assertStringStartsWith('501 ', $server->handle('RCPT TO:'.$separator.'<user@example.com>'));
            $this->assertSame([], $session->getRecipients());
        }
    }

    public function test_equivalent_quoted_mailboxes_do_not_create_duplicate_recipients(): void
    {
        $session = new LocalSession;
        $server = new Server($session, new Configuration(fn () => null, maxRecipients: 1));
        $server->handle('EHLO client.example');
        $this->assertSame('250 2.1.0 Ok', $server->handle('MAIL FROM:<>'));
        foreach (['User@example.com', '"User"@EXAMPLE.COM', '"U\\ser"@example.com'] as $address) {
            $this->assertSame('250 2.1.5 Ok', $server->handle('RCPT TO:<'.$address.'>'));
        }
        $this->assertSame(['User@example.com'], $session->getRecipients());
        $this->assertStringStartsWith('501 ', $server->handle('RCPT TO:<>'));
    }

    #[DataProvider('unexpectedPolicyResults')]
    public function test_unexpected_policy_results_are_temporary_and_preserve_existing_recipients(mixed $result): void
    {
        $session = new LocalSession;
        $server = new Server($session, new Configuration(fn () => null, acceptRecipient: fn (string $email) => $email === 'known@example.com' ? true : $result));
        $server->handle('EHLO client.example');
        $server->handle('MAIL FROM:<>');
        $server->handle('RCPT TO:<known@example.com>');
        $this->assertLogs('SMTP recipient callback failed.', function () use ($server) {
            $this->assertStringStartsWith('451 ', $server->handle('RCPT TO:<other@example.com>'));
        });
        $this->assertSame(['known@example.com'], $session->getRecipients());
        $this->assertSame('250 2.1.5 Ok', $server->handle('RCPT TO:<known@example.com>'));
    }

    public static function unexpectedPolicyResults(): array
    {
        return [['false'], ['true'], [''], [1], [0], [null], [[]], [['allowed']], [new stdClass]];
    }
}
