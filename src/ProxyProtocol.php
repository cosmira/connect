<?php

namespace Cosmira\Connect;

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
        $binary = @inet_pton($peer);

        if ($binary === false) {
            return false;
        }

        $bytes = strlen($binary);

        foreach ($ranges as $range) {
            [$network, $bits] = array_pad(explode('/', $range, 2), 2, (string) ($bytes * 8));
            $networkBinary = @inet_pton($network);

            if ($networkBinary === false || strlen($networkBinary) !== $bytes) {
                continue;
            }

            $prefix = (int) $bits;
            $fullBytes = intdiv($prefix, 8);
            $remainingBits = $prefix % 8;

            if ($fullBytes > 0 && substr($binary, 0, $fullBytes) !== substr($networkBinary, 0, $fullBytes)) {
                continue;
            }

            if ($remainingBits > 0) {
                $mask = (0xFF << (8 - $remainingBits)) & 0xFF;

                if ((ord($binary[$fullBytes]) & $mask) !== (ord($networkBinary[$fullBytes]) & $mask)) {
                    continue;
                }
            }

            return true;
        }

        return false;
    }

    private function parseV1(): bool
    {
        $end = strpos($this->buffer, "\n");

        if ($end === false) {
            return false;
        }

        $line = substr($this->buffer, 0, $end);

        if (! str_ends_with($line, "\r") || str_contains($line, "\0")) {
            throw new InvalidArgumentException('Malformed PROXY v1 header.');
        }

        $tokens = explode(' ', substr($line, 0, -1));

        if (($tokens[0] ?? '') !== 'PROXY') {
            throw new InvalidArgumentException('Malformed PROXY v1 header.');
        }

        $protocol = $tokens[1] ?? '';

        if ($protocol === 'UNKNOWN') {
            $this->finish(substr($this->buffer, $end + 1), null);

            return true;
        }

        if (($protocol !== 'TCP4' && $protocol !== 'TCP6') || count($tokens) !== 6) {
            throw new InvalidArgumentException('Malformed PROXY v1 header.');
        }

        $flag = $protocol === 'TCP4' ? FILTER_FLAG_IPV4 : FILTER_FLAG_IPV6;
        $source = self::validateIp($tokens[2], $flag);

        if (self::validateIp($tokens[3], $flag) === null) {
            throw new InvalidArgumentException('Malformed PROXY v1 header.');
        }

        if ($source === null || ! self::validPort($tokens[4]) || ! self::validPort($tokens[5])) {
            throw new InvalidArgumentException('Malformed PROXY v1 header.');
        }

        $this->finish(substr($this->buffer, $end + 1), $source);

        return true;
    }

    private function parseV2(): bool
    {
        if (strlen($this->buffer) < 12) {
            if (str_starts_with(self::V2_SIGNATURE, $this->buffer)) {
                return false;
            }

            throw new InvalidArgumentException('Malformed PROXY v2 header.');
        }

        if (! str_starts_with($this->buffer, self::V2_SIGNATURE)) {
            throw new InvalidArgumentException('Malformed PROXY v2 header.');
        }

        if (strlen($this->buffer) < 16) {
            return false;
        }

        $versionCommand = ord($this->buffer[12]);
        $familyTransport = ord($this->buffer[13]);
        $lengthField = unpack('n', substr($this->buffer, 14, 2));

        if ($lengthField === false) {
            throw new InvalidArgumentException('Malformed PROXY v2 header.');
        }

        $length = $lengthField[1];

        if (($versionCommand & 0xF0) !== 0x20) {
            throw new InvalidArgumentException('Unsupported PROXY protocol version.');
        }

        $command = $versionCommand & 0x0F;

        if ($command === 0x00) {
            if (! $this->hasV2Payload($length)) {
                return false;
            }

            $this->finish(substr($this->buffer, 16 + $length), null);

            return true;
        }

        if ($command !== 0x01) {
            throw new InvalidArgumentException('Malformed PROXY v2 header.');
        }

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

        $address = $family === 0x10
            ? inet_ntop(substr($this->buffer, 16, 4))
            : inet_ntop(substr($this->buffer, 16, 16));

        if ($address === false) {
            throw new InvalidArgumentException('Malformed PROXY v2 address.');
        }

        $address = self::normalize($address);
        $this->finish(substr($this->buffer, 16 + $length), $address);

        return true;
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
