<?php

use Cosmira\Connect\Listener;
use Cosmira\Connect\Protocol\Configuration;
use Cosmira\Connect\Protocol\IncomingMessage;

require __DIR__.'/vendor/autoload.php';

$config = [
    'address'              => '127.0.0.1',
    'port'                 => 2525,
    'hostname'             => 'localhost',
    'tls'                  => null, // new \Cosmira\Connect\Tls('/etc/connect/fullchain.pem', '/etc/connect/privkey.pem')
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
    'authenticate'         => null,
    'acceptRecipient'      => null,
    'onMessage'            => function (IncomingMessage $message): void {
        throw new LogicException('Configure onMessage to persist incoming mail.');
    },
];

(new Listener(new Configuration(...$config)))->run();
