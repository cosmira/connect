<?php

namespace Cosmira\Connect\Tests;

use Cosmira\Connect\Protocol\AuthLimiter;
use Cosmira\Connect\Protocol\AuthLimiterInterface;
use Cosmira\Connect\Protocol\Configuration;
use Cosmira\Connect\Protocol\IncomingMessage;
use Cosmira\Connect\Protocol\LocalSession;
use Cosmira\Connect\Server;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class SmtpSecurityTest extends TestCase
{
    private const EHLO_PLAIN = "250-localhost\r\n250-PIPELINING\r\n250-SIZE 10485760\r\n250-STARTTLS\r\n250-ENHANCEDSTATUSCODES\r\n250-8BITMIME\r\n250 SMTPUTF8";

    private const EHLO_TLS = "250-localhost\r\n250-PIPELINING\r\n250-SIZE 10485760\r\n250-AUTH PLAIN LOGIN\r\n250-ENHANCEDSTATUSCODES\r\n250-8BITMIME\r\n250 SMTPUTF8";

    use AssertsErrorLogs;

    private TlsSession $session;
    private Server $server;
    private array $credentials = [];
    private array $messages = [];

    protected function setUp(): void
    {
        $this->session = new TlsSession;
        $this->server = new Server($this->session, new Configuration(function (IncomingMessage $message) {
            $this->messages[] = $message;
        }, authenticate: function (string $username, string $password): bool {
            $this->credentials[] = [$username, $password];

            return $username === 'user@example.com' && $password === 'secret';
        }));
    }

    private function encrypt(): void
    {
        $this->assertSame(self::EHLO_PLAIN, $this->server->handle('EHLO before.example'));
        $this->assertStringStartsWith('220 ', $this->server->handle('STARTTLS'));
        $this->session->completeHandshake();
        $this->assertSame(self::EHLO_TLS, $this->server->handle('EHLO after.example'));
    }

    private function plain(): string
    {
        return 'AUTH PLAIN '.base64_encode("\0user@example.com\0secret");
    }

    public function test_shared_auth_budget_blocks_verification_and_is_not_reset_by_success(): void
    {
        $calls = 0;
        $config = new Configuration(fn () => null, authenticate: function () use (&$calls): bool {
            return ++$calls === 1;
        });
        $limiter = new AuthLimiter(2, 60);

        foreach (['235 ', '535 ', '454 '] as $expected) {
            $session = new TlsSession;
            $server = new Server($session, $config, $limiter);
            $server->handle('EHLO before.example');
            $server->handle('STARTTLS');
            $session->completeHandshake();
            $server->handle('EHLO after.example');
            $this->assertStringStartsWith($expected, $server->handle($this->plain()));
        }

        $this->assertSame(2, $calls, 'Throttled attempts must not reach the credential provider.');
        $this->assertTrue($session->closed);
        $this->assertNull($session->authIdentity);
    }

    public function test_username_budget_is_shared_across_peer_addresses(): void
    {
        $calls = 0;
        $config = new Configuration(fn () => null, authenticate: function () use (&$calls): bool {
            $calls++;

            return false;
        });
        $limiter = new AuthLimiter(2, 60);

        foreach (['192.0.2.1', '192.0.2.2', '192.0.2.3'] as $index => $peer) {
            $session = new class($peer) extends TlsSession
            {
                public function __construct(private string $peer) {}

                public function getPeerAddress(): ?string
                {
                    return $this->peer;
                }
            };
            $server = new Server($session, $config, $limiter);
            $server->handle('EHLO before.example');
            $server->handle('STARTTLS');
            $session->completeHandshake();
            $server->handle('EHLO after.example');
            $expected = $index < 2 ? '535 ' : '454 ';
            $this->assertStringStartsWith($expected, $server->handle($this->plain()));
        }

        $this->assertSame(2, $calls, 'The third peer must be throttled for the username.');
    }

    public function test_custom_limiter_receives_peer_and_username_keys(): void
    {
        $limiter = new class implements AuthLimiterInterface
        {
            /** @var list<string> */
            public array $keys = [];

            public function attempt(string $key): bool
            {
                $this->keys[] = $key;

                return true;
            }
        };
        $config = new Configuration(fn () => null, authenticate: fn (): bool => true, limiter: $limiter);
        $server = new Server($this->session, $config);
        $server->handle('EHLO before.example');
        $server->handle('STARTTLS');
        $this->session->completeHandshake();
        $server->handle('EHLO after.example');
        $this->assertStringStartsWith('235 ', $server->handle($this->plain()));
        $this->assertSame(['unknown', 'user:user@example.com'], $limiter->keys);
    }

    public function test_starttls_resets_all_pre_tls_state_and_requires_a_new_ehlo(): void
    {
        $this->server->handle('EHLO before.example');
        $this->session->authenticate('untrusted-before-tls');
        $this->server->handle('STARTTLS');
        $this->assertSame('', $this->server->handle('NOOP'));
        $this->session->completeHandshake();
        $this->assertNull($this->session->clientHostname);
        $this->assertNull($this->session->authIdentity);
        $this->assertStringStartsWith('503 ', $this->server->handle('MAIL FROM:<>'));
        $this->assertStringStartsWith('503 ', $this->server->handle($this->plain()));
        $this->assertSame(self::EHLO_TLS, $this->server->handle('EHLO after.example'));
        $this->assertStringStartsWith('235 ', $this->server->handle($this->plain()));
    }

    public function test_plaintext_pipelined_commands_are_discarded_at_starttls(): void
    {
        $this->server->receive("EHLO before.example\r\nSTARTTLS\r\nEHLO injected.example\r\nMAIL FROM:<>\r\n");
        $this->assertCount(2, $this->session->responses);
        $this->server->receive($this->plain()."\r\n");
        $this->assertCount(2, $this->session->responses);
        $this->session->completeHandshake();
        $this->assertNull($this->session->sender);
        $this->assertNull($this->session->clientHostname);
        $this->server->receive("NOOP\r\n");
        $this->assertSame('250 2.0.0 OK', $this->session->responses[2]);
        $this->assertSame([], $this->credentials);
    }

    #[DataProvider('invalidStartTlsSequences')]
    public function test_starttls_is_only_available_in_the_correct_state(array $commands, string $argument, string $code): void
    {
        foreach ($commands as $command) {
            $this->server->handle($command);
        }
        $this->assertStringStartsWith($code.' ', $this->server->handle('STARTTLS'.$argument));
        $this->assertFalse($this->session->isSecure());
    }

    public static function invalidStartTlsSequences(): array
    {
        return [
            [[], '', '503'],
            [['HELO client.example'], '', '503'],
            [['EHLO client.example'], ' extra', '501'],
            [['EHLO client.example', 'MAIL FROM:<>'], '', '503'],
        ];
    }

    public function test_no_starttls_is_advertised_without_transport_support(): void
    {
        $session = new LocalSession;
        $server = new Server($session, new Configuration(fn () => null));
        $this->assertSame("250-localhost\r\n250-PIPELINING\r\n250-SIZE 10485760\r\n250-ENHANCEDSTATUSCODES\r\n250-8BITMIME\r\n250 SMTPUTF8", $server->handle('EHLO client.example'));
        $this->assertStringStartsWith('454 ', $server->handle('STARTTLS'));
    }

    public function test_tls_cannot_be_started_again_inside_tls(): void
    {
        $this->encrypt();
        $this->assertStringStartsWith('503 ', $this->server->handle('STARTTLS'));
        $this->assertTrue($this->session->isSecure());
    }

    public function test_transport_exception_aborts_without_sending_plaintext_after_ready(): void
    {
        $session = new class extends TlsSession
        {
            public function startTls(callable $onSecure): void
            {
                throw new RuntimeException('Handshake failed');
            }
        };
        $server = new Server($session, new Configuration(fn () => null));
        $server->receive("EHLO client.example\r\nSTARTTLS\r\nNOOP\r\n");
        $this->assertTrue($session->closed);
        $this->assertCount(2, $session->responses);
        $this->assertStringStartsWith('220 ', $session->responses[1]);
    }

    public function test_transport_cannot_claim_success_without_encryption(): void
    {
        $session = new class extends TlsSession
        {
            public function startTls(callable $onSecure): void
            {
                $onSecure();
            }
        };
        $server = new Server($session, new Configuration(fn () => null));
        $server->handle('EHLO client.example');
        $server->handle('STARTTLS');
        $this->assertTrue($session->closed);
    }

    public function test_auth_is_never_advertised_or_verified_in_plaintext(): void
    {
        $this->server->handle('EHLO client.example');
        $this->assertStringStartsWith('530 ', $this->server->handle($this->plain()));
        $this->assertSame([], $this->credentials);
        $this->assertNull($this->session->authIdentity);
    }

    public function test_plain_initial_response_authenticates_and_survives_transaction_resets(): void
    {
        $this->encrypt();
        $this->assertStringStartsWith('235 ', $this->server->handle($this->plain()));
        $this->assertSame([['user@example.com', 'secret']], $this->credentials);
        $this->assertSame('user@example.com', $this->session->authIdentity);
        $this->assertStringStartsWith('503 ', $this->server->handle($this->plain()));
        $this->server->handle('RSET');
        $this->server->handle('EHLO again.example');
        $this->assertSame('user@example.com', $this->session->authIdentity);
        $this->server->requireAuthentication();
        $this->server->receive("MAIL FROM:<>\r\nRCPT TO:<hidden@example.com>\r\nDATA\r\nSubject: test\r\n\r\nbody\r\n.\r\n");
        $this->assertCount(1, $this->messages);
        $this->assertSame('user@example.com', $this->messages[0]->authIdentity);
        $this->assertSame('user@example.com', $this->session->authIdentity);
    }

    public function test_plain_challenge_response_authenticates(): void
    {
        $this->encrypt();
        $this->assertSame('334 ', $this->server->handle('AUTH PLAIN'));
        $this->assertStringStartsWith('235 ', $this->server->handle(substr($this->plain(), 11)));
    }

    #[DataProvider('loginInitialResponses')]
    public function test_login_authenticates_with_both_initial_response_forms(string $command): void
    {
        $this->encrypt();
        $response = $this->server->handle($command);
        if ($command === 'AUTH LOGIN') {
            $this->assertSame('334 VXNlcm5hbWU6', $response);
            $response = $this->server->handle(base64_encode('user@example.com'));
        }
        $this->assertSame('334 UGFzc3dvcmQ6', $response);
        $this->assertStringStartsWith('235 ', $this->server->handle(base64_encode('secret')));
        $this->assertSame([['user@example.com', 'secret']], $this->credentials);
    }

    public static function loginInitialResponses(): array
    {
        return [['AUTH LOGIN'], ['AUTH LOGIN '.base64_encode('user@example.com')]];
    }

    #[DataProvider('invalidPlainResponses')]
    public function test_malformed_plain_never_reaches_the_callback(string $response, string $code): void
    {
        $this->encrypt();
        $this->assertStringStartsWith($code.' ', $this->server->handle('AUTH PLAIN '.$response));
        $this->assertSame([], $this->credentials);
        $this->assertNull($this->session->authIdentity);
        $this->assertSame('250 2.0.0 OK', $this->server->handle('NOOP'));
    }

    public static function invalidPlainResponses(): array
    {
        return [
            ['!!!!', '501'], ['=', '501'], ['*', '501'],
            [base64_encode("\0user\0"), '501'],
            [base64_encode("\0\0password"), '501'],
            [base64_encode("\0user\0password\0extra"), '501'],
            [base64_encode("user\0password"), '501'],
            [base64_encode("other@example.com\0user@example.com\0secret"), '535'],
            [base64_encode("\0\xff\0secret"), '501'],
            ['AHVz ZXIAc2VjcmV0', '501'],
        ];
    }

    public function test_matching_plain_authorization_identity_is_accepted(): void
    {
        $this->encrypt();
        $this->assertStringStartsWith('235 ', $this->server->handle('AUTH PLAIN '.base64_encode("user@example.com\0user@example.com\0secret")));
    }

    public function test_five_failed_logins_close_the_connection_without_accepting_mail(): void
    {
        $this->encrypt();
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->assertStringStartsWith('535 ', $this->server->handle('AUTH PLAIN '.base64_encode("\0user@example.com\0wrong")));
            $this->assertSame($attempt === 4, $this->session->closed);
        }
        $this->server->receive("MAIL FROM:<>\r\n");
        $this->assertNull($this->session->sender);
        $this->assertCount(5, $this->credentials);
    }

    public function test_auth_cancellation_clears_the_challenge(): void
    {
        $this->encrypt();
        $this->server->handle('AUTH LOGIN');
        $this->server->handle(base64_encode('user@example.com'));
        $this->assertStringStartsWith('501 ', $this->server->handle('*'));
        $this->assertSame('250 2.0.0 OK', $this->server->handle('NOOP'));
        $this->assertStringStartsWith('235 ', $this->server->handle($this->plain()));
        $this->assertCount(1, $this->credentials);
    }

    public function test_auth_is_rejected_during_a_mail_transaction(): void
    {
        $this->encrypt();
        $this->server->handle('MAIL FROM:<>');
        $this->assertStringStartsWith('503 ', $this->server->handle($this->plain()));
        $this->assertSame([], $this->credentials);
    }

    public function test_required_authentication_blocks_mail_before_login(): void
    {
        $this->server->requireAuthentication();
        $this->server->handle('EHLO client.example');
        $this->assertStringStartsWith('530 ', $this->server->handle('MAIL FROM:<>'));
        $this->assertNull($this->session->sender);
        $this->assertSame([], $this->messages);
    }

    public function test_required_authentication_without_a_callback_is_a_configuration_error(): void
    {
        $server = new Server(new LocalSession, new Configuration(fn () => null));
        $this->expectException(LogicException::class);
        $server->requireAuthentication();
    }

    public function test_callback_failure_is_temporary_and_does_not_leak_the_password(): void
    {
        $server = new Server($this->session, new Configuration(fn () => null, authenticate: fn () => throw new RuntimeException('secret password')));
        $server->handle('EHLO client.example');
        $server->handle('STARTTLS');
        $this->session->completeHandshake();
        $server->handle('EHLO client.example');
        $this->assertLogs('SMTP authentication callback failed.', function () use ($server) {
            $this->assertSame('454 4.7.0 Authentication temporarily unavailable', $server->handle($this->plain()));
        });
        $this->assertNull($this->session->authIdentity);
    }

    public function test_truthy_callback_results_cannot_authenticate_a_user(): void
    {
        $server = new Server($this->session, new Configuration(fn () => null, authenticate: fn () => 'yes'));
        $server->handle('EHLO client.example');
        $server->handle('STARTTLS');
        $this->session->completeHandshake();
        $server->handle('EHLO client.example');
        $this->assertStringStartsWith('535 ', $server->handle($this->plain()));
        $this->assertNull($this->session->authIdentity);
    }

    public function test_shared_configuration_does_not_share_authentication_state(): void
    {
        $config = new Configuration(fn () => null, authenticate: fn () => true);
        $first = new TlsSession;
        $second = new TlsSession;
        $servers = [new Server($first, $config), new Server($second, $config)];
        foreach ([$first, $second] as $index => $session) {
            $servers[$index]->handle('EHLO before.example');
            $servers[$index]->handle('STARTTLS');
            $session->completeHandshake();
            $servers[$index]->handle('EHLO after.example');
        }
        $this->assertStringStartsWith('235 ', $servers[0]->handle($this->plain()));
        $servers[1]->requireAuthentication();
        $this->assertStringStartsWith('530 ', $servers[1]->handle('MAIL FROM:<>'));
        $this->assertNull($second->authIdentity);
        $this->assertStringStartsWith('235 ', $servers[1]->handle($this->plain()));
    }

    public function test_authentication_is_not_shared_between_connections(): void
    {
        $this->encrypt();
        $this->server->handle($this->plain());
        $other = new TlsSession;
        $server = new Server($other, new Configuration(fn () => null, authenticate: fn () => true));
        $server->requireAuthentication();
        $server->handle('EHLO other.example');
        $this->assertStringStartsWith('530 ', $server->handle('MAIL FROM:<>'));
        $this->assertNull($other->authIdentity);
    }

    public function test_a_command_during_an_auth_challenge_does_not_execute(): void
    {
        $this->encrypt();
        $this->server->handle('AUTH LOGIN');
        $this->assertStringStartsWith('501 ', $this->server->handle('MAIL FROM:<>'));
        $this->assertNull($this->session->sender);
        $this->assertSame([], $this->credentials);
    }

    public function test_empty_and_unknown_authentication_mechanisms_do_not_start_a_challenge(): void
    {
        $this->encrypt();
        $this->assertStringStartsWith('501 ', $this->server->handle('AUTH'));
        $this->assertStringStartsWith('504 ', $this->server->handle('AUTH CRAM-MD5'));
        $this->assertSame('250 2.0.0 OK', $this->server->handle('NOOP'));
        $this->assertSame([], $this->credentials);
    }

    public function test_oversized_auth_response_is_rejected_before_verification(): void
    {
        $this->encrypt();
        $this->server->handle('AUTH PLAIN');
        $this->server->receive(str_repeat('A', 12287));
        $this->assertTrue($this->session->closed);
        $this->assertSame([], $this->credentials);
    }

    public function test_every_tcp_split_preserves_login_challenge_state(): void
    {
        $wire = "AUTH LOGIN\r\n".base64_encode('user@example.com')."\r\n".base64_encode('secret')."\r\n";
        for ($split = 0; $split <= strlen($wire); $split++) {
            $session = new TlsSession;
            $credentials = [];
            $server = new Server($session, new Configuration(fn () => null, authenticate: function (string $username, string $password) use (&$credentials) {
                $credentials[] = [$username, $password];

                return true;
            }));
            $server->handle('EHLO before.example');
            $server->handle('STARTTLS');
            $session->completeHandshake();
            $server->handle('EHLO after.example');
            $server->receive(substr($wire, 0, $split));
            $server->receive(substr($wire, $split));
            $this->assertSame([['user@example.com', 'secret']], $credentials, "Split $split");
            $this->assertSame('user@example.com', $session->authIdentity);
            $this->assertSame(['334 VXNlcm5hbWU6', '334 UGFzc3dvcmQ6', '235 2.7.0 Authentication successful'], array_slice($session->responses, 3));
        }
    }

    public function test_credentials_with_255_byte_fields_are_supported(): void
    {
        $seen = [];
        $server = new Server($this->session, new Configuration(fn () => null, authenticate: function ($username, $password) use (&$seen) {
            $seen = [$username, $password];

            return true;
        }));
        $server->handle('EHLO client.example');
        $server->handle('STARTTLS');
        $this->session->completeHandshake();
        $server->handle('EHLO client.example');
        $username = str_repeat('u', 255);
        $password = str_repeat('p', 255);
        $server->receive('AUTH PLAIN '.base64_encode("$username\0$username\0$password")."\r\n");
        $this->assertSame([$username, $password], $seen);
        $this->assertSame($username, $this->session->authIdentity);
    }
}
