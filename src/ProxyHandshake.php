<?php

namespace Cosmira\Connect;

use Closure;
use Cosmira\Connect\Protocol\ProxyProtocol;
use InvalidArgumentException;
use React\EventLoop\Loop;
use React\EventLoop\TimerInterface;
use React\Socket\ConnectionInterface;
use SensitiveParameter;

final class ProxyHandshake
{
    private ?TimerInterface $timer = null;
    private Closure $onData;
    private Closure $onClose;

    /**
     * @param Closure(string): void $onHeader
     * @param Closure(): void       $onEnd
     */
    public function __construct(
        private ConnectionInterface $connection,
        private ProxyProtocol $parser,
        private float $timeout,
        private Closure $onHeader,
        private Closure $onEnd,
    ) {
        $this->onClose = fn () => $this->end();
        $this->onData = function (#[SensitiveParameter] string $chunk): void {
            try {
                $complete = $this->parser->feed($chunk);
            } catch (InvalidArgumentException) {
                $this->abort();

                return;
            }

            if (! $complete) {
                return;
            }

            $this->cleanup();
            ($this->onHeader)($this->parser->remainder());
        };
    }

    public function start(): void
    {
        $this->connection->pause();
        $this->connection->on('close', $this->onClose);
        $this->connection->on('data', $this->onData);
        $this->timer = Loop::addTimer($this->timeout, fn () => $this->abort());
        $this->connection->resume();
    }

    private function abort(): void
    {
        $this->cleanup();
        $this->connection->close();
        ($this->onEnd)();
    }

    private function end(): void
    {
        $this->cleanup();
        ($this->onEnd)();
    }

    private function cleanup(): void
    {
        if ($this->timer !== null) {
            Loop::cancelTimer($this->timer);
            $this->timer = null;
        }

        $this->connection->removeListener('data', $this->onData);
        $this->connection->removeListener('close', $this->onClose);
    }
}
