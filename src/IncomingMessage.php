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
    ) {}
}
