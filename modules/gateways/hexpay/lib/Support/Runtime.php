<?php

namespace HexPay\Whmcs\Support;

/**
 * Shared hosting often lists functions in php.ini `disable_functions`. Since PHP 8
 * a disabled function is simply undefined, so calling it is a fatal Error that `@`
 * does not suppress. Every optional built-in we call goes through this class.
 */
final class Runtime
{
    public static function available(string $function): bool
    {
        if (!function_exists($function)) {
            return false;
        }
        $disabled = array_map('trim', explode(',', strtolower((string) ini_get('disable_functions'))));
        return !in_array(strtolower($function), $disabled, true);
    }

    /** curl extension loaded and none of the functions we call disabled. */
    public static function curlUsable(): bool
    {
        foreach (['curl_init', 'curl_setopt_array', 'curl_setopt', 'curl_exec', 'curl_getinfo', 'curl_error', 'curl_errno'] as $fn) {
            if (!self::available($fn)) {
                return false;
            }
        }
        return true;
    }

    /** Best effort: on hosts where set_time_limit is disabled the default limit applies. */
    public static function extendTimeLimit(int $seconds): void
    {
        if (self::available('set_time_limit')) {
            @set_time_limit($seconds);
        }
    }

    /**
     * IPv4 addresses of a host, or [] when DNS functions are disabled or the
     * lookup fails (callers treat [] as "could not check", not as an error).
     *
     * @return list<string>
     */
    public static function resolveHost(string $host): array
    {
        return self::available('gethostbynamel') ? (gethostbynamel($host) ?: []) : [];
    }
}
