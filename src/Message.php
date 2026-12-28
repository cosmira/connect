<?php

namespace Cosmira\Connect;

use Closure;
use Cosmira\Connect\Protocol\Configuration;
use Cosmira\Connect\Protocol\Hostname;
use Cosmira\Connect\Protocol\IncomingMessage;
use Cosmira\Connect\Protocol\Reply;
use Cosmira\Connect\Protocol\Session;
use Cosmira\Connect\Protocol\Status;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Log\LogLevel;
use Throwable;

class Message
{
    private Closure $onMessage;

    /**
     * @param callable(IncomingMessage): void $onMessage Persist before returning; throw on failure.
     */
    public function __construct(
        callable $onMessage,
        private string $hostname = 'localhost',
        private ?Configuration $config = null,
    ) {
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

            $config = $this->config;

            if ($config !== null) {
                $context = $config->context($session, [
                    'sender'     => $sender,
                    'recipients' => count($session->recipients),
                ]);
                $config->emit(Configuration::EVENT_MESSAGE, $context);
                $config->log(LogLevel::INFO, 'SMTP message accepted.', $context);
            }

            return Status::SUCCESS->reply('Message received');
        } catch (Throwable) {
            $this->reportFailure($session, $sender);

            return Status::PROCESSING_ERROR->reply();
        }
    }

    private function reportFailure(Session $session, string $sender): void
    {
        $config = $this->config;

        if ($config === null) {
            error_log('SMTP message processing failed.');

            return;
        }

        $context = $config->context($session, [
            'sender'     => $sender,
            'recipients' => count($session->recipients),
            'reason'     => 'message processing failed',
        ]);
        $config->emit(Configuration::EVENT_ERROR, $context);
        $config->log(LogLevel::ERROR, 'SMTP message processing failed.', $context);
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
