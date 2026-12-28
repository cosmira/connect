<?php

namespace Cosmira\Connect\Commands;

use Cosmira\Connect\Protocol\Action;
use Cosmira\Connect\Protocol\Configuration;
use Cosmira\Connect\Protocol\Reply;
use Cosmira\Connect\Protocol\Session;
use Cosmira\Connect\Protocol\Status;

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

    public function __construct(private Configuration $config) {}

    public function handle(Session $session, string $argument, Configuration $config): Reply
    {
        $topics = $this->topics();

        if ($argument === '') {
            return Status::HELP->reply('Commands: '.implode(' ', array_keys($topics)));
        }

        $topic = strtoupper($argument);

        if (! isset($topics[$topic])) {
            return Status::PARAMETERS_ERROR->reply('Unknown HELP topic: '.$argument);
        }

        return Status::HELP->reply($topics[$topic]);
    }

    /**
     * @return array<string, string>
     */
    private function topics(): array
    {
        $topics = self::TOPICS;

        if ($this->config->authenticate === null) {
            unset($topics['AUTH']);
        }

        return $topics;
    }
}
