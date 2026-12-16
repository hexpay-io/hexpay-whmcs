<?php

namespace HexPay\Whmcs;

/** Hex Pay environment and its endpoints. */
enum Environment: string
{
    case Production = 'production';
    case Demo = 'demo';
    /** Internal Hex Pay environment (TON testnet), see isAvailable(). */
    case Stage = 'stage';

    public static function fromName(?string $name): self
    {
        return self::tryFrom(strtolower((string) $name)) ?? self::Production;
    }

    /**
     * Merchants never see Stage: it needs define('HEXPAY_STAGE', true) in the WHMCS
     * configuration.php, so that testnet coins cannot pay real invoices by accident.
     */
    public function isAvailable(): bool
    {
        return $this !== self::Stage || (defined('HEXPAY_STAGE') && constant('HEXPAY_STAGE') === true);
    }

    /** The Demo API is open: no store, no token. */
    public function requiresToken(): bool
    {
        return $this !== self::Demo;
    }

    public function apiUrl(string $path): string
    {
        return match ($this) {
            self::Production => 'https://api.hexpay.io',
            self::Demo => 'https://api.demo.hexpay.io',
            self::Stage => 'https://api.stage.hexpay.io',
        } . $path;
    }

    /** @return list<string> */
    public function checkoutHosts(): array
    {
        return match ($this) {
            self::Production => ['payment.hexpay.io'],
            self::Demo => ['demo.hexpay.io', 'demo.stage.hexpay.io'],
            self::Stage => ['payment.stage.hexpay.io'],
        };
    }

    /** True when the URL is an https link to the Hex Pay checkout of this environment. */
    public function isCheckoutUrl(mixed $url): bool
    {
        // 512 is the size of mod_hexpay_payments.checkout_url.
        $parts = is_string($url) && strlen($url) <= 512 ? parse_url($url) : false;
        return is_array($parts)
            && ($parts['scheme'] ?? '') === 'https'
            && !isset($parts['user']) && !isset($parts['pass'])
            && ($parts['port'] ?? 443) === 443
            && in_array(strtolower($parts['host'] ?? ''), $this->checkoutHosts(), true);
    }

    public function explorerUrl(string $txHash): string
    {
        $host = $this === self::Production ? 'tonviewer.com' : 'testnet.tonviewer.com';
        return 'https://' . $host . '/transaction/' . rawurlencode($txHash);
    }
}
