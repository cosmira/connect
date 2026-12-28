<?php

namespace Cosmira\Connect\Protocol;

use InvalidArgumentException;

/**
 * Parser for the HAProxy PROXY protocol v1/v2 header.
 *
 * @see https://www.haproxy.org/download/2.9/doc/proxy-protocol.txt
 */
final class ProxyProtocol
{
    private const MAX_HEADER_BYTES = 536;
    private const V1_PREFIX = 'PROXY ';
    private const V2_SIGNATURE = "\r\n\r\n\x00\r\nQUIT\n";
    private const MALFORMED_V1 = 'Malformed PROXY v1 header.';
    private const MALFORMED_V2 = 'Malformed PROXY v2 header.';

    private string $buffer = '';
    private ?string $address = null;
    private string $remainder = '';
    private bool $done = false;

    /**
     * Feed a chunk of the header; false means more bytes are required.
     */
    public function feed(string $chunk): bool
    {
        if ($this->done) {
            return true;
        }

        $this->buffer .= $chunk;

        if (strlen($this->buffer) > self::MAX_HEADER_BYTES) {
            throw new InvalidArgumentException('PROXY header is too long.');
        }

        if (str_starts_with($this->buffer, self::V1_PREFIX)) {
            return $this->parseV1();
        }

        if (strlen($this->buffer) < 6 && str_starts_with(self::V1_PREFIX, $this->buffer)) {
            return false;
        }

        return $this->parseV2();
    }

    /**
     * Client address from the header; null means UNKNOWN or LOCAL (use real peer).
     */
    public function address(): ?string
    {
        return $this->address;
    }

    public function remainder(): string
    {
        return $this->remainder;
    }

    /**
     * @param list<string> $ranges
     */
    public static function trusts(string $peer, array $ranges): bool
    {
        if (filter_var($peer, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        $binary = inet_pton($peer);

        if ($binary === false) {
            return false;
        }

        foreach ($ranges as $range) {
            if (self::matchesRange($binary, $range)) {
                return true;
            }
        }

        return false;
    }

    private static function matchesRange(string $binary, string $range): bool
    {
        $parts = explode('/', $range, 2);
        $network = $parts[0];
        $networkBinary = filter_var($network, FILTER_VALIDATE_IP) === false
            ? false
            : inet_pton($network);

        if ($networkBinary === false || strlen($networkBinary) !== strlen($binary)) {
            return false;
        }

        $prefix = (int) ($parts[1] ?? strlen($binary) * 8);

        return self::maskMatches($binary, $networkBinary, intdiv($prefix, 8), $prefix % 8);
    }

    private static function maskMatches(
        string $binary,
        string $networkBinary,
        int $fullBytes,
        int $bits,
    ): bool {
        if (
            $fullBytes > 0
            && substr($binary, 0, $fullBytes) !== substr($networkBinary, 0, $fullBytes)
        ) {
            return false;
        }

        if ($bits === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $bits)) & 0xFF;

        return (ord($binary[$fullBytes]) & $mask) === (ord($networkBinary[$fullBytes]) & $mask);
    }

    private function parseV1(): bool
    {
        $end = strpos($this->buffer, "\n");

        if ($end === false) {
            return false;
        }

        $line = substr($this->buffer, 0, $end);

        if (! str_ends_with($line, "\r") || str_contains($line, "\0")) {
            throw new InvalidArgumentException(self::MALFORMED_V1);
        }

        $tokens = explode(' ', substr($line, 0, -1));

        if (($tokens[0] ?? '') !== 'PROXY') {
            throw new InvalidArgumentException(self::MALFORMED_V1);
        }

        $this->finish(substr($this->buffer, $end + 1), $this->v1Address($tokens));

        return true;
    }

    /**
     * @param array<int, string> $tokens
     */
    private function v1Address(array $tokens): ?string
    {
        $protocol = $tokens[1] ?? '';

        if ($protocol === 'UNKNOWN') {
            return null;
        }

        $flag = match ($protocol) {
            'TCP4'  => FILTER_FLAG_IPV4,
            'TCP6'  => FILTER_FLAG_IPV6,
            default => throw new InvalidArgumentException(self::MALFORMED_V1),
        };

        $source = self::v1Endpoint($tokens, $flag);

        if ($source === null) {
            throw new InvalidArgumentException(self::MALFORMED_V1);
        }

        return $source;
    }

    /**
     * @param array<int, string> $tokens
     */
    private static function v1Endpoint(array $tokens, int $flag): ?string
    {
        if (count($tokens) !== 6) {
            return null;
        }

        $source = self::validateIp($tokens[2], $flag);
        $destination = self::validateIp($tokens[3], $flag);
        $portsValid = self::validPort($tokens[4]) && self::validPort($tokens[5]);

        if ($source === null || $destination === null || ! $portsValid) {
            return null;
        }

        return $source;
    }

    private function parseV2(): bool
    {
        $this->assertV2Signature();

        if (strlen($this->buffer) < 16) {
            return false;
        }

        $versionCommand = ord($this->buffer[12]);

        if (($versionCommand & 0xF0) !== 0x20) {
            throw new InvalidArgumentException('Unsupported PROXY protocol version.');
        }

        $familyTransport = ord($this->buffer[13]);
        $length = self::v2Length($this->buffer);
        $command = $versionCommand & 0x0F;

        if ($command === 0x00) {
            return $this->finishLocal($length);
        }

        if ($command !== 0x01) {
            throw new InvalidArgumentException(self::MALFORMED_V2);
        }

        return $this->finishProxy($length, $familyTransport);
    }

    private function assertV2Signature(): void
    {
        if (strlen($this->buffer) >= 12) {
            if (! str_starts_with($this->buffer, self::V2_SIGNATURE)) {
                throw new InvalidArgumentException(self::MALFORMED_V2);
            }

            return;
        }

        if (! str_starts_with(self::V2_SIGNATURE, $this->buffer)) {
            throw new InvalidArgumentException(self::MALFORMED_V2);
        }
    }

    private static function v2Length(string $buffer): int
    {
        $field = unpack('n', substr($buffer, 14, 2));

        if ($field === false) {
            throw new InvalidArgumentException(self::MALFORMED_V2);
        }

        return $field[1];
    }

    private function finishLocal(int $length): bool
    {
        if (! $this->hasV2Payload($length)) {
            return false;
        }

        $this->finish(substr($this->buffer, 16 + $length), null);

        return true;
    }

    private function finishProxy(int $length, int $familyTransport): bool
    {
        $family = $familyTransport & 0xF0;
        $transport = $familyTransport & 0x0F;
        $required = match ($family) {
            0x10    => 12,
            0x20    => 36,
            default => throw new InvalidArgumentException('Unsupported PROXY protocol family.'),
        };

        if ($transport !== 0x01) {
            throw new InvalidArgumentException('Unsupported PROXY protocol transport.');
        }

        if ($length < $required) {
            throw new InvalidArgumentException('Short PROXY v2 address block.');
        }

        if (! $this->hasV2Payload($length)) {
            return false;
        }

        $raw = substr($this->buffer, 16, $family === 0x10 ? 4 : 16);
        $address = self::v2Address($raw);
        $this->finish(substr($this->buffer, 16 + $length), $address);

        return true;
    }

    private static function v2Address(string $raw): string
    {
        $address = inet_ntop($raw);

        if ($address === false) {
            throw new InvalidArgumentException('Malformed PROXY v2 address.');
        }

        return self::normalize($address);
    }

    private function hasV2Payload(int $length): bool
    {
        if (16 + $length > self::MAX_HEADER_BYTES) {
            throw new InvalidArgumentException('PROXY header is too long.');
        }

        return strlen($this->buffer) >= 16 + $length;
    }

    private function finish(string $remainder, ?string $address): void
    {
        $this->buffer = '';
        $this->remainder = $remainder;
        $this->address = $address;
        $this->done = true;
    }

    private static function validPort(string $value): bool
    {
        return ctype_digit($value) && (int) $value <= 65535;
    }

    private static function validateIp(string $value, int $flag): ?string
    {
        if (filter_var($value, FILTER_VALIDATE_IP, $flag) === false) {
            return null;
        }

        return self::normalize($value);
    }

    private static function normalize(string $address): string
    {
        if (str_starts_with(strtolower($address), '::ffff:')) {
            $ipv4 = substr($address, 7);

            if (filter_var($ipv4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                return $ipv4;
            }
        }

        return $address;
    }
}
