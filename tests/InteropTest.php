<?php

namespace Cosmira\Connect\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('integration')]
class InteropTest extends TestCase
{
    private static string $directory;
    /** @var resource|false */
    private $process = false;
    /** @var array<int, resource> */
    private array $pipes = [];
    private string $address = '';
    private int $port = 0;

    public static function setUpBeforeClass(): void
    {
        if (! extension_loaded('openssl') || ! function_exists('proc_open')) {
            self::markTestSkipped('OpenSSL and proc_open are required for interop tests.');
        }

        self::$directory = sys_get_temp_dir().'/connect-interop-'.bin2hex(random_bytes(8));
        mkdir(self::$directory, 0700);
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        $request = openssl_csr_new(['commonName' => 'localhost'], $key, ['digest_alg' => 'sha256']);
        $certificate = openssl_csr_sign($request, null, $key, 365, ['digest_alg' => 'sha256']);
        openssl_pkey_export($key, $privateKey);
        openssl_x509_export($certificate, $publicCertificate);
        file_put_contents(self::$directory.'/key.pem', $privateKey);
        file_put_contents(self::$directory.'/cert.pem', $publicCertificate);
        copy(__DIR__.'/fixtures/interop-config.php', self::$directory.'/config.php');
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
        $this->startServer(self::$directory.'/config.php');
    }

    protected function tearDown(): void
    {
        $this->stopServer();
    }

    public function test_postfix_smtp_source_delivers_multiple_messages_in_one_session(): void
    {
        $smtpSource = $this->binary('smtp-source', ['/usr/libexec/postfix/smtp-source', '/usr/sbin/smtp-source']);
        if ($smtpSource === null) {
            $this->markTestSkipped('Postfix smtp-source is not installed.');
        }

        $this->restartServer(['authenticate' => null]);
        $this->assertCommandSucceeds([
            $smtpSource, '-d', '-m', '2', '-M', 'client.example',
            '-f', 'sender@example.com', '-t', 'recipient@example.com', '-l', '128',
            $this->address,
        ]);

        $messages = $this->messages();
        $this->assertCount(2, $messages);

        foreach ($messages as $message) {
            $this->assertSame('sender@example.com', $message['sender']);
            $this->assertSame(['recipient@example.com'], $message['recipients']);
            $this->assertSame('SMTP', $message['protocol']);
            $this->assertFalse($message['secure']);
            $this->assertNull($message['identity']);
            $this->assertStringStartsWith('Received: from client.example', $this->decoded($message));
        }
    }

    public function test_postfix_smtp_source_delivers_eight_bit_content(): void
    {
        $smtpSource = $this->binary('smtp-source', ['/usr/libexec/postfix/smtp-source', '/usr/sbin/smtp-source']);
        if ($smtpSource === null) {
            $this->markTestSkipped('Postfix smtp-source is not installed.');
        }

        $this->restartServer(['authenticate' => null]);
        $file = self::$directory.'/eight-bit.eml';
        file_put_contents($file, "Subject: Привет\n\nТело письма — UTF-8\n");
        $this->assertCommandSucceeds([
            $smtpSource, '-F', $file, '-M', 'client.example',
            '-f', 'sender@example.com', '-t', 'recipient@example.com',
            $this->address,
        ]);

        $messages = $this->messages();
        $this->assertCount(1, $messages);
        $content = $this->decoded($messages[0]);
        $this->assertStringContainsString('Subject: Привет', $content);
        $this->assertStringContainsString('Тело письма — UTF-8', $content);
        $this->assertSame('SMTP', $messages[0]['protocol']);
    }

    public function test_postfix_smtp_source_reports_size_limit_rejection(): void
    {
        $smtpSource = $this->binary('smtp-source', ['/usr/libexec/postfix/smtp-source', '/usr/sbin/smtp-source']);
        if ($smtpSource === null) {
            $this->markTestSkipped('Postfix smtp-source is not installed.');
        }

        $this->restartServer(['authenticate' => null, 'maxMessageBytes' => 256]);
        $result = $this->runCommand([
            $smtpSource, '-A', '-l', '2048', '-M', 'client.example',
            '-f', 'sender@example.com', '-t', 'recipient@example.com',
            $this->address,
        ]);
        $this->assertSame([], $this->messages(), 'An oversized message must not be stored.');
        $this->assertStringContainsString('552', $result['stdout']."\n".$result['stderr']);
    }

    #[DataProvider('swaksMechanisms')]
    public function test_swaks_starttls_authenticates_and_sends_eight_bit_body(string $mechanism): void
    {
        $swaks = $this->binary('swaks');
        if ($swaks === null) {
            $this->markTestSkipped('swaks is not installed.');
        }

        $this->assertCommandSucceeds([
            $swaks, '--server', $this->address, '--from', 'sender@example.com',
            '--to', 'recipient@example.com', '--tls', '--auth', $mechanism,
            '--auth-user', 'user@example.com', '--auth-password', 'test-password',
            '--header', 'Subject: Swaks interop', '--body', 'Привет, 8bit!', '--timeout', '10',
        ]);

        $messages = $this->messages();
        $this->assertCount(1, $messages);
        $this->assertTrue($messages[0]['secure']);
        $this->assertSame('user@example.com', $messages[0]['identity']);
        $this->assertSame('ESMTPSA', $messages[0]['protocol']);
        $content = $this->decoded($messages[0]);
        $this->assertStringContainsString('Subject: Swaks interop', $content);
        $this->assertStringContainsString('Привет, 8bit!', $content);
    }

    public static function swaksMechanisms(): array
    {
        return [['PLAIN'], ['LOGIN']];
    }

    public function test_swaks_delivers_over_implicit_tls(): void
    {
        $swaks = $this->binary('swaks');
        if ($swaks === null) {
            $this->markTestSkipped('swaks is not installed.');
        }

        $this->restartServer(['implicitTls' => true]);
        $this->assertCommandSucceeds([
            $swaks, '--server', $this->address, '--from', 'sender@example.com',
            '--to', 'recipient@example.com', '--tls-on-connect', '--auth', 'PLAIN',
            '--auth-user', 'user@example.com', '--auth-password', 'test-password',
            '--header', 'Subject: Implicit TLS interop', '--body', 'encrypted on connect', '--timeout', '10',
        ]);

        $messages = $this->messages();
        $this->assertCount(1, $messages);
        $this->assertTrue($messages[0]['secure']);
        $this->assertSame('user@example.com', $messages[0]['identity']);
        $this->assertSame('ESMTPSA', $messages[0]['protocol']);
        $this->assertStringContainsString('encrypted on connect', $this->decoded($messages[0]));
    }

    public function test_python_smtplib_parses_esmtp_features_and_sends_eight_bit_body(): void
    {
        $python = $this->requirePython();
        $this->restartServer(['authenticate' => null]);
        $script = <<<'PY'
import json, smtplib, sys
host, port = sys.argv[1], int(sys.argv[2])
client = smtplib.SMTP(host, port, local_hostname='client.example', timeout=10)
code, response = client.ehlo()
features = {key: value.strip() for key, value in client.esmtp_features.items()}
message = 'Subject: smtplib interop\r\n\r\nПривет, 8bit!\r\n'.encode('utf-8')
refused = client.sendmail('sender@example.com', ['recipient@example.com'], message, mail_options=['BODY=8BITMIME'])
quit_code, quit_response = client.quit()
print(json.dumps({'ehlo': code, 'features': features, 'refused': refused, 'quit': quit_code}))
PY;
        $result = $this->runCommand([$python, '-c', $script, '127.0.0.1', (string) $this->port]);
        $this->assertSame(0, $result['exit'], $result['stderr']);
        $parsed = json_decode(trim($result['stdout']), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(250, $parsed['ehlo']);
        foreach (['pipelining', 'size', '8bitmime', 'enhancedstatuscodes', 'smtputf8', 'starttls'] as $feature) {
            $this->assertArrayHasKey($feature, $parsed['features']);
        }

        $this->assertSame('10485760', $parsed['features']['size']);
        $this->assertSame([], $parsed['refused']);
        $this->assertSame(221, $parsed['quit']);

        $messages = $this->messages();
        $this->assertCount(1, $messages);
        $this->assertSame('sender@example.com', $messages[0]['sender']);
        $this->assertSame(['recipient@example.com'], $messages[0]['recipients']);
        $this->assertSame('ESMTP', $messages[0]['protocol']);
        $this->assertFalse($messages[0]['secure']);
        $this->assertStringContainsString('Привет, 8bit!', $this->decoded($messages[0]));
    }

    #[DataProvider('pythonTlsModes')]
    public function test_python_smtplib_tls_modes_authenticate(string $mode): void
    {
        $python = $this->requirePython();
        if ($mode === 'ssl') {
            $this->restartServer(['implicitTls' => true]);
        }

        $script = <<<'PY'
import json, smtplib, ssl, sys
host, port, mode = sys.argv[1], int(sys.argv[2]), sys.argv[3]
context = ssl._create_unverified_context()
if mode == 'starttls':
    client = smtplib.SMTP(host, port, local_hostname='client.example', timeout=10)
    client.ehlo()
    client.starttls(context=context)
else:
    client = smtplib.SMTP_SSL(host, port, local_hostname='client.example', timeout=10, context=context)
client.ehlo()
login_code, login_response = client.login('user@example.com', 'test-password')
refused = client.sendmail(
    'sender@example.com',
    ['recipient@example.com'],
    'Subject: smtplib TLS interop\r\n\r\nsecurely delivered\r\n',
)
quit_code, quit_response = client.quit()
print(json.dumps({'login': login_code, 'refused': refused, 'quit': quit_code}))
PY;
        $result = $this->runCommand([$python, '-c', $script, '127.0.0.1', (string) $this->port, $mode]);
        $this->assertSame(0, $result['exit'], $result['stderr']);
        $parsed = json_decode(trim($result['stdout']), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(235, $parsed['login']);
        $this->assertSame([], $parsed['refused']);
        $this->assertSame(221, $parsed['quit']);

        $messages = $this->messages();
        $this->assertCount(1, $messages);
        $this->assertTrue($messages[0]['secure']);
        $this->assertSame('user@example.com', $messages[0]['identity']);
        $this->assertSame('ESMTPSA', $messages[0]['protocol']);
        $this->assertStringContainsString('securely delivered', $this->decoded($messages[0]));
    }

    public static function pythonTlsModes(): array
    {
        return [['starttls'], ['ssl']];
    }

    public function test_python_client_pipelines_commands_including_quit_after_data(): void
    {
        $python = $this->requirePython();
        $this->restartServer(['authenticate' => null]);
        $script = <<<'PY'
import json, socket, sys
host, port = sys.argv[1], int(sys.argv[2])
def read_reply(sock):
    lines = []
    while True:
        line = b''
        while not line.endswith(b'\n'):
            chunk = sock.recv(1)
            if not chunk:
                raise RuntimeError('connection closed: ' + repr(lines))
            line += chunk
        lines.append(line.decode('ascii').rstrip('\r\n'))
        if line[3:4] != b'-':
            break
    return lines
with socket.create_connection((host, port), timeout=10) as sock:
    greeting = read_reply(sock)
    sock.sendall(
        b'EHLO client.example\r\n'
        b'MAIL FROM:<sender@example.com> SIZE=20\r\n'
        b'RCPT TO:<recipient@example.com>\r\n'
        b'DATA\r\n'
    )
    replies = [read_reply(sock) for _ in range(4)]
    sock.sendall(b'Subject: Pipelined\r\n\r\nbody\r\n.\r\nQUIT\r\n')
    tail = [read_reply(sock) for _ in range(2)]
    print(json.dumps({'greeting': greeting, 'replies': replies, 'tail': tail}))
PY;
        $result = $this->runCommand([$python, '-c', $script, '127.0.0.1', (string) $this->port]);
        $this->assertSame(0, $result['exit'], $result['stderr']);
        $parsed = json_decode(trim($result['stdout']), true, 512, JSON_THROW_ON_ERROR);

        $this->assertStringStartsWith('220 ', $parsed['greeting'][0]);
        $this->assertStringStartsWith('250-localhost', $parsed['replies'][0][0]);
        $this->assertContains('250-PIPELINING', $parsed['replies'][0]);
        $this->assertSame(['250 2.1.0 Ok'], $parsed['replies'][1]);
        $this->assertSame(['250 2.1.5 Ok'], $parsed['replies'][2]);
        $this->assertStringStartsWith('354 3.0.0 ', $parsed['replies'][3][0]);
        $this->assertSame(['250 2.0.0 Message received'], $parsed['tail'][0]);
        $this->assertSame(['221 2.0.0 Bye'], $parsed['tail'][1]);

        $messages = $this->messages();
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('Subject: Pipelined', $this->decoded($messages[0]));
        $this->assertStringContainsString('body', $this->decoded($messages[0]));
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
        $this->address = trim(substr($line, strlen('SMTP listening on '.$scheme.'://')));
        $this->port = (int) substr($this->address, strrpos($this->address, ':') + 1);
    }

    private function stopServer(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            foreach ($this->pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($this->process);
        }

        $this->process = false;
        $this->pipes = [];
    }

    private function restartServer(array $settings): void
    {
        $this->stopServer();
        $path = self::$directory.'/custom-config.php';
        file_put_contents($path, '<?php $base = require '.var_export(self::$directory.'/config.php', true).'; '
            .'return new \\Cosmira\\Connect\\Protocol\\Configuration(...array_replace(get_object_vars($base), '
            .var_export($settings, true).'));');
        $this->startServer($path, ($settings['implicitTls'] ?? false) ? 'tls' : 'tcp');
    }

    private function runCommand(array $command): array
    {
        $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + 15;
        $status = ['running' => true, 'exitcode' => -1];

        do {
            $read = [$pipes[1], $pipes[2]];
            $write = $except = [];
            stream_select($read, $write, $except, 1);
            foreach ($read as $pipe) {
                $chunk = stream_get_contents($pipe);
                if ($pipe === $pipes[1]) {
                    $stdout .= $chunk;
                } else {
                    $stderr .= $chunk;
                }
            }
            $status = proc_get_status($process);
            if (! $status['running']) {
                break;
            }
        } while (microtime(true) < $deadline);

        $stdout .= stream_get_contents($pipes[1]);
        $stderr .= stream_get_contents($pipes[2]);
        if ($status['running']) {
            proc_terminate($process);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        if ($status['running']) {
            $this->fail('Command timed out: '.implode(' ', $command)."\n".$stdout."\n".$stderr);
        }

        return ['exit' => $status['exitcode'], 'stdout' => $stdout, 'stderr' => $stderr];
    }

    private function assertCommandSucceeds(array $command): void
    {
        $result = $this->runCommand($command);
        $this->assertSame(
            0,
            $result['exit'],
            'Command failed: '.implode(' ', $command)."\n".$result['stdout']."\n".$result['stderr'],
        );
    }

    private function messages(): array
    {
        if (! is_file(self::$directory.'/messages.jsonl')) {
            return [];
        }

        $lines = file(self::$directory.'/messages.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $this->assertIsArray($lines);

        return array_map(
            fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            $lines,
        );
    }

    private function decoded(array $message): string
    {
        $content = base64_decode($message['content'], true);
        $this->assertIsString($content);

        return $content;
    }

    private function binary(string $name, array $candidates = []): ?string
    {
        foreach ($candidates as $candidate) {
            if (is_executable($candidate)) {
                return $candidate;
            }
        }

        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
            if ($directory !== '' && is_executable($directory.'/'.$name)) {
                return $directory.'/'.$name;
            }
        }

        return null;
    }

    private function requirePython(): string
    {
        $python = $this->binary('python3');
        if ($python === null) {
            $this->markTestSkipped('python3 is required for Python interop tests.');
        }

        $check = $this->runCommand([$python, '-c', 'import smtplib']);
        if ($check['exit'] !== 0) {
            $this->markTestSkipped('python3 smtplib module is required for Python interop tests.');
        }

        return $python;
    }
}
