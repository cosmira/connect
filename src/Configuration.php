<?php

namespace Cosmira\Connect;

use Closure;
use Cosmira\Connect\Connections\Session;
use InvalidArgumentException;

final readonly class Configuration
{
    public Closure $onMessage;
    public ?Closure $acceptRecipient;
    public ?Closure $authenticate;

    /**
     * @param callable(IncomingMessage): void      $onMessage
     * @param null|callable(string, Session): bool $acceptRecipient
     * @param null|callable(string, string): bool  $authenticate
     * @param list<string>                         $trustedProxies
     */
    public function __construct(
        callable $onMessage,
        ?callable $acceptRecipient = null,
        public int $maxMessageBytes = 10_485_760,
        ?callable $authenticate = null,
        public string $hostname = 'localhost',
        public ?Tls $tls = null,
        public string $address = '127.0.0.1',
        public int $port = 2525,
        public int $maxConnections = 100,
        public int $maxRecipients = 100,
        public int $bufferMemoryBytes = 65_536,
        public int $maxPendingBytes = 65_536,
        public int $idleTimeout = 300,
        public int $tlsHandshakeTimeout = 30,
        public int $closeTimeout = 5,
        public int $connectionTimeout = 600,
        public int $maxAuthAttempts = 10,
        public int $authWindow = 60,
        public int $maxConnectionsPerIp = 10,
        public bool $implicitTls = false,
        public array $trustedProxies = [],
    ) {
        if (min($maxMessageBytes, $maxConnections, $maxRecipients, $bufferMemoryBytes,
            $maxPendingBytes, $idleTimeout, $tlsHandshakeTimeout, $closeTimeout,
            $connectionTimeout, $maxAuthAttempts, $authWindow, $maxConnectionsPerIp) < 1) {
            throw new InvalidArgumentException('Limits and timeouts must be positive.');
        }

        if ($port < 0 || $port > 65535 || ! filter_var($address, FILTER_VALIDATE_IP)) {
            throw new InvalidArgumentException('The listener requires an IP address and a port between 0 and 65535.');
        }

        $domain = filter_var($hostname, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            && ($hostname === 'localhost' || str_contains($hostname, '.'));
        $literal = preg_match('/^\[(IPv6:)?([0-9a-f:.]+)\]$/iD', $hostname, $address)
            && filter_var($address[2], FILTER_VALIDATE_IP, $address[1] !== '' ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4);

        if (! $domain && ! $literal) {
            throw new InvalidArgumentException('The server hostname must be a FQDN or address literal.');
        }

        foreach ($trustedProxies as $proxy) {
            if (! is_string($proxy) || ! self::validProxyRange($proxy)) {
                throw new InvalidArgumentException('Trusted proxies must be IP addresses or CIDR ranges.');
            }
        }

        $this->onMessage = Closure::fromCallable($onMessage);
        $this->acceptRecipient = $acceptRecipient === null ? null : Closure::fromCallable($acceptRecipient);
        $this->authenticate = $authenticate === null ? null : Closure::fromCallable($authenticate);
    }

    private static function validProxyRange(string $range): bool
    {
        $parts = explode('/', $range);

        if (count($parts) > 2 || filter_var($parts[0], FILTER_VALIDATE_IP) === false) {
            return false;
        }

        if (count($parts) === 1) {
            return true;
        }

        $bits = $parts[1] ?? '';
        $binary = inet_pton($parts[0]);

        return $binary !== false && ctype_digit($bits) && (int) $bits <= strlen($binary) * 8;
    }
}
