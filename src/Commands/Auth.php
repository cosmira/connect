<?php

namespace Cosmira\Connect\Commands;

use Cosmira\Connect\Protocol\Action;
use Cosmira\Connect\Protocol\AuthLimiterInterface;
use Cosmira\Connect\Protocol\Configuration;
use Cosmira\Connect\Protocol\Reply;
use Cosmira\Connect\Protocol\Session;
use Cosmira\Connect\Protocol\Status;
use Psr\Log\LogLevel;
use SensitiveParameter;
use Throwable;

final class Auth implements Action
{
    private const MECHANISMS = ['PLAIN', 'LOGIN'];
    private const PLAIN = 'PLAIN';
    private const USERNAME_CHALLENGE = 'VXNlcm5hbWU6';
    private const PASSWORD_CHALLENGE = 'UGFzc3dvcmQ6';
    private const TOO_MANY_ATTEMPTS = '4.7.0 Too many authentication attempts; try again later';

    private ?string $challenge = null;
    private ?string $username = null;
    private int $attempts = 0;

    public function __construct(private AuthLimiterInterface $limiter) {}

    public function isChallenging(): bool
    {
        return $this->challenge !== null;
    }

    public function handle(
        Session $session,
        #[SensitiveParameter] string $argument,
        Configuration $config,
    ): Reply {
        $reply = $this->guard($session, $argument);

        if ($reply !== null) {
            return $reply;
        }

        $parts = explode(' ', $argument, 2);
        $mechanism = strtoupper($parts[0]);

        if (! in_array($mechanism, self::MECHANISMS, true)) {
            return Status::COMMAND_NOT_SUPPORTED->reply(
                '5.5.4 Unsupported authentication mechanism',
            );
        }

        if (! $this->limiter->attempt($session->getPeerAddress() ?? 'unknown')) {
            $session->close();

            return $this->fail(
                $session,
                $config,
                Status::TEMPORARY_FAILURE->reply(self::TOO_MANY_ATTEMPTS),
                'too many attempts',
            );
        }

        $this->attempts++;
        $this->challenge = $mechanism === self::PLAIN ? 'plain' : 'username';
        $initial = $parts[1] ?? null;

        if ($initial !== null) {
            return $this->continue($session, $initial, $config);
        }

        return $mechanism === self::PLAIN
            ? Status::AUTH_CHALLENGE->reply()
            : Status::AUTH_CHALLENGE->reply(self::USERNAME_CHALLENGE);
    }

    public function continue(
        Session $session,
        #[SensitiveParameter] string $response,
        Configuration $config,
    ): Reply {
        if ($response === '*') {
            return $this->fail(
                $session,
                $config,
                Status::PARAMETERS_ERROR->reply('5.7.0 Authentication canceled'),
                'canceled',
            );
        }

        $decoded = $this->decode($response);

        if ($decoded === null) {
            return $this->fail(
                $session,
                $config,
                Status::PARAMETERS_ERROR->reply('5.5.2 Invalid authentication response'),
                'invalid response',
            );
        }

        if ($this->challenge === 'plain') {
            return $this->plain($session, $decoded, $config);
        }

        return $this->login($session, $decoded, $config);
    }

    private function guard(Session $session, string $argument): ?Reply
    {
        if (! $session->extendedGreeting) {
            return Status::BAD_SEQUENCE->reply('5.5.1 Send EHLO first');
        }

        if ($session->authIdentity !== null || $session->sender !== null) {
            return Status::BAD_SEQUENCE->reply('5.5.1 AUTH not permitted in the current state');
        }

        if (! $session->isSecure()) {
            return Status::AUTH_REQUIRED->reply('5.7.0 Must issue STARTTLS first');
        }

        if ($argument === '') {
            return Status::PARAMETERS_ERROR->reply('5.5.2 AUTH requires a mechanism');
        }

        return null;
    }

    private function decode(string $response): ?string
    {
        $decoded = base64_decode($response, true);

        if ($decoded === false) {
            return null;
        }

        if (base64_encode($decoded) !== $response || preg_match('//u', $decoded) !== 1) {
            return null;
        }

        return $decoded;
    }

    private function plain(Session $session, string $decoded, Configuration $config): Reply
    {
        $parts = explode("\0", $decoded);

        if (count($parts) !== 3 || $parts[1] === '' || $parts[2] === '') {
            return $this->fail(
                $session,
                $config,
                Status::PARAMETERS_ERROR->reply('5.5.2 Invalid PLAIN response'),
                'invalid PLAIN response',
            );
        }

        [$authorization, $username, $password] = $parts;

        if ($authorization !== '' && $authorization !== $username) {
            return $this->fail(
                $session,
                $config,
                Status::AUTH_FAILED->reply(),
                'authorization mismatch',
                $username,
            );
        }

        return $this->verify($session, $username, $password, $config);
    }

    private function login(Session $session, string $decoded, Configuration $config): Reply
    {
        if ($decoded === '' || str_contains($decoded, "\0")) {
            return $this->fail(
                $session,
                $config,
                Status::PARAMETERS_ERROR->reply('5.5.2 Invalid LOGIN response'),
                'invalid LOGIN response',
            );
        }

        if ($this->challenge === 'username') {
            $this->username = $decoded;
            $this->challenge = 'password';

            return Status::AUTH_CHALLENGE->reply(self::PASSWORD_CHALLENGE);
        }

        return $this->finishLogin($session, $decoded, $config);
    }

    private function finishLogin(Session $session, string $password, Configuration $config): Reply
    {
        $username = $this->username;

        if ($this->challenge !== 'password' || $username === null) {
            return $this->fail(
                $session,
                $config,
                Status::PARAMETERS_ERROR->reply('5.5.2 No LOGIN challenge in progress'),
                'no LOGIN challenge',
            );
        }

        return $this->verify($session, $username, $password, $config);
    }

    private function verify(
        Session $session,
        string $username,
        #[SensitiveParameter] string $password,
        Configuration $config,
    ): Reply {
        $this->challenge = null;
        $this->username = null;

        if (! $this->limiter->attempt('user:'.$username)) {
            return $this->fail(
                $session,
                $config,
                Status::TEMPORARY_FAILURE->reply(self::TOO_MANY_ATTEMPTS),
                'too many attempts',
                $username,
            );
        }

        try {
            $verify = $config->authenticate;

            if ($verify === null || $verify($username, $password) !== true) {
                return $this->fail(
                    $session,
                    $config,
                    Status::AUTH_FAILED->reply(),
                    'invalid credentials',
                    $username,
                );
            }
        } catch (Throwable) {
            // Callback exception messages and traces may contain credentials.
            $context = $config->context($session, [
                'success'  => false,
                'username' => $username,
                'reason'   => 'callback failed',
            ]);
            $config->emit(Configuration::EVENT_ERROR, $context);
            $config->log(LogLevel::ERROR, 'SMTP authentication callback failed.', $context);

            return $this->fail(
                $session,
                $config,
                Status::TEMPORARY_FAILURE->reply(),
                'callback failed',
                $username,
            );
        }

        $session->authenticate($username);
        $context = $config->context($session, ['success' => true, 'username' => $username]);
        $config->emit(Configuration::EVENT_AUTH, $context);
        $config->metrics()->authSucceeded();
        $config->log(LogLevel::INFO, 'SMTP authentication succeeded.', $context);

        return Status::AUTH_SUCCESS->reply();
    }

    private function fail(
        Session $session,
        Configuration $config,
        Reply $response,
        string $reason,
        ?string $username = null,
    ): Reply {
        $this->challenge = null;
        $this->username = null;
        $extra = ['success' => false, 'reason' => $reason];

        if ($username !== null) {
            $extra['username'] = $username;
        }

        $context = $config->context($session, $extra);
        $config->emit(Configuration::EVENT_AUTH, $context);
        $config->metrics()->authFailed();
        $config->log(LogLevel::WARNING, 'SMTP authentication failed.', $context);

        if ($this->attempts >= 5) {
            $session->close();
        }

        return $response;
    }
}
