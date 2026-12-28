<?php

namespace Cosmira\Connect\Tests;

use Cosmira\Connect\Protocol\Status;
use PHPUnit\Framework\TestCase;

class ReplyTest extends TestCase
{
    public function test_default_message_and_status_remain_available_before_serialization(): void
    {
        $reply = Status::SUCCESS->reply();
        $this->assertSame(Status::SUCCESS, $reply->status);
        $this->assertSame('250 2.0.0 OK', (string) $reply);
    }

    public function test_custom_text_replaces_the_default_message(): void
    {
        $this->assertSame('250 2.0.0 Message received', (string) Status::SUCCESS->reply('Message received'));
        $this->assertSame('501 5.5.4 MAIL FROM:<address>', (string) Status::PARAMETERS_ERROR->reply('MAIL FROM:<address>'));
    }

    public function test_explicit_enhanced_status_code_is_not_duplicated(): void
    {
        $this->assertSame('250 2.1.0 Ok', (string) Status::SUCCESS->reply('2.1.0 Ok'));
        $this->assertSame('553 5.6.7 Must declare SMTPUTF8 to send unicode address',
            (string) Status::MAILBOX_NAME_ERROR->reply('5.6.7 Must declare SMTPUTF8 to send unicode address'));
    }

    public function test_multiline_reply_repeats_the_enhanced_code_on_every_line(): void
    {
        $this->assertSame("250-2.0.0 smtp.example.com\r\n250-2.0.0 STARTTLS\r\n250 2.0.0 AUTH PLAIN LOGIN",
            (string) Status::SUCCESS->reply('smtp.example.com', 'STARTTLS', 'AUTH PLAIN LOGIN'));
        $this->assertSame("250-smtp.example.com\r\n250-STARTTLS\r\n250 AUTH PLAIN LOGIN",
            (string) Status::SUCCESS->reply('smtp.example.com', 'STARTTLS', 'AUTH PLAIN LOGIN')->withoutEnhanced());
    }

    public function test_empty_sasl_challenge_preserves_the_required_space(): void
    {
        $this->assertSame('334 ', (string) Status::AUTH_CHALLENGE->reply());
    }
}
