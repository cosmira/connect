<?php

namespace Cosmira\Connect\Connections;

trait SessionData
{
    private ?string $clientHostname = null;
    private bool $extendedGreeting = false;
    private bool $smtpUtf8 = false;
    private bool $authenticationRequired = false;
    private ?string $authenticatedIdentity = null;
    private ?string $sender = null;
    /** @var list<string> */
    private array $recipients = [];
    private bool $awaitingData = false;
    private int $bufferMemoryBytes = 65_536;
    /** @var resource|null */
    private $message = null;
    private bool $closed = false;

    public function setClientHostname(string $hostname): void
    {
        $this->clientHostname = $hostname;
        $this->extendedGreeting = false;
    }

    public function getClientHostname(): ?string
    {
        return $this->clientHostname;
    }

    public function useExtendedGreeting(): void
    {
        $this->extendedGreeting = true;
    }

    public function hasExtendedGreeting(): bool
    {
        return $this->extendedGreeting;
    }

    public function useSmtpUtf8(): void
    {
        $this->smtpUtf8 = true;
    }

    public function hasSmtpUtf8(): bool
    {
        return $this->smtpUtf8;
    }

    public function requireAuthentication(): void
    {
        $this->authenticationRequired = true;
    }

    public function requiresAuthentication(): bool
    {
        return $this->authenticationRequired;
    }

    public function setSender(string $email): void
    {
        $this->sender = $email;
    }

    public function getSender(): ?string
    {
        return $this->sender;
    }

    public function addRecipient(string $email): void
    {
        if (! in_array($email, $this->recipients, true)) {
            $this->recipients[] = $email;
        }
    }

    /** @return list<string> */
    public function getRecipients(): array
    {
        return $this->recipients;
    }

    public function beginData(int $memoryBytes = 65_536): void
    {
        $this->bufferMemoryBytes = $memoryBytes;
        $this->awaitingData = true;
    }

    public function isAwaitingData(): bool
    {
        return $this->awaitingData;
    }

    public function addMessageLine(string $line): void
    {
        if ($this->message === null) {
            $message = @fopen('php://temp/maxmemory:'.$this->bufferMemoryBytes, 'w+b');

            if ($message === false) {
                throw new \RuntimeException('Cannot open the message buffer.');
            }

            $this->message = $message;
        }

        $data = $line."\r\n";

        if (@fwrite($this->message, $data) !== strlen($data)) {
            throw new \RuntimeException('Cannot write the message buffer.');
        }
    }

    public function getMessage(): string
    {
        $message = $this->message;

        if ($message === null) {
            return '';
        }

        if (! rewind($message) || ($content = stream_get_contents($message)) === false) {
            throw new \RuntimeException('Cannot read the message buffer.');
        }

        return $content;
    }

    public function discardMessage(): void
    {
        if ($this->message !== null) {
            $message = $this->message;
            $this->message = null;
            fclose($message);
        }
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

    public function close(): void
    {
        $this->closed = true;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function reset(): void
    {
        $this->sender = null;
        $this->recipients = [];
        $this->discardMessage();
        $this->awaitingData = false;
        $this->smtpUtf8 = false;
    }

    public function export(): string
    {
        return $this->getMessage();
    }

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
        throw new \LogicException('This session does not support STARTTLS.');
    }

    public function authenticate(string $identity): void
    {
        $this->authenticatedIdentity = $identity;
    }

    public function getAuthenticatedIdentity(): ?string
    {
        return $this->authenticatedIdentity;
    }

    public function restart(): void
    {
        $this->reset();
        $this->clientHostname = null;
        $this->extendedGreeting = false;
        $this->authenticatedIdentity = null;
    }

    public function abort(): void
    {
        $this->restart();
        $this->close();
    }
}
