<?php

/**
 * Test bootstrap: Composer autoload, WHMCS constants and function stubs.
 * WHMCS functions used directly by the gateway file are stubbed here; the module
 * library itself talks to WHMCS only through Platform (FakePlatform in tests).
 */

require dirname(__DIR__) . '/vendor/autoload.php';

define('WHMCS', true);
define('ROOTDIR', dirname(__DIR__));

class_alias(\Illuminate\Database\Capsule\Manager::class, 'WHMCS\Database\Capsule');
class_alias(\HexPay\Whmcs\Tests\Support\FakeSetting::class, 'WHMCS\Config\Setting');

require_once dirname(__DIR__) . '/modules/gateways/hexpay/bootstrap.php';

// Stubs for WHMCS globals called from modules/gateways/hexpay.php.
if (!function_exists('logTransaction')) {
    function logTransaction($gateway, $data, $status): void
    {
    }
    function getGatewayVariables($gateway): array
    {
        return [];
    }
}

// Hooks registered by modules/gateways/hexpay/hooks.php, with the module under test.
function add_hook(string $name, int $priority, callable $callback): void
{
    $GLOBALS['hexpay_test_hooks'][$name] = $callback;
}

function hexpay_hook_module(): ?\HexPay\Whmcs\Module
{
    return \HexPay\Whmcs\Module::instance();
}
