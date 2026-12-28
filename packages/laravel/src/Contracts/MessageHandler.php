<?php

namespace Cosmira\Connect\Laravel\Contracts;

use Cosmira\Connect\IncomingMessage;

interface MessageHandler
{
    public function handle(IncomingMessage $message): void;
}
