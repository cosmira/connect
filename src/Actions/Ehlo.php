<?php

namespace Cosmira\Connect\Actions;

use Cosmira\Connect\Configuration;
use Cosmira\Connect\Connections\Session;
use Cosmira\Connect\Reply;
use Cosmira\Connect\Status;

class Ehlo extends Helo
{
    public function handle(Session $session, string $argument, Configuration $config): Reply
    {
        $reply = parent::handle($session, $argument, $config);

        if ($reply->status !== Status::SUCCESS) {
            return $reply;
        }

        $session->useExtendedGreeting();
        $lines = [$config->hostname];

        if ($session->canStartTls() && ! $session->isSecure()) {
            $lines[] = 'STARTTLS';
        }

        if ($config->authenticate !== null && $session->isSecure()) {
            $lines[] = 'AUTH PLAIN LOGIN';
        }

        return Status::SUCCESS->reply(...$lines);
    }
}
