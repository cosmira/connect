<?php

namespace Cosmira\Connect\Tests;

use Cosmira\Connect\Commands\Data;
use Cosmira\Connect\Commands\Helo;
use Cosmira\Connect\Commands\Mail;
use Cosmira\Connect\Commands\Rcpt;
use Cosmira\Connect\Message;
use Cosmira\Connect\Protocol\Configuration;
use Cosmira\Connect\Protocol\LocalSession;
use Cosmira\Connect\Protocol\Status;
use PHPUnit\Framework\TestCase;

class SmtpHandlersTest extends TestCase
{
    public function test_handlers_enforce_the_envelope_even_when_called_directly(): void
    {
        $session = new LocalSession;
        $config = new Configuration(fn () => null);
        $mail = new Mail;
        $rcpt = new Rcpt;
        $data = new Data;
        $this->assertStringStartsWith('503 ', (string) $mail->handle($session, 'FROM:<>', $config));
        $this->assertStringStartsWith('503 ', (string) $rcpt->handle($session, 'TO:<user@example.com>', $config));
        $this->assertStringStartsWith('503 ', (string) $data->handle($session, '', $config));
        (new Helo)->handle($session, 'client.example', $config);
        $this->assertSame(Status::SUCCESS, $mail->handle($session, 'FROM:<>', $config)->status);
        $this->assertSame(Status::SUCCESS, $rcpt->handle($session, 'TO:<user@example.com>', $config)->status);
        $this->assertStringStartsWith('354 ', (string) $data->handle($session, '', $config));
    }

    public function test_message_handler_rejects_input_outside_data(): void
    {
        $handler = new Message(function () {
            $this->fail('No transaction is in progress.');
        });
        $this->assertStringStartsWith('503 ', (string) $handler->handle(new LocalSession, 'body'));
    }
}
