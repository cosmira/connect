<?php

use Cosmira\Connect\Listener;

require $argv[1];

(new Listener(require $argv[2]))->run();
