<?php

namespace Cosmira\Connect;

use Stringable;

final readonly class Reply implements Stringable
{
    /** @param list<string> $lines */
    public function __construct(public Status $status, public array $lines, public bool $enhanced = true) {}

    public function withoutEnhanced(): self
    {
        return new self($this->status, $this->lines, false);
    }

    public function __toString(): string
    {
        $lines = $this->lines === [] ? [$this->status->message()] : $this->lines;
        $code = (string) $this->status->value;
        $enhanced = $this->enhanced ? $this->status->enhanced() : '';
        $last = count($lines) - 1;
        $result = '';

        foreach ($lines as $index => $line) {
            if ($enhanced !== '' && ! preg_match('/^\d\.\d{1,3}\.\d{1,3}(?: |$)/', $line)) {
                $line = $enhanced.' '.$line;
            }
            $result .= $code.($index === $last ? ' ' : '-').$line;
            if ($index !== $last) {
                $result .= "\r\n";
            }
        }

        return $result;
    }
}
