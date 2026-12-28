<?php

namespace Cosmira\Connect\Protocol;

use DateTimeImmutable;

final readonly class IncomingMessage
{
    public bool $secure;

    /** @param string[] $recipients SMTP envelope recipients, including Bcc. */
    public function __construct(
        public string $sender,
        public array $recipients,
        public string $content,
        public string $clientHostname,
        public ?string $authIdentity = null,
        public ?string $peerAddress = null,
        public ?DateTimeImmutable $receivedAt = null,
        public string $protocol = 'ESMTP',
    ) {
        $this->secure = preg_match('/^(?:ESMTP|UTF8SMTP)S/', $protocol) === 1;
    }

    public function isTls(): bool
    {
        return $this->secure;
    }

    public function authenticated(): bool
    {
        return $this->authIdentity !== null;
    }

    public function authIdentity(): ?string
    {
        return $this->authIdentity;
    }
}
