<?php

/**
 * Hex Pay callback endpoint (webhook, pay button, client return).
 *
 * Entry file only, parseable on old PHP. The handler lives in
 * modules/gateways/hexpay/callback.php (PHP 8.1+).
 */

require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../../../includes/gatewayfunctions.php';
require_once __DIR__ . '/../../../includes/invoicefunctions.php';

if (PHP_VERSION_ID < 80100 || !(require_once __DIR__ . '/../hexpay/bootstrap.php')) {
    // Temporary from Hex Pay's point of view: webhooks are retried.
    http_response_code(503);
    header('Cache-Control: no-store');
    exit;
}

require __DIR__ . '/../hexpay/callback.php';
