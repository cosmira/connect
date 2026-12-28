<?php

namespace Cosmira\Connect\Protocol;

interface AuthLimiterInterface
{
    public function attempt(string $key): bool;
}
