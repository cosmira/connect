<?php

namespace Cosmira\Connect\Commands;

use Cosmira\Connect\Protocol\Action;
use Cosmira\Connect\Protocol\Configuration;
use Cosmira\Connect\Protocol\Reply;
use Cosmira\Connect\Protocol\Session;
use Cosmira\Connect\Protocol\Status;

class Expn implements Action
{
    public function handle(Session $session, string $argument, Configuration $config): Reply
    {
        return Status::COMMAND_NOT_IMPLEMENTED->reply();
    }
}
