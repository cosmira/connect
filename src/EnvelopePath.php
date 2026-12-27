<?php

namespace Cosmira\Connect;

final readonly class EnvelopePath
{
    private const ATOM_ASCII = '[a-zA-Z0-9!#$%&\x27*+\x2d\x2f=?^_`{|}~]';

    private const QUOTED_ASCII = '"(?:[\x20-\x21\x23-\x5b\x5d-\x7e]|\\\\[\x20-\x7e])*"';

    private function __construct(public string $address, public string $parameters) {}

    public static function parse(string $path): ?self
    {
        if (preg_match('/[\x00-\x1f\x7f]/', $path)) {
            return null;
        }

        if (! preg_match('/^<((?:[^<>"\\\\]|"(?:[^"\\\\]|\\\\.)*")*)>(?:[ \t]+(.+))?$/D', $path, $matches)) {
            return null;
        }

        return new self($matches[1], $matches[2] ?? '');
    }

    public function mailbox(bool $allowUtf8 = false): ?string
    {
        $address = $this->address;

        if (strlen($address) > 254 || ($allowUtf8 && ! self::validUtf8Text($address))) {
            return null;
        }

        if (str_starts_with($address, '@')) {
            if (! preg_match('/^(@[^,:@<>\"\\\\]+(?:,@[^,:@<>\"\\\\]+)*):(.+)$/D', $address, $matches)) {
                return null;
            }
            foreach (explode(',', substr($matches[1], 1)) as $hop) {
                $hop = substr($hop, 1);
                if (! self::domain($hop) && ! ($allowUtf8 && preg_match('/[^\x00-\x7f]/', $hop) && self::utf8Domain($hop))) {
                    return null;
                }
            }
            $address = $matches[2];
        }

        if ($address === '') {
            return $this->address === '' ? '' : null;
        }

        $atom = self::ATOM_ASCII.($allowUtf8 ? '|[\x80-\xff]' : '');
        $dotString = '(?:'.$atom.')+(?:\.(?:'.$atom.')+)*';
        $quoted = $allowUtf8
            ? '"(?:[\x20-\x21\x23-\x5b\x5d-\x7e]|[\x80-\xff]|\\\\[\x20-\x7e])*"'
            : self::QUOTED_ASCII;

        if (! preg_match('/^('.$dotString.'|'.$quoted.')@(.+)$/D', $address, $matches)) {
            return null;
        }

        $local = $matches[1];
        $domain = $matches[2];

        if (strlen($local) > 64) {
            return null;
        }

        if ($domain[0] === '[') {
            if (! self::literal($domain)) {
                return null;
            }
        } elseif ($allowUtf8 && preg_match('/[^\x00-\x7f]/', $domain)) {
            if (! self::utf8Domain($domain)) {
                return null;
            }
        } elseif (! self::domain($domain)) {
            return null;
        }

        if ($local[0] === '"') {
            $unquoted = preg_replace('/\\\\([\x20-\x7e])/', '$1', substr($local, 1, -1));
            if ($unquoted === null) {
                return null;
            }
            if (preg_match('/^'.$dotString.'$/D', $unquoted)) {
                $local = $unquoted;
            } else {
                $local = '"'.addcslashes($unquoted, '\\"').'"';
            }
        }

        return $local.'@'.strtolower($domain);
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
            if ($label === '' || strlen($label) > 63 || str_starts_with($label, '-') || str_ends_with($label, '-')
                || ! preg_match('/^(?:[a-zA-Z0-9-]|[\x80-\xff])+$/D', $label)) {
                return false;
            }
        }

        return true;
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

    private static function validUtf8Text(string $text): bool
    {
        return preg_match('//u', $text) === 1
            && preg_match('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $text) === 0;
    }
}
