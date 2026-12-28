<?php

namespace Cosmira\Connect\Protocol;

interface Action
{
    public function handle(Session $session, string $argument, Configuration $config): Reply;
}
