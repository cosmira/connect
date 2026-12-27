<?php

namespace Cosmira\Connect\Tests;

use Closure;
use Cosmira\Connect\Connections\LocalSession;

class TlsSession extends LocalSession
{
    private bool $secure = false;
    private ?Closure $onSecure = null;

    public function canStartTls(): bool
    {
        return ! $this->secure;
    }

    public function isSecure(): bool
    {
        return $this->secure;
    }

    public function startTls(callable $onSecure): void
    {
        $this->onSecure = Closure::fromCallable($onSecure);
    }

    public function completeHandshake(): void
    {
        $this->secure = true;
        ($this->onSecure)();
        $this->onSecure = null;
    }
}
