<?php

/**
 * Hex Pay callback endpoint (implementation). Included by
 * modules/gateways/callback/hexpay.php after WHMCS init and the bootstrap.
 *
 *   ?action=webhook   POST from Hex Pay (signed `completed` notification)
 *   ?action=pay       POST from the invoice button: create or reuse a payment, redirect to checkout
 *   ?action=return    GET, client back from the checkout (redirectUrl)
 *   ?action=methods   POST from the settings page (admins only): payment methods of the store
 */

use HexPay\Whmcs\Http\Response;
use HexPay\Whmcs\Module;
use HexPay\Whmcs\Payment\CreateOutcome;
use HexPay\Whmcs\Payment\ReturnHandler;
use HexPay\Whmcs\Settings;
use HexPay\Whmcs\Support\Runtime;
use HexPay\Whmcs\Webhook\WebhookHandler;

if (!defined('HEXPAY_BOOTSTRAPPED')) {
    exit;
}

$action = is_string($_GET['action'] ?? null) ? $_GET['action'] : '';
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

try {
    $module = Module::instance();
} catch (\Throwable) {
    // Database unavailable or similar: temporary for Hex Pay, generic for the client.
    http_response_code(503);
    header('Cache-Control: no-store');
    exit;
}

$trace = $module->logger->traceId;
$base = $module->platform->systemUrl();

if (!$module->settings->active) {
    $invoiceId = (int) ($_POST['invoiceid'] ?? $_GET['invoiceid'] ?? 0);
    if ($action === 'pay' || $action === 'return') {
        // A client with an old invoice page or coming back from the checkout.
        Response::redirect($base . ($invoiceId > 0 ? 'viewinvoice.php?id=' . $invoiceId : 'clientarea.php'), $trace)->send();
    } else {
        // Let Hex Pay retry webhooks in case the module is re-enabled.
        Response::json(503, ['error' => 'gateway_inactive'], $trace)->send();
    }
    exit;
}

switch ($action) {
    case 'webhook':
        Runtime::extendTimeLimit(25);
        $module->webhookHandler()
            ->handle($method, WebhookHandler::readBody(), WebhookHandler::requestHeaders())
            ->send();
        break;

    case 'pay':
        $invoiceId = (int) ($_POST['invoiceid'] ?? 0);
        $invoiceUrl = $base . 'viewinvoice.php?id=' . $invoiceId;
        if ($method !== 'POST' || $invoiceId <= 0) {
            Response::redirect($base . 'clientarea.php', $trace)->send();
            break;
        }
        if (!$module->platform->checkCsrfToken()) {
            Response::redirect($invoiceUrl, $trace)->send();
            break;
        }
        $result = $module->creator()->start($invoiceId, $module->platform->currentClientId());
        $target = match ($result->outcome) {
            CreateOutcome::Created, CreateOutcome::Reused => $result->checkoutUrl,
            CreateOutcome::Completed => Settings::callbackUrl($base, 'return', $invoiceId),
            CreateOutcome::Forbidden => $base . 'clientarea.php',
            CreateOutcome::NotPayable => $invoiceUrl,
            CreateOutcome::Unavailable => $invoiceUrl . '&hexpay=unavailable',
        };
        Response::redirect($target, $trace)->send();
        break;

    case 'return':
        $invoiceId = (int) ($_GET['invoiceid'] ?? 0);
        if ($invoiceId <= 0) {
            Response::redirect($base . 'clientarea.php', $trace)->send();
            break;
        }
        $outcome = $module->returnHandler()->handle($invoiceId, $module->platform->currentClientId());
        $suffix = match ($outcome) {
            ReturnHandler::RESULT_PAID => '&paymentsuccess=true',
            ReturnHandler::RESULT_PENDING => '&hexpay=pending',
            default => '',
        };
        Response::redirect($base . 'viewinvoice.php?id=' . $invoiceId . $suffix, $trace)->send();
        break;

    case 'methods':
        $module->methodList()
            ->handle($method, ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest', $_POST)
            ->send();
        break;

    default:
        Response::json(404, ['error' => 'unknown_action'], $trace)->send();
}
