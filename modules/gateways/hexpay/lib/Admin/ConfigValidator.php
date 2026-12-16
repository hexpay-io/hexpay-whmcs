<?php

namespace HexPay\Whmcs\Admin;

use HexPay\Whmcs\Api\ApiClient;
use HexPay\Whmcs\Api\ApiException;
use HexPay\Whmcs\Http\HttpClient;
use HexPay\Whmcs\Payment\FiatCatalog;
use HexPay\Whmcs\Settings;
use HexPay\Whmcs\Support\Diagnostics;
use HexPay\Whmcs\Support\Jwt;
use HexPay\Whmcs\Support\Runtime;

/** Checks run when the admin saves the gateway settings: a list of problems, empty when usable. */
final class ConfigValidator
{
    /** @var \Closure(string): list<string> */
    private \Closure $resolveHost;

    /** Accepted fiat currencies fetched during validate(), to be cached on save. @var array<string,int> */
    public array $fiatCurrencies = [];

    /** Problems that do not block saving; written to the Gateway Log. @var list<string> */
    public array $warnings = [];

    public function __construct(private readonly HttpClient $http, ?\Closure $resolveHost = null)
    {
        $this->resolveHost = $resolveHost ?? Runtime::resolveHost(...);
    }

    /** @return list<string> */
    public function validate(Settings $settings, string $systemUrl, int $now): array
    {
        $errors = $this->validateSystemUrl($systemUrl);
        if (!extension_loaded('bcmath')) {
            $errors[] = 'PHP extension bcmath is required. Ask your hosting provider to enable it.';
        }
        if (!Runtime::curlUsable()) {
            $errors[] = 'PHP extension curl is required (and curl_exec must not be in disable_functions). Ask your hosting provider to enable it.';
        }
        $credentials = self::validateCredentials($settings, $now);
        if ($credentials !== null) {
            $errors[] = $credentials;
        }
        // The API is asked only when everything on our side is fine.
        return $errors ?: $this->validateWithApi($settings);
    }

    private static function validateCredentials(Settings $settings, int $now): ?string
    {
        if (!$settings->environment->isAvailable()) {
            return 'The Stage environment is not enabled on this WHMCS. Choose Production or Demo.';
        }
        if (!$settings->environment->requiresToken()) {
            return null;
        }
        $exp = Jwt::expiresAt($settings->token);
        return match (true) {
            $settings->token === '' => 'API token is empty. Paste the token issued by the Hex Pay bot.',
            Jwt::subject($settings->token) === null => 'API token is not valid. Copy the whole token from the Hex Pay bot.',
            $exp !== null && $exp <= $now => 'API token expired on ' . gmdate('Y-m-d', $exp) . '. Issue a new token in the Hex Pay bot.',
            default => null,
        };
    }

    /** @return list<string> */
    private function validateWithApi(Settings $settings): array
    {
        $api = new ApiClient($this->http, $settings->environment, $settings->token);
        $errors = [];
        try {
            $methods = $api->listPaymentMethods();
            if ($methods === []) {
                $errors[] = Diagnostics::NO_PAYMENT_METHODS;
            } elseif ($settings->paymentMethod !== Settings::METHOD_CUSTOMER_CHOICE && !in_array($settings->paymentMethod, $methods, true)) {
                $errors[] = 'Payment method ' . Settings::methodLabel($settings->paymentMethod)
                    . ' is not enabled for your Hex Pay store. Enable it in the Hex Pay bot or choose "Customer choice".';
            }
            // Without this list no invoice can be paid.
            $this->fiatCurrencies = FiatCatalog::normalize($api->listFiatCurrencies());
            if ($this->fiatCurrencies === []) {
                $errors[] = 'Hex Pay returned no accepted fiat currencies. Contact Hex Pay support.';
            }
        } catch (ApiException $e) {
            $errors[] = Diagnostics::hint($e);
        }
        return $errors;
    }

    /** @return list<string> */
    public function validateSystemUrl(string $systemUrl): array
    {
        $parts = parse_url($systemUrl);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
            return ['System URL (' . Settings::GENERAL_SETTINGS_PATH . ') must start with https://.'];
        }
        $host = strtolower(trim($parts['host'], '[]'));
        $isIp = filter_var($host, FILTER_VALIDATE_IP) !== false;
        if ($isIp ? !self::isPublicIp($host) : preg_match('/(^|\.)(localhost|local|internal)$/', $host)) {
            return ["System URL host {$host} is not reachable from the internet. Hex Pay needs a public address for webhooks."];
        }
        if ($isIp) {
            return [];
        }
        foreach (($this->resolveHost)($host) as $ip) {
            if (!self::isPublicIp($ip)) {
                // Not an error: behind NAT or with split DNS the server sees a private address for a public site.
                $this->warnings[] = "System URL host {$host} resolves to a private address ({$ip}) on this server. "
                    . 'Make sure it is public on the internet, otherwise webhooks will not arrive.';
                break;
            }
        }
        return [];
    }

    private static function isPublicIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }
}
