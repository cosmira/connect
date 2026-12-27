<?php

namespace Cosmira\Connect\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('integration')]
class SmtpTlsIntegrationTest extends TestCase
{
    use ReadsReceivedMessages;

    private static string $directory;
    private $process;
    private array $pipes = [];
    private array $clients = [];
    private string $address;
    private int $maxMessageBytes = 10_485_760;

    public static function setUpBeforeClass(): void
    {
        if (! extension_loaded('openssl') || ! function_exists('proc_open')) {
            self::markTestSkipped('OpenSSL and proc_open are required for real TLS tests.');
        }

        self::$directory = sys_get_temp_dir().'/connect-tls-'.bin2hex(random_bytes(8));
        mkdir(self::$directory, 0700);
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        $request = openssl_csr_new(['commonName' => 'localhost'], $key, ['digest_alg' => 'sha256']);
        $certificate = openssl_csr_sign($request, null, $key, 1, ['digest_alg' => 'sha256']);
        openssl_pkey_export($key, $privateKey);
        openssl_x509_export($certificate, $publicCertificate);
        file_put_contents(self::$directory.'/key.pem', $privateKey);
        file_put_contents(self::$directory.'/cert.pem', $publicCertificate);
        copy(__DIR__.'/fixtures/smtp-config.php', self::$directory.'/config.php');
    }

    public static function tearDownAfterClass(): void
    {
        if (isset(self::$directory)) {
            foreach (glob(self::$directory.'/*') as $file) {
                unlink($file);
            }
            rmdir(self::$directory);
        }
    }

    protected function setUp(): void
    {
        @unlink(self::$directory.'/messages.jsonl');
        $this->maxMessageBytes = 10_485_760;
        $this->startServer(self::$directory.'/config.php');
    }

    private function startServer(string $configuration, string $scheme = 'tcp'): void
    {
        $this->process = proc_open([
            PHP_BINARY, __DIR__.'/fixtures/listen.php', dirname(__DIR__).'/vendor/autoload.php', $configuration,
        ], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $this->pipes);
        $this->assertIsResource($this->process);
        $read = [$this->pipes[1]];
        $write = $except = [];
        $this->assertSame(1, stream_select($read, $write, $except, 5), 'SMTP listener did not start.');
        $line = fgets($this->pipes[1]);
        $this->assertStringStartsWith('SMTP listening on '.$scheme.'://127.0.0.1:', $line);
        $this->address = trim(substr($line, strlen('SMTP listening on ')));
    }

    protected function tearDown(): void
    {
        $this->stopServer();
    }

    private function stopServer(): void
    {
        foreach ($this->clients as $client) {
            if (is_resource($client)) {
                fclose($client);
            }
        }
        $this->clients = [];
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            foreach ($this->pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($this->process);
        }
    }

    private function restartServer(array $settings): void
    {
        $this->stopServer();
        $this->maxMessageBytes = $settings['maxMessageBytes'] ?? 10_485_760;
        $path = self::$directory.'/custom-config.php';
        file_put_contents($path, '<?php $base = require '.var_export(self::$directory.'/config.php', true).'; '
            .'return new \\Cosmira\\Connect\\Configuration(...array_replace(get_object_vars($base), '.var_export($settings, true).'));');
        $this->startServer($path, ($settings['implicitTls'] ?? false) ? 'tls' : 'tcp');
    }

    private function connect()
    {
        $context = stream_context_create(['ssl' => [
            'cafile'            => self::$directory.'/cert.pem',
            'peer_name'         => 'localhost',
            'verify_peer'       => true,
            'verify_peer_name'  => true,
            'allow_self_signed' => true,
        ]]);
        $client = stream_socket_client($this->address, $error, $message, 5, STREAM_CLIENT_CONNECT, $context);
        $this->assertIsResource($client, $message);
        stream_set_timeout($client, 5);
        $this->clients[] = $client;
        $this->assertStringStartsWith('220 ', $this->reply($client));

        return $client;
    }

    private function reply($client): string
    {
        $reply = '';
        do {
            $line = fgets($client, 16384);
            if ($line === false) {
                stream_set_blocking($this->pipes[2], false);
                $this->fail('SMTP connection closed or timed out: '.stream_get_contents($this->pipes[2]));
            }
            $reply .= $line;
        } while (isset($line[3]) && $line[3] === '-');

        return rtrim($reply, "\r\n");
    }

    private function command($client, string $command): string
    {
        $this->assertSame(strlen($command) + 2, fwrite($client, $command."\r\n"));

        return $this->reply($client);
    }

    private function ehloReply(bool $secure): string
    {
        $lines = ['250-localhost', '250-PIPELINING', '250-SIZE '.$this->maxMessageBytes];

        if ($secure) {
            $lines[] = '250-AUTH PLAIN LOGIN';
        } else {
            $lines[] = '250-STARTTLS';
        }

        array_push($lines, '250-ENHANCEDSTATUSCODES', '250-8BITMIME', '250 SMTPUTF8');

        return implode("\r\n", $lines);
    }

    private function encrypt($client): void
    {
        $this->assertSame($this->ehloReply(false), $this->command($client, 'EHLO client.example'));
        $this->assertStringStartsWith('220 ', $this->command($client, 'STARTTLS'));
        $this->assertTrue(stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT));
        $this->assertSame($this->ehloReply(true), $this->command($client, 'EHLO encrypted.example'));
        $this->assertContains(stream_get_meta_data($client)['crypto']['protocol'], ['TLSv1.2', 'TLSv1.3']);
    }

    private function authenticate($client): void
    {
        $this->assertStringStartsWith('235 ', $this->command($client, 'AUTH PLAIN '.base64_encode("\0user@example.com\0test-password")));
    }

    #[DataProvider('disconnects')]
    public function test_ip_slot_is_released_after_every_disconnect_path(string $reason): void
    {
        $this->restartServer([
            'maxConnections'      => 5,
            'maxConnectionsPerIp' => 1,
            'idleTimeout'         => $reason === 'idle' ? 1 : 30,
            'connectionTimeout'   => $reason === 'deadline' ? 1 : 30,
            'maxMessageBytes'     => 4,
        ]);
        $client = $this->connect();

        $excess = stream_socket_client($this->address, $error, $message, 5);
        stream_set_timeout($excess, 5);
        $this->assertSame('', fread($excess, 1));
        $this->assertTrue(feof($excess));
        fclose($excess);

        if ($reason === 'quit') {
            $this->assertSame('221 2.0.0 Bye', $this->command($client, 'QUIT'));
        } elseif ($reason === 'idle' || $reason === 'deadline') {
            $this->assertStringStartsWith('421 ', $this->reply($client));
        } elseif ($reason === 'disconnect') {
            stream_socket_shutdown($client, STREAM_SHUT_WR);
        } elseif ($reason === 'failed TLS' || $reason === 'abandoned TLS') {
            $this->command($client, 'EHLO client.example');
            $this->command($client, 'STARTTLS');
            if ($reason === 'failed TLS') {
                fwrite($client, "not TLS\r\n");
            }
            stream_socket_shutdown($client, STREAM_SHUT_WR);
        } elseif ($reason === 'oversized DATA') {
            $this->encrypt($client);
            $this->authenticate($client);
            $this->command($client, 'MAIL FROM:<>');
            $this->command($client, 'RCPT TO:<recipient@example.com>');
            $this->command($client, 'DATA');
            $this->assertSame('552 5.3.4 Message size limit exceeded; closing connection', $this->command($client, 'abc'));
        } elseif ($reason === 'AUTH lockout') {
            $this->encrypt($client);
            for ($attempt = 0; $attempt < 5; $attempt++) {
                $this->assertStringStartsWith('535 ', $this->command($client, 'AUTH PLAIN '.base64_encode("\0user@example.com\0wrong")));
            }
        }

        stream_get_contents($client);
        $this->assertTrue(feof($client));
        $replacement = $this->connect();
        $this->assertSame('250 2.0.0 OK', $this->command($replacement, 'NOOP'));
    }

    public static function disconnects(): array
    {
        return array_map(fn (string $reason) => [$reason], ['quit', 'disconnect', 'failed TLS', 'abandoned TLS', 'idle', 'deadline', 'oversized DATA', 'AUTH lockout']);
    }

    public function test_oversized_upload_is_closed_without_a_terminating_dot(): void
    {
        $this->restartServer(['maxMessageBytes' => 4]);
        $client = $this->connect();
        $this->encrypt($client);
        $this->authenticate($client);
        $this->assertStringStartsWith('250 ', $this->command($client, 'MAIL FROM:<>'));
        $this->assertStringStartsWith('250 ', $this->command($client, 'RCPT TO:<recipient@example.com>'));
        $this->assertStringStartsWith('354 ', $this->command($client, 'DATA'));
        $this->assertSame('552 5.3.4 Message size limit exceeded; closing connection', $this->command($client, 'abc'));
        $this->assertSame('', fread($client, 1));
        $this->assertTrue(feof($client));
        $this->assertFileDoesNotExist(self::$directory.'/messages.jsonl');
        $other = $this->connect();
        $this->assertSame('250 2.0.0 OK', $this->command($other, 'NOOP'));
    }

    public function test_auth_budget_survives_reconnections_and_abandoned_login_challenges(): void
    {
        $this->restartServer(['maxAuthAttempts' => 2, 'authWindow' => 60]);
        $first = $this->connect();
        $this->encrypt($first);
        $this->assertStringStartsWith('334 ', $this->command($first, 'AUTH LOGIN'));
        fclose($first);

        $second = $this->connect();
        $this->encrypt($second);
        $this->assertStringStartsWith('535 ', $this->command($second, 'AUTH PLAIN '.base64_encode("\0user@example.com\0wrong")));
        $this->command($second, 'QUIT');

        $third = $this->connect();
        $this->encrypt($third);
        $this->assertStringStartsWith('454 ', $this->command($third, 'AUTH PLAIN '.base64_encode("\0user@example.com\0test-password")));
        $this->assertSame('', fread($third, 1));
        $this->assertTrue(feof($third));

    }

    public function test_trickled_data_cannot_extend_the_absolute_connection_deadline(): void
    {
        $this->restartServer(['connectionTimeout' => 2, 'idleTimeout' => 1]);
        $client = $this->connect();
        $this->encrypt($client);
        $this->authenticate($client);
        $this->command($client, 'MAIL FROM:<>');
        $this->command($client, 'RCPT TO:<recipient@example.com>');
        $this->assertStringStartsWith('354 ', $this->command($client, 'DATA'));

        $guard = microtime(true) + 5;
        do {
            $this->assertSame(1, fwrite($client, 'a'));
            $read = [$client];
            $write = $except = [];
            $ready = stream_select($read, $write, $except, 0, 200_000);
            $this->assertNotFalse($ready);
        } while ($ready === 0 && microtime(true) < $guard);

        $this->assertSame(1, $ready, 'Trickled DATA kept the connection alive beyond its deadline.');
        $this->assertSame('421 4.3.2 Connection time limit exceeded', $this->reply($client));
        $this->assertSame('', fread($client, 1));
        $this->assertTrue(feof($client));
        $this->assertFileDoesNotExist(self::$directory.'/messages.jsonl');
        $other = $this->connect();
        $this->assertSame('250 2.0.0 OK', $this->command($other, 'NOOP'));
    }

    public function test_absolute_deadline_during_tls_closes_without_a_plaintext_reply(): void
    {
        $this->restartServer(['connectionTimeout' => 1, 'idleTimeout' => 30, 'tlsHandshakeTimeout' => 30]);
        $client = $this->connect();
        $this->command($client, 'EHLO client.example');
        $this->command($client, 'STARTTLS');
        $this->assertSame('', fread($client, 1));
        $this->assertTrue(feof($client));
    }

    public function test_verified_tls_authentication_and_delivery_over_a_real_socket(): void
    {
        $client = $this->connect();
        $this->assertStringStartsWith('503 ', $this->command($client, 'AUTH LOGIN'));
        $this->assertStringStartsWith('530 ', $this->command($client, 'MAIL FROM:<>'));
        $this->encrypt($client);
        $this->authenticate($client);
        $this->assertSame('250 2.1.0 Ok', $this->command($client, 'MAIL FROM:<> AUTH=<>'));
        $this->assertStringStartsWith('550 ', $this->command($client, 'RCPT TO:<unknown@example.com>'));
        $this->assertSame('250 2.1.5 Ok', $this->command($client, 'RCPT TO:<recipient@example.com>'));
        $this->assertStringStartsWith('354 ', $this->command($client, 'DATA'));
        $wire = "Subject: TLS\r\nContent-Transfer-Encoding: base64\r\n\r\nAAECA//+\r\n..dot\r\n.\r\n";
        fwrite($client, $wire);
        $this->assertSame('250 2.0.0 Message received', $this->reply($client));
        $record = json_decode(trim(file_get_contents(self::$directory.'/messages.jsonl')), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('', $record['sender']);
        $this->assertSame(['recipient@example.com'], $record['recipients']);
        $this->assertSame('user@example.com', $record['identity']);
        $stored = base64_decode($record['content'], true);
        $this->assertStringStartsWith("Received: from encrypted.example ([127.0.0.1])\r\n\tby localhost with ESMTPSA; ", $stored);
        $this->assertSame("Subject: TLS\r\nContent-Transfer-Encoding: base64\r\n\r\nAAECA//+\r\n.dot\r\n", explode("\r\n", $stored, 3)[2]);
        $this->assertSame('221 2.0.0 Bye', $this->command($client, 'QUIT'));
        $this->assertSame('', fread($client, 1));
    }

    public function test_pipelined_commands_after_the_data_terminator_deliver_a_second_message(): void
    {
        $client = $this->connect();
        $this->encrypt($client);
        $this->authenticate($client);
        $this->command($client, 'MAIL FROM:<>');
        $this->command($client, 'RCPT TO:<recipient@example.com>');
        $this->assertStringStartsWith('354 ', $this->command($client, 'DATA'));
        $wire = "Subject: First\r\n\r\nbody\r\n.\r\nMAIL FROM:<forged@example.com>\r\nRCPT TO:<recipient@example.com>\r\nDATA\r\nforged\r\n.\r\n";
        $this->assertSame(strlen($wire), fwrite($client, $wire));
        $this->assertSame('250 2.0.0 Message received', $this->reply($client));
        $this->assertSame('250 2.1.0 Ok', $this->reply($client));
        $this->assertSame('250 2.1.5 Ok', $this->reply($client));
        $this->assertStringStartsWith('354 3.0.0 ', $this->reply($client));
        $this->assertSame('250 2.0.0 Message received', $this->reply($client));
        $this->assertSame('250 2.0.0 OK', $this->command($client, 'NOOP'));
        $this->assertSame('221 2.0.0 Bye', $this->command($client, 'QUIT'));
        $records = file(self::$directory.'/messages.jsonl', FILE_IGNORE_NEW_LINES);
        $this->assertCount(2, $records);
        $first = json_decode($records[0], true, flags: JSON_THROW_ON_ERROR);
        $second = json_decode($records[1], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('', $first['sender']);
        $this->assertSame("Subject: First\r\n\r\nbody\r\n", explode("\r\n", base64_decode($first['content'], true), 3)[2]);
        $this->assertSame('forged@example.com', $second['sender']);
        $this->assertSame("forged\r\n", explode("\r\n", base64_decode($second['content'], true), 3)[2]);
    }

    public function test_abandoned_handshakes_do_not_break_the_listener(): void
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $client = $this->connect();
            $this->command($client, 'EHLO client.example');
            $this->command($client, 'STARTTLS');
            fclose($client);
        }

        $other = $this->connect();
        $this->encrypt($other);
        $this->authenticate($other);
    }

    public function test_login_challenges_work_over_tls(): void
    {
        $client = $this->connect();
        $this->encrypt($client);
        $this->assertSame('334 VXNlcm5hbWU6', $this->command($client, 'AUTH LOGIN'));
        $this->assertSame('334 UGFzc3dvcmQ6', $this->command($client, base64_encode('user@example.com')));
        $this->assertStringStartsWith('235 ', $this->command($client, base64_encode('test-password')));
        $this->assertStringStartsWith('503 ', $this->command($client, 'AUTH LOGIN'));
        $this->assertStringStartsWith('503 ', $this->command($client, 'STARTTLS'));
        $this->assertSame('250 2.0.0 Session reset', $this->command($client, 'RSET'));
        $this->assertSame('250 2.1.0 Ok', $this->command($client, 'MAIL FROM:<>'));
    }

    public function test_failed_handshake_closes_without_a_plaintext_fallback(): void
    {
        $client = $this->connect();
        $this->command($client, 'EHLO client.example');
        $this->command($client, 'STARTTLS');
        fwrite($client, "MAIL FROM:<>\r\n");
        stream_socket_shutdown($client, STREAM_SHUT_WR);
        $this->assertSame('', stream_get_contents($client));
        $this->assertTrue(feof($client));
        $this->assertFileDoesNotExist(self::$directory.'/messages.jsonl');
        $other = $this->connect();
        $this->encrypt($other);
        $this->authenticate($other);
    }

    public function test_pipelined_plaintext_cannot_authenticate_after_the_upgrade(): void
    {
        $client = $this->connect();
        $this->command($client, 'EHLO client.example');
        fwrite($client, "STARTTLS\r\nEHLO attacker.example\r\nAUTH PLAIN ".base64_encode("\0user@example.com\0test-password")."\r\n");
        $this->assertStringStartsWith('220 ', $this->reply($client));
        $this->assertTrue(stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT));
        $this->assertStringStartsWith('530 ', $this->command($client, 'MAIL FROM:<>'));
        $this->assertStringStartsWith('503 ', $this->command($client, 'AUTH LOGIN'));
        $this->assertStringContainsString('AUTH PLAIN LOGIN', $this->command($client, 'EHLO fresh.example'));
        $this->authenticate($client);
    }

    public function test_a_pending_handshake_does_not_block_other_clients(): void
    {
        $silent = $this->connect();
        $this->command($silent, 'EHLO client.example');
        $this->command($silent, 'STARTTLS');
        $other = $this->connect();
        $this->encrypt($other);
        $this->authenticate($other);
        fclose(array_shift($this->clients));
        $third = $this->connect();
        $this->encrypt($third);
        $this->authenticate($third);
    }

    public function test_tls_1_2_is_supported_without_requiring_tls_1_3(): void
    {
        $client = $this->connect();
        $this->command($client, 'EHLO client.example');
        $this->command($client, 'STARTTLS');
        $this->assertTrue(stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT));
        $this->assertSame('TLSv1.2', stream_get_meta_data($client)['crypto']['protocol']);
        $this->assertStringContainsString('AUTH PLAIN LOGIN', $this->command($client, 'EHLO encrypted.example'));
        $this->authenticate($client);
    }

    public function test_a_client_rejects_a_certificate_for_the_wrong_hostname(): void
    {
        $client = $this->connect();
        stream_context_set_option($client, 'ssl', 'peer_name', 'wrong.example.com');
        $this->command($client, 'EHLO client.example');
        $this->command($client, 'STARTTLS');
        $this->assertFalse(@stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT));
        fclose(array_shift($this->clients));
        $other = $this->connect();
        $this->encrypt($other);
        $this->authenticate($other);
        $this->assertFileDoesNotExist(self::$directory.'/messages.jsonl');
    }

    public function test_a_silent_tls_peer_is_closed_after_the_handshake_deadline(): void
    {
        $this->restartServer(['tlsHandshakeTimeout' => 1]);
        $client = $this->connect();
        $this->command($client, 'EHLO client.example');
        $this->command($client, 'STARTTLS');
        stream_set_timeout($client, 5);
        $this->assertSame('', fread($client, 1));
        $this->assertTrue(feof($client));
        $other = $this->connect();
        $this->encrypt($other);
        $this->authenticate($other);
    }

    public function test_idle_timeout_during_tls_aborts_without_a_plaintext_reply(): void
    {
        $this->restartServer(['idleTimeout' => 1, 'tlsHandshakeTimeout' => 30]);
        $client = $this->connect();
        $this->command($client, 'EHLO client.example');
        $this->command($client, 'STARTTLS');
        $this->assertSame('', fread($client, 1));
        $this->assertTrue(feof($client));
        $other = $this->connect();
        $this->assertSame('250 2.0.0 OK', $this->command($other, 'NOOP'));
    }

    public function test_configured_idle_timeout_sends_a_closing_reply(): void
    {
        $this->restartServer(['idleTimeout' => 1]);
        $client = $this->connect();
        $this->assertSame('421 4.4.2 Idle timeout', $this->reply($client));
        $this->assertSame('', fread($client, 1));
        $this->assertTrue(feof($client));
    }

    public function test_an_auth_callback_exception_never_exposes_credentials_in_logs(): void
    {
        $client = $this->connect();
        $this->encrypt($client);
        $this->assertStringStartsWith('454 ', $this->command($client, 'AUTH PLAIN '.base64_encode("\0unavailable\0do-not-log-this")));
        stream_set_blocking($this->pipes[2], false);
        $log = stream_get_contents($this->pipes[2]);
        $this->assertStringContainsString('SMTP authentication callback failed.', $log);
        $this->assertStringNotContainsString('do-not-log-this', $log);
        $this->assertStringNotContainsString('Stack trace', $log);
    }

    public function test_implicit_tls_authenticates_from_the_first_command_and_hides_starttls(): void
    {
        $this->restartServer(['implicitTls' => true]);
        $client = $this->connect();
        $this->assertSame($this->ehloReply(true), $this->command($client, 'EHLO implicit.example'));
        $this->assertSame('503 5.5.1 STARTTLS not permitted in the current state', $this->command($client, 'STARTTLS'));
        $this->assertSame('530 5.7.0 Authentication required', $this->command($client, 'MAIL FROM:<>'));
        $this->authenticate($client);
        $this->assertSame('250 2.1.0 Ok', $this->command($client, 'MAIL FROM:<>'));
        $this->assertSame('250 2.1.5 Ok', $this->command($client, 'RCPT TO:<recipient@example.com>'));
        $this->assertStringStartsWith('354 3.0.0 ', $this->command($client, 'DATA'));
        $wire = "Subject: Implicit TLS\r\n\r\nbody\r\n.\r\n";
        $this->assertSame(strlen($wire), fwrite($client, $wire));
        $this->assertSame('250 2.0.0 Message received', $this->reply($client));
        $record = json_decode(trim(file_get_contents(self::$directory.'/messages.jsonl')), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('user@example.com', $record['identity']);
        $stored = base64_decode($record['content'], true);
        $this->assertStringStartsWith("Received: from implicit.example ([127.0.0.1])\r\n\tby localhost with ESMTPSA; ", $stored);
        $this->assertSame('221 2.0.0 Bye', $this->command($client, 'QUIT'));
        $this->assertSame('', fread($client, 1));
        $this->assertTrue(feof($client));
    }

    public function test_connection_limit_rejects_excess_clients_and_recovers_after_close(): void
    {
        $this->restartServer(['maxConnections' => 2]);
        for ($i = 0; $i < 2; $i++) {
            $this->connect();
        }
        $excess = stream_socket_client($this->address, $error, $message, 5);
        stream_set_timeout($excess, 5);
        $this->assertSame('', fread($excess, 1));
        $this->assertTrue(feof($excess));
        fclose($excess);
        $this->command($this->clients[0], 'QUIT');
        fclose(array_shift($this->clients));
        $this->connect();
    }
}
