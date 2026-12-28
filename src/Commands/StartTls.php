<?php

namespace Cosmira\Connect\Commands;

use Cosmira\Connect\Protocol\Action;
use Cosmira\Connect\Protocol\Configuration;
use Cosmira\Connect\Protocol\Reply;
use Cosmira\Connect\Protocol\Session;
use Cosmira\Connect\Protocol\Status;

class StartTls implements Action
{
    public function handle(Session $session, string $argument, Configuration $config): Reply
    {
        if ($argument !== '') {
            return Status::PARAMETERS_ERROR->reply('Syntax: STARTTLS');
        }

        if (! $session->extendedGreeting || $session->isSecure() || $session->sender !== null) {
            return Status::BAD_SEQUENCE->reply('STARTTLS not permitted in the current state');
        }

        if (! $session->canStartTls()) {
            return Status::TEMPORARY_FAILURE->reply('TLS not available');
        }

        return Status::READY->reply('Ready to start TLS');
    }
}
