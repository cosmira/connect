<?php

namespace Cosmira\Connect\Tests;

use Cosmira\Connect\Protocol\Configuration;
use Cosmira\Connect\Protocol\IncomingMessage;
use Cosmira\Connect\Protocol\LocalSession;
use Cosmira\Connect\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SmtpProtocolTest extends TestCase
{
    use ReadsReceivedMessages;

    private LocalSession $session;
    private Server $server;
    private array $messages = [];

    protected function setUp(): void
    {
        $this->session = new LocalSession;
        $this->server = new Server($this->session, new Configuration(function (IncomingMessage $message) {
            $this->messages[] = $message;
        }));
    }

    private function ehlo(): void
    {
        $this->assertStringStartsWith('250-', $this->server->handle('EHLO client.example'));
    }

    private function assertEnhanced(string $expected, string $reply): void
    {
        $this->assertStringStartsWith($expected.' ', $reply);
        $this->assertMatchesRegularExpression('/^\d{3} \d\.\d{1,3}\.\d{1,3} /', $reply);
    }

    public function test_size_parameter_is_validated_on_mail_from(): void
    {
        $this->ehlo();

        foreach (['SIZE=0', 'SIZE=010', 'SIZE=10485760'] as $parameter) {
            $this->assertSame('250 2.1.0 Ok', $this->server->handle("MAIL FROM:<sender@example.com> $parameter"));
            $this->assertSame('sender@example.com', $this->session->sender);
            $this->server->handle('RSET');
        }

        foreach (['SIZE=abc', 'SIZE=', 'SIZE=-1', 'SIZE', 'SIZE=1 SIZE=2', 'SIZE=1 SIZE=abc'] as $parameter) {
            $this->assertEnhanced('501', $this->server->handle("MAIL FROM:<sender@example.com> $parameter"));
            $this->assertNull($this->session->sender);
        }

        $this->assertSame('552 5.3.4 Message size exceeds fixed limit', $this->server->handle('MAIL FROM:<sender@example.com> SIZE=10485761'));
        $this->assertNull($this->session->sender);
    }

    public function test_size_parameter_requires_extended_greeting(): void
    {
        $this->server->handle('HELO client.example');
        $this->assertSame('555 5.5.4 Unsupported option: SIZE=1', $this->server->handle('MAIL FROM:<sender@example.com> SIZE=1'));
        $this->assertNull($this->session->sender);
    }

    public function test_body_parameter_accepts_only_supported_values(): void
    {
        $this->ehlo();

        foreach (['BODY=7BIT', 'BODY=8BITMIME', 'body=8bitmime'] as $parameter) {
            $this->assertSame('250 2.1.0 Ok', $this->server->handle("MAIL FROM:<sender@example.com> $parameter"));
            $this->server->handle('RSET');
        }

        foreach (['BODY=BINARYMIME', 'BODY=', 'BODY', 'BODY=8BITMIME extra'] as $parameter) {
            $this->assertEnhanced('555', $this->server->handle("MAIL FROM:<sender@example.com> $parameter"));
            $this->assertNull($this->session->sender);
        }

        $this->assertEnhanced('501', $this->server->handle('MAIL FROM:<sender@example.com> BODY=7BIT BODY=8BITMIME'));
        $this->server->handle('HELO client.example');
        $this->assertEnhanced('555', $this->server->handle('MAIL FROM:<sender@example.com> BODY=8BITMIME'));
    }

    public function test_smtputf8_requires_declaration_and_accepts_unicode_mailboxes(): void
    {
        $this->ehlo();

        $this->assertEnhanced('553', $this->server->handle('MAIL FROM:<тест@example.com>'));
        $this->assertNull($this->session->sender);

        $this->assertSame('250 2.1.0 Ok', $this->server->handle('MAIL FROM:<тест@example.com> SMTPUTF8'));
        $this->assertSame('тест@example.com', $this->session->sender);
        $this->assertSame('250 2.1.5 Ok', $this->server->handle('RCPT TO:<получатель@example.com>'));
        $this->assertSame(['получатель@example.com'], $this->session->recipients);
        $this->assertStringStartsWith('354 3.0.0 ', $this->server->handle('DATA'));
        $this->assertSame('250 2.0.0 Message received', $this->server->handle('.'));
        $this->assertStringContainsString('with UTF8SMTP;', $this->messages[0]->content);
        $this->assertSame('UTF8SMTP', $this->messages[0]->protocol);
        $this->assertSame('тест@example.com', $this->messages[0]->sender);

        $this->server->handle('RSET');
        $this->assertSame('250 2.1.0 Ok', $this->server->handle('MAIL FROM:<user@example.com>'));
        $this->assertEnhanced('553', $this->server->handle('RCPT TO:<тест@example.com>'));
        $this->assertEnhanced('555', $this->server->handle('RCPT TO:<recipient@example.com> SMTPUTF8'));

        $this->server->handle('RSET');
        $this->assertSame('250 2.1.0 Ok', $this->server->handle('MAIL FROM:<user@пример.рф> SMTPUTF8'));
        $this->assertSame('user@пример.рф', $this->session->sender);

        foreach (['SMTPUTF8=1', 'SMTPUTF8 SMTPUTF8'] as $parameters) {
            $this->server->handle('RSET');
            $this->assertEnhanced('501', $this->server->handle("MAIL FROM:<user@example.com> $parameters"));
        }
    }

    public function test_invalid_utf8_in_smtputf8_path_is_rejected(): void
    {
        $this->ehlo();
        $this->assertEnhanced('553', $this->server->handle("MAIL FROM:<bad\xc3\x28@example.com> SMTPUTF8"));
        $this->assertNull($this->session->sender);
    }

    public function test_ascii_paths_remain_strict_without_smtputf8(): void
    {
        $this->ehlo();
        $this->assertSame('250 2.1.0 Ok', $this->server->handle('MAIL FROM:<Mixed.Case@Example.COM>'));
        $this->assertSame('Mixed.Case@example.com', $this->session->sender);
        $this->server->handle('RSET');
        $this->assertEnhanced('553', $this->server->handle('MAIL FROM:<a@@b>'));
        $this->server->handle('RSET');
        $this->assertSame('250 2.1.0 Ok', $this->server->handle('MAIL FROM:<a@b>'));
    }

    #[DataProvider('heloHostnames')]
    public function test_helo_and_ehlo_validate_the_client_hostname(string $hostname, bool $valid): void
    {
        $reply = $this->server->handle("HELO $hostname");

        if ($valid) {
            $this->assertSame('250 localhost', $reply);
            $this->assertSame($hostname, $this->session->clientHostname);
        } else {
            $this->assertEnhanced('501', $reply);
            $this->assertNull($this->session->clientHostname);
        }

        $reply = $this->server->handle("EHLO $hostname");

        if ($valid) {
            $this->assertStringStartsWith('250-', $reply);
            $this->assertTrue($this->session->extendedGreeting);
        } else {
            $this->assertEnhanced('501', $reply);
            $this->assertFalse($this->session->extendedGreeting);
        }
    }

    public static function heloHostnames(): array
    {
        return [
            ['client.example', true],
            ['localhost', true],
            ['mx-1.example.com', true],
            ['[127.0.0.1]', true],
            ['[IPv6:2001:db8::1]', true],
            ['', false],
            ['bad_host.example', false],
            ['two words', false],
            ['-host.example', false],
            ['host-.example', false],
            ['host..example', false],
            ['host.example.', false],
            ['[999.1.1.1]', false],
            ['[IPv6:not-an-ip]', false],
            ['[2001:db8::1]', false],
            [str_repeat('a', 64).'.example', false],
            [str_repeat('a.', 128).'example', false],
            ['hosté.example', false],
        ];
    }

    public function test_invalid_ehlo_does_not_enable_extended_features(): void
    {
        $this->assertEnhanced('501', $this->server->handle('EHLO bad_host.example'));
        $this->assertFalse($this->session->extendedGreeting);
        $this->assertEnhanced('503', $this->server->handle('MAIL FROM:<sender@example.com> SIZE=1'));
        $this->assertSame('250 localhost', $this->server->handle('HELO client.example'));
        $this->assertEnhanced('555', $this->server->handle('MAIL FROM:<sender@example.com> SIZE=1'));
    }

    public function test_expn_is_not_implemented(): void
    {
        $this->assertSame('502 5.5.1 Command not implemented', $this->server->handle('EXPN staff'));
        $this->assertSame('502 5.5.1 Command not implemented', $this->server->handle('EXPN'));
    }

    public function test_help_lists_commands_and_known_topics(): void
    {
        $list = $this->server->handle('HELP');
        $this->assertStringStartsWith('214 2.0.0 Commands: ', $list);
        foreach (['HELO', 'EHLO', 'MAIL', 'RCPT', 'DATA', 'RSET', 'NOOP', 'VRFY', 'QUIT', 'HELP', 'STARTTLS', 'EXPN'] as $command) {
            $this->assertStringContainsString($command, $list);
        }

        $this->assertSame('214 2.0.0 Syntax: MAIL FROM:<address> [parameters]', $this->server->handle('HELP mail'));
        $this->assertSame('214 2.0.0 Syntax: EXPN list', $this->server->handle('HELP EXPN'));
        $this->assertEnhanced('501', $this->server->handle('HELP UNKNOWN'));
    }

    #[DataProvider('vrfyRequests')]
    public function test_vrfy_syntax_and_utf8_handling(string $argument, string $expected): void
    {
        $this->ehlo();
        $this->assertStringStartsWith($expected.' ', $this->server->handle('VRFY'.$argument === '' ? 'VRFY' : 'VRFY '.$argument));
    }

    public static function vrfyRequests(): array
    {
        return [
            ['', '501'],
            ['user@example.com', '252'],
            ['<user@example.com>', '252'],
            ['user@example.com SMTPUTF8', '252'],
            ['user@example.com extra', '501'],
            ['user@example.com SMTPUTF8 extra', '501'],
            ['a b', '501'],
            ['invalid@', '501'],
            ['тест@example.com', '553'],
            ['тест@example.com SMTPUTF8', '252'],
        ];
    }

    public function test_vrfy_answers_with_enhanced_code(): void
    {
        $this->ehlo();
        $this->assertSame('252 2.5.2 Cannot VRFY user, but will accept message and attempt delivery', $this->server->handle('VRFY user@example.com'));
    }

    public function test_noop_accepts_and_ignores_arguments(): void
    {
        $this->assertSame('250 2.0.0 OK', $this->server->handle('NOOP'));
        $this->assertSame('250 2.0.0 OK', $this->server->handle('NOOP keep-alive text'));
    }

    public function test_enhanced_status_codes_are_present_on_representative_replies(): void
    {
        $this->assertSame('500 5.5.2 Syntax error, command unrecognized', $this->server->handle('UNKNOWN'));
        $this->assertSame('501 5.5.4 Syntax: DATA', $this->server->handle('DATA now'));
        $this->assertSame('503 5.5.1 Bad sequence of commands', $this->server->handle('DATA'));
        $this->assertSame('221 2.0.0 Bye', $this->server->handle('QUIT'));
    }

    public function test_pipelined_invalid_command_gets_its_reply_and_connection_survives(): void
    {
        $this->server->receive("NOOP\r\nFOO\r\nNOOP\r\n");

        $this->assertSame([
            '250 2.0.0 OK',
            '500 5.5.2 Syntax error, command unrecognized',
            '250 2.0.0 OK',
        ], $this->session->responses);
        $this->assertFalse($this->session->closed);
    }

    public function test_error_limit_closes_with_421(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->assertEnhanced('500', $this->server->handle('FOO'));
        }

        $this->assertSame('421 4.7.0 Too many errors', $this->server->handle('NOOP'));
        $this->assertTrue($this->session->closed);
    }

    public function test_repeated_noop_commands_count_toward_the_junk_limit(): void
    {
        for ($i = 0; $i < 100; $i++) {
            $this->assertSame('250 2.0.0 OK', $this->server->handle('NOOP'));
        }

        $this->assertSame('250 2.0.0 OK', $this->server->handle('NOOP'));

        for ($i = 0; $i < 19; $i++) {
            $this->assertEnhanced('500', $this->server->handle('FOO'));
        }

        $this->assertSame('421 4.7.0 Too many errors', $this->server->handle('NOOP'));
        $this->assertTrue($this->session->closed);
    }

    public function test_excessive_pipelined_commands_close_the_connection(): void
    {
        $this->server->receive(str_repeat("NOOP\r\n", 102));

        $this->assertSame('421 4.7.0 Too many pipelined commands', $this->session->responses[count($this->session->responses) - 1]);
        $this->assertTrue($this->session->closed);
    }

    public function test_pipelined_message_body_lines_do_not_count_as_commands(): void
    {
        $body = str_repeat("body line\r\n", 150);
        $this->server->receive(
            "EHLO client.example\r\nMAIL FROM:<sender@example.com>\r\nRCPT TO:<recipient@example.com>\r\n"
            ."DATA\r\n".$body.".\r\n"
        );

        $this->assertFalse($this->session->closed);
        $this->assertCount(1, $this->messages);
        $this->assertStringContainsString($body, $this->messages[0]->content);
        $this->assertSame(
            '250 2.0.0 Message received',
            $this->session->responses[count($this->session->responses) - 1]
        );
    }

    public function test_incoming_message_exposes_protocol_and_security_state(): void
    {
        $this->server->handle('EHLO client.example');
        $this->server->handle('MAIL FROM:<sender@example.com>');
        $this->server->handle('RCPT TO:<recipient@example.com>');
        $this->server->handle('DATA');
        $this->server->handle('body');
        $this->server->handle('.');

        $message = $this->messages[0];
        $this->assertSame('ESMTP', $message->protocol);
        $this->assertFalse($message->isTls());
        $this->assertFalse($message->secure);
        $this->assertFalse($message->authenticated());
        $this->assertNull($message->authIdentity());
        $this->assertSame('client.example', $message->clientHostname);
        $this->assertStringContainsString('with ESMTP;', $message->content);
    }

    public function test_smtp_protocol_is_reported_without_ehlo(): void
    {
        $this->server->handle('HELO client.example');
        $this->server->handle('MAIL FROM:<sender@example.com>');
        $this->server->handle('RCPT TO:<recipient@example.com>');
        $this->server->handle('DATA');
        $this->server->handle('body');
        $this->server->handle('.');

        $this->assertSame('SMTP', $this->messages[0]->protocol);
        $this->assertStringContainsString('with SMTP;', $this->messages[0]->content);
    }

    public function test_authenticated_tls_session_reports_esmtpsa_and_auth_accepts_empty_parameter(): void
    {
        $session = new TlsSession;
        $messages = [];
        $server = new Server($session, new Configuration(function (IncomingMessage $message) use (&$messages) {
            $messages[] = $message;
        }, authenticate: fn (string $user, string $password): bool => $user === 'user@example.com' && $password === 'secret'));
        $server->handle('EHLO before.example');
        $server->handle('STARTTLS');
        $session->completeHandshake();
        $server->handle('EHLO after.example');

        $this->assertSame('250 2.1.0 Ok', $server->handle('MAIL FROM:<sender@example.com> AUTH=<>'));
        $server->handle('RSET');
        $this->assertSame('235 2.7.0 Authentication successful', $server->handle('AUTH PLAIN '.base64_encode("\0user@example.com\0secret")));
        $this->assertSame('250 2.1.0 Ok', $server->handle('MAIL FROM:<sender@example.com> AUTH=+2B'));
        $this->assertSame('250 2.1.5 Ok', $server->handle('RCPT TO:<recipient@example.com>'));
        $server->handle('DATA');
        $server->handle('body');
        $this->assertSame('250 2.0.0 Message received', $server->handle('.'));

        $message = $messages[0];
        $this->assertSame('ESMTPSA', $message->protocol);
        $this->assertTrue($message->isTls());
        $this->assertTrue($message->secure);
        $this->assertTrue($message->authenticated());
        $this->assertSame('user@example.com', $message->authIdentity());
        $this->assertStringContainsString('with ESMTPSA;', $message->content);
    }

    public function test_secure_smtp_utf8_session_reports_transport_security(): void
    {
        $session = new TlsSession;
        $messages = [];
        $server = new Server($session, new Configuration(function (IncomingMessage $message) use (&$messages) {
            $messages[] = $message;
        }));
        $server->handle('EHLO before.example');
        $server->handle('STARTTLS');
        $session->completeHandshake();
        $server->handle('EHLO after.example');
        $server->handle('MAIL FROM:<sender@example.com> SMTPUTF8');
        $server->handle('RCPT TO:<recipient@example.com>');
        $server->handle('DATA');
        $server->handle('body');
        $this->assertSame('250 2.0.0 Message received', $server->handle('.'));

        $message = $messages[0];
        $this->assertSame('UTF8SMTPS', $message->protocol);
        $this->assertTrue($message->isTls());
        $this->assertStringContainsString('with UTF8SMTPS;', $message->content);
    }
}
