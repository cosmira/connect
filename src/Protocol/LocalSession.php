<?php

namespace Cosmira\Connect\Protocol;

class LocalSession extends Session
{
    /** @var list<string> */
    public array $responses = [];

    public function write(?string $response = ''): ?string
    {
        if ($response !== null && $response !== '') {
            $this->responses[] = $response;
        }

        return $response;
    }
}
