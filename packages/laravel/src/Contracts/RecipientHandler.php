<?php

namespace Cosmira\Connect\Laravel\Contracts;

use Cosmira\Connect\Connections\Session;

interface RecipientHandler
{
    public function accept(string $recipient, Session $session): bool;
}
