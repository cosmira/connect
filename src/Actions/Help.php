<?php

namespace Cosmira\Connect\Actions;

use Cosmira\Connect\Configuration;
use Cosmira\Connect\Connections\Session;
use Cosmira\Connect\Reply;
use Cosmira\Connect\Server;
use Cosmira\Connect\Status;

class Help implements Action
{
    public function handle(Session $session, string $argument, Configuration $config): Reply
    {
        return Status::HELP->reply(implode(' ', array_keys(Server::commands($config))));
    }
}
