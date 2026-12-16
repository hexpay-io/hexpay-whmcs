<?php

/**
 * Loads the Hex Pay module library without Composer.
 *
 * Safe to include several times. Returns false when the module cannot run
 * (files missing), so callers such as the hook file can stay silent.
 */

if (defined('HEXPAY_BOOTSTRAPPED')) {
    return true;
}

// The library uses PHP 8.1 syntax; on older PHP the entry files show an error instead.
if (PHP_VERSION_ID < 80100) {
    return false;
}

$hexpayLib = __DIR__ . '/lib';
if (!is_dir($hexpayLib)) {
    return false;
}

define('HEXPAY_BOOTSTRAPPED', true);

require_once __DIR__ . '/version.php';

spl_autoload_register(static function (string $class) use ($hexpayLib): void {
    $prefix = 'HexPay\\Whmcs\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = $hexpayLib . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

// Ed25519 verification: native ext-sodium when present, bundled sodium_compat otherwise.
if (!function_exists('sodium_crypto_sign_verify_detached')) {
    $compat = __DIR__ . '/vendor/sodium_compat/autoload.php';
    if (is_file($compat)) {
        require_once $compat;
    }
}

return true;
