<?php

namespace Cosmira\Connect\Connections;

use Closure;
use Evenement\EventEmitter;
use React\EventLoop\Loop;
use React\EventLoop\TimerInterface;
use React\Socket\ConnectionInterface;
use React\Socket\SecureServer;
use React\Socket\ServerInterface;
use SensitiveParameter;

/** Present an existing connection to SecureServer through its public server API. */
final class StartTlsAdapter extends EventEmitter implements ServerInterface
{
    private SecureServer $server;
    private TimerInterface $timer;
    private Closure $closed;
    private Closure $onSecure;
    private Closure $onFailure;
    private bool $settled = false;

    public function __construct(
        private ConnectionInterface $connection,
        #[SensitiveParameter] array $context,
        callable $onSecure,
        callable $onFailure,
        int $timeout = 30,
    ) {
        $this->onSecure = Closure::fromCallable($onSecure);
        $this->onFailure = Closure::fromCallable($onFailure);
        $this->server = new SecureServer($this, null, $context);
        $this->timer = Loop::addTimer($timeout, fn () => $this->failed());
        $this->closed = fn () => $this->failed();
        $connection->on('close', $this->closed);
        $this->server->on('connection', function () {
            if ($this->finish()) {
                ($this->onSecure)();
            }
        });
        $this->server->on('error', fn () => $this->failed());
        $this->emit('connection', [$connection]);
    }

    private function finish(): bool
    {
        if ($this->settled) {
            return false;
        }

        $this->settled = true;
        Loop::cancelTimer($this->timer);
        $this->connection->removeListener('close', $this->closed);
        $this->server->removeAllListeners();
        $this->removeAllListeners();

        return true;
    }

    private function failed(): void
    {
        if ($this->finish()) {
            // Restore stream ownership so close removes the handshake's read watcher.
            $this->connection->resume();
            ($this->onFailure)();
            $this->close();
        }
    }

    public function getAddress(): ?string
    {
        return $this->connection->getLocalAddress();
    }

    public function pause(): void
    {
        $this->connection->pause();
    }

    public function resume(): void
    {
        $this->connection->resume();
    }

    public function close(): void
    {
        $this->connection->close();
    }
}
