<?php

namespace Cosmira\Connect\Laravel\Tests\Fixtures;

use Cosmira\Connect\Laravel\Contracts\AuthenticationHandler;

class PasswordAuthenticationHandler implements AuthenticationHandler
{
    public function authenticate(string $username, string $password): bool
    {
        return $username === 'user@example.com' && $password === 'secret';
    }
}
