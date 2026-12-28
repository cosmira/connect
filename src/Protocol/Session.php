<?php

namespace Cosmira\Connect\Protocol;

use LogicException;
use RuntimeException;

abstract class Session
{
    public ?string $clientHostname = null;
    public bool $extendedGreeting = false;
    public bool $smtpUtf8 = false;
    public bool $authenticationRequired = false;
    public ?string $authIdentity = null;
    public ?string $sender = null;
    /** @var list<string> */
    public array $recipients = [];
    public bool $awaitingData = false;
    public bool $closed = false;

    private int $bufferMemoryBytes = 65_536;
    /** @var resource|null */
    private $message = null;

    public function addRecipient(string $email): void
    {
        if (! in_array($email, $this->recipients, true)) {
            $this->recipients[] = $email;
        }
    }

    public function beginData(int $memoryBytes = 65_536): void
    {
        $this->bufferMemoryBytes = $memoryBytes;
        $this->awaitingData = true;
    }

    public function addMessageLine(string $line): void
    {
        if ($this->message === null) {
            $this->message = $this->openBuffer();
        }

        $data = $line."\r\n";

        if (fwrite($this->message, $data) !== strlen($data)) {
            throw new RuntimeException('Cannot write the message buffer.');
        }
    }

    public function getMessage(): string
    {
        $message = $this->message;

        if ($message === null) {
            return '';
        }

        if (! rewind($message)) {
            throw new RuntimeException('Cannot read the message buffer.');
        }

        $content = stream_get_contents($message);

        if ($content === false) {
            throw new RuntimeException('Cannot read the message buffer.');
        }

        return $content;
    }

    public function discardMessage(): void
    {
        if ($this->message === null) {
            return;
        }

        $message = $this->message;
        $this->message = null;
        fclose($message);
    }

    public function reset(): void
    {
        $this->sender = null;
        $this->recipients = [];
        $this->discardMessage();
        $this->awaitingData = false;
        $this->smtpUtf8 = false;
    }

    public function restart(): void
    {
        $this->reset();
        $this->clientHostname = null;
        $this->extendedGreeting = false;
        $this->authIdentity = null;
    }

    public function authenticate(string $identity): void
    {
        $this->authIdentity = $identity;
    }

    public function close(): void
    {
        $this->closed = true;
    }

    public function isBackpressured(): bool
    {
        return false;
    }

    public function onDrain(callable $callback): void {}

    public function getPeerAddress(): ?string
    {
        return null;
    }

    abstract public function write(?string $response = ''): mixed;

    public function canStartTls(): bool
    {
        return false;
    }

    public function isSecure(): bool
    {
        return false;
    }

    public function startTls(callable $onSecure): void
    {
        throw new LogicException('This session does not support STARTTLS.');
    }

    public function abort(): void
    {
        $this->restart();
        $this->close();
    }

    public function completeTls(): void
    {
        if (! $this->isSecure()) {
            $this->abort();

            return;
        }

        $this->restart();
    }

    private function openBuffer()
    {
        $message = fopen('php://temp/maxmemory:'.$this->bufferMemoryBytes, 'w+b');

        if ($message === false) {
            throw new RuntimeException('Cannot open the message buffer.');
        }

        return $message;
    }
}
