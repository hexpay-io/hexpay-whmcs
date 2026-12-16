<?php

namespace HexPay\Whmcs\Admin;

use HexPay\Whmcs\Settings;
use HexPay\Whmcs\Support\Jwt;

/** Admin warning when the API token expires within 30 days. */
final class TokenNotice
{
    public const WARN_DAYS = 30;

    /** Message, or null when no warning is due. */
    public static function message(string $token, int $now): ?string
    {
        $exp = Jwt::expiresAt($token);
        if ($exp === null || $exp - $now >= self::WARN_DAYS * 86400) {
            return null;
        }
        $state = $exp <= $now
            ? 'expired on ' . gmdate('Y-m-d', $exp) . ', crypto payments do not work'
            : 'expires on ' . gmdate('Y-m-d', $exp) . ' (in ' . intdiv($exp - $now, 86400) . ' days)';
        return "Hex Pay API token {$state}. Issue a new one in the Hex Pay bot and paste it into " . Settings::SETTINGS_PATH . '.';
    }
}
