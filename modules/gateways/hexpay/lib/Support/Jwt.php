<?php

namespace HexPay\Whmcs\Support;

/**
 * Reads claims of the merchant API token. The module does not verify the token
 * signature (Hex Pay does that); it only needs `exp` and `sub` for diagnostics
 * and the store fingerprint.
 */
final class Jwt
{
    /** @return array<string,mixed>|null */
    public static function claims(string $token): ?array
    {
        $parts = explode('.', trim($token));
        if (count($parts) !== 3) {
            return null;
        }
        $json = self::base64UrlDecode($parts[1]);
        if ($json === null) {
            return null;
        }
        $claims = json_decode($json, true);
        return is_array($claims) ? $claims : null;
    }

    public static function looksValid(string $token): bool
    {
        return self::claims($token) !== null;
    }

    public static function expiresAt(string $token): ?int
    {
        $exp = self::claims($token)['exp'] ?? null;
        return is_int($exp) || (is_string($exp) && ctype_digit($exp)) ? (int) $exp : null;
    }

    /** Store UUID (`sub`). */
    public static function subject(string $token): ?string
    {
        $sub = self::claims($token)['sub'] ?? null;
        return is_string($sub) && $sub !== '' ? $sub : null;
    }

    public static function base64UrlDecode(string $value): ?string
    {
        if ($value === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $value)) {
            return null;
        }
        $decoded = base64_decode(strtr($value, '-_', '+/') . str_repeat('=', (4 - strlen($value) % 4) % 4), true);
        return $decoded === false ? null : $decoded;
    }

    /** Masks a secret for logs: only the last 4 characters stay visible. */
    public static function mask(string $secret): string
    {
        if ($secret === '') {
            return '';
        }
        return strlen($secret) <= 4 ? '****' : '****' . substr($secret, -4);
    }
}
