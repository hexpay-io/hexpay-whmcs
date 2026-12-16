<?php

/**
 * Hex Pay hooks. WHMCS loads this file on every page, so it stays parseable on
 * old PHP and does nothing when PHP < 8.1 or the module files are missing.
 * The hooks live in modules/gateways/hexpay/hooks.php (PHP 8.1+).
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

if (PHP_VERSION_ID >= 80100) {
    $hexpayDir = dirname(dirname(__DIR__)) . '/modules/gateways/hexpay';
    if (is_file($hexpayDir . '/bootstrap.php') && (require_once $hexpayDir . '/bootstrap.php')) {
        require_once $hexpayDir . '/hooks.php';
    }
    unset($hexpayDir);
}
