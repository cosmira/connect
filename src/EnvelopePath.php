<?php

namespace Cosmira\Connect;

final readonly class EnvelopePath
{
    private const ATOM = '[a-zA-Z0-9!#$%&\x27*+\x2d\x2f=?^_`{|}~]+';
    private const QUOTED = '"(?:[\x20-\x21\x23-\x5b\x5d-\x7e]|\\\\[\x20-\x7e])*"';

    private function __construct(public string $address, public string $parameters) {}

    public static function parse(string $path): ?self
    {
        if (preg_match('/[\x00-\x1f\x7f]/', str_replace("\t", '', $path))
            || ! preg_match('/^<((?:[^<>"\\\\]|"(?:[^"\\\\]|\\\\.)*")*)>(?:[ \t]+(.+))?$/D', $path, $matches)) {
            return null;
        }

        return new self($matches[1], $matches[2] ?? '');
    }

    public function mailbox(): ?string
    {
        $address = $this->address;
        if (strlen($address) > 254) {
            return null;
        }

        // Obsolete source routes are accepted and ignored (RFC 5321 §4.1.2).
        if (str_starts_with($address, '@')) {
            $separator = strpos($address, ':');
            if ($separator === false) {
                return null;
            }
            foreach (explode(',', substr($address, 0, $separator)) as $route) {
                if (! str_starts_with($route, '@') || ! self::domain(substr($route, 1))) {
                    return null;
                }
            }
            $address = substr($address, $separator + 1);
        }

        if ($address === '') {
            return $this->address === '' ? '' : null;
        }

        $dotString = self::ATOM.'(?:\.'.self::ATOM.')*';
        if (! preg_match('/^('.$dotString.'|'.self::QUOTED.')@(.+)$/D', $address, $parts)
            || strlen($parts[1]) > 64) {
            return null;
        }

        $local = $parts[1];
        $domain = $parts[2];
        if (str_starts_with($domain, '[')) {
            $literal = substr($domain, 1, -1);
            $valid = str_ends_with($domain, ']') && (strncasecmp($literal, 'IPv6:', 5) === 0
                ? filter_var(substr($literal, 5), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)
                : filter_var($literal, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4));
        } else {
            $valid = self::domain($domain);
        }

        if (! $valid) {
            return null;
        }

        if (str_starts_with($local, '"')) {
            $local = preg_replace('/\\\\([\x20-\x7e])/', '$1', substr($local, 1, -1));
            if ($local === null) {
                return null;
            }
            if (! preg_match('/^'.$dotString.'$/D', $local)) {
                $local = '"'.addcslashes($local, '\\"').'"';
            }
        }

        return $local.'@'.strtolower($domain);
    }

    private static function domain(string $domain): bool
    {
        return ! str_ends_with($domain, '.')
            && filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }
}
