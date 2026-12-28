<?php

namespace Cosmira\Connect\Tests;

use Cosmira\Connect\Protocol\LocalSession;
use PHPUnit\Framework\TestCase;

class SmtpSessionTest extends TestCase
{
    public function test_can_store_client_hostname()
    {
        $session = new LocalSession;
        $session->clientHostname = 'example.com';

        $this->assertEquals('example.com', $session->clientHostname);
    }

    public function test_can_store_sender_and_recipients()
    {
        $session = new LocalSession;
        $session->sender = 'sender@example.com';
        $session->addRecipient('recipient@example.com');

        $this->assertEquals('sender@example.com', $session->sender);
        $this->assertContains('recipient@example.com', $session->recipients);
    }

    public function test_transaction_reset_and_tls_restart_preserve_the_authentication_requirement(): void
    {
        $session = new LocalSession;
        $session->clientHostname = 'client.example';
        $session->extendedGreeting = true;
        $session->authenticationRequired = true;
        $session->authenticate('user@example.com');
        $session->sender = 'sender@example.com';
        $session->addRecipient('recipient@example.com');
        $session->beginData();
        $session->addMessageLine('body');
        $session->reset();
        $this->assertTrue($session->extendedGreeting);
        $this->assertTrue($session->authenticationRequired);
        $this->assertSame('user@example.com', $session->authIdentity);
        $this->assertSame([], $session->recipients);
        $this->assertSame('', $session->getMessage());
        $this->assertFalse($session->awaitingData);
        $session->restart();
        $this->assertFalse($session->extendedGreeting);
        $this->assertTrue($session->authenticationRequired);
        $this->assertNull($session->clientHostname);
        $this->assertNull($session->authIdentity);
        $this->assertFalse($session->closed);
    }

    public function test_can_store_message_lines()
    {
        $session = new LocalSession;
        $session->addMessageLine('Hello');
        $session->addMessageLine('World');

        $this->assertEquals("Hello\r\nWorld\r\n", $session->getMessage());
    }
}
