<?php

namespace HexPay\Whmcs;

use HexPay\Whmcs\Support\Jwt;

/** Gateway settings as configured in the WHMCS admin area. */
final class Settings
{
    public const GATEWAY = 'hexpay';
    /** Where the admin finds these settings (for hints in logs and emails). */
    public const SETTINGS_PATH = 'System Settings > Payment Gateways > Hex Pay (Crypto)';
    public const GENERAL_SETTINGS_PATH = 'System Settings > General Settings';
    public const NOT_CONFIGURED = 'Gateway is not configured: API token or PHP bcmath extension missing';

    public const METHOD_CUSTOMER_CHOICE = 'customer_choice';

    public const TTL_MIN = 900;
    public const TTL_MAX = 43200;
    public const TTL_DEFAULT = 7200;

    public function __construct(
        /** '' where no token may be sent: in Demo (a production token may still be saved) and in Stage when not enabled. */
        public readonly string $token,
        public readonly Environment $environment,
        public readonly string $paymentMethod,
        public readonly int $ttl,
        public readonly string $buttonTheme,
        /** WHMCS currency id from "Convert To For Processing", 0 when not set. */
        public readonly int $convertTo,
        public readonly bool $active,
    ) {
    }

    /** @param array<string,mixed> $params getGatewayVariables() output */
    public static function fromParams(array $params): self
    {
        $ttl = filter_var($params['paymentTtl'] ?? '', FILTER_VALIDATE_INT);
        $method = (string) ($params['paymentMethod'] ?? '');
        $theme = (string) ($params['buttonTheme'] ?? '');

        $environment = Environment::fromName($params['environment'] ?? null);

        return new self(
            $environment->requiresToken() && $environment->isAvailable() ? trim((string) ($params['apiToken'] ?? '')) : '',
            $environment,
            self::isMethod($method) ? $method : self::METHOD_CUSTOMER_CHOICE,
            is_int($ttl) && $ttl >= self::TTL_MIN && $ttl <= self::TTL_MAX ? $ttl : self::TTL_DEFAULT,
            in_array($theme, ['dark', 'light', 'auto'], true) ? $theme : 'auto',
            (int) ($params['convertto'] ?? 0),
            !empty($params['type']) || !empty($params['name']),
        );
    }

    /** True for a preselected method, "COIN:CHAIN" (fits mod_hexpay_payments.payment_option). */
    public static function isMethod(mixed $value): bool
    {
        return is_string($value) && (bool) preg_match('/^[A-Za-z0-9._-]{1,15}:[A-Za-z0-9._-]{1,15}$/D', $value);
    }

    public static function methodLabel(string $method): string
    {
        return $method === self::METHOD_CUSTOMER_CHOICE ? 'Customer choice' : str_replace(':', ' · ', $method);
    }

    /** False when the API token is missing in an environment that needs one. */
    public function hasCredentials(): bool
    {
        return $this->token !== '' || !$this->environment->requiresToken();
    }

    /** False when no payment can be created; see NOT_CONFIGURED. */
    public function isUsable(): bool
    {
        return extension_loaded('bcmath') && $this->hasCredentials();
    }

    /** URL of modules/gateways/callback/hexpay.php; $base is the System URL with a trailing slash. */
    public static function callbackUrl(string $base, string $action, ?int $invoiceId = null): string
    {
        return $base . 'modules/gateways/callback/' . self::GATEWAY . '.php?action=' . $action
            . ($invoiceId === null ? '' : '&invoiceid=' . $invoiceId);
    }

    /** `paymentOptions` for POST /v1/payments, or null for Customer choice. */
    public function paymentOptions(): ?array
    {
        if ($this->paymentMethod === self::METHOD_CUSTOMER_CHOICE) {
            return null;
        }
        [$coin, $chain] = explode(':', $this->paymentMethod, 2);
        return ['methods' => [['coin' => $coin, 'chain' => $chain]]];
    }

    /**
     * Connection fingerprint stored with each payment: environment + store UUID
     * (Demo has no stores, so all its payments share one fingerprint).
     * A payment whose fingerprint differs from the current one goes to manual review.
     */
    public function fingerprint(): string
    {
        $store = $this->environment->requiresToken() ? Jwt::subject($this->token) ?? 'unknown' : 'shared';
        return $this->environment->value . ':' . $store;
    }
}
