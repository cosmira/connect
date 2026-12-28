<?php

namespace Cosmira\Connect\Commands;

use Cosmira\Connect\Protocol\Action;
use Cosmira\Connect\Protocol\Configuration;
use Cosmira\Connect\Protocol\EnvelopePath;
use Cosmira\Connect\Protocol\Reply;
use Cosmira\Connect\Protocol\Session;
use Cosmira\Connect\Protocol\Status;

class Mail implements Action
{
    private const UNSUPPORTED = 'Unsupported option: ';
    private const AUTH_VALUE = '/^(?:[\x21-\x2a\x2c-\x3c\x3e-\x7e]|\+[0-9a-f]{2})+$/iD';
    private const UNICODE = '5.6.7 Must declare SMTPUTF8 to send unicode address';
    private const FLAGS = [
        'utf8'        => false,
        'size'        => false,
        'body'        => false,
        'auth'        => false,
        'invalidAuth' => false,
        'sizeLimit'   => false,
    ];

    public function handle(Session $session, string $argument, Configuration $config): Reply
    {
        $reply = $this->guard($session);

        if ($reply !== null) {
            return $reply;
        }

        $path = $this->path($argument);

        if ($path === null) {
            return Status::PARAMETERS_ERROR->reply('MAIL FROM:<address>');
        }

        $tokens = $this->parameters($path);

        if ($tokens !== [] && ! $session->extendedGreeting) {
            return Status::MAIL_PARAMETER_UNSUPPORTED->reply(self::UNSUPPORTED.$tokens[0]);
        }

        $flags = self::FLAGS;
        $reply = $this->applyParameters($tokens, $session, $config, $flags);

        if ($reply !== null) {
            return $reply;
        }

        $reply = $this->parameterErrors($flags);

        if ($reply !== null) {
            return $reply;
        }

        $reply = $this->acceptSender($session, $path, $flags['utf8']);

        if ($reply !== null) {
            return $reply;
        }

        return Status::SUCCESS->reply('2.1.0 Ok');
    }

    private function guard(Session $session): ?Reply
    {
        if ($session->authenticationRequired && $session->authIdentity === null) {
            return Status::AUTH_REQUIRED->reply();
        }

        if ($session->clientHostname === null || $session->sender !== null) {
            return Status::BAD_SEQUENCE->reply();
        }

        return null;
    }

    private function path(string $argument): ?EnvelopePath
    {
        if (preg_match('/^FROM:[ \t]*(<.*)$/iD', $argument, $matches) !== 1) {
            return null;
        }

        return EnvelopePath::parse($matches[1]);
    }

    /**
     * @return list<string>
     */
    private function parameters(EnvelopePath $path): array
    {
        $parameters = trim($path->parameters);

        if ($parameters === '') {
            return [];
        }

        $tokens = preg_split('/[ \t]+/', $parameters);

        return $tokens === false ? [] : $tokens;
    }

    /**
     * @param list<string>        $tokens
     * @param array<string, bool> $flags
     */
    private function applyParameters(
        array $tokens,
        Session $session,
        Configuration $config,
        array &$flags,
    ): ?Reply {
        foreach ($tokens as $token) {
            $reply = $this->applyParameter($token, $session, $config, $flags);

            if ($reply !== null) {
                return $reply;
            }

            if ($flags['invalidAuth']) {
                break;
            }
        }

        return null;
    }

    /**
     * @param array<string, bool> $flags
     */
    private function applyParameter(
        string $token,
        Session $session,
        Configuration $config,
        array &$flags,
    ): ?Reply {
        $position = strpos($token, '=');
        $keyword = strtoupper($position === false ? $token : substr($token, 0, $position));
        $value = $position === false ? null : substr($token, $position + 1);

        return match ($keyword) {
            'SMTPUTF8' => $this->smtpUtf8($value, $flags),
            'SIZE'     => $this->size($value, $config, $flags),
            'BODY'     => $this->body($value, $token, $flags),
            'AUTH'     => $this->authParameter($value, $token, $session, $config, $flags),
            default    => $this->unknownParameter($position, $token, $flags),
        };
    }

    /**
     * @param array<string, bool> $flags
     */
    private function smtpUtf8(?string $value, array &$flags): ?Reply
    {
        if ($value !== null) {
            return Status::PARAMETERS_ERROR->reply('Bad SMTPUTF8 parameter syntax');
        }

        if ($flags['utf8']) {
            return Status::PARAMETERS_ERROR->reply('Duplicate SMTPUTF8 parameter');
        }

        $flags['utf8'] = true;

        return null;
    }

    /**
     * @param array<string, bool> $flags
     */
    private function size(?string $value, Configuration $config, array &$flags): ?Reply
    {
        if ($value === null || $value === '' || ctype_digit($value) === false) {
            return Status::PARAMETERS_ERROR->reply('Bad message size syntax');
        }

        if ($flags['size']) {
            return Status::PARAMETERS_ERROR->reply('Duplicate SIZE parameter');
        }

        $flags['size'] = true;

        if (self::exceedsLimit($value, $config->maxMessageBytes)) {
            $flags['sizeLimit'] = true;
        }

        return null;
    }

    private static function exceedsLimit(string $size, int $limit): bool
    {
        $normalized = ltrim($size, '0');
        $normalized = $normalized === '' ? '0' : $normalized;
        $limitString = (string) $limit;

        if (strlen($normalized) !== strlen($limitString)) {
            return strlen($normalized) > strlen($limitString);
        }

        return strcmp($normalized, $limitString) > 0;
    }

    /**
     * @param array<string, bool> $flags
     */
    private function body(?string $value, string $token, array &$flags): ?Reply
    {
        if ($value === null || ! in_array(strtoupper($value), ['7BIT', '8BITMIME'], true)) {
            return Status::MAIL_PARAMETER_UNSUPPORTED->reply(self::UNSUPPORTED.$token);
        }

        if ($flags['body']) {
            return Status::PARAMETERS_ERROR->reply('Duplicate BODY parameter');
        }

        $flags['body'] = true;

        return null;
    }

    /**
     * @param array<string, bool> $flags
     */
    private function authParameter(
        ?string $value,
        string $token,
        Session $session,
        Configuration $config,
        array &$flags,
    ): ?Reply {
        if ($value === null || $config->authenticate === null || ! $session->isSecure()) {
            return Status::MAIL_PARAMETER_UNSUPPORTED->reply(self::UNSUPPORTED.$token);
        }

        if ($flags['auth']) {
            return Status::PARAMETERS_ERROR->reply('Duplicate AUTH parameter');
        }

        if (preg_match(self::AUTH_VALUE, $value) !== 1) {
            $flags['invalidAuth'] = true;

            return null;
        }

        $flags['auth'] = true;

        return null;
    }

    /**
     * @param array<string, bool> $flags
     */
    private function unknownParameter(int|false $position, string $token, array &$flags): ?Reply
    {
        if ($flags['auth'] && $position === false) {
            $flags['invalidAuth'] = true;

            return null;
        }

        return Status::MAIL_PARAMETER_UNSUPPORTED->reply(self::UNSUPPORTED.$token);
    }

    /**
     * @param array<string, bool> $flags
     */
    private function parameterErrors(array $flags): ?Reply
    {
        if ($flags['invalidAuth']) {
            return Status::PARAMETERS_ERROR->reply('Invalid AUTH parameter');
        }

        if ($flags['sizeLimit']) {
            return Status::ACTION_ABORTED->reply('Message size exceeds fixed limit');
        }

        return null;
    }

    private function acceptSender(Session $session, EnvelopePath $path, bool $utf8): ?Reply
    {
        if (preg_match('/[^\x00-\x7f]/', $path->address) === 1 && ! $utf8) {
            return Status::MAILBOX_NAME_ERROR->reply(self::UNICODE);
        }

        $email = $path->mailbox($utf8);

        if ($email === null) {
            return Status::MAILBOX_NAME_ERROR->reply();
        }

        $session->sender = $email;

        if ($utf8) {
            $session->smtpUtf8 = true;
        }

        return null;
    }
}
