<?php

use Cosmira\Connect\Connections\Tls;
use Cosmira\Connect\Protocol\Configuration;
use Cosmira\Connect\Protocol\IncomingMessage;

return new Configuration(
    port: 0,
    tls: new Tls(__DIR__.'/cert.pem', __DIR__.'/key.pem'),
    authenticate: function (string $username, string $password): bool {
        if ($username === 'unavailable') {
            throw new RuntimeException('Secret: '.$password);
        }

        return $username === 'user@example.com' && hash_equals('test-password', $password);
    },
    acceptRecipient: fn (string $email): bool => $email === 'recipient@example.com',
    onMessage: function (IncomingMessage $message): void {
        $record = json_encode([
            'sender'     => $message->sender,
            'recipients' => $message->recipients,
            'identity'   => $message->authIdentity,
            'content'    => base64_encode($message->content),
        ], JSON_THROW_ON_ERROR)."\n";

        if (file_put_contents(__DIR__.'/messages.jsonl', $record, FILE_APPEND | LOCK_EX) !== strlen($record)) {
            throw new RuntimeException('Storage failed');
        }
    },
);
