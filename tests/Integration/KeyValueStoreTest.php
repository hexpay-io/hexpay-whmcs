<?php

namespace HexPay\Whmcs\Tests\Integration;

use HexPay\Whmcs\Tests\Support\TestCase;

final class KeyValueStoreTest extends TestCase
{
    public function testSetInsertsThenOverwrites(): void
    {
        $kv = $this->module()->kv;
        $kv->set('x', '1');
        $kv->set('x', '1');
        $kv->set('x', '2');
        $this->assertSame('2', $kv->get('x'));
    }

    public function testThrottleAllowsOncePerPeriod(): void
    {
        $kv = $this->module()->kv;
        $this->clock->freeze('2026-01-01 00:00:00');
        $this->assertTrue($kv->throttle('x', 60));
        $this->assertFalse($kv->throttle('x', 60));
        $this->clock->advance(59);
        $this->assertFalse($kv->throttle('x', 60));
        $this->clock->advance(1);
        $this->assertTrue($kv->throttle('x', 60));
        $this->assertFalse($kv->throttle('x', 60));
    }
}
