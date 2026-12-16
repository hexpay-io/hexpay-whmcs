<?php

/**
 * Hex Pay hooks (implementation), included by includes/hooks/hexpay.php after
 * the bootstrap succeeded: hide the gateway where the currency cannot be paid,
 * and warn the admin about an expiring token and payments waiting for review.
 *
 * Does nothing when the gateway is not active.
 */

use HexPay\Whmcs\Admin\TokenNotice;
use HexPay\Whmcs\Module;
use HexPay\Whmcs\Settings;

if (!defined('WHMCS') || !defined('HEXPAY_BOOTSTRAPPED')) {
    return;
}

if (!function_exists('hexpay_hook_module')) {
    /** Module instance when the gateway is active, null otherwise. Never throws. */
    function hexpay_hook_module(): ?Module
    {
        static $module = false;
        if ($module === false) {
            try {
                $active = \WHMCS\Database\Capsule::table('tblpaymentgateways')->where('gateway', Settings::GATEWAY)->exists();
                $module = $active && is_file(dirname(__DIR__) . '/hexpay.php') ? Module::instance() : null;
            } catch (\Throwable) {
                $module = null;
            }
        }
        return $module;
    }
}

/** Removes Hex Pay from the gateway lists when the cart or client currency cannot be paid. */
foreach (['ClientAreaPageCart', 'ClientAreaPageAddFunds', 'ClientAreaPageMassPay'] as $hexpayHook) {
    add_hook($hexpayHook, 1, static function (array $vars) use ($hexpayHook): array {
        $module = hexpay_hook_module();
        if ($module === null || !is_array($vars['gateways'] ?? null)) {
            return [];
        }
        try {
            // Add Funds and Mass Pay create invoices in the client's own currency.
            if ($hexpayHook === 'ClientAreaPageCart') {
                $currency = (string) ($vars['currency']['code'] ?? '');
            } else {
                $clientId = $module->platform->currentClientId();
                $currency = $clientId === null ? '' : $module->invoices->clientCurrencyCode($clientId);
            }
            if ($currency === '' || $module->currencies->canPay($currency)) {
                return [];
            }
            $module->currencies->reportUnsupported($currency);
        } catch (\Throwable) {
            return [];
        }
        return ['gateways' => array_filter(
            $vars['gateways'],
            static fn ($gateway, $key) => ($gateway['sysname'] ?? $key) !== Settings::GATEWAY,
            ARRAY_FILTER_USE_BOTH,
        )];
    });
}
unset($hexpayHook);

/** Removes Hex Pay from the invoice "change payment method" dropdown for unpayable currencies. */
add_hook('ClientAreaPageViewInvoice', 1, function (array $vars) {
    $module = hexpay_hook_module();
    if ($module === null || !is_string($vars['gatewaydropdown'] ?? null)) {
        return [];
    }
    try {
        $invoice = $module->invoices->find((int) ($vars['invoiceid'] ?? 0));
        // The current gateway stays in the list.
        if ($invoice === null || $invoice->paymentMethod === Settings::GATEWAY || $module->currencies->canPay($invoice->currencyCode)) {
            return [];
        }
    } catch (\Throwable) {
        return [];
    }
    $dropdown = preg_replace('#<option[^>]*value="' . Settings::GATEWAY . '"[^>]*>.*?</option>#si', '', $vars['gatewaydropdown']);
    return is_string($dropdown) ? ['gatewaydropdown' => $dropdown] : [];
});

/** Admin banner: token expiring within 30 days, payments waiting for manual review. */
add_hook('AdminAreaHeaderOutput', 1, static function (): string {
    $module = hexpay_hook_module();
    if ($module === null) {
        return '';
    }
    $messages = [];
    try {
        $tokenMessage = TokenNotice::message($module->settings->token, time());
        if ($tokenMessage !== null) {
            $messages[] = $tokenMessage;
            if ($module->kv->throttle('token_expiry', 86400)) {
                $module->logger->log('Warning', $tokenMessage);
            }
        }
        $review = $module->payments->countManualReviewSince(gmdate('Y-m-d H:i:s', time() - 7 * 86400));
        if ($review > 0) {
            $messages[] = "{$review} Hex Pay payment(s) need manual review. See Billing > Gateway Log (status \"Manual Review\") and the admin emails.";
        }
    } catch (\Throwable) {
        return '';
    }
    return implode('', array_map(
        static fn (string $message) => '<div class="alert alert-warning" style="margin:10px 15px">' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</div>',
        $messages,
    ));
});
