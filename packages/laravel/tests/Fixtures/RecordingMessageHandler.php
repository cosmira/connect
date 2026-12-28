<?php

namespace Cosmira\Connect\Laravel\Tests\Fixtures;

use Cosmira\Connect\Laravel\Contracts\MessageHandler;
use Cosmira\Connect\Protocol\IncomingMessage;

class RecordingMessageHandler implements MessageHandler
{
    /** @var IncomingMessage[] */
    public array $messages = [];

    public function handle(IncomingMessage $message): void
    {
        $this->messages[] = $message;
    }
}
