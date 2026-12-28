<?php

namespace Cosmira\Connect;

use Closure;
use Cosmira\Connect\Protocol\Hostname;
use Cosmira\Connect\Protocol\IncomingMessage;
use Cosmira\Connect\Protocol\Reply;
use Cosmira\Connect\Protocol\Session;
use Cosmira\Connect\Protocol\Status;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

class Message
{
    private Closure $onMessage;

    /**
     * @param callable(IncomingMessage): void $onMessage Persist before returning; throw on failure.
     */
    public function __construct(callable $onMessage, private string $hostname = 'localhost')
    {
        $this->onMessage = Closure::fromCallable($onMessage);
    }

    public function handle(Session $session, string $line, string $protocol = 'SMTP'): ?Reply
    {
        if (! $session->awaitingData || $session->sender === null || $session->recipients === []) {
            return Status::BAD_SEQUENCE->reply();
        }

        if ($line !== '.') {
            $session->addMessageLine(str_starts_with($line, '.') ? substr($line, 1) : $line);

            return null;
        }

        $reply = $this->receive($session, $session->sender, $protocol);
        $session->reset();

        return $reply;
    }

    private function receive(Session $session, string $sender, string $protocol): Reply
    {
        try {
            $receivedAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $client = Hostname::normalize($session->clientHostname);
            $peer = $session->getPeerAddress();
            $trace = $this->trace($client, $peer, $protocol, $receivedAt);

            ($this->onMessage)(new IncomingMessage(
                sender: $sender,
                recipients: $session->recipients,
                content: $trace.$session->getMessage(),
                clientHostname: $client,
                authIdentity: $session->authIdentity,
                peerAddress: $peer,
                receivedAt: $receivedAt,
                protocol: $protocol,
            ));

            return Status::SUCCESS->reply('Message received');
        } catch (Throwable) {
            error_log('SMTP message processing failed.');

            return Status::PROCESSING_ERROR->reply();
        }
    }

    private function trace(
        string $client,
        ?string $peer,
        string $protocol,
        DateTimeImmutable $receivedAt,
    ): string {
        $address = $peer === null ? '' : ' (['.(str_contains($peer, ':') ? 'IPv6:' : '').$peer.'])';

        return 'Received: from '.$client.$address
            ."\r\n\tby ".$this->hostname.' with '.$protocol
            .'; '.$receivedAt->format('r')."\r\n";
    }
}
