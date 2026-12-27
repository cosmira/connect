<?php

namespace Cosmira\Connect\Connections;

class LocalSession implements Session
{
    use SessionData;

    public array $responses = [];

    public function write(?string $response = ''): ?string
    {
        if ($response !== null && $response !== '') {
            $this->responses[] = $response;
        }

        return $response;
    }
}
