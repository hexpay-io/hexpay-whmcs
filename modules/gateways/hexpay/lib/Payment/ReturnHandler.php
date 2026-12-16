<?php

namespace HexPay\Whmcs\Payment;

use HexPay\Whmcs\Api\ApiClient;
use HexPay\Whmcs\Api\ApiException;
use HexPay\Whmcs\Db\InvoiceRepository;
use HexPay\Whmcs\Db\PaymentRepository;
use HexPay\Whmcs\Db\PaymentRow;
use HexPay\Whmcs\Settings;
use HexPay\Whmcs\Support\Clock;
use HexPay\Whmcs\Support\Diagnostics;
use HexPay\Whmcs\Support\Logger;

/**
 * Client came back from the Hex Pay checkout (redirectUrl). Reaching this URL proves
 * nothing: we ask the API for the status of the invoice's open payments and settle the
 * completed ones. This closes the invoice when the webhook did not arrive.
 *
 * The URL is public and the client may have logged out, so payments are checked for
 * anyone, but the outcome is reported only to the client who owns the invoice.
 */
final class ReturnHandler
{
    public const RESULT_PAID = 'paid';
    public const RESULT_PENDING = 'pending';
    public const RESULT_NONE = 'none';

    /** Do not poll the same payment more often than this (the URL is public). */
    public const POLL_INTERVAL_SECONDS = 5;

    public function __construct(
        private readonly PaymentRepository $payments,
        private readonly InvoiceRepository $invoices,
        private readonly ApiClient $api,
        private readonly Settings $settings,
        private readonly Settlement $settlement,
        private readonly Logger $logger,
        private readonly Clock $clock,
    ) {
    }

    public function handle(int $invoiceId, ?int $clientId): string
    {
        $waiting = false;
        foreach ($this->payments->forInvoice($invoiceId, [PaymentRow::OPEN, PaymentRow::SETTLING], 3) as $row) {
            if ($row->fingerprint !== $this->settings->fingerprint() || $row->remoteStatus === PaymentRow::REMOTE_NOT_FOUND) {
                continue; // another store or environment, or a payment Hex Pay no longer knows: nothing to ask
            }
            $status = $this->currentStatus($row);
            if ($status === 'completed') {
                $waiting = $this->settlement->settle($row->paymentId, 'return') === SettleOutcome::Retry || $waiting;
            } elseif ($status === 'created' || $status === 'pending') {
                $waiting = true;
            }
        }

        $invoice = $this->invoices->find($invoiceId);
        if ($invoice === null || $clientId === null || $invoice->clientId !== $clientId) {
            return self::RESULT_NONE;
        }
        if ($invoice->status === 'Paid') {
            return self::RESULT_PAID;
        }
        return $waiting ? self::RESULT_PENDING : self::RESULT_NONE;
    }

    /** Expired payments are polled too: a late transfer turns them `completed`. */
    private function currentStatus(PaymentRow $row): string
    {
        if ($row->lastPolledAt !== null
            && $this->clock->now()->getTimestamp() - $row->lastPolledAt->getTimestamp() < self::POLL_INTERVAL_SECONDS) {
            return $row->remoteStatus;
        }
        try {
            $status = $this->api->getPaymentStatus($row->paymentId);
        } catch (ApiException $e) {
            $this->logger->log('Error', 'Return: could not check payment status', ['payment_id' => $row->paymentId] + Diagnostics::context($e));
            if (!$e->isNotFound()) {
                return $row->remoteStatus;
            }
            $status = PaymentRow::REMOTE_NOT_FOUND;
        }
        $this->payments->setRemoteStatus($row->paymentId, $status);
        return $status;
    }
}
