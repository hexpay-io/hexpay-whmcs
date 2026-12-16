<?php

namespace HexPay\Whmcs\Tests\Support;

use DateTimeImmutable;
use DateTimeZone;
use HexPay\Whmcs\Support\Clock;

/** Real time until freeze() or advance() is called. */
final class FrozenClock extends Clock
{
    private ?DateTimeImmutable $frozen = null;

    public function now(): DateTimeImmutable
    {
        return $this->frozen ?? parent::now();
    }

    public function freeze(DateTimeImmutable|string $at): void
    {
        $this->frozen = is_string($at) ? new DateTimeImmutable($at, new DateTimeZone('UTC')) : $at;
    }

    public function advance(int $seconds): void
    {
        $this->frozen = $this->now()->modify(sprintf('%+d seconds', $seconds));
    }
}
