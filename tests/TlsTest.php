<?php

namespace Cosmira\Connect\Tests;

use Cosmira\Connect\Connections\ReactSession;
use Cosmira\Connect\Tls;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use React\Socket\ConnectionInterface;

class TlsTest extends TestCase
{
    private static string $directory;

    public static function setUpBeforeClass(): void
    {
        if (! extension_loaded('openssl')) {
            self::markTestSkipped('OpenSSL is required.');
        }
        self::$directory = sys_get_temp_dir().'/connect-cert-'.bin2hex(random_bytes(8));
        mkdir(self::$directory, 0700);
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        $request = openssl_csr_new(['commonName' => 'localhost'], $key);
        $certificate = openssl_csr_sign($request, null, $key, 1);
        openssl_x509_export($certificate, $cert);
        openssl_pkey_export($key, $plainKey);
        openssl_pkey_export($key, $encryptedKey, 'test-passphrase');
        file_put_contents(self::$directory.'/cert.pem', $cert);
        file_put_contents(self::$directory.'/key.pem', $plainKey);
        file_put_contents(self::$directory.'/encrypted.pem', $encryptedKey);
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

    public function test_valid_certificate_and_key_can_be_configured(): void
    {
        $this->assertInstanceOf(Tls::class, new Tls(self::$directory.'/cert.pem', self::$directory.'/key.pem'));
    }

    public function test_encrypted_private_keys_are_supported(): void
    {
        $this->assertInstanceOf(Tls::class, new Tls(self::$directory.'/cert.pem', self::$directory.'/encrypted.pem', 'test-passphrase'));
    }

    public function test_incorrect_key_passphrase_fails_before_listening(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Tls(self::$directory.'/cert.pem', self::$directory.'/encrypted.pem', 'wrong');
    }

    public function test_missing_certificates_fail_before_listening(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Tls(self::$directory.'/missing.pem', self::$directory.'/key.pem');
    }

    public function test_directories_cannot_be_used_as_certificate_files(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Tls(self::$directory, self::$directory.'/key.pem');
    }

    public function test_mismatched_certificates_and_keys_fail_before_listening(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($key, $privateKey);
        file_put_contents(self::$directory.'/other-key.pem', $privateKey);
        $this->expectException(InvalidArgumentException::class);
        new Tls(self::$directory.'/cert.pem', self::$directory.'/other-key.pem');
    }

    public function test_starttls_waits_for_the_ready_response_to_drain(): void
    {
        $connection = $this->createMock(ConnectionInterface::class);
        $connection->method('getLocalAddress')->willReturn('tcp://127.0.0.1:2525');
        $connection->expects($this->once())->method('write')->with("220 Ready\r\n")->willReturn(false);
        $connection->expects($this->once())->method('pause');
        $connection->expects($this->atLeastOnce())->method('close');
        $drain = null;
        $connection->expects($this->once())->method('once')->with('drain', $this->callback(function ($callback) use (&$drain) {
            $drain = $callback;

            return true;
        }));
        $session = new ReactSession($connection, new Tls(self::$directory.'/cert.pem', self::$directory.'/key.pem'));
        $session->write('220 Ready');
        $session->startTls(function () {
            $this->fail('The fake connection cannot complete a real TLS handshake.');
        });
        $this->assertFalse($session->isClosed());
        $this->assertIsCallable($drain);
        $drain();
        $this->assertTrue($session->isClosed());
    }
}
