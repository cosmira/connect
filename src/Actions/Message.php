<?php

namespace Cosmira\Connect\Actions;

use Closure;
use Cosmira\Connect\Connections\Session;
use Cosmira\Connect\Hostname;
use Cosmira\Connect\IncomingMessage;
use Cosmira\Connect\Reply;
use Cosmira\Connect\Status;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

class Message
{
    private Closure $onMessage;

    /** @param callable(IncomingMessage): void $onMessage Persist before returning; throw on failure. */
    public function __construct(callable $onMessage, private string $hostname = 'localhost')
    {
        $this->onMessage = Closure::fromCallable($onMessage);
    }

    public function handle(Session $session, string $line, string $protocol = 'SMTP'): ?Reply
    {
        $sender = $session->getSender();

        if (! $session->isAwaitingData() || $sender === null || $session->getRecipients() === []) {
            return Status::BAD_SEQUENCE->reply();
        }

        if ($line !== '.') {
            $session->addMessageLine(str_starts_with($line, '.') ? substr($line, 1) : $line);

            return null;
        }

        try {
            $receivedAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $peer = $session->getPeerAddress();
            $client = Hostname::normalize($session->getClientHostname());
            $address = $peer === null ? '' : ' (['.(str_contains($peer, ':') ? 'IPv6:' : '').$peer.'])';
            $trace = 'Received: from '.$client.$address."\r\n\tby ".$this->hostname.' with '.$protocol.'; '.$receivedAt->format('r')."\r\n";

            ($this->onMessage)(new IncomingMessage(
                sender: $sender,
                recipients: $session->getRecipients(),
                content: $trace.$session->getMessage(),
                clientHostname: $client,
                authenticatedIdentity: $session->getAuthenticatedIdentity(),
                peerAddress: $peer,
                receivedAt: $receivedAt,
                secure: $session->isSecure(),
                protocol: $protocol,
            ));

            return Status::SUCCESS->reply('Message received');
        } catch (Throwable) {
            error_log('SMTP message processing failed.');

            return Status::PROCESSING_ERROR->reply();
        } finally {
            $session->reset();
        }
    }
}
