<?php

namespace HexPay\Whmcs\Payment;

final class CreateResult
{
    public function __construct(
        public readonly CreateOutcome $outcome,
        public readonly string $checkoutUrl = '',
        public readonly string $paymentId = '',
    ) {
    }
}
