<?php

namespace Cosmira\Connect;

use DateTimeImmutable;

final readonly class IncomingMessage
{
    /** @param string[] $recipients SMTP envelope recipients, including Bcc. */
    public function __construct(
        public string $sender,
        public array $recipients,
        public string $content,
        public string $clientHostname,
        public ?string $authenticatedIdentity = null,
        public ?string $peerAddress = null,
        public ?DateTimeImmutable $receivedAt = null,
        public bool $secure = false,
        public string $protocol = 'ESMTP',
    ) {}

    public function isTls(): bool
    {
        return $this->secure;
    }

    public function authenticated(): bool
    {
        return $this->authenticatedIdentity !== null;
    }

    public function authIdentity(): ?string
    {
        return $this->authenticatedIdentity;
    }
}
