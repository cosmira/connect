<?php

namespace Cosmira\Connect\Actions;

use Cosmira\Connect\Configuration;
use Cosmira\Connect\Connections\Session;
use Cosmira\Connect\Reply;

interface Action
{
    public function handle(Session $session, string $argument, Configuration $config): Reply;
}
