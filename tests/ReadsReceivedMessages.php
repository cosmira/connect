<?php

namespace Cosmira\Connect\Tests;

use Cosmira\Connect\Protocol\IncomingMessage;

trait ReadsReceivedMessages
{
    private function originalContent(IncomingMessage $message): string
    {
        $parts = explode("\r\n", $message->content, 3);
        $this->assertStringStartsWith('Received: from ', $parts[0]);
        $this->assertStringStartsWith("\tby ", $parts[1]);

        return $parts[2];
    }
}
