<?php

namespace Cosmira\Connect\Actions;

use Cosmira\Connect\Configuration;
use Cosmira\Connect\Connections\Session;
use Cosmira\Connect\Reply;
use Cosmira\Connect\Status;

class Data implements Action
{
    public function handle(Session $session, string $argument, Configuration $config): Reply
    {
        if ($argument !== '') {
            return Status::PARAMETERS_ERROR->reply('Syntax: DATA');
        }

        if ($session->getSender() === null || $session->getRecipients() === []) {
            return Status::BAD_SEQUENCE->reply();
        }

        $session->beginData($config->bufferMemoryBytes);

        return Status::START_MAIL_INPUT->reply();
    }
}
