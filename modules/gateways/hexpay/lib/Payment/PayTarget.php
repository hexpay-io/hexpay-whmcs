<?php

namespace HexPay\Whmcs\Payment;

/** What the client pays at Hex Pay: amount and currency after optional conversion. */
final class PayTarget
{
    public function __construct(
        public readonly string $amount,
        public readonly string $currency,
        /** Decimal places Hex Pay uses for $currency (minorUnit). */
        public readonly int $scale,
    ) {
    }
}
