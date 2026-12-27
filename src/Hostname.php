<?php

namespace Cosmira\Connect;

final class Hostname
{
    public static function isValid(string $hostname): bool
    {
        if ($hostname === '' || strlen($hostname) > 255) {
            return false;
        }

        if (preg_match('/^\[(IPv6:)?([0-9a-f:.]+)\]$/iD', $hostname, $matches)) {
            $address = $matches[2];
            $isIpv6 = $matches[1] !== '';

            return filter_var($address, FILTER_VALIDATE_IP, $isIpv6 ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4) !== false;
        }

        if (str_ends_with($hostname, '.')) {
            return false;
        }

        foreach (explode('.', $hostname) as $label) {
            if ($label === '' || strlen($label) > 63
                || ! preg_match('/^[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?$/D', $label)) {
                return false;
            }
        }

        return true;
    }

    public static function normalize(?string $hostname): string
    {
        if ($hostname === null || ! self::isValid($hostname)) {
            return 'unknown';
        }

        return $hostname;
    }
}
