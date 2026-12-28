<?php

namespace Cosmira\Connect\Protocol;

use Closure;
use Cosmira\Connect\Connections\Tls;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;

/**
 * @param callable(IncomingMessage): void      $onMessage
 * @param null|callable(string, Session): bool $acceptRecipient
 * @param null|callable(string, string): bool  $authenticate
 * @param mixed                                ...$options      Named settings documented in README
 */
final class Configuration
{
    private const LISTENER_ERROR = 'The listener requires an IP address and port from 0 to 65535.';
    private const PROXIES_ERROR = 'Trusted proxies must be IP addresses or CIDR ranges.';
    private const ERROR_LEVEL = 'error';
    private const DEFAULTS = [
        'address'         => '127.0.0.1',
        'port'            => 2525,
        'maxConnections'  => 100,
        'maxRecipients'   => 100,
        'maxMessageBytes' => 10_485_760,
        'bufferBytes'     => 65_536,
        'maxPendingBytes' => 65_536,
        'idleTimeout'     => 300,
        'tlsTimeout'      => 30,
        'closeTimeout'    => 5,
        'sessionTimeout'  => 600,
        'maxAuthAttempts' => 10,
        'authWindow'      => 60,
        'maxPerIp'        => 10,
        'implicitTls'     => false,
        'trustedProxies'  => [],
        'onEvent'         => null,
    ];

    private const HOSTNAME_LITERAL = '/^\[(IPv6:)?([0-9a-f:.]+)\]$/iD';

    public const EVENT_CONNECT = 'connect';
    public const EVENT_CLOSE = 'close';
    public const EVENT_AUTH = 'auth';
    public const EVENT_MESSAGE = 'message';
    public const EVENT_RECIPIENT_REJECTED = 'recipient.rejected';
    public const EVENT_TIMEOUT = 'timeout';
    public const EVENT_ERROR = 'error';

    public Closure $onMessage;
    public ?Closure $acceptRecipient;
    public ?Closure $authenticate;
    public ?Closure $onEvent;
    public string $address;
    public int $port;
    public int $maxConnections;
    public int $maxRecipients;
    public int $maxMessageBytes;
    public int $bufferBytes;
    public int $maxPendingBytes;
    public int $idleTimeout;
    public int $tlsTimeout;
    public int $closeTimeout;
    public int $sessionTimeout;
    public int $maxAuthAttempts;
    public int $authWindow;
    public int $maxPerIp;
    public bool $implicitTls;
    private Metrics $metrics;

    /** @var list<string> */
    public array $trustedProxies;

    public function __construct(
        callable $onMessage,
        ?callable $acceptRecipient = null,
        ?callable $authenticate = null,
        public ?Tls $tls = null,
        public ?LoggerInterface $logger = null,
        public ?AuthLimiterInterface $limiter = null,
        public string $hostname = 'localhost',
        mixed ...$options
    ) {
        $this->onMessage = Closure::fromCallable($onMessage);
        $this->acceptRecipient = $acceptRecipient === null
            ? null
            : Closure::fromCallable($acceptRecipient);
        $this->authenticate = $authenticate === null ? null : Closure::fromCallable($authenticate);
        self::validateHostname($hostname);
        $this->metrics = new Metrics;
        $this->applyOptions($options);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function emit(string $event, array $context = []): void
    {
        $this->metrics->observe($event);

        if ($this->onEvent !== null) {
            ($this->onEvent)($event, $context);
        }
    }

    public function metrics(): Metrics
    {
        return $this->metrics;
    }

    /**
     * @param array<string, mixed> $context
     */
    public function log(string $level, string $message, array $context = []): void
    {
        if ($this->logger !== null) {
            $this->logger->log($level, $message, $context);

            return;
        }

        if ($level === self::ERROR_LEVEL) {
            error_log($message);
        }
    }

    private static function validateHostname(string $hostname): void
    {
        $isDomain = filter_var($hostname, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            && ($hostname === 'localhost' || str_contains($hostname, '.'));

        if ($isDomain || self::isAddressLiteral($hostname)) {
            return;
        }

        throw new InvalidArgumentException('The hostname must be a FQDN or address literal.');
    }

    private static function isAddressLiteral(string $hostname): bool
    {
        if (preg_match(self::HOSTNAME_LITERAL, $hostname, $matches) !== 1) {
            return false;
        }

        $flag = $matches[1] !== '' ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4;

        return filter_var($matches[2], FILTER_VALIDATE_IP, $flag) !== false;
    }

    /**
     * @param array<int|string, mixed> $options
     */
    private function applyOptions(array $options): void
    {
        $unknown = array_diff_key($options, self::DEFAULTS);

        if ($unknown !== []) {
            throw new InvalidArgumentException(
                'Unknown configuration option: '.implode(', ', array_keys($unknown)),
            );
        }

        $values = $options + self::DEFAULTS;
        $this->onEvent = self::eventOption($values);
        $this->applyNetwork($values);
        $this->applyLimits($values);
        $this->applyTimeouts($values);
    }

    /**
     * @param array<int|string, mixed> $values
     */
    private function applyNetwork(array $values): void
    {
        $this->address = self::addressOption($values);
        $this->port = self::portOption($values);
        $this->maxConnections = self::intOption($values, 'maxConnections');
        $this->maxRecipients = self::intOption($values, 'maxRecipients');
        $this->maxPerIp = self::intOption($values, 'maxPerIp');
        $this->implicitTls = self::boolOption($values, 'implicitTls');
        $this->trustedProxies = self::proxyOption($values);
    }

    /**
     * @param array<int|string, mixed> $values
     */
    private function applyLimits(array $values): void
    {
        $this->maxMessageBytes = self::intOption($values, 'maxMessageBytes');
        $this->bufferBytes = self::intOption($values, 'bufferBytes');
        $this->maxPendingBytes = self::intOption($values, 'maxPendingBytes');
        $this->maxAuthAttempts = self::intOption($values, 'maxAuthAttempts');
        $this->authWindow = self::intOption($values, 'authWindow');
    }

    /**
     * @param array<int|string, mixed> $values
     */
    private function applyTimeouts(array $values): void
    {
        $this->idleTimeout = self::intOption($values, 'idleTimeout');
        $this->tlsTimeout = self::intOption($values, 'tlsTimeout');
        $this->closeTimeout = self::intOption($values, 'closeTimeout');
        $this->sessionTimeout = self::intOption($values, 'sessionTimeout');
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    public function context(Session $session, array $extra = []): array
    {
        return $extra + [
            'peer'         => $session->getPeerAddress(),
            'sessionId'    => spl_object_id($session),
            'authIdentity' => $session->authIdentity,
        ];
    }

    /**
     * @param array<int|string, mixed> $values
     */
    private static function eventOption(array $values): ?Closure
    {
        $onEvent = $values['onEvent'];

        if ($onEvent === null) {
            return null;
        }

        if (! is_callable($onEvent)) {
            throw new InvalidArgumentException('The event callback must be callable.');
        }

        return Closure::fromCallable($onEvent);
    }

    /**
     * @param array<int|string, mixed> $values
     */
    private static function addressOption(array $values): string
    {
        $address = $values['address'];

        if (! is_string($address) || filter_var($address, FILTER_VALIDATE_IP) === false) {
            throw new InvalidArgumentException(self::LISTENER_ERROR);
        }

        return $address;
    }

    /**
     * @param array<int|string, mixed> $values
     */
    private static function portOption(array $values): int
    {
        $port = $values['port'];

        if (! is_int($port) || $port < 0 || $port > 65535) {
            throw new InvalidArgumentException(self::LISTENER_ERROR);
        }

        return $port;
    }

    /**
     * @param array<int|string, mixed> $values
     */
    private static function intOption(array $values, string $name): int
    {
        $value = $values[$name];

        if (! is_int($value) || $value < 1) {
            throw new InvalidArgumentException('Limits and timeouts must be positive.');
        }

        return $value;
    }

    /**
     * @param array<int|string, mixed> $values
     */
    private static function boolOption(array $values, string $name): bool
    {
        $value = $values[$name];

        if (! is_bool($value)) {
            throw new InvalidArgumentException('Boolean settings must be true or false.');
        }

        return $value;
    }

    /**
     * @param array<int|string, mixed> $values
     *
     * @return list<string>
     */
    private static function proxyOption(array $values): array
    {
        $proxies = $values['trustedProxies'];

        if (! is_array($proxies)) {
            throw new InvalidArgumentException(self::PROXIES_ERROR);
        }

        $valid = [];

        foreach ($proxies as $proxy) {
            if (! is_string($proxy) || ! self::validProxyRange($proxy)) {
                throw new InvalidArgumentException(self::PROXIES_ERROR);
            }

            $valid[] = $proxy;
        }

        return $valid;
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
        $limit = $binary === false ? 0 : strlen($binary) * 8;

        return $binary !== false && ctype_digit($bits) && (int) $bits <= $limit;
    }
}
