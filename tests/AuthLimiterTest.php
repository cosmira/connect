<?php

namespace Cosmira\Connect\Tests;

use Cosmira\Connect\Protocol\AuthLimiter;
use PHPUnit\Framework\TestCase;

class AuthLimiterTest extends TestCase
{
    public function test_attempt_budget_is_independent_for_each_address(): void
    {
        $limiter = new AuthLimiter(2, 60);
        $this->assertTrue($limiter->attempt('192.0.2.1'));
        $this->assertTrue($limiter->attempt('192.0.2.1'));
        $this->assertFalse($limiter->attempt('192.0.2.1'));
        $this->assertTrue($limiter->attempt('192.0.2.2'));
        $this->assertFalse($limiter->attempt('192.0.2.1'));
    }

    public function test_full_address_table_rejects_new_addresses_without_evicting_existing_limits(): void
    {
        $limiter = new AuthLimiter(1, 1);
        for ($index = 0; $index < 10_000; $index++) {
            if (! $limiter->attempt('peer-'.$index)) {
                $this->fail('The address table rejected a peer before reaching its capacity.');
            }
        }

        $this->assertFalse($limiter->attempt('another-peer'));
        $this->assertFalse($limiter->attempt('peer-0'));
        usleep(1_100_000);
        $this->assertTrue($limiter->attempt('another-peer'));
        $this->assertTrue($limiter->attempt('peer-0'));
        $this->assertFalse($limiter->attempt('peer-0'));
    }

    public function test_denied_attempts_do_not_extend_the_window(): void
    {
        $limiter = new AuthLimiter(1, 1);
        $this->assertTrue($limiter->attempt('192.0.2.1'));
        usleep(650_000);
        $this->assertFalse($limiter->attempt('192.0.2.1'));
        usleep(450_000);
        $this->assertTrue($limiter->attempt('192.0.2.1'));
    }
}
