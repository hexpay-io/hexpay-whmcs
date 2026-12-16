<?php

namespace HexPay\Whmcs\Support;

use InvalidArgumentException;

/**
 * Decimal arithmetic on strings via bcmath. Amounts never pass through float.
 */
final class Money
{
    /** Internal precision, enough for any currency; also used to compare amounts exactly. */
    public const SCALE = 8;

    public static function isDecimal(mixed $value): bool
    {
        return is_string($value) && (bool) preg_match('/^-?\d{1,20}(\.\d{1,18})?$/D', $value);
    }

    /** Decimal column value: a string, or a number when the driver returns one; '0' when unusable. */
    public static function fromDb(mixed $value): string
    {
        if (is_int($value) || is_float($value)) {
            $value = number_format($value, 10, '.', '');
        }
        return self::isDecimal($value) ? $value : '0';
    }

    /** Rounds half away from zero to $scale decimal places. */
    public static function round(string $amount, int $scale = 2): string
    {
        $amount = self::of($amount);
        $half = '0.' . str_repeat('0', $scale) . '5';
        $adjusted = bccomp($amount, '0', self::SCALE) >= 0
            ? bcadd($amount, $half, self::SCALE)
            : bcsub($amount, $half, self::SCALE);
        return bcadd($adjusted, '0', $scale);
    }

    public static function add(string $a, string $b, int $scale = 2): string
    {
        return bcadd(self::of($a), self::of($b), $scale);
    }

    public static function sub(string $a, string $b, int $scale = 2): string
    {
        return bcsub(self::of($a), self::of($b), $scale);
    }

    public static function cmp(string $a, string $b, int $scale = 2): int
    {
        return bccomp(self::of($a), self::of($b), $scale);
    }

    public static function equals(string $a, string $b, int $scale = 2): bool
    {
        return self::cmp($a, $b, $scale) === 0;
    }

    public static function isPositive(string $amount, int $scale = 2): bool
    {
        return self::cmp($amount, '0', $scale) > 0;
    }

    /**
     * Converts an amount with WHMCS currency rates (each relative to the default
     * currency), the same formula WHMCS uses for "Convert To For Processing".
     */
    public static function convert(string $amount, string $fromRate, string $toRate, int $scale = 2): string
    {
        $fromRate = self::of($fromRate);
        $toRate = self::of($toRate);
        if (bccomp($fromRate, '0', self::SCALE) <= 0) {
            throw new InvalidArgumentException('Currency rate must be positive');
        }
        $inDefault = bcdiv(self::of($amount), $fromRate, 12);
        return self::round(bcmul($inDefault, $toRate, 12), $scale);
    }

    /** Formats an amount for the Hex Pay API: positive, rounded to the currency's minor unit (2 by default). */
    public static function forApi(string $amount, int $scale = 2): string
    {
        $value = self::round($amount, $scale);
        if (!self::isPositive($value, $scale)) {
            throw new InvalidArgumentException('Amount must be positive');
        }
        return $value;
    }

    private static function of(string $value): string
    {
        if (!self::isDecimal($value)) {
            throw new InvalidArgumentException('Not a decimal amount');
        }
        return $value;
    }
}
