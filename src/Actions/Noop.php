<?php

namespace Cosmira\Connect\Actions;

use Cosmira\Connect\Configuration;
use Cosmira\Connect\Connections\Session;
use Cosmira\Connect\Reply;
use Cosmira\Connect\Status;

class Noop implements Action
{
    public function handle(Session $session, string $argument, Configuration $config): Reply
    {
        return Status::SUCCESS->reply();
    }
}
