<?php

namespace Cosmira\Connect\Tests;

use Cosmira\Connect\Configuration;
use Cosmira\Connect\Connections\LocalSession;
use Cosmira\Connect\IncomingMessage;
use Cosmira\Connect\Server;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class SmtpCompatibilityTest extends TestCase
{
    use AssertsErrorLogs;
    use ReadsReceivedMessages;

    private function encryptedServer(TlsSession $session): Server
    {
        $server = new Server($session, new Configuration(fn () => null, authenticate: fn () => true));
        $server->handle('EHLO before.example');
        $server->handle('STARTTLS');
        $session->completeHandshake();
        $server->handle('EHLO after.example');

        return $server;
    }

    #[DataProvider('validSubmitters')]
    public function test_advertised_auth_accepts_the_mail_parameter_without_trusting_it(string $submitter): void
    {
        $session = new TlsSession;
        $server = $this->encryptedServer($session);
        $server->handle('AUTH PLAIN '.base64_encode("\0user@example.com\0password"));
        $this->assertSame('250 2.1.0 Ok', $server->handle('MAIL FROM:<sender@example.com> AUTH='.$submitter));
        $this->assertSame('sender@example.com', $session->getSender());
        $this->assertSame('user@example.com', $session->getAuthenticatedIdentity());
    }

    public static function validSubmitters(): array
    {
        return [['<>'], ['other@example.com'], ['e+3Dmc2@example.com'], ['name+2Btag@example.com']];
    }

    public function test_mail_auth_is_accepted_without_login_but_cannot_authenticate(): void
    {
        $session = new TlsSession;
        $server = $this->encryptedServer($session);
        $this->assertSame('250 2.1.0 Ok', $server->handle('MAIL FROM:<> AUTH=asserted@example.com'));
        $this->assertNull($session->getAuthenticatedIdentity());
    }

    #[DataProvider('invalidSubmitters')]
    public function test_invalid_mail_auth_does_not_change_the_envelope(string $submitter): void
    {
        $session = new TlsSession;
        $server = $this->encryptedServer($session);
        $this->assertStringStartsWith('501 ', $server->handle('MAIL FROM:<> AUTH='.$submitter));
        $this->assertNull($session->getSender());
    }

    public static function invalidSubmitters(): array
    {
        return [[''], ['bad+'], ['bad+GG'], ['a=b'], ['a b'], ['<> AUTH=<>']];
    }

    public function test_mail_auth_cannot_be_used_before_it_is_advertised(): void
    {
        $session = new LocalSession;
        $server = new Server($session, new Configuration(fn () => null, authenticate: fn () => true));
        $server->handle('EHLO client.example');
        $this->assertStringStartsWith('555 ', $server->handle('MAIL FROM:<> AUTH=<>'));
        $this->assertNull($session->getSender());
    }

    public function test_auth_extends_the_mail_command_line_limit_by_500_octets(): void
    {
        $session = new TlsSession;
        $server = $this->encryptedServer($session);
        $line = 'MAIL FROM:<> AUTH='.str_repeat('a', 992);
        $this->assertSame(1010, strlen($line));
        $this->assertSame('250 2.1.0 Ok', $server->handle($line));
        $server->handle('RSET');
        $this->assertStringStartsWith('500 ', $server->handle($line.'a'));
        $this->assertTrue($session->isClosed());
    }

    #[DataProvider('postmasterAddresses')]
    public function test_postmaster_is_normalized_and_passes_through_application_policy(string $address): void
    {
        $session = new LocalSession;
        $seen = [];
        $server = new Server($session, new Configuration(fn () => null, acceptRecipient: function ($email) use (&$seen) {
            $seen[] = $email;

            return true;
        }, hostname: 'smtp.example.com'));
        $server->handle('HELO client.example');
        $server->handle('MAIL FROM:<>');
        $this->assertSame('250 2.1.5 Ok', $server->handle('RCPT TO:<'.$address.'>'));
        $this->assertSame(['postmaster@smtp.example.com'], $seen);
    }

    public static function postmasterAddresses(): array
    {
        return [['Postmaster'], ['POSTMASTER'], ['postmaster@SMTP.EXAMPLE.COM']];
    }

    #[DataProvider('postmasterHostnames')]
    public function test_domainless_postmaster_never_becomes_an_overlong_mailbox(string $hostname, string $expected): void
    {
        $session = new LocalSession;
        $seen = [];
        $server = new Server($session, new Configuration(fn () => null, acceptRecipient: function (string $email) use (&$seen): bool {
            $seen[] = $email;

            return true;
        }, hostname: $hostname));
        $server->handle('HELO client.example');
        $server->handle('MAIL FROM:<>');
        $this->assertSame('250 2.1.5 Ok', $server->handle('RCPT TO:<PoStMaStEr>'));
        $this->assertSame([$expected], $seen);
        $this->assertSame([$expected], $session->getRecipients());
    }

    public static function postmasterHostnames(): array
    {
        $prefix = implode('.', [str_repeat('a', 63), str_repeat('b', 63), str_repeat('c', 63)]).'.';
        $hostname = $prefix.str_repeat('d', 51);

        return [
            [$hostname, 'postmaster@'.$hostname],
            [$prefix.str_repeat('d', 52), 'postmaster'],
            [$prefix.str_repeat('d', 61), 'postmaster'],
        ];
    }

    public function test_long_hostname_postmaster_still_requires_application_authorization(): void
    {
        $hostname = self::postmasterHostnames()[2][0];
        $seen = [];
        $session = new LocalSession;
        $server = new Server($session, new Configuration(fn () => null, acceptRecipient: function (string $email) use (&$seen): bool {
            $seen[] = $email;

            return false;
        }, hostname: $hostname));
        $server->handle('HELO client.example');
        $server->handle('MAIL FROM:<>');
        $this->assertStringStartsWith('550 ', $server->handle('RCPT TO:<Postmaster>'));
        $this->assertSame(['postmaster'], $seen);
        $this->assertSame([], $session->getRecipients());
        $this->assertStringStartsWith('553 ', $server->handle('RCPT TO:<u@'.$hostname.'>'));
        $this->assertSame(['postmaster'], $seen);
    }

    public function test_configured_recipient_limit_is_enforced(): void
    {
        $session = new LocalSession;
        $server = new Server($session, new Configuration(fn () => null, maxRecipients: 2));
        $server->handle('HELO client.example');
        $server->handle('MAIL FROM:<>');
        $this->assertSame('250 2.1.5 Ok', $server->handle('RCPT TO:<one@example.com>'));
        $this->assertSame('250 2.1.5 Ok', $server->handle('RCPT TO:<two@example.com>'));
        $this->assertStringStartsWith('452 ', $server->handle('RCPT TO:<three@example.com>'));
        $this->assertSame(['one@example.com', 'two@example.com'], $session->getRecipients());
    }

    public function test_postmaster_does_not_bypass_recipient_authorization(): void
    {
        $server = new Server(new LocalSession, new Configuration(fn () => null, acceptRecipient: fn () => false));
        $server->handle('HELO client.example');
        $server->handle('MAIL FROM:<>');
        $this->assertStringStartsWith('550 ', $server->handle('RCPT TO:<Postmaster>'));
        $this->assertStringStartsWith('553 ', $server->handle('RCPT TO:<ordinary-local-name>'));
    }

    public function test_configured_hostname_is_used_in_all_greetings(): void
    {
        $server = new Server(new LocalSession, new Configuration(fn () => null, hostname: 'smtp.example.com'));
        $this->assertSame('220 smtp.example.com ESMTP Connect', $server->greeting());
        $this->assertSame('250 smtp.example.com', $server->handle('HELO client.example'));
        $this->assertSame("250-smtp.example.com\r\n250-PIPELINING\r\n250-SIZE 10485760\r\n250-ENHANCEDSTATUSCODES\r\n250-8BITMIME\r\n250 SMTPUTF8", $server->handle('EHLO client.example'));
    }

    #[DataProvider('addressLiterals')]
    public function test_server_identity_supports_ip_address_literals(string $hostname): void
    {
        $server = new Server(new LocalSession, new Configuration(fn () => null, hostname: $hostname));
        $this->assertSame('220 '.$hostname.' ESMTP Connect', $server->greeting());
    }

    public static function addressLiterals(): array
    {
        return [['[127.0.0.1]'], ['[IPv6:2001:db8::1]']];
    }

    #[DataProvider('invalidHostnames')]
    public function test_invalid_server_identity_is_rejected_before_acceptance(string $hostname): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Server(new LocalSession, new Configuration(fn () => null, hostname: $hostname));
    }

    public static function invalidHostnames(): array
    {
        return [[''], ['mail'], ["smtp.example.com\r\n250 forged"], ['bad;host.example'], ['[IPv6:127.0.0.1]'], ['[999.1.1.1]']];
    }

    public function test_received_trace_uses_trusted_peer_metadata_and_preserves_the_original_message(): void
    {
        $messages = [];
        $session = new class extends LocalSession
        {
            public function getPeerAddress(): ?string
            {
                return '2001:db8::1';
            }
        };
        $server = new Server($session, new Configuration(function (IncomingMessage $message) use (&$messages) {
            $messages[] = $message;
        }, hostname: 'smtp.example.com'));
        $original = "Received: from previous.example by relay.example; old\r\nSubject: Original\r\n\r\nbody\r\n";
        $server->receive("EHLO client.example\r\nMAIL FROM:<>\r\nRCPT TO:<user@example.com>\r\nDATA\r\n".$original.".\r\n");
        $this->assertCount(1, $messages);
        $message = $messages[0];
        $this->assertSame($original, $this->originalContent($message));
        $this->assertStringStartsWith("Received: from client.example ([IPv6:2001:db8::1])\r\n\tby smtp.example.com with ESMTP; ", $message->content);
        $this->assertSame(2, substr_count($message->content, 'Received:'));
        $this->assertSame('2001:db8::1', $message->peerAddress);
        $this->assertSame('+00:00', $message->receivedAt->format('P'));
        $this->assertStringContainsString($message->receivedAt->format('r'), $message->content);
    }

    public function test_hostile_helo_is_rejected_before_it_can_reach_the_received_trace(): void
    {
        $messages = [];
        $session = new LocalSession;
        $server = new Server($session, new Configuration(function (IncomingMessage $message) use (&$messages) {
            $messages[] = $message;
        }));
        $server->receive("HELO attacker);with;ESMTPSA\r\nMAIL FROM:<>\r\nRCPT TO:<user@example.com>\r\nDATA\r\n.\r\n");
        $this->assertSame('501 5.5.4 HELO/EHLO hostname', $session->responses[0]);
        $this->assertNull($session->getClientHostname());
        $this->assertSame([], $messages);
        $server->receive("EHLO client.example\r\nMAIL FROM:<>\r\nRCPT TO:<user@example.com>\r\nDATA\r\n.\r\n");
        $this->assertCount(1, $messages);
        $this->assertStringStartsWith("Received: from client.example\r\n", $messages[0]->content);
        $this->assertStringNotContainsString('attacker', $messages[0]->content);
    }

    public function test_failed_spool_writes_are_drained_and_rejected_before_delivery(): void
    {
        $session = new class extends LocalSession
        {
            public function addMessageLine(string $line): void
            {
                throw new RuntimeException('disk unavailable');
            }
        };
        $server = new Server($session, new Configuration(function () {
            $this->fail('No message may be delivered after a buffer failure.');
        }));
        $this->assertLogs('SMTP message buffer failed.', function () use ($server) {
            $server->receive("HELO client.example\r\nMAIL FROM:<>\r\nRCPT TO:<user@example.com>\r\nDATA\r\nbody\r\n");
        });
        $this->assertCount(4, $session->responses);
        $this->assertTrue($session->isAwaitingData());
        $server->receive("MAIL FROM:<injected@example.com>\r\n.\r\n");
        $server->receive("NOOP\r\n");
        $this->assertStringStartsWith('451 ', $session->responses[4]);
        $this->assertSame('250 2.0.0 OK', $session->responses[5]);
        $this->assertNull($session->getSender());
    }
}
