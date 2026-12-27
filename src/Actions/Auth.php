<?php

namespace Cosmira\Connect\Actions;

use Cosmira\Connect\AuthLimiter;
use Cosmira\Connect\Configuration;
use Cosmira\Connect\Connections\Session;
use Cosmira\Connect\Reply;
use Cosmira\Connect\Status;
use SensitiveParameter;
use Throwable;

final class Auth implements Action
{
    private ?string $challenge = null;
    private ?string $username = null;
    private int $attempts = 0;

    public function __construct(private AuthLimiter $limiter) {}

    public function isChallenging(): bool
    {
        return $this->challenge !== null;
    }

    public function handle(Session $session, #[SensitiveParameter] string $argument, Configuration $config): Reply
    {
        if (! $session->hasExtendedGreeting()) {
            return Status::BAD_SEQUENCE->reply('5.5.1 Send EHLO first');
        }

        if ($session->getAuthenticatedIdentity() !== null || $session->getSender() !== null) {
            return Status::BAD_SEQUENCE->reply('5.5.1 AUTH not permitted in the current state');
        }

        if (! $session->isSecure()) {
            return Status::AUTH_REQUIRED->reply('5.7.0 Must issue STARTTLS first');
        }

        if ($argument === '') {
            return Status::PARAMETERS_ERROR->reply('5.5.2 AUTH requires a mechanism');
        }

        $parts = explode(' ', $argument, 2);
        $mechanism = strtoupper($parts[0]);
        $initial = $parts[1] ?? null;

        if (! in_array($mechanism, ['PLAIN', 'LOGIN'], true)) {
            return Status::COMMAND_NOT_SUPPORTED->reply('5.5.4 Unsupported authentication mechanism');
        }

        if (! $this->limiter->attempt($session->getPeerAddress() ?? 'unknown')) {
            $session->close();

            return Status::TEMPORARY_FAILURE->reply('4.7.0 Too many authentication attempts; try again later');
        }

        $this->attempts++;
        $this->challenge = $mechanism === 'PLAIN' ? 'plain' : 'username';

        if ($initial !== null) {
            return $this->continue($session, $initial, $config);
        }

        return $mechanism === 'PLAIN' ? Status::AUTH_CHALLENGE->reply() : Status::AUTH_CHALLENGE->reply('VXNlcm5hbWU6');
    }

    public function continue(Session $session, #[SensitiveParameter] string $response, Configuration $config): Reply
    {
        if ($response === '*') {
            return $this->fail($session, Status::PARAMETERS_ERROR->reply('5.7.0 Authentication canceled'));
        }

        $decoded = base64_decode($response, true);

        if ($decoded === false || base64_encode($decoded) !== $response || ! preg_match('//u', $decoded)) {
            return $this->fail($session, Status::PARAMETERS_ERROR->reply('5.5.2 Invalid authentication response'));
        }

        if ($this->challenge === 'plain') {
            $parts = explode("\0", $decoded);

            if (count($parts) !== 3 || $parts[1] === '' || $parts[2] === '') {
                return $this->fail($session, Status::PARAMETERS_ERROR->reply('5.5.2 Invalid PLAIN response'));
            }

            [$authorization, $username, $password] = $parts;

            if ($authorization !== '' && $authorization !== $username) {
                return $this->fail($session, Status::AUTH_FAILED->reply());
            }

            return $this->verify($session, $username, $password, $config);
        }

        if ($decoded === '' || str_contains($decoded, "\0")) {
            return $this->fail($session, Status::PARAMETERS_ERROR->reply('5.5.2 Invalid LOGIN response'));
        }

        if ($this->challenge === 'username') {
            $this->username = $decoded;
            $this->challenge = 'password';

            return Status::AUTH_CHALLENGE->reply('UGFzc3dvcmQ6');
        }

        $username = $this->username;

        if ($this->challenge !== 'password' || $username === null) {
            return $this->fail($session, Status::PARAMETERS_ERROR->reply('5.5.2 No LOGIN challenge in progress'));
        }

        return $this->verify($session, $username, $decoded, $config);
    }

    private function verify(Session $session, string $username, #[SensitiveParameter] string $password, Configuration $config): Reply
    {
        $this->challenge = null;
        $this->username = null;

        try {
            $verify = $config->authenticate;

            if ($verify === null || $verify($username, $password) !== true) {
                return $this->fail($session, Status::AUTH_FAILED->reply());
            }
        } catch (Throwable) {
            // Callback exception messages and traces may contain credentials.
            error_log('SMTP authentication callback failed.');

            return $this->fail($session, Status::TEMPORARY_FAILURE->reply());
        }

        $session->authenticate($username);

        return Status::AUTH_SUCCESS->reply();
    }

    private function fail(Session $session, Reply $response): Reply
    {
        $this->challenge = null;
        $this->username = null;

        if ($this->attempts >= 5) {
            $session->close();
        }

        return $response;
    }
}
