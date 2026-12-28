<?php

namespace Cosmira\Connect\Protocol;

final class Metrics
{
    private const COUNTERS = [
        'connect'            => 'connectionsAccepted',
        'close'              => 'connectionsClosed',
        'message'            => 'messagesAccepted',
        'recipient.rejected' => 'recipientsRejected',
        'timeout'            => 'timeouts',
    ];

    /** @var array<string, int> */
    private array $counters = [
        'connectionsAccepted' => 0,
        'connectionsClosed'   => 0,
        'messagesAccepted'    => 0,
        'recipientsRejected'  => 0,
        'authSuccesses'       => 0,
        'authFailures'        => 0,
        'timeouts'            => 0,
    ];

    public function observe(string $event): void
    {
        $counter = self::COUNTERS[$event] ?? null;

        if ($counter !== null) {
            $this->counters[$counter]++;
        }
    }

    public function authSucceeded(): void
    {
        $this->counters['authSuccesses']++;
    }

    public function authFailed(): void
    {
        $this->counters['authFailures']++;
    }

    /**
     * @return array<string, int>
     */
    public function snapshot(): array
    {
        return [
            'connectionsAccepted' => $this->counters['connectionsAccepted'],
            'connectionsClosed'   => $this->counters['connectionsClosed'],
            'activeConnections'   => max(
                0,
                $this->counters['connectionsAccepted'] - $this->counters['connectionsClosed'],
            ),
            'messagesAccepted'    => $this->counters['messagesAccepted'],
            'recipientsRejected'  => $this->counters['recipientsRejected'],
            'authSuccesses'       => $this->counters['authSuccesses'],
            'authFailures'        => $this->counters['authFailures'],
            'timeouts'            => $this->counters['timeouts'],
        ];
    }
}
