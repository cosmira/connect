<?php

namespace Cosmira\Connect\Actions;

use Cosmira\Connect\Configuration;
use Cosmira\Connect\Connections\Session;
use Cosmira\Connect\EnvelopePath;
use Cosmira\Connect\Reply;
use Cosmira\Connect\Status;

class Vrfy implements Action
{
    public function handle(Session $session, string $argument, Configuration $config): Reply
    {
        $tokens = $argument === '' ? [] : preg_split('/[ \t]+/', $argument);

        if ($tokens === false || $tokens === []) {
            return Status::PARAMETERS_ERROR->reply('Syntax: VRFY address [SMTPUTF8]');
        }

        $utf8 = count($tokens) > 1 && strcasecmp($tokens[count($tokens) - 1], 'SMTPUTF8') === 0;

        if ($utf8) {
            array_pop($tokens);
        }

        if (count($tokens) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $tokens[0])) {
            return Status::PARAMETERS_ERROR->reply('Syntax: VRFY address [SMTPUTF8]');
        }

        $address = $tokens[0];

        if (! $utf8 && preg_match('/[^\x00-\x7f]/', $address)) {
            return Status::MAILBOX_NAME_ERROR->reply('5.6.7 Must declare SMTPUTF8 to send unicode address');
        }

        $path = EnvelopePath::parse(str_starts_with($address, '<') ? $address : '<'.$address.'>');

        if ($path === null || $path->mailbox($utf8) === null || $path->mailbox($utf8) === '' || $path->parameters !== '') {
            return Status::PARAMETERS_ERROR->reply('5.1.3 Bad recipient address syntax');
        }

        return Status::CANNOT_VERIFY->reply();
    }
}
