<?php

/**
 * Hex Pay — crypto payments for WHMCS (Third Party Gateway). Implementation,
 * included by modules/gateways/hexpay.php on PHP 8.1+.
 *
 * The client clicks "Pay with crypto" on the invoice; the module creates a Hex Pay
 * payment and sends the client to the Hex Pay checkout. The invoice is credited
 * by the signed `completed` webhook or, as a fallback, when the client returns.
 *
 * @see https://docs.hexpay.io
 */

use HexPay\Whmcs\Admin\ConfigValidator;
use HexPay\Whmcs\Admin\MethodList;
use HexPay\Whmcs\Db\KeyValueStore;
use HexPay\Whmcs\Db\Schema;
use HexPay\Whmcs\Environment;
use HexPay\Whmcs\Http\CurlHttpClient;
use HexPay\Whmcs\Module;
use HexPay\Whmcs\Payment\FiatCatalog;
use HexPay\Whmcs\Platform\WhmcsPlatform;
use HexPay\Whmcs\Settings;
use HexPay\Whmcs\Support\Clock;
use HexPay\Whmcs\Support\Lang;
use HexPay\Whmcs\Support\Logger;
use HexPay\Whmcs\Support\Runtime;
use HexPay\Whmcs\View\Button;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/bootstrap.php';

function hexpay_MetaData(): array
{
    return [
        'DisplayName' => 'Hex Pay',
        'APIVersion' => '1.1',
        'DisableLocalCreditCardInput' => true,
        'TokenisedStorage' => false,
    ];
}

function hexpay_config(): array
{
    $missing = [];
    if (!extension_loaded('bcmath')) {
        $missing[] = 'PHP extension <strong>bcmath</strong> is missing.';
    }
    if (!Runtime::curlUsable()) {
        $missing[] = 'PHP extension <strong>curl</strong> is missing or its functions are listed in <code>disable_functions</code>.';
    }

    return [
        'FriendlyName' => [
            'Type' => 'System',
            'Value' => 'Hex Pay (Crypto)',
        ],
    ] + ($missing ? [
        'UsageNotes' => [
            'Type' => 'System',
            'Value' => 'The gateway does not work yet: ' . implode(' ', $missing),
        ],
    ] : []) + [
        'environment' => [
            'FriendlyName' => 'Environment',
            'Type' => 'dropdown',
            'Options' => [
                Environment::Production->value => 'Production',
                Environment::Demo->value => 'Demo (test payments, no real money)',
            ] + (Environment::Stage->isAvailable() ? [Environment::Stage->value => 'Stage (Hex Pay internal, TON testnet)'] : []),
            'Default' => Environment::Production->value,
            'Description' => 'Demo needs no API token. Production needs the token issued by the Hex Pay bot.',
        ],
        'apiToken' => [
            'FriendlyName' => 'API token',
            'Type' => 'password',
            'Size' => '60',
            'Description' => 'JWT issued by the Hex Pay bot when the store was created. Valid for one year.',
        ],
        'paymentMethod' => [
            'FriendlyName' => 'Payment method',
            'Type' => 'dropdown',
            'Options' => hexpay_methodOptions(),
            'Default' => Settings::METHOD_CUSTOMER_CHOICE,
            'Description' => 'Customer choice shows every method enabled for your store. ' . hexpay_settingsScript(),
        ],
        'paymentTtl' => [
            'FriendlyName' => 'Payment TTL',
            'Type' => 'text',
            'Size' => '8',
            'Default' => (string) Settings::TTL_DEFAULT,
            'Description' => 'Seconds the client has to pay, ' . Settings::TTL_MIN . '–' . Settings::TTL_MAX . '.',
        ],
        'buttonTheme' => [
            'FriendlyName' => 'Button theme',
            'Type' => 'dropdown',
            'Options' => [
                'auto' => 'Auto (contrasts with the page: light button on dark themes)',
                'dark' => 'Dark',
                'light' => 'Light',
            ],
            'Default' => 'auto',
        ],
    ];
}

/**
 * Options known without asking Hex Pay: the methods loaded last time and the saved one.
 * assets/settings.js replaces them with the current methods of the store.
 *
 * @return array<string,string>
 */
function hexpay_methodOptions(): array
{
    $methods = [Settings::METHOD_CUSTOMER_CHOICE];
    try {
        $db = \WHMCS\Database\Capsule::connection();
        // The saved method first: without it the form would silently switch to another one.
        $methods[] = $db->table('tblpaymentgateways')->where('gateway', Settings::GATEWAY)->where('setting', 'paymentMethod')->value('value');
        $methods = array_merge($methods, MethodList::cached(new KeyValueStore($db, new Clock())));
    } catch (\Throwable) {
        // Tables are created on first use.
    }
    $options = [];
    foreach ($methods as $method) {
        if ($method === Settings::METHOD_CUSTOMER_CHOICE || Settings::isMethod($method)) {
            $options[$method] = Settings::methodLabel($method);
        }
    }
    return $options;
}

/** Settings page script: loads the store's methods into the dropdown, hides the token in Demo. */
function hexpay_settingsScript(): string
{
    // Path only: the admin area may be open on another host name than System URL.
    $base = rtrim((string) parse_url((new WhmcsPlatform())->systemUrl(), PHP_URL_PATH), '/') . '/';
    $url = htmlspecialchars(Settings::callbackUrl($base, 'methods'), ENT_QUOTES, 'UTF-8');
    return '<span id="hexpay-methods" data-url="' . $url . '"></span>'
        . '<script>' . file_get_contents(__DIR__ . '/assets/settings.js') . '</script>';
}

/**
 * Runs when the admin saves the settings.
 *
 * @throws \Exception
 */
function hexpay_config_validate(array $params): void
{
    $ttl = filter_var($params['paymentTtl'] ?? '', FILTER_VALIDATE_INT);
    $errors = [];
    if ($ttl === false || $ttl < Settings::TTL_MIN || $ttl > Settings::TTL_MAX) {
        $errors[] = 'Payment TTL must be a whole number of seconds between ' . Settings::TTL_MIN . ' and ' . Settings::TTL_MAX . '.';
    }

    $settings = Settings::fromParams($params);
    $platform = new WhmcsPlatform();
    $validator = new ConfigValidator(new CurlHttpClient());
    $errors = array_merge($errors, $validator->validate($settings, $platform->systemUrl(), time()));
    if ($errors) {
        throw new \WHMCS\Exception\Module\InvalidConfiguration(implode(' ', $errors));
    }

    $logger = new Logger($platform, $settings->token);
    foreach ($validator->warnings as $warning) {
        $logger->log('Warning', $warning);
    }
    try {
        $db = \WHMCS\Database\Capsule::connection();
        (new Schema($db))->migrate();
        FiatCatalog::save(new KeyValueStore($db, new Clock()), $settings->environment, $validator->fiatCurrencies);
    } catch (\Throwable) {
        // Both are done on the next request.
    }
}

/**
 * Invoice page payment button. Never creates a payment: WHMCS also calls this
 * while rendering emails. The form posts to our callback, which creates the payment.
 */
function hexpay_link(array $params): string
{
    $invoiceId = (int) ($params['invoiceid'] ?? 0);
    try {
        $module = Module::instance();
        $lang = $module->lang();
        $available = $module->settings->isUsable();
        if ($available) {
            $invoice = $module->invoices->find($invoiceId);
            $available = $invoice === null || $module->currencies->canPay($invoice->currencyCode);
            if (!$available) {
                $module->currencies->reportUnsupported($invoice->currencyCode, $invoiceId);
            }
        } else {
            $module->logger->log('Error', Settings::NOT_CONFIGURED, ['invoice_id' => $invoiceId]);
        }
    } catch (\Throwable) {
        $lang = new Lang('english');
        $available = false;
    }
    if (!$available) {
        return Button::styles() . Button::notice($lang->get('unavailable'), 'warning');
    }

    $notice = match ($_GET['hexpay'] ?? '') {
        'pending' => Button::notice($lang->get('pending')),
        'unavailable' => Button::notice($lang->get('unavailable'), 'warning'),
        default => '',
    };
    $action = Settings::callbackUrl($module->platform->systemUrl(), 'pay');
    return Button::styles() . $notice
        . Button::form($action, $invoiceId, $module->platform->csrfToken(), $module->settings->buttonTheme, $lang);
}

// No hexpay_refund(): Hex Pay is non-custodial and has no refund API, see README.
