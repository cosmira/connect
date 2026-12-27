<?php

namespace Cosmira\Connect\Tests;

trait AssertsErrorLogs
{
    private function assertLogs(string $expected, callable $operation): void
    {
        $path = tempnam(sys_get_temp_dir(), 'connect-log-');
        $previous = ini_set('error_log', $path);

        try {
            $operation();
            $this->assertStringContainsString($expected, file_get_contents($path));
        } finally {
            ini_set('error_log', $previous);
            unlink($path);
        }
    }
}
