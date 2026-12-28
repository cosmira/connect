<?php

require dirname(__DIR__, 2).'/vendor/autoload.php';

use Cosmira\Connect\Protocol\Configuration;
use Cosmira\Connect\Protocol\LocalSession;
use Cosmira\Connect\Server;

$servers = [];
for ($i = 0; $i < 4; $i++) {
    $server = new Server(new LocalSession, new Configuration(fn () => throw new RuntimeException('Not yet accepted')));
    $server->receive("EHLO client.example\r\nMAIL FROM:<>\r\nRCPT TO:<user@example.com>\r\nDATA\r\n");
    for ($line = 0; $line < 8500; $line++) {
        $server->handle(str_repeat('x', 998));
    }
    $servers[] = $server;
}
echo count($servers).' buffered messages';
