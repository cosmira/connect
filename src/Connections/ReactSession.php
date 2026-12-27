<?php

namespace Cosmira\Connect\Connections;

use Closure;
use Cosmira\Connect\Tls;
use React\EventLoop\Loop;
use React\EventLoop\TimerInterface;
use React\Socket\ConnectionInterface;

class ReactSession implements Session
{
    use SessionData;

    private bool $waitingForDrain = false;

    private ?Closure $drained = null;
    private ?TimerInterface $closeTimer = null;
    private bool $upgradingTls = false;

    public function __construct(
        protected ConnectionInterface $connection,
        private ?Tls $tls = null,
        private int $closeTimeout = 5,
        private int $tlsHandshakeTimeout = 30,
        private ?string $peerAddress = null,
    ) {
        $connection->on('drain', function () {
            $this->waitingForDrain = false;

            if ($this->drained !== null) {
                ($this->drained)();
            }

            if (! $this->isClosed() && ! $this->upgradingTls && ! $this->isBackpressured()) {
                $this->connection->resume();
            }
        });
        $connection->on('close', function () {
            $this->cancelCloseTimer();
            $this->drained = null;
            $this->restart();
            $this->close();
        });
    }

    public function isBackpressured(): bool
    {
        return $this->waitingForDrain;
    }

    public function onDrain(callable $callback): void
    {
        $this->drained = Closure::fromCallable($callback);
    }

    public function getPeerAddress(): ?string
    {
        return $this->peerAddress ?? self::peerAddress($this->connection);
    }

    public static function peerAddress(ConnectionInterface $connection): ?string
    {
        $host = parse_url($connection->getRemoteAddress() ?? '', PHP_URL_HOST);
        $address = is_string($host) ? trim($host, '[]') : '';

        if (! filter_var($address, FILTER_VALIDATE_IP)) {
            return null;
        }

        if (str_starts_with(strtolower($address), '::ffff:')) {
            $ipv4 = substr($address, 7);

            if (filter_var($ipv4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                return $ipv4;
            }
        }

        return $address;
    }

    public function canStartTls(): bool
    {
        return $this->tls !== null && ! $this->isSecure();
    }

    public function isSecure(): bool
    {
        return str_starts_with($this->connection->getLocalAddress() ?? '', 'tls://');
    }

    public function startTls(callable $onSecure): void
    {
        $tls = $this->tls;

        if ($tls === null || $this->isSecure()) {
            throw new \LogicException('STARTTLS is unavailable for this connection.');
        }

        $this->upgradingTls = true;

        if (! $this->waitingForDrain) {
            $this->connection->pause();
        }
        $upgrade = function () use ($onSecure, $tls) {
            if (! $this->isClosed()) {
                $tls->upgrade($this->connection, function () use ($onSecure) {
                    $this->upgradingTls = false;
                    $onSecure();
                }, fn () => $this->abort(), $this->tlsHandshakeTimeout);
            }
        };

        if ($this->waitingForDrain) {
            $this->connection->once('drain', $upgrade);
        } else {
            $upgrade();
        }
    }

    public function abort(): void
    {
        $this->cancelCloseTimer();
        $this->drained = null;
        $this->restart();
        $this->close();
        $this->connection->resume();
        $this->connection->close();
    }

    public function write(?string $response = ''): mixed
    {
        if ($response === null || $response === '') {
            return null;
        }

        if ($this->isClosed()) {
            $this->connection->pause();
            $this->closeTimer ??= Loop::addTimer($this->closeTimeout, fn () => $this->abort());
            $this->connection->end($response."\r\n");

            return null;
        }

        $written = $this->connection->write($response."\r\n");
        $this->waitingForDrain = $written === false;

        if ($this->waitingForDrain) {
            $this->connection->pause();
        }

        return $written;
    }

    private function cancelCloseTimer(): void
    {
        if ($this->closeTimer !== null) {
            Loop::cancelTimer($this->closeTimer);
            $this->closeTimer = null;
        }
    }
}
