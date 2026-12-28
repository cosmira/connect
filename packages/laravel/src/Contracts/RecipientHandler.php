<?php

namespace Cosmira\Connect\Laravel\Contracts;

use Cosmira\Connect\Protocol\Session;

interface RecipientHandler
{
    public function accept(string $recipient, Session $session): bool;
}
