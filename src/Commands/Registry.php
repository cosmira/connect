<?php

namespace Cosmira\Connect\Commands;

use Cosmira\Connect\Protocol\Action;
use Cosmira\Connect\Protocol\Configuration;

final class Registry
{
    /** @param array<string, Action> $actions */
    private function __construct(private array $actions) {}

    public static function create(Auth $auth, Configuration $config): self
    {
        return new self([
            'HELO'     => new Helo,
            'EHLO'     => new Ehlo,
            'MAIL'     => new Mail,
            'RCPT'     => new Rcpt,
            'DATA'     => new Data,
            'RSET'     => new Rset,
            'NOOP'     => new Noop,
            'VRFY'     => new Vrfy,
            'QUIT'     => new Quit,
            'STARTTLS' => new StartTls,
            ...($config->authenticate !== null ? ['AUTH' => $auth] : []),
            'HELP'     => new Help($config),
            'EXPN'     => new Expn,
        ]);
    }

    public function find(string $command): ?Action
    {
        return $this->actions[$command] ?? null;
    }
}
