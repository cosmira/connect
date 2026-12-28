<?php

use Cosmira\Connect\Connections\Tls;
use Cosmira\Connect\Listener;
use Cosmira\Connect\Protocol\Configuration;
use Cosmira\Connect\Protocol\IncomingMessage;
use React\EventLoop\Loop;

require dirname(__DIR__).'/vendor/autoload.php';

$configPath = $argv[1] ?? null;
if ($configPath === null) {
    fwrite(STDERR, "Usage: scenario_server.php <config.json>\n");
    exit(1);
}

$config = json_decode(file_get_contents($configPath), true, 512, JSON_THROW_ON_ERROR);
$directory = $config['directory'];
$accepted = $bytes = $peakConnections = 0;
$traceMismatches = $checksumMismatches = $protocolMismatches = $identityMismatches = 0;
$authCalls = $authSuccesses = $authFailures = $authenticatedMessages = 0;
$protocols = [];
$socket = null;
$finished = false;
$telemetry = fopen($directory.'/php.csv', 'w');
$header = ['time', 'accepted', 'bytes', 'active', 'peak_connections', 'heap_used', 'heap_allocated',
    'heap_peak', 'mismatches', 'auth_calls', 'auth_successes', 'auth_failures'];
fputcsv($telemetry, $header, escape: '');

$mismatches = fn (): int => $traceMismatches + $checksumMismatches + $protocolMismatches + $identityMismatches;

$writeTelemetry = function () use ($telemetry, $socket, &$accepted, &$bytes, &$peakConnections,
    &$authCalls, &$authSuccesses, &$authFailures, $mismatches): void {
    $active = 0;
    if ($socket !== null) {
        $active = count($socket->getConnections());
    }
    $peakConnections = max($peakConnections, $active);
    if (! is_resource($telemetry)) {
        return;
    }
    fputcsv($telemetry, [microtime(true), $accepted, $bytes, $active, $peakConnections,
        memory_get_usage(), memory_get_usage(true), memory_get_peak_usage(true),
        $mismatches(), $authCalls, $authSuccesses, $authFailures], escape: '');
    fflush($telemetry);
};

$finalize = function () use ($directory, $telemetry, $writeTelemetry, &$finished, &$accepted, &$bytes,
    &$peakConnections, &$traceMismatches, &$checksumMismatches, &$protocolMismatches,
    &$identityMismatches, &$authCalls, &$authSuccesses, &$authFailures, &$authenticatedMessages,
    &$protocols, $mismatches): void {
    if ($finished) {
        return;
    }
    $finished = true;
    $writeTelemetry();
    fclose($telemetry);
    $summary = [
        'accepted'               => $accepted,
        'bytes'                  => $bytes,
        'mismatches'             => $mismatches(),
        'trace_mismatches'       => $traceMismatches,
        'checksum_mismatches'    => $checksumMismatches,
        'protocol_mismatches'    => $protocolMismatches,
        'identity_mismatches'    => $identityMismatches,
        'protocols'              => $protocols === [] ? (object) [] : $protocols,
        'authenticated_messages' => $authenticatedMessages,
        'auth_calls'             => $authCalls,
        'auth_successes'         => $authSuccesses,
        'auth_failures'          => $authFailures,
        'peak_connections'       => $peakConnections,
        'heap_used'              => memory_get_usage(),
        'heap_allocated'         => memory_get_usage(true),
        'heap_peak'              => memory_get_peak_usage(true),
    ];
    file_put_contents($directory.'/summary.json', json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
};

register_shutdown_function($finalize);
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, fn () => exit(0));
    pcntl_signal(SIGINT, fn () => exit(0));
}

$authenticate = null;
if ($config['authenticate'] !== null) {
    $expectedUsername = $config['authenticate']['username'];
    $expectedPassword = $config['authenticate']['password'];
    $authenticate = function (string $username, string $password) use (&$authCalls, &$authSuccesses,
        &$authFailures, $expectedUsername, $expectedPassword): bool {
        $authCalls++;
        $ok = hash_equals($expectedUsername, $username) && hash_equals($expectedPassword, $password);
        if ($ok) {
            $authSuccesses++;
        } else {
            $authFailures++;
        }

        return $ok;
    };
}

$onMessage = function (IncomingMessage $message) use (&$accepted, &$bytes, &$peakConnections, &$socket,
    &$traceMismatches, &$checksumMismatches, &$protocolMismatches, &$identityMismatches,
    &$authenticatedMessages, &$protocols, $config): void {
    if ($message->sender !== $config['expectedSender'] || $message->recipients !== [$config['expectedRecipient']]) {
        $traceMismatches++;
    }
    $content = $message->content;
    $lineEnd = strpos($content, "\r\n");
    $traceEnd = $lineEnd === false ? false : strpos($content, "\r\n", $lineEnd + 2);
    $body = '';
    if ($lineEnd === false || $traceEnd === false || ! str_starts_with($content, 'Received: from ')
        || ! str_starts_with(substr($content, $lineEnd + 2), "\tby ")) {
        $traceMismatches++;
    } else {
        $trace = substr($content, 0, $traceEnd);
        $body = substr($content, $traceEnd + 2);
        if (preg_match('/\tby \S+ with ([A-Za-z0-9]+); /', $trace, $match)) {
            $protocol = $match[1];
            $protocols[$protocol] = ($protocols[$protocol] ?? 0) + 1;
            if ($config['expectedProtocol'] !== null && $protocol !== $config['expectedProtocol']) {
                $protocolMismatches++;
            }
        } else {
            $protocolMismatches++;
        }
    }
    if ($message->authIdentity !== null) {
        $authenticatedMessages++;
    }
    if ($config['expectedIdentity'] !== null && $message->authIdentity !== $config['expectedIdentity']) {
        $identityMismatches++;
    }
    if ($config['expectedSha256'] !== null && hash('sha256', $body) !== $config['expectedSha256']) {
        $checksumMismatches++;
    }
    $bytes += strlen($body);
    $accepted++;
    if ($socket !== null) {
        $peakConnections = max($peakConnections, count($socket->getConnections()));
    }
};

$listener = new Listener(new Configuration(
    onMessage: $onMessage,
    acceptRecipient: fn (string $email): bool => $email === $config['expectedRecipient'],
    maxMessageBytes: (int) $config['maxMessageBytes'],
    authenticate: $authenticate,
    hostname: $config['hostname'],
    tls: $config['tls'] === null ? null : new Tls($config['tls']['certificate'], $config['tls']['privateKey']),
    address: $config['address'],
    port: (int) $config['port'],
    maxConnections: (int) $config['maxConnections'],
    idleTimeout: (int) $config['idleTimeout'],
    sessionTimeout: (int) $config['sessionTimeout'],
    maxAuthAttempts: (int) $config['maxAuthAttempts'],
    authWindow: (int) $config['authWindow'],
    maxPerIp: (int) $config['maxPerIp'],
));

$socket = $listener->listen();
Loop::addPeriodicTimer(0.1, fn () => $writeTelemetry());
echo $socket->getAddress().PHP_EOL;
Loop::run();
