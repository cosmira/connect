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
            return Status::PARAMETERS_ERROR->reply('Syntax: STARTTLS');
        }

        if (! $session->hasExtendedGreeting() || $session->isSecure() || $session->getSender() !== null) {
            return Status::BAD_SEQUENCE->reply('STARTTLS not permitted in the current state');
        }

        if (! $session->canStartTls()) {
            return Status::TEMPORARY_FAILURE->reply('TLS not available');
        }

        return Status::READY->reply('Ready to start TLS');
    }
}
