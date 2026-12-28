<?php

namespace Cosmira\Connect\Protocol;

use Stringable;

final readonly class Reply implements Stringable
{
    public function __construct(
        public Status $status,
        public array $lines,
        public bool $enhanced = true,
    ) {}

    public function withoutEnhanced(): self
    {
        return new self($this->status, $this->lines, false);
    }

    public function __toString(): string
    {
        $lines = $this->lines === [] ? [$this->status->message()] : $this->lines;
        $enhanced = $this->enhanced ? $this->status->enhanced() : '';
        $last = count($lines) - 1;
        $result = '';

        foreach ($lines as $index => $line) {
            if ($enhanced !== '' && preg_match('/^\d\.\d{1,3}\.\d{1,3}(?: |$)/', $line) !== 1) {
                $line = $enhanced.' '.$line;
            }

            $separator = $index === $last ? ' ' : '-';
            $result .= $this->status->value.$separator.$line.($index === $last ? '' : "\r\n");
        }

        return $result;
    }
}
