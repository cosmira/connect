<?php

namespace Cosmira\Connect\Laravel\Contracts;

interface AuthenticationHandler
{
    public function authenticate(string $username, string $password): bool;
}
