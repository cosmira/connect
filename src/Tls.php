<?php

namespace Cosmira\Connect;

use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use React\Socket\ConnectionInterface;
use SensitiveParameter;

final readonly class Tls
{
    private array $context;

    public function __construct(
        string $certificate,
        string $privateKey,
        #[SensitiveParameter] string $passphrase = '',
        ?LoggerInterface $logger = null,
    ) {
        if (! extension_loaded('openssl')) {
            throw new InvalidArgumentException('TLS requires the OpenSSL extension.');
        }

        if (! is_file($certificate) || ! is_readable($certificate) || ! is_file($privateKey) || ! is_readable($privateKey)) {
            throw new InvalidArgumentException('TLS certificate and private key must be readable.');
        }

        $certificateData = @file_get_contents($certificate);
        $keyData = @file_get_contents($privateKey);

        if ($certificateData === false || $keyData === false) {
            throw new InvalidArgumentException('Cannot read TLS certificate or private key.');
        }

        $cert = @openssl_x509_read($certificateData);
        $key = @openssl_pkey_get_private($keyData, $passphrase);

        if ($cert === false || $key === false || ! openssl_x509_check_private_key($cert, $key)) {
            throw new InvalidArgumentException('TLS certificate and private key must be valid and match.');
        }

        $details = @openssl_x509_parse($cert);
        $expiresAt = is_array($details) ? ($details['validTo_time_t'] ?? null) : null;

        if (! is_int($expiresAt)) {
            throw new InvalidArgumentException('TLS certificate must have a valid expiration date.');
        }

        if ($expiresAt <= time()) {
            throw new InvalidArgumentException('TLS certificate has expired.');
        }

        if ($expiresAt < time() + 30 * 86_400) {
            $logger?->warning('TLS certificate expires soon.', [
                'expiresAt'     => gmdate('Y-m-d\TH:i:s\Z', $expiresAt),
                'daysRemaining' => intdiv($expiresAt - time(), 86_400),
            ]);
        }

        $this->context = [
            'local_cert'          => realpath($certificate),
            'local_pk'            => realpath($privateKey),
            'passphrase'          => $passphrase,
            'crypto_method'       => STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER,
            'disable_compression' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function context(): array
    {
        return $this->context;
    }

    public function upgrade(ConnectionInterface $connection, callable $onSecure, callable $onFailure, int $timeout = 30): void
    {
        new StartTlsAdapter($connection, $this->context, $onSecure, $onFailure, $timeout);
    }
}
