<?php

namespace HexPay\Whmcs\Tests\Integration;

use HexPay\Whmcs\Tests\Support\TestCase;

final class HooksTest extends TestCase
{
    private const GATEWAYS = [
        'hexpay' => ['sysname' => 'hexpay', 'name' => 'Hex Pay (Crypto)'],
        'banktransfer' => ['sysname' => 'banktransfer', 'name' => 'Bank Transfer'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__, 2) . '/modules/gateways/hexpay/hooks.php';
        $this->module();
    }

    private function callHook(string $hook, array $vars): array
    {
        return ($GLOBALS['hexpay_test_hooks'][$hook])($vars);
    }

    /** @dataProvider clientPages */
    public function testGatewayHiddenWhenClientCurrencyCannotBePaid(string $hook): void
    {
        $vars = ['gateways' => self::GATEWAYS];
        $this->assertSame([], $this->callHook($hook, $vars), 'USD is accepted: nothing changes');

        $this->setClientCurrency(1, 3); // RUB, no conversion
        $this->assertSame(['gateways' => ['banktransfer' => self::GATEWAYS['banktransfer']]], $this->callHook($hook, $vars));
        $this->assertSame([], $this->callHook($hook, []), 'page without a gateway list');
    }

    public static function clientPages(): array
    {
        return [['ClientAreaPageAddFunds'], ['ClientAreaPageMassPay']];
    }

    public function testGatewayHiddenInCart(): void
    {
        $this->assertSame([], $this->callHook('ClientAreaPageCart', ['gateways' => self::GATEWAYS, 'currency' => ['code' => 'USD']]));
        $out = $this->callHook('ClientAreaPageCart', ['gateways' => self::GATEWAYS, 'currency' => ['code' => 'RUB']]);
        $this->assertSame(['banktransfer'], array_keys($out['gateways']));
    }
}
