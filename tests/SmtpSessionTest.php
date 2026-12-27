<?php

namespace Cosmira\Connect\Tests;

use Cosmira\Connect\Connections\LocalSession;
use PHPUnit\Framework\TestCase;

class SmtpSessionTest extends TestCase
{
    public function test_can_store_client_hostname()
    {
        $session = new LocalSession;
        $session->setClientHostname('example.com');

        $this->assertEquals('example.com', $session->getClientHostname());
    }

    public function test_can_store_sender_and_recipients()
    {
        $session = new LocalSession;
        $session->setSender('sender@example.com');
        $session->addRecipient('recipient@example.com');

        $this->assertEquals('sender@example.com', $session->getSender());
        $this->assertContains('recipient@example.com', $session->getRecipients());
    }

    public function test_transaction_reset_and_tls_restart_preserve_the_authentication_requirement(): void
    {
        $session = new LocalSession;
        $session->setClientHostname('client.example');
        $session->useExtendedGreeting();
        $session->requireAuthentication();
        $session->authenticate('user@example.com');
        $session->setSender('sender@example.com');
        $session->addRecipient('recipient@example.com');
        $session->beginData();
        $session->addMessageLine('body');
        $session->reset();
        $this->assertTrue($session->hasExtendedGreeting());
        $this->assertTrue($session->requiresAuthentication());
        $this->assertSame('user@example.com', $session->getAuthenticatedIdentity());
        $this->assertSame([], $session->getRecipients());
        $this->assertSame('', $session->getMessage());
        $this->assertFalse($session->isAwaitingData());
        $session->restart();
        $this->assertFalse($session->hasExtendedGreeting());
        $this->assertTrue($session->requiresAuthentication());
        $this->assertNull($session->getClientHostname());
        $this->assertNull($session->getAuthenticatedIdentity());
        $this->assertFalse($session->isClosed());
    }

    public function test_can_store_message_lines()
    {
        $session = new LocalSession;
        $session->addMessageLine('Hello');
        $session->addMessageLine('World');

        $this->assertEquals("Hello\r\nWorld\r\n", $session->getMessage());
    }
}
