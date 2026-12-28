<?php

namespace Cosmira\Connect\Laravel\Contracts;

use Cosmira\Connect\Protocol\IncomingMessage;

interface MessageHandler
{
    public function handle(IncomingMessage $message): void;
}
