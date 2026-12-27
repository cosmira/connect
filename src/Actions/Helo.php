<?php

namespace Cosmira\Connect\Actions;

use Cosmira\Connect\Configuration;
use Cosmira\Connect\Connections\Session;
use Cosmira\Connect\Hostname;
use Cosmira\Connect\Reply;
use Cosmira\Connect\Status;

class Helo implements Action
{
    public function handle(Session $session, string $argument, Configuration $config): Reply
    {
        if (! Hostname::isValid($argument)) {
            return Status::PARAMETERS_ERROR->reply('HELO/EHLO hostname');
        }

        $session->reset();
        $session->setClientHostname($argument);

        return Status::SUCCESS->reply($config->hostname)->withoutEnhanced();
    }
}
