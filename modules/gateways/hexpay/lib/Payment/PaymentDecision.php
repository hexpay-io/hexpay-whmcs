<?php

namespace HexPay\Whmcs\Payment;

use DateTimeImmutable;
use HexPay\Whmcs\Db\Invoice;
use HexPay\Whmcs\Db\PaymentRow;
use HexPay\Whmcs\Settings;
use HexPay\Whmcs\Support\Money;

/** Rules for crediting and reusing payments. Pure: no I/O. */
final class PaymentDecision
{
    /** A `settling` row older than this is considered abandoned and retried. */
    public const SETTLING_STALE_SECONDS = 120;

    /** A payment closer than this to expiry is not handed to the client again. */
    public const REUSE_MIN_REMAINING_SECONDS = 120;

    /** Outcome of a payment that is finished or being settled by another process; null = go on. */
    public static function outcomeByState(PaymentRow $row, DateTimeImmutable $now): ?SettleOutcome
    {
        return match ($row->state) {
            PaymentRow::SETTLED => SettleOutcome::Duplicate,
            PaymentRow::MANUAL_REVIEW => SettleOutcome::ManualReview,
            PaymentRow::SETTLING => $row->settlingAt !== null
                && $now->getTimestamp() - $row->settlingAt->getTimestamp() < self::SETTLING_STALE_SECONDS
                    ? SettleOutcome::Retry
                    : null,
            default => null,
        };
    }

    /**
     * Why a completed payment must not be credited automatically, or null when it may.
     *
     * @param array<string,mixed> $remote GET /v1/payments/{id}, status already known to be `completed`
     */
    public static function reviewReason(PaymentRow $row, ?Invoice $invoice, array $remote): ?string
    {
        $remoteAmount = $remote['amount'] ?? null;

        return match (true) {
            ($remote['id'] ?? null) !== $row->paymentId => 'Hex Pay returned a different payment id',
            (string) ($remote['orderId'] ?? '') !== (string) $row->invoiceId => 'orderId of the payment does not match the invoice',
            !Money::isDecimal($remoteAmount)
                || !Money::equals($remoteAmount, $row->payAmount, Money::SCALE)
                || strtoupper((string) ($remote['currency'] ?? '')) !== $row->payCurrency => 'Payment amount or currency differs from the snapshot',
            $invoice === null => 'Invoice was deleted',
            $invoice->currencyCode !== $row->invoiceCurrency => "Invoice currency changed from {$row->invoiceCurrency} to {$invoice->currencyCode}",
            $invoice->paymentMethod !== Settings::GATEWAY => 'Invoice payment method changed to ' . $invoice->paymentMethod,
            !$invoice->isUnpaid() => "Invoice is {$invoice->status}, not Unpaid",
            !Money::isPositive($row->invoiceBalance) => 'Snapshot balance is not positive',
            default => null,
        };
    }

    /** Whether an existing payment can be given to the client again instead of creating a new one. */
    public static function canReuse(
        PaymentRow $row,
        Invoice $invoice,
        PayTarget $target,
        Settings $settings,
        DateTimeImmutable $now,
    ): bool {
        return $row->state === PaymentRow::OPEN
            && in_array($row->remoteStatus, ['created', 'pending'], true)
            && $row->fingerprint === $settings->fingerprint()
            && $row->paymentOption === $settings->paymentMethod
            && $row->invoiceCurrency === $invoice->currencyCode
            && Money::equals($row->invoiceBalance, $invoice->balance)
            && Money::equals($row->payAmount, $target->amount, Money::SCALE)
            && $row->payCurrency === $target->currency
            && $row->expiresAt !== null
            && $row->expiresAt->getTimestamp() - $now->getTimestamp() >= self::REUSE_MIN_REMAINING_SECONDS;
    }
}
