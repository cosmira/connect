<?php

namespace Cosmira\Connect;

final class AuthLimiter
{
    private const MAX_ADDRESSES = 10_000;

    /** @var array<string, array{expires: float, attempts: int}> */
    private array $addresses = [];
    private float $nextExpiry = INF;

    public function __construct(private int $maxAttempts = 10, private int $window = 60) {}

    public function attempt(string $address): bool
    {
        $now = (float) hrtime(true) / 1_000_000_000.0;

        if (isset($this->addresses[$address]) && $this->addresses[$address]['expires'] <= $now) {
            unset($this->addresses[$address]);
        }

        if (! isset($this->addresses[$address])) {
            if (count($this->addresses) >= self::MAX_ADDRESSES) {
                if ($this->nextExpiry > $now) {
                    return false;
                }

                $this->nextExpiry = INF;
                foreach ($this->addresses as $key => $entry) {
                    if ($entry['expires'] <= $now) {
                        unset($this->addresses[$key]);
                    } else {
                        $this->nextExpiry = min($this->nextExpiry, $entry['expires']);
                    }
                }

                if (count($this->addresses) >= self::MAX_ADDRESSES) {
                    return false;
                }
            }

            $expires = $now + (float) $this->window;
            $this->addresses[$address] = ['expires' => $expires, 'attempts' => 0];
            $this->nextExpiry = min($this->nextExpiry, $expires);
        }

        if ($this->addresses[$address]['attempts'] >= $this->maxAttempts) {
            return false;
        }

        $this->addresses[$address]['attempts']++;

        return true;
    }
}
