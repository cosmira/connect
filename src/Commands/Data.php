<?php

namespace Cosmira\Connect\Commands;

use Cosmira\Connect\Protocol\Action;
use Cosmira\Connect\Protocol\Configuration;
use Cosmira\Connect\Protocol\Reply;
use Cosmira\Connect\Protocol\Session;
use Cosmira\Connect\Protocol\Status;

class Data implements Action
{
    public function handle(Session $session, string $argument, Configuration $config): Reply
    {
        if ($argument !== '') {
            return Status::PARAMETERS_ERROR->reply('Syntax: DATA');
        }

        if ($session->sender === null || $session->recipients === []) {
            return Status::BAD_SEQUENCE->reply();
        }

        $session->beginData($config->bufferBytes);

        return Status::START_MAIL_INPUT->reply();
    }
}
