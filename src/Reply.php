<?php

namespace Cosmira\Connect;

use Stringable;

final readonly class Reply implements Stringable
{
    /** @param non-empty-list<string> $lines */
    public function __construct(public Status $status, public array $lines) {}

    public function __toString(): string
    {
        $lines = $this->lines;
        $last = array_pop($lines);
        $prefix = $this->status->value;

        return implode('', array_map(fn (string $line) => $prefix.'-'.$line."\r\n", $lines)).$prefix.' '.$last;
    }
}
