<?php

namespace Cosmira\Connect\Actions;

use Cosmira\Connect\Configuration;
use Cosmira\Connect\Connections\Session;
use Cosmira\Connect\Reply;
use Cosmira\Connect\Status;

class Rset implements Action
{
    public function handle(Session $session, string $argument, Configuration $config): Reply
    {
        if ($argument !== '') {
            return Status::PARAMETERS_ERROR->reply('Syntax: RSET');
        }

        $session->reset();

        return Status::SUCCESS->reply('Session reset');
    }
}
