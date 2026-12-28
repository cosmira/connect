<?php

namespace Cosmira\Connect\Protocol;

final readonly class EnvelopePath
{
    private const ATOM_ASCII = '[a-zA-Z0-9!#$%&\x27*+\x2d\x2f=?^_`{|}~]';
    private const QUOTED_ASCII = '"(?:[\x20-\x21\x23-\x5b\x5d-\x7e]|\\\\[\x20-\x7e])*"';
    private const QUOTED_UTF8 = '"(?:[\x20-\x21\x23-\x5b\x5d-\x7e]|[\x80-\xff]|\\\\[\x20-\x7e])*"';
    private const PATH_PATTERN = '/^<((?:[^<>"\\\\]|"(?:[^"\\\\]|\\\\.)*")*)>(?:[ \t]+(.+))?$/D';
    private const ROUTE_PATTERN = '/^(@[^,:@<>"\\\\]+(?:,@[^,:@<>"\\\\]+)*):(.+)$/D';

    private function __construct(public string $address, public string $parameters) {}

    public static function parse(string $path): ?self
    {
        if (preg_match('/[\x00-\x1f\x7f]/', $path) === 1) {
            return null;
        }

        if (preg_match(self::PATH_PATTERN, $path, $matches) !== 1) {
            return null;
        }

        return new self($matches[1], $matches[2] ?? '');
    }

    public function mailbox(bool $allowUtf8 = false): ?string
    {
        $raw = $this->address;

        if (strlen($raw) > 254 || ($allowUtf8 && ! self::validUtf8Text($raw))) {
            return null;
        }

        $address = self::stripSourceRoute($raw, $allowUtf8);

        if ($address === null) {
            return null;
        }

        if ($address === '') {
            return $raw === '' ? '' : null;
        }

        return $this->parseMailbox($address, $allowUtf8);
    }

    private static function stripSourceRoute(string $address, bool $allowUtf8): ?string
    {
        if (! str_starts_with($address, '@')) {
            return $address;
        }

        if (preg_match(self::ROUTE_PATTERN, $address, $matches) !== 1) {
            return null;
        }

        foreach (explode(',', substr($matches[1], 1)) as $hop) {
            if (! self::validRouteDomain(ltrim($hop, '@'), $allowUtf8)) {
                return null;
            }
        }

        return $matches[2];
    }

    private static function validRouteDomain(string $domain, bool $allowUtf8): bool
    {
        if (self::domain($domain)) {
            return true;
        }

        return $allowUtf8 && self::hasNonAscii($domain) && self::utf8Domain($domain);
    }

    private function parseMailbox(string $address, bool $allowUtf8): ?string
    {
        $atom = self::ATOM_ASCII.($allowUtf8 ? '|[\x80-\xff]' : '');
        $dotString = '(?:'.$atom.')+(?:\.(?:'.$atom.')+)*';
        $quoted = $allowUtf8 ? self::QUOTED_UTF8 : self::QUOTED_ASCII;

        if (preg_match('/^('.$dotString.'|'.$quoted.')@(.+)$/D', $address, $matches) !== 1) {
            return null;
        }

        $local = $matches[1];
        $domain = $matches[2];

        if (strlen($local) > 64 || ! self::validMailboxDomain($domain, $allowUtf8)) {
            return null;
        }

        if ($local[0] === '"') {
            $local = self::normalizeQuotedLocal($local, $dotString);
        }

        return $local.'@'.strtolower($domain);
    }

    private static function validMailboxDomain(string $domain, bool $allowUtf8): bool
    {
        if ($domain[0] === '[') {
            return self::literal($domain);
        }

        if ($allowUtf8 && self::hasNonAscii($domain)) {
            return self::utf8Domain($domain);
        }

        return self::domain($domain);
    }

    private static function normalizeQuotedLocal(string $local, string $dotString): string
    {
        $unquoted = preg_replace('/\\\\([\x20-\x7e])/', '$1', substr($local, 1, -1)) ?? '';
        $plain = preg_match('/^'.$dotString.'$/D', $unquoted) === 1;

        return $plain ? $unquoted : '"'.addcslashes($unquoted, '\\"').'"';
    }

    private static function domain(string $domain): bool
    {
        return $domain !== ''
            && ! str_ends_with($domain, '.')
            && filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }

    private static function utf8Domain(string $domain): bool
    {
        if ($domain === '' || str_ends_with($domain, '.') || strlen($domain) > 255) {
            return false;
        }

        foreach (explode('.', $domain) as $label) {
            if (! self::validUtf8Label($label)) {
                return false;
            }
        }

        return true;
    }

    private static function validUtf8Label(string $label): bool
    {
        if ($label === '' || strlen($label) > 63) {
            return false;
        }

        if (str_starts_with($label, '-') || str_ends_with($label, '-')) {
            return false;
        }

        return preg_match('/^(?:[a-zA-Z0-9-]|[\x80-\xff])+$/D', $label) === 1;
    }

    private static function literal(string $domain): bool
    {
        if (strlen($domain) < 3 || ! str_ends_with($domain, ']')) {
            return false;
        }

        $inner = substr($domain, 1, -1);

        if (str_starts_with(strtolower($inner), 'ipv6:')) {
            return filter_var(substr($inner, 5), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        }

        return filter_var($inner, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
    }

    private static function hasNonAscii(string $value): bool
    {
        return preg_match('/[^\x00-\x7f]/', $value) === 1;
    }

    private static function validUtf8Text(string $text): bool
    {
        return preg_match('//u', $text) === 1
            && preg_match('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $text) === 0;
    }
}
