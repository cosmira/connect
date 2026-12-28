<?php

use Cosmira\Connect\Connections\Tls;
use Cosmira\Connect\Listener;
use Cosmira\Connect\Protocol\Configuration;
use Cosmira\Connect\Protocol\IncomingMessage;

require __DIR__.'/vendor/autoload.php';

$config = [
    'address'              => '127.0.0.1',
    'port'                 => 2525,
    'hostname'             => 'localhost',
    'tls'                  => null, // new Tls('/etc/connect/fullchain.pem', '/etc/connect/privkey.pem')
    'implicitTls'          => false, // true serves SMTPS directly on this port
    'trustedProxies'       => [], // IP addresses or CIDR ranges allowed to send PROXY headers
    'maxConnections'       => 100, // Also bounds simultaneous temporary DATA files.
    'maxPerIp'             => 10,
    'maxMessageBytes'      => 10_485_760,
    'maxRecipients'        => 100,
    'bufferBytes'          => 65_536,
    'maxPendingBytes'      => 65_536,
    'idleTimeout'          => 300,
    'tlsTimeout'           => 30,
    'closeTimeout'         => 5,
    'sessionTimeout'       => 600,
    'maxAuthAttempts'      => 10,
    'authWindow'           => 60,
    'logger'               => null, // optional Psr\Log\LoggerInterface
    'limiter'              => null, // optional Cosmira\Connect\Protocol\AuthLimiterInterface
    'onEvent'              => null, // optional callable(string $event, array $context): void
    'authenticate'         => null,
    'acceptRecipient'      => null,
    'onMessage'            => function (IncomingMessage $message): void {
        throw new LogicException('Configure onMessage to persist incoming mail.');
    },
];

(new Listener(new Configuration(...$config)))->run();
