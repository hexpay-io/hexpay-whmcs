<?php

namespace HexPay\Whmcs\Tests\Support;

/** Stand-in for \WHMCS\Config\Setting. */
final class FakeSetting
{
    public static function getValue(string $setting): ?string
    {
        return $setting === 'SystemURL' ? 'https://billing.example.com/' : null;
    }
}
