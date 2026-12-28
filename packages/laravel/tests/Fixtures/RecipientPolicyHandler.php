<?php

namespace Cosmira\Connect\Laravel\Tests\Fixtures;

use Cosmira\Connect\Laravel\Contracts\RecipientHandler;
use Cosmira\Connect\Protocol\Session;

class RecipientPolicyHandler implements RecipientHandler
{
    public function accept(string $recipient, Session $session): bool
    {
        return $recipient === 'postmaster@example.com';
    }
}
