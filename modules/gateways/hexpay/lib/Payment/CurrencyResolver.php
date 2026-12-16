<?php

namespace HexPay\Whmcs\Payment;

use HexPay\Whmcs\Db\Invoice;
use HexPay\Whmcs\Db\InvoiceRepository;
use HexPay\Whmcs\Db\KeyValueStore;
use HexPay\Whmcs\Settings;
use HexPay\Whmcs\Support\Logger;
use HexPay\Whmcs\Support\Money;

/**
 * Decides the currency sent to Hex Pay. A currency Hex Pay accepts goes as is; any other
 * one goes through WHMCS "Convert To For Processing" (WHMCS rates, no rates of our own).
 * With neither, the gateway is unavailable for the invoice.
 */
final class CurrencyResolver
{
    public function __construct(
        private readonly InvoiceRepository $invoices,
        private readonly Settings $settings,
        private readonly FiatCatalog $catalog,
        private readonly KeyValueStore $kv,
        private readonly Logger $logger,
    ) {
    }

    /** True when an invoice/cart in $currencyCode can be paid through Hex Pay. */
    public function canPay(string $currencyCode): bool
    {
        return $this->catalog->accepts($currencyCode) || $this->conversionTarget() !== null;
    }

    public function resolve(Invoice $invoice): ?PayTarget
    {
        $code = strtoupper($invoice->currencyCode);
        if ($this->catalog->accepts($code)) {
            $scale = $this->catalog->minorUnit($code);
            return new PayTarget(Money::round($invoice->balance, $scale), $code, $scale);
        }

        $target = $this->conversionTarget();
        if ($target === null) {
            return null;
        }
        $code = strtoupper((string) $target->code);
        $scale = $this->catalog->minorUnit($code);
        return new PayTarget(
            Money::convert($invoice->balance, $invoice->currencyRate, Money::fromDb($target->rate), $scale),
            $code,
            $scale,
        );
    }

    /** Tells the admin, once a day per currency, why the gateway is unavailable and what to set. */
    public function reportUnsupported(string $currencyCode, ?int $invoiceId = null): void
    {
        if ($this->kv->throttle('currency:' . $currencyCode, 86400)) {
            $this->logger->log('Error', $this->unsupportedHint($currencyCode), $invoiceId === null ? [] : ['invoice_id' => $invoiceId]);
        }
    }

    public function unsupportedHint(string $currencyCode): string
    {
        $accepted = $this->catalog->describe();
        if ($accepted === '') {
            $error = $this->catalog->lastError();
            return 'Hex Pay has not returned its list of accepted currencies yet, so no invoice can be paid. Save '
                . Settings::SETTINGS_PATH . ' to retry now.' . ($error !== '' ? ' Last error: ' . $error : '');
        }
        return 'Currency ' . strtoupper($currencyCode) . ' is not accepted by Hex Pay. Set "Convert To For Processing" to '
            . $accepted . ' in ' . Settings::SETTINGS_PATH . '.';
    }

    /** "Convert To For Processing" currency, when it is set and Hex Pay accepts it. */
    private function conversionTarget(): ?object
    {
        $target = $this->settings->convertTo > 0 ? $this->invoices->currency($this->settings->convertTo) : null;
        return $target !== null && $this->catalog->accepts((string) $target->code) ? $target : null;
    }
}
