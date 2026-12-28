<?php

use Cosmira\Connect\Listener;
use Cosmira\Connect\Protocol\Configuration;
use Cosmira\Connect\Protocol\IncomingMessage;
use React\EventLoop\Loop;

require dirname(__DIR__).'/vendor/autoload.php';

$directory = $argv[1];
$storage = $argv[2];
$accepted = $bytes = $peakConnections = 0;
$socket = null;
$telemetry = fopen($directory.'/php.csv', 'w');
fputcsv($telemetry, ['time', 'accepted', 'bytes', 'active', 'peak_connections', 'heap_used', 'heap_allocated', 'heap_peak'], escape: '');

$listener = new Listener(new Configuration(
    port: 0,
    maxConnections: 4096,
    maxPerIp: 4096,
    idleTimeout: 120,
    sessionTimeout: 600,
    acceptRecipient: fn (string $email): bool => $email === 'recipient@example.test',
    onMessage: function (IncomingMessage $message) use ($directory, $storage, &$accepted, &$bytes, &$peakConnections, &$socket): void {
        if ($message->sender !== 'sender@example.test' || $message->recipients !== ['recipient@example.test']) {
            throw new RuntimeException('Unexpected envelope.');
        }

        $file = fopen($directory.'/messages/'.($accepted + 1).'.eml', 'xb');

        try {
            if (fwrite($file, $message->content) !== strlen($message->content)) {
                throw new RuntimeException('Incomplete write.');
            }
            if ($storage === 'fsync' && (! fflush($file) || ! fsync($file))) {
                throw new RuntimeException('Cannot sync message.');
            }
        } finally {
            fclose($file);
        }

        $accepted++;
        $bytes += strlen($message->content);
        $peakConnections = max($peakConnections, count($socket->getConnections()));
    },
));

$socket = $listener->listen();
Loop::addPeriodicTimer(0.1, function () use ($telemetry, $socket, &$accepted, &$bytes, &$peakConnections): void {
    $active = count($socket->getConnections());
    $peakConnections = max($peakConnections, $active);
    fputcsv($telemetry, [microtime(true), $accepted, $bytes, $active, $peakConnections,
        memory_get_usage(), memory_get_usage(true), memory_get_peak_usage(true)], escape: '');
    fflush($telemetry);
});

echo $socket->getAddress().PHP_EOL;
Loop::run();
