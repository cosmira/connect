<?php

namespace Cosmira\Connect\Actions;

use Cosmira\Connect\Configuration;
use Cosmira\Connect\Connections\Session;
use Cosmira\Connect\Reply;
use Cosmira\Connect\Status;

class Helo implements Action
{
    public function handle(Session $session, string $argument, Configuration $config): Reply
    {
        if ($argument === '' || preg_match('/[\s\x00-\x1f\x7f]/', $argument)) {
            return Status::PARAMETERS_ERROR->reply('HELO/EHLO <hostname>');
        }

        $session->reset();
        $session->setClientHostname($argument);

        return Status::SUCCESS->reply($config->hostname);
    }
}
