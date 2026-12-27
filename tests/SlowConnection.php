<?php

namespace Cosmira\Connect\Tests;

use Evenement\EventEmitter;
use React\Socket\ConnectionInterface;
use React\Stream\WritableStreamInterface;

class SlowConnection extends EventEmitter implements ConnectionInterface
{
    public array $writes = [];
    public bool $paused = false;
    public bool $closed = false;
    public bool $ended = false;
    public array $writeResults = [false];

    public function getRemoteAddress()
    {
        return 'tcp://127.0.0.1:1234';
    }

    public function getLocalAddress()
    {
        return 'tcp://127.0.0.1:2525';
    }

    public function isReadable()
    {
        return ! $this->closed;
    }

    public function isWritable()
    {
        return ! $this->closed && ! $this->ended;
    }

    public function pause()
    {
        $this->paused = true;
    }

    public function resume()
    {
        $this->paused = false;
    }

    public function pipe(WritableStreamInterface $dest, array $options = [])
    {
        return $dest;
    }

    public function write($data)
    {
        $this->writes[] = $data;

        return array_shift($this->writeResults) ?? true;
    }

    public function end($data = null)
    {
        if ($data !== null) {
            $this->write($data);
        }

        $this->ended = true;
    }

    public function close()
    {
        $this->closed = true;
        $this->emit('close');
    }

    public function drain(): void
    {
        $this->emit('drain');
    }
}
