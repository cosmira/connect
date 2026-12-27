<?php

namespace Cosmira\Connect\Actions;

use Cosmira\Connect\Configuration;
use Cosmira\Connect\Connections\Session;
use Cosmira\Connect\Reply;
use Cosmira\Connect\Server;
use Cosmira\Connect\Status;

class Help implements Action
{
    private const TOPICS = [
        'HELO'     => 'Syntax: HELO hostname',
        'EHLO'     => 'Syntax: EHLO hostname',
        'MAIL'     => 'Syntax: MAIL FROM:<address> [parameters]',
        'RCPT'     => 'Syntax: RCPT TO:<address> [parameters]',
        'DATA'     => 'Syntax: DATA',
        'RSET'     => 'Syntax: RSET',
        'NOOP'     => 'Syntax: NOOP',
        'VRFY'     => 'Syntax: VRFY address [SMTPUTF8]',
        'QUIT'     => 'Syntax: QUIT',
        'HELP'     => 'Syntax: HELP [topic]',
        'AUTH'     => 'Syntax: AUTH PLAIN|LOGIN [initial-response]',
        'STARTTLS' => 'Syntax: STARTTLS',
        'EXPN'     => 'Syntax: EXPN list',
    ];

    public function handle(Session $session, string $argument, Configuration $config): Reply
    {
        if ($argument === '') {
            return Status::HELP->reply('Commands: '.implode(' ', array_keys(Server::commands($config))));
        }

        $topic = strtoupper($argument);

        if (! isset(self::TOPICS[$topic]) || ! isset(Server::commands($config)[$topic])) {
            return Status::PARAMETERS_ERROR->reply('Unknown HELP topic: '.$argument);
        }

        return Status::HELP->reply(self::TOPICS[$topic]);
    }
}
