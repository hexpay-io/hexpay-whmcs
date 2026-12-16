<?php

namespace HexPay\Whmcs\Payment;

use HexPay\Whmcs\Api\ApiClient;
use HexPay\Whmcs\Api\ApiException;
use HexPay\Whmcs\Db\InvoiceRepository;
use HexPay\Whmcs\Db\PaymentRepository;
use HexPay\Whmcs\Db\PaymentRow;
use HexPay\Whmcs\Platform\Platform;
use HexPay\Whmcs\Settings;
use HexPay\Whmcs\Support\Clock;
use HexPay\Whmcs\Support\Diagnostics;
use HexPay\Whmcs\Support\Logger;
use HexPay\Whmcs\Support\Money;

/**
 * Credits an invoice for a completed Hex Pay payment. The only way to do it, shared
 * by the webhook and the client return:
 *  1. GET /v1/payments/{id} confirms `completed` and gives the tx hashes.
 *  2. Short DB transaction: lock the invoice row, then the payment row; decide; move the
 *     payment to `settling` or `manual_review`.
 *  3. Duplicate check, addInvoicePayment() with the snapshot balance, then `settled`.
 * No HTTP and no addInvoicePayment() under a lock.
 */
final class Settlement
{
    public function __construct(
        private readonly PaymentRepository $payments,
        private readonly InvoiceRepository $invoices,
        private readonly ApiClient $api,
        private readonly Settings $settings,
        private readonly Platform $platform,
        private readonly Logger $logger,
        private readonly Clock $clock,
    ) {
    }

    /** @param string $source "webhook" | "return" (for the Gateway Log) */
    public function settle(string $paymentId, string $source): SettleOutcome
    {
        try {
            $row = $this->payments->find($paymentId);
        } catch (\Throwable $e) {
            return $this->retry('Database error while loading the payment', $paymentId, $e);
        }
        if ($row === null) {
            return SettleOutcome::Retry;
        }
        $outcome = PaymentDecision::outcomeByState($row, $this->clock->now());
        if ($outcome !== null) {
            return $outcome;
        }
        if ($row->fingerprint !== $this->settings->fingerprint()) {
            // Cannot even ask the API: the current token belongs to another store or environment.
            return $this->manualReview($row, 'Hex Pay store or environment changed since the payment was created', [], $source);
        }

        try {
            $remote = $this->api->getPayment($paymentId);
        } catch (ApiException $e) {
            $this->logger->log('Error', 'Could not load the payment from Hex Pay', ['payment_id' => $paymentId, 'source' => $source] + Diagnostics::context($e));
            return $e->isNotFound()
                ? $this->manualReview($row, 'Hex Pay does not know this payment', [], $source)
                : SettleOutcome::Retry;
        }
        if ($remote['status'] !== 'completed') {
            $this->logger->log('Info', 'Payment is not completed at Hex Pay yet', ['payment_id' => $paymentId, 'status' => $remote['status'], 'source' => $source]);
            return SettleOutcome::Retry;
        }

        $hashes = self::transactionHashes($remote);
        try {
            [$outcome, $reviewReason] = $this->payments->transaction(fn () => $this->claim($row, $remote, $hashes));
        } catch (\Throwable $e) {
            return $this->retry('Database error while settling', $paymentId, $e);
        }
        if ($reviewReason !== null) {
            $this->notifyManualReview($row, $reviewReason, $hashes, $source);
        }
        return $outcome ?? $this->credit($row, $hashes, $source);
    }

    /**
     * Runs in the transaction. Outcome null means the payment is now `settling` and must be credited.
     *
     * @param array<string,mixed> $remote
     * @param list<string> $hashes
     * @return array{0: ?SettleOutcome, 1: ?string} outcome, and the reason of a new manual review
     */
    private function claim(PaymentRow $row, array $remote, array $hashes): array
    {
        // Lock order: invoice row first, then payment row.
        $invoice = $this->invoices->find($row->invoiceId, true);
        $row = $this->payments->find($row->paymentId, true);
        $outcome = $row === null ? SettleOutcome::Retry : PaymentDecision::outcomeByState($row, $this->clock->now());
        if ($outcome !== null) {
            return [$outcome, null];
        }

        $reason = PaymentDecision::reviewReason($row, $invoice, $remote);
        if ($reason !== null) {
            $this->payments->moveToManualReview($row->paymentId, $reason, $hashes);
            return [SettleOutcome::ManualReview, $reason];
        }
        $this->payments->update($row->paymentId, [
            'state' => PaymentRow::SETTLING,
            'settling_at' => $this->clock->sqlNow(),
            'remote_status' => 'completed',
            'tx_hashes' => $hashes ? json_encode($hashes) : null,
        ]);
        return [null, null];
    }

    /** @param list<string> $hashes */
    private function credit(PaymentRow $row, array $hashes, string $source): SettleOutcome
    {
        $paymentId = $row->paymentId;
        try {
            // On any failure the row stays `settling` and is retried later.
            if ($this->invoices->transactionExists($paymentId)) {
                $this->markSettled($paymentId);
                $this->logger->log('Info', 'WHMCS already has a transaction with this payment id, nothing to credit', ['payment_id' => $paymentId, 'invoice_id' => $row->invoiceId]);
                return SettleOutcome::Duplicate;
            }
            $this->platform->addInvoicePayment($row->invoiceId, $paymentId, Money::round($row->invoiceBalance));
            $credited = $this->invoices->transactionExists($paymentId);
        } catch (\Throwable $e) {
            return $this->retry('Could not credit the invoice', $paymentId, $e);
        }
        if (!$credited) {
            return $this->manualReview($row, 'WHMCS did not record the payment (addInvoicePayment)', $hashes, $source);
        }

        $this->markSettled($paymentId);
        $this->addNote($row, $hashes, 'Paid via Hex Pay');
        $this->logger->log('Success', 'Invoice credited', [
            'payment_id' => $paymentId,
            'invoice_id' => $row->invoiceId,
            'amount' => $row->invoiceBalance . ' ' . $row->invoiceCurrency,
            'paid' => $row->payAmount . ' ' . $row->payCurrency,
            'tx' => implode(', ', $hashes),
            'source' => $source,
        ]);
        return SettleOutcome::Settled;
    }

    private function markSettled(string $paymentId): void
    {
        try {
            $this->payments->update($paymentId, ['state' => PaymentRow::SETTLED, 'settled_at' => $this->clock->sqlNow()]);
        } catch (\Throwable $e) {
            // The WHMCS transaction exists, so the next attempt resolves this as a duplicate.
            $this->logger->log('Error', 'Could not mark payment settled', ['payment_id' => $paymentId, 'error' => $e->getMessage()]);
        }
    }

    /** @param list<string> $hashes */
    private function manualReview(PaymentRow $row, string $reason, array $hashes, string $source): SettleOutcome
    {
        try {
            $moved = $this->payments->moveToManualReview($row->paymentId, $reason, $hashes);
            $current = $moved ? null : $this->payments->find($row->paymentId);
        } catch (\Throwable $e) {
            return $this->retry('Could not mark payment for manual review', $row->paymentId, $e);
        }
        if ($moved) {
            $this->notifyManualReview($row, $reason, $hashes, $source);
        }
        // Not moved: another process finished this payment meanwhile and notified the admin if needed.
        return $current?->state === PaymentRow::SETTLED ? SettleOutcome::Duplicate : SettleOutcome::ManualReview;
    }

    /**
     * Every manual review reaches the admin three ways: Gateway Log, admin email,
     * and a note on the invoice with the transaction hash.
     *
     * @param list<string> $hashes
     */
    private function notifyManualReview(PaymentRow $row, string $reason, array $hashes, string $source): void
    {
        $links = implode(', ', array_map($row->environment()->explorerUrl(...), $hashes));

        $this->logger->log('Manual Review', 'Payment completed at Hex Pay but the invoice was not credited: ' . $reason, [
            'payment_id' => $row->paymentId,
            'invoice_id' => $row->invoiceId,
            'snapshot' => "{$row->invoiceBalance} {$row->invoiceCurrency} / {$row->payAmount} {$row->payCurrency}",
            'tx' => $links,
            'source' => $source,
        ]);

        $message = "A Hex Pay payment completed, but invoice #{$row->invoiceId} was not credited automatically.\n\n"
            . "Reason: {$reason}\n"
            . "Hex Pay payment id: {$row->paymentId}\n"
            . "Amount paid: {$row->payAmount} {$row->payCurrency} (invoice balance at payment creation: {$row->invoiceBalance} {$row->invoiceCurrency})\n"
            . ($links !== '' ? "Transaction: {$links}\n" : '')
            . "\nIf the money belongs to this invoice, use Add Payment on it with the Hex Pay payment id as Transaction ID. "
            . 'Otherwise refund the client from your wallet: the transaction shows the sender address.';
        try {
            $this->platform->sendAdminEmail('Hex Pay: payment needs manual review (invoice #' . $row->invoiceId . ')', $message);
        } catch (\Throwable $e) {
            $this->logger->log('Error', 'Could not send the manual review email', ['error' => $e->getMessage()]);
        }

        $this->addNote($row, $hashes, 'Hex Pay payment received, pending manual review');
    }

    /** @param list<string> $hashes */
    private function addNote(PaymentRow $row, array $hashes, string $title): void
    {
        $line = "{$title}: {$row->payAmount} {$row->payCurrency}, payment {$row->paymentId}";
        foreach ($hashes as $hash) {
            $line .= ', tx ' . $row->environment()->explorerUrl($hash);
        }
        try {
            $this->invoices->appendNote($row->invoiceId, $line);
        } catch (\Throwable $e) {
            $this->logger->log('Error', 'Could not add invoice note', ['invoice_id' => $row->invoiceId, 'error' => $e->getMessage()]);
        }
    }

    private function retry(string $message, string $paymentId, \Throwable $e): SettleOutcome
    {
        $this->logger->log('Error', $message, ['payment_id' => $paymentId, 'error' => $e->getMessage()]);
        return SettleOutcome::Retry;
    }

    /** @return list<string> */
    private static function transactionHashes(array $remote): array
    {
        $hashes = array_filter(
            (array) ($remote['paymentDetails']['transactionSignatures'] ?? []),
            static fn ($hash) => is_string($hash) && preg_match('/^[A-Za-z0-9+\/=_-]{8,128}$/', $hash),
        );
        return array_slice(array_values($hashes), 0, 10);
    }
}
