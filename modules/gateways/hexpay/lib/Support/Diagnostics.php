<?php

namespace HexPay\Whmcs\Support;

use HexPay\Whmcs\Api\ApiException;
use HexPay\Whmcs\Settings;

/**
 * Turns API errors into admin hints: what happened and what to do. Shown in the Gateway Log
 * and on the settings page, never to the client.
 */
final class Diagnostics
{
    public const NO_PAYMENT_METHODS = 'Your Hex Pay store has no enabled payment methods. Add one in the Hex Pay bot.';

    public static function hint(ApiException $e): string
    {
        if ($e->isAuth()) {
            return 'Hex Pay rejected the API token (401). Issue a new token in the Hex Pay bot, paste it into '
                . Settings::SETTINGS_PATH . ' and check Environment.';
        }

        return match ($e->errorCode) {
            'network_error' => 'Could not reach the Hex Pay API (' . $e->getMessage() . '). Check outbound HTTPS, DNS and CA certificates on this server.',
            'unsupported_currency' => 'Hex Pay no longer accepts this currency. Set "Convert To For Processing" to an accepted one in ' . Settings::SETTINGS_PATH . '.',
            'payment_method_disabled', 'payment_method_not_found' => 'The selected payment method is not enabled for your Hex Pay store. '
                . 'Enable it in the Hex Pay bot or choose "Customer choice" in ' . Settings::SETTINGS_PATH . '.',
            'no_payment_methods' => self::NO_PAYMENT_METHODS,
            'invalid_webhook_url', 'invalid_redirect_url' => 'Hex Pay rejected the callback URL. System URL (' . Settings::GENERAL_SETTINGS_PATH . ') must be a public https:// address.',
            'payment_concurrent_limit_exceeded' => 'The store has too many active payments. They expire on their own; contact Hex Pay support if this repeats.',
            'zero_exchange_rate' => 'Hex Pay has no exchange rate for this currency now. Retry later.',
            'payment_not_found' => 'Hex Pay does not know this payment. It may belong to another environment or store.',
            'bad_response' => 'Unexpected Hex Pay API response: ' . $e->getMessage() . '.',
            default => $e->isTransient()
                ? 'Hex Pay API is temporarily unavailable (HTTP ' . $e->httpStatus . '). Retry later.'
                : 'Hex Pay API error (HTTP ' . $e->httpStatus . '): ' . $e->getMessage(),
        };
    }

    /** @return array<string,mixed> Gateway Log fields */
    public static function context(ApiException $e): array
    {
        $hint = self::hint($e);
        return array_filter([
            'hint' => $hint,
            'http_status' => $e->httpStatus,
            'error_code' => $e->errorCode,
            'param' => $e->param,
            'api_message' => str_contains($hint, $e->getMessage()) ? '' : $e->getMessage(),
        ]);
    }
}
