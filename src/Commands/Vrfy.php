<?php

namespace Cosmira\Connect\Commands;

use Cosmira\Connect\Protocol\Action;
use Cosmira\Connect\Protocol\Configuration;
use Cosmira\Connect\Protocol\EnvelopePath;
use Cosmira\Connect\Protocol\Reply;
use Cosmira\Connect\Protocol\Session;
use Cosmira\Connect\Protocol\Status;

class Vrfy implements Action
{
    private const SYNTAX = 'Syntax: VRFY address [SMTPUTF8]';
    private const UNICODE = '5.6.7 Must declare SMTPUTF8 to send unicode address';
    private const BAD_ADDRESS = '5.1.3 Bad recipient address syntax';

    public function handle(Session $session, string $argument, Configuration $config): Reply
    {
        $parts = $this->parts($argument);

        if ($parts === null) {
            return Status::PARAMETERS_ERROR->reply(self::SYNTAX);
        }

        [$address, $utf8] = $parts;
        $reply = $this->validateMailbox($address, $utf8);

        return $reply ?? Status::CANNOT_VERIFY->reply();
    }

    private function validateMailbox(string $address, bool $utf8): ?Reply
    {
        if (! $utf8 && preg_match('/[^\x00-\x7f]/', $address) === 1) {
            return Status::MAILBOX_NAME_ERROR->reply(self::UNICODE);
        }

        $path = EnvelopePath::parse(str_starts_with($address, '<') ? $address : '<'.$address.'>');

        if ($path === null || $path->parameters !== '') {
            return Status::PARAMETERS_ERROR->reply(self::BAD_ADDRESS);
        }

        $mailbox = $path->mailbox($utf8);

        if ($mailbox === null || $mailbox === '') {
            return Status::PARAMETERS_ERROR->reply(self::BAD_ADDRESS);
        }

        return null;
    }

    /**
     * @return array{string, bool}|null
     */
    private function parts(string $argument): ?array
    {
        if ($argument === '') {
            return null;
        }

        $tokens = preg_split('/[ \t]+/', $argument);

        if ($tokens === false || $tokens === []) {
            return null;
        }

        $last = $tokens[count($tokens) - 1];
        $utf8 = count($tokens) > 1 && strcasecmp($last, 'SMTPUTF8') === 0;

        if ($utf8) {
            array_pop($tokens);
        }

        if (count($tokens) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $tokens[0]) === 1) {
            return null;
        }

        return [$tokens[0], $utf8];
    }
}
