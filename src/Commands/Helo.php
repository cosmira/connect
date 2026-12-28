<?php

namespace Cosmira\Connect\Commands;

use Cosmira\Connect\Protocol\Action;
use Cosmira\Connect\Protocol\Configuration;
use Cosmira\Connect\Protocol\Hostname;
use Cosmira\Connect\Protocol\Reply;
use Cosmira\Connect\Protocol\Session;
use Cosmira\Connect\Protocol\Status;

class Helo implements Action
{
    public function handle(Session $session, string $argument, Configuration $config): Reply
    {
        if (! Hostname::isValid($argument)) {
            return Status::PARAMETERS_ERROR->reply('HELO/EHLO hostname');
        }

        $session->reset();
        $session->clientHostname = $argument;
        $session->extendedGreeting = false;

        return Status::SUCCESS->reply($config->hostname)->withoutEnhanced();
    }
}
