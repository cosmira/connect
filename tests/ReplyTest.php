<?php

namespace Cosmira\Connect\Tests;

use Cosmira\Connect\Status;
use PHPUnit\Framework\TestCase;

class ReplyTest extends TestCase
{
    public function test_default_message_and_status_remain_available_before_serialization(): void
    {
        $reply = Status::SUCCESS->reply();
        $this->assertSame(Status::SUCCESS, $reply->status);
        $this->assertSame('250 OK', (string) $reply);
    }

    public function test_custom_text_replaces_the_default_message(): void
    {
        $this->assertSame('250 Message received', (string) Status::SUCCESS->reply('Message received'));
        $this->assertSame('501 MAIL FROM:<address>', (string) Status::PARAMETERS_ERROR->reply('MAIL FROM:<address>'));
    }

    public function test_multiline_reply_uses_continuation_markers_until_the_last_line(): void
    {
        $this->assertSame("250-smtp.example.com\r\n250-STARTTLS\r\n250 AUTH PLAIN LOGIN",
            (string) Status::SUCCESS->reply('smtp.example.com', 'STARTTLS', 'AUTH PLAIN LOGIN'));
    }

    public function test_empty_sasl_challenge_preserves_the_required_space(): void
    {
        $this->assertSame('334 ', (string) Status::AUTH_CHALLENGE->reply());
    }
}
