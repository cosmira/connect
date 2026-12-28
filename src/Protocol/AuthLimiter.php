<?php

namespace Cosmira\Connect\Protocol;

class AuthLimiter implements AuthLimiterInterface
{
    private const MAX_KEYS = 10_000;

    /** @var array<string, float> */
    private array $expires = [];
    /** @var array<string, int> */
    private array $attempts = [];
    private float $nextExpiry = INF;

    public function __construct(private int $maxAttempts = 10, private int $window = 60) {}

    public function attempt(string $key): bool
    {
        $now = (float) hrtime(true) / 1_000_000_000.0;

        if (isset($this->expires[$key]) && $this->expires[$key] <= $now) {
            $this->forget($key);
        }

        if (! isset($this->expires[$key]) && ! $this->open($key, $now)) {
            return false;
        }

        $attempts = $this->attempts[$key] ?? 0;

        if ($attempts >= $this->maxAttempts) {
            return false;
        }

        $this->attempts[$key] = $attempts + 1;

        return true;
    }

    private function open(string $key, float $now): bool
    {
        if (count($this->expires) >= self::MAX_KEYS) {
            $this->evictExpired($now);

            if (count($this->expires) >= self::MAX_KEYS) {
                return false;
            }
        }

        $expires = $now + (float) $this->window;
        $this->expires[$key] = $expires;
        $this->attempts[$key] = 0;
        $this->nextExpiry = min($this->nextExpiry, $expires);

        return true;
    }

    private function evictExpired(float $now): void
    {
        if ($this->nextExpiry > $now) {
            return;
        }

        $this->nextExpiry = INF;

        foreach ($this->expires as $key => $expires) {
            if ($expires <= $now) {
                $this->forget($key);

                continue;
            }

            $this->nextExpiry = min($this->nextExpiry, $expires);
        }
    }

    private function forget(string $key): void
    {
        unset($this->expires[$key], $this->attempts[$key]);
    }
}
