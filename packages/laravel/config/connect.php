<?php

use Cosmira\Connect\Laravel\Handlers\LogMessageHandler;

return [
    // Hostname announced in the SMTP greeting and EHLO response.
    'hostname' => env('CONNECT_HOSTNAME', 'localhost'),

    // Address and port the listener binds to.
    'address' => env('CONNECT_ADDRESS', '127.0.0.1'),
    'port'    => (int) env('CONNECT_PORT', 2525),

    // STARTTLS certificate and key. Leave both empty to disable STARTTLS.
    'tls' => [
        'certificate' => env('CONNECT_TLS_CERTIFICATE'),
        'private_key' => env('CONNECT_TLS_PRIVATE_KEY'),
        'passphrase'  => env('CONNECT_TLS_PASSPHRASE', ''),
    ],

    // Connection and message limits.
    'max_connections'        => (int) env('CONNECT_MAX_CONNECTIONS', 100),
    'max_connections_per_ip' => (int) env('CONNECT_MAX_CONNECTIONS_PER_IP', 10),
    'max_recipients'         => (int) env('CONNECT_MAX_RECIPIENTS', 100),
    'max_message_bytes'      => (int) env('CONNECT_MAX_MESSAGE_BYTES', 10_485_760),
    'buffer_memory_bytes'    => (int) env('CONNECT_BUFFER_MEMORY_BYTES', 65_536),
    'max_pending_bytes'      => (int) env('CONNECT_MAX_PENDING_BYTES', 65_536),
    'max_auth_attempts'      => (int) env('CONNECT_MAX_AUTH_ATTEMPTS', 10),
    'auth_window'            => (int) env('CONNECT_AUTH_WINDOW', 60),

    // Timeouts in seconds.
    'idle_timeout'          => (int) env('CONNECT_IDLE_TIMEOUT', 300),
    'tls_handshake_timeout' => (int) env('CONNECT_TLS_HANDSHAKE_TIMEOUT', 30),
    'close_timeout'         => (int) env('CONNECT_CLOSE_TIMEOUT', 5),
    'connection_timeout'    => (int) env('CONNECT_CONNECTION_TIMEOUT', 600),

    // Handler class names or callables. Recipient and authentication handlers
    // may be null to disable recipient filtering or AUTH respectively.
    'handlers' => [
        'message'      => env('CONNECT_MESSAGE_HANDLER', LogMessageHandler::class),
        'recipient'    => env('CONNECT_RECIPIENT_HANDLER'),
        'authenticate' => env('CONNECT_AUTHENTICATE_HANDLER'),
    ],

    // Log channel and level used by package handlers.
    'logging' => [
        'enabled' => (bool) env('CONNECT_LOGGING_ENABLED', true),
        'channel' => env('CONNECT_LOG_CHANNEL'),
        'level'   => env('CONNECT_LOG_LEVEL', 'info'),
    ],
];
