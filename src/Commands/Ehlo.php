<?php

namespace Cosmira\Connect\Commands;

use Cosmira\Connect\Protocol\Configuration;
use Cosmira\Connect\Protocol\Reply;
use Cosmira\Connect\Protocol\Session;
use Cosmira\Connect\Protocol\Status;

class Ehlo extends Helo
{
    public function handle(Session $session, string $argument, Configuration $config): Reply
    {
        $reply = parent::handle($session, $argument, $config);

        if ($reply->status !== Status::SUCCESS) {
            return $reply;
        }

        $session->extendedGreeting = true;
        $lines = [$config->hostname, 'PIPELINING', 'SIZE '.$config->maxMessageBytes];

        if ($session->canStartTls() && ! $session->isSecure()) {
            $lines[] = 'STARTTLS';
        }

        if ($config->authenticate !== null && $session->isSecure()) {
            $lines[] = 'AUTH PLAIN LOGIN';
        }

        $lines[] = 'ENHANCEDSTATUSCODES';
        $lines[] = '8BITMIME';
        $lines[] = 'SMTPUTF8';

        return Status::SUCCESS->reply(...$lines)->withoutEnhanced();
    }
}
