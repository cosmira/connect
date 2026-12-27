<?php

namespace Cosmira\Connect\Connections;

interface Session
{
    public function setClientHostname(string $hostname): void;

    public function getClientHostname(): ?string;

    public function useExtendedGreeting(): void;

    public function hasExtendedGreeting(): bool;

    public function useSmtpUtf8(): void;

    public function hasSmtpUtf8(): bool;

    public function requireAuthentication(): void;

    public function requiresAuthentication(): bool;

    public function setSender(string $email): void;

    public function getSender(): ?string;

    public function addRecipient(string $email): void;

    /** @return string[] */
    public function getRecipients(): array;

    public function beginData(int $memoryBytes = 65_536): void;

    public function isAwaitingData(): bool;

    public function addMessageLine(string $line): void;

    public function getMessage(): string;

    public function discardMessage(): void;

    public function isBackpressured(): bool;

    public function onDrain(callable $callback): void;

    public function getPeerAddress(): ?string;

    public function close(): void;

    public function isClosed(): bool;

    /** Clear the transaction, preserving the greeting and connection state. */
    public function reset(): void;

    public function write(?string $response = ''): mixed;

    public function export(): string;

    public function canStartTls(): bool;

    public function isSecure(): bool;

    /** Start encryption after the ready reply has been written. Abort on failure. */
    public function startTls(callable $onSecure): void;

    public function authenticate(string $identity): void;

    public function getAuthenticatedIdentity(): ?string;

    /** Discard the greeting, authentication, and transaction after TLS. */
    public function restart(): void;

    /** Immediately close the transport without sending a plaintext reply. */
    public function abort(): void;
}
