<?php

namespace HexPay\Whmcs\Db;

use DateTimeImmutable;
use HexPay\Whmcs\Environment;
use HexPay\Whmcs\Support\Clock;

/** One row of mod_hexpay_payments: a Hex Pay payment and its snapshot. */
final class PaymentRow
{
    public const OPEN = 'open';
    public const SETTLING = 'settling';
    public const SETTLED = 'settled';
    public const MANUAL_REVIEW = 'manual_review';

    /** remote_status of a payment the API answers 404 for (e.g. Demo restarted); never reused. */
    public const REMOTE_NOT_FOUND = 'not_found';

    public function __construct(
        public readonly string $paymentId,
        public readonly int $invoiceId,
        public readonly string $fingerprint,
        public readonly string $state,
        public readonly string $remoteStatus,
        public readonly string $invoiceCurrency,
        public readonly string $invoiceBalance,
        public readonly string $payAmount,
        public readonly string $payCurrency,
        public readonly string $paymentOption,
        public readonly string $checkoutUrl,
        public readonly ?DateTimeImmutable $expiresAt,
        public readonly ?DateTimeImmutable $settlingAt,
        public readonly ?DateTimeImmutable $lastPolledAt,
        public readonly ?string $reviewReason,
    ) {
    }

    public static function fromDb(object $r): self
    {
        return new self(
            (string) $r->payment_id,
            (int) $r->invoice_id,
            (string) $r->fingerprint,
            (string) $r->state,
            (string) $r->remote_status,
            (string) $r->invoice_currency,
            (string) $r->invoice_balance,
            (string) $r->pay_amount,
            (string) $r->pay_currency,
            (string) $r->payment_option,
            (string) $r->checkout_url,
            Clock::fromSql($r->expires_at),
            Clock::fromSql($r->settling_at),
            Clock::fromSql($r->last_polled_at),
            $r->review_reason === null ? null : (string) $r->review_reason,
        );
    }

    /** Environment the payment was created in (first part of the fingerprint). */
    public function environment(): Environment
    {
        return Environment::fromName(explode(':', $this->fingerprint, 2)[0]);
    }
}
