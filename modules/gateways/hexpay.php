<?php

/**
 * Hex Pay — crypto payments for WHMCS.
 *
 * Entry file only. WHMCS loads every gateway file when listing gateways, so this
 * file stays parseable on old PHP: on PHP < 8.1 it registers a stub gateway that
 * explains the requirement instead of breaking the admin page. The module itself
 * lives in modules/gateways/hexpay/gateway.php (PHP 8.1+).
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

if (PHP_VERSION_ID >= 80100 && (require_once __DIR__ . '/hexpay/bootstrap.php')) {
    require_once __DIR__ . '/hexpay/gateway.php';
} else {
    function hexpay_MetaData()
    {
        return array('DisplayName' => 'Hex Pay', 'APIVersion' => '1.1');
    }

    function hexpay_config()
    {
        return array(
            'FriendlyName' => array('Type' => 'System', 'Value' => 'Hex Pay (Crypto)'),
            'UsageNotes' => array(
                'Type' => 'System',
                'Value' => 'The gateway is disabled: Hex Pay requires PHP 8.1 or newer (this server runs PHP '
                    . PHP_VERSION . ') and the complete module files.',
            ),
        );
    }

    function hexpay_link($params)
    {
        return '';
    }
}
