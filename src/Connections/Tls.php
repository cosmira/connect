<?php

namespace Cosmira\Connect\Connections;

use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use React\Socket\ConnectionInterface;
use SensitiveParameter;

final readonly class Tls
{
    private const WARN_BEFORE_SECONDS = 30 * 86_400;
    private const INVALID_PAIR = 'TLS certificate and private key must be valid and match.';
    private const CRYPTO_METHOD = STREAM_CRYPTO_METHOD_TLSv1_2_SERVER
        | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER;

    private array $context;

    public function __construct(
        string $certificate,
        string $privateKey,
        #[SensitiveParameter] string $passphrase = '',
        ?LoggerInterface $logger = null,
    ) {
        self::assertSupported();
        self::assertReadable($certificate, $privateKey);
        $certificateData = self::read($certificate);
        $keyData = self::read($privateKey);
        $this->context = [
            'local_cert'          => realpath($certificate),
            'local_pk'            => realpath($privateKey),
            'passphrase'          => $passphrase,
            'crypto_method'       => self::CRYPTO_METHOD,
            'disable_compression' => true,
        ];
        $expiresAt = self::assertValidPair($certificateData, $keyData, $passphrase);
        self::assertNotExpired($expiresAt, $logger);
    }

    /**
     * @return array<string, mixed>
     */
    public function context(): array
    {
        return $this->context;
    }

    public function upgrade(
        ConnectionInterface $connection,
        callable $onSecure,
        callable $onFailure,
        int $timeout = 30,
    ): void {
        new StartTlsAdapter($connection, $this->context, $onSecure, $onFailure, $timeout);
    }

    private static function assertSupported(): void
    {
        if (! extension_loaded('openssl')) {
            throw new InvalidArgumentException('TLS requires the OpenSSL extension.');
        }
    }

    private static function assertReadable(string $certificate, string $privateKey): void
    {
        if (! self::isReadableFile($certificate) || ! self::isReadableFile($privateKey)) {
            throw new InvalidArgumentException('TLS certificate and private key must be readable.');
        }
    }

    private static function isReadableFile(string $path): bool
    {
        return is_file($path) && is_readable($path);
    }

    private static function read(string $path): string
    {
        $data = file_get_contents($path);

        if ($data === false) {
            throw new InvalidArgumentException('Cannot read TLS certificate or private key.');
        }

        return $data;
    }

    private static function assertValidPair(
        string $certificateData,
        string $keyData,
        string $passphrase,
    ): int {
        $details = openssl_x509_parse($certificateData);
        $key = openssl_pkey_get_private($keyData, $passphrase);

        if (! is_array($details) || $key === false) {
            throw new InvalidArgumentException(self::INVALID_PAIR);
        }

        $cert = openssl_x509_read($certificateData);

        if ($cert === false || ! openssl_x509_check_private_key($cert, $key)) {
            throw new InvalidArgumentException(self::INVALID_PAIR);
        }

        $expiresAt = $details['validTo_time_t'] ?? null;

        if (! is_int($expiresAt)) {
            throw new InvalidArgumentException('TLS certificate has no valid expiration date.');
        }

        return $expiresAt;
    }

    private static function assertNotExpired(int $expiresAt, ?LoggerInterface $logger): void
    {
        $now = time();

        if ($expiresAt <= $now) {
            throw new InvalidArgumentException('TLS certificate has expired.');
        }

        if ($expiresAt < $now + self::WARN_BEFORE_SECONDS) {
            $logger?->warning('TLS certificate expires soon.', [
                'expiresAt'     => gmdate('Y-m-d\TH:i:s\Z', $expiresAt),
                'daysRemaining' => intdiv($expiresAt - $now, 86_400),
            ]);
        }
    }
}
