<?php

namespace Cosmira\Connect\Actions;

use Cosmira\Connect\Configuration;
use Cosmira\Connect\Connections\Session;
use Cosmira\Connect\Reply;
use Cosmira\Connect\Status;

class StartTls implements Action
{
    public function handle(Session $session, string $argument, Configuration $config): Reply
    {
        if ($argument !== '') {
            return Status::PARAMETERS_ERROR->reply('5.5.2 STARTTLS takes no arguments');
        }

        if (! $session->hasExtendedGreeting() || $session->isSecure() || $session->getSender() !== null) {
            return Status::BAD_SEQUENCE->reply('5.5.1 STARTTLS not permitted in the current state');
        }

        if (! $session->canStartTls()) {
            return Status::TEMPORARY_FAILURE->reply('4.7.0 TLS unavailable');
        }

        return Status::READY->reply('2.0.0 Ready to start TLS');
    }
}
