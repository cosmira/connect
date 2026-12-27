<?php

namespace Cosmira\Connect\Laravel\Handlers;

use Cosmira\Connect\IncomingMessage;
use Cosmira\Connect\Laravel\Contracts\MessageHandler;
use Psr\Log\LoggerInterface;

class LogMessageHandler implements MessageHandler
{
    public function __construct(
        private LoggerInterface $logger,
        private string $level = 'info',
    ) {}

    public function handle(IncomingMessage $message): void
    {
        $this->logger->log($this->level, 'Incoming SMTP message accepted.', [
            'sender'                 => $message->sender,
            'recipients'             => $message->recipients,
            'size'                   => strlen($message->content),
            'client_hostname'        => $message->clientHostname,
            'authenticated_identity' => $message->authenticatedIdentity,
            'peer_address'           => $message->peerAddress,
        ]);
    }
}
