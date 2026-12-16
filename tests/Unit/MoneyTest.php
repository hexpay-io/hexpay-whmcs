<?php

namespace HexPay\Whmcs\Tests\Unit;

use HexPay\Whmcs\Support\Money;
use PHPUnit\Framework\TestCase;

final class MoneyTest extends TestCase
{
    public function testRoundsHalfUp(): void
    {
        $this->assertSame('1.01', Money::round('1.005'));
        $this->assertSame('1.00', Money::round('1.0049'));
        $this->assertSame('-1.01', Money::round('-1.005'));
        $this->assertSame('100.00', Money::round('100'));
    }

    public function testComparisonIsExactWithoutFloat(): void
    {
        // 0.1 + 0.2 != 0.3 in float; must be equal here.
        $this->assertTrue(Money::equals(Money::add('0.10', '0.20'), '0.30'));
        $this->assertSame(1, Money::cmp('100.01', '100.00'));
    }

    public function testConvertUsesWhmcsRates(): void
    {
        // 9000 RUB at rate 90 (relative to USD 1.0) = 100 USD.
        $this->assertSame('100.00', Money::convert('9000.00', '90.00000', '1.00000'));
        // 100 USD to EUR at 0.92.
        $this->assertSame('92.00', Money::convert('100.00', '1', '0.92000'));
    }

    public function testRejectsGarbage(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Money::round('1,5');
    }

    public function testReadsDatabaseDecimals(): void
    {
        $this->assertSame('90.00000', Money::fromDb('90.00000'));
        $this->assertTrue(Money::equals('90.5', Money::fromDb(90.5)));
        $this->assertTrue(Money::equals('90', Money::fromDb(90)));
        $this->assertSame('0', Money::fromDb(null));
    }

    public function testForApiRequiresPositive(): void
    {
        $this->assertSame('10.50', Money::forApi('10.5'));
        $this->expectException(\InvalidArgumentException::class);
        Money::forApi('0.00');
    }
}
