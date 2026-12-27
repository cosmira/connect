<?php

namespace Cosmira\Connect\Laravel\Tests\Fixtures;

use Cosmira\Connect\IncomingMessage;
use Cosmira\Connect\Laravel\Contracts\MessageHandler;

class RecordingMessageHandler implements MessageHandler
{
    /** @var IncomingMessage[] */
    public array $messages = [];

    public function handle(IncomingMessage $message): void
    {
        $this->messages[] = $message;
    }
}
