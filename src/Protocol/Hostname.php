<?php

namespace Cosmira\Connect\Protocol;

final class Hostname
{
    private const LABEL_PATTERN = '/^[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?$/D';
    private const LITERAL_PATTERN = '/^\[(IPv6:)?([0-9a-f:.]+)\]$/iD';

    public static function isValid(string $hostname): bool
    {
        if ($hostname === '' || strlen($hostname) > 255) {
            return false;
        }

        if (str_starts_with($hostname, '[')) {
            return self::validAddressLiteral($hostname);
        }

        if (str_ends_with($hostname, '.')) {
            return false;
        }

        foreach (explode('.', $hostname) as $label) {
            if (! self::validLabel($label)) {
                return false;
            }
        }

        return true;
    }

    public static function normalize(?string $hostname): string
    {
        return $hostname === null || ! self::isValid($hostname) ? 'unknown' : $hostname;
    }

    private static function validLabel(string $label): bool
    {
        return $label !== ''
            && strlen($label) <= 63
            && preg_match(self::LABEL_PATTERN, $label) === 1;
    }

    private static function validAddressLiteral(string $hostname): bool
    {
        if (preg_match(self::LITERAL_PATTERN, $hostname, $matches) !== 1) {
            return false;
        }

        $flag = $matches[1] !== '' ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4;

        return filter_var($matches[2], FILTER_VALIDATE_IP, $flag) !== false;
    }
}
