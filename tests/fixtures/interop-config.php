<?php

use Cosmira\Connect\Connections\Tls;
use Cosmira\Connect\Protocol\Configuration;
use Cosmira\Connect\Protocol\IncomingMessage;

return new Configuration(
    port: 0,
    tls: new Tls(__DIR__.'/cert.pem', __DIR__.'/key.pem'),
    authenticate: fn (string $username, string $password): bool => $username === 'user@example.com'
        && hash_equals('test-password', $password),
    acceptRecipient: fn (string $email): bool => true,
    onMessage: function (IncomingMessage $message): void {
        $record = json_encode([
            'sender'     => $message->sender,
            'recipients' => $message->recipients,
            'identity'   => $message->authIdentity,
            'secure'     => $message->secure,
            'protocol'   => $message->protocol,
            'client'     => $message->clientHostname,
            'content'    => base64_encode($message->content),
        ], JSON_THROW_ON_ERROR)."\n";

        if (file_put_contents(__DIR__.'/messages.jsonl', $record, FILE_APPEND | LOCK_EX) !== strlen($record)) {
            throw new RuntimeException('Storage failed');
        }
    },
);
