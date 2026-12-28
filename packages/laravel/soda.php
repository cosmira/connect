<?php

use Cosmira\Soda\Config\RuleCatalog;
use Cosmira\Soda\Config\Soda;

return Soda::configure()
    ->withPaths([__DIR__.'/src'])
    ->with(RuleCatalog::standard());
