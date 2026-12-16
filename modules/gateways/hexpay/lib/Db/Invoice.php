<?php

namespace HexPay\Whmcs\Db;

/** The parts of a WHMCS invoice the module looks at. */
final class Invoice
{
    public function __construct(
        public readonly int $id,
        public readonly int $clientId,
        public readonly string $status,
        /** Unpaid remainder in the invoice currency: total minus net transactions. */
        public readonly string $balance,
        public readonly string $paymentMethod,
        public readonly string $currencyCode,
        public readonly string $currencyRate,
    ) {
    }

    public function isUnpaid(): bool
    {
        return $this->status === 'Unpaid';
    }
}
