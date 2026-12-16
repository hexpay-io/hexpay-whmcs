<?php

namespace HexPay\Whmcs\Support;

use DateTimeImmutable;
use DateTimeZone;

/** Source of the current time (tests replace it) and time formats of the database and the API. */
class Clock
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /** UTC timestamp in the format the module stores in the database. */
    public function sqlNow(): string
    {
        return self::toSql($this->now());
    }

    public static function toSql(DateTimeImmutable $at): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    public static function fromSql(?string $value): ?DateTimeImmutable
    {
        return DateTimeImmutable::createFromFormat('Y-m-d H:i:s', (string) $value, new DateTimeZone('UTC')) ?: null;
    }

    /** Parses an RFC 3339 timestamp from the API; null when malformed. */
    public static function parseRfc3339(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,9})?(Z|[+-]\d{2}:\d{2})$/D', $value)) {
            return null;
        }
        // PHP accepts at most microseconds; trim longer fractions.
        $value = preg_replace('/(\.\d{6})\d+/', '$1', $value);
        try {
            return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
    }
}
