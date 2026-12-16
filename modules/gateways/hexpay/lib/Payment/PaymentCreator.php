<?php

namespace HexPay\Whmcs\Payment;

use HexPay\Whmcs\Api\ApiClient;
use HexPay\Whmcs\Api\ApiException;
use HexPay\Whmcs\Db\Invoice;
use HexPay\Whmcs\Db\InvoiceLock;
use HexPay\Whmcs\Db\InvoiceRepository;
use HexPay\Whmcs\Db\KeyValueStore;
use HexPay\Whmcs\Db\PaymentRepository;
use HexPay\Whmcs\Db\PaymentRow;
use HexPay\Whmcs\Platform\Platform;
use HexPay\Whmcs\Settings;
use HexPay\Whmcs\Support\Clock;
use HexPay\Whmcs\Support\Diagnostics;
use HexPay\Whmcs\Support\Logger;
use HexPay\Whmcs\Support\Money;
use HexPay\Whmcs\Support\Uuid;

/**
 * Creates a Hex Pay payment for an invoice when the client clicks the button, or reuses
 * a live one with the same balance. Serialised per invoice by InvoiceLock.
 */
final class PaymentCreator
{
    public const LOCK_TIMEOUT = 15;

    public function __construct(
        private readonly PaymentRepository $payments,
        private readonly InvoiceRepository $invoices,
        private readonly InvoiceLock $lock,
        private readonly KeyValueStore $kv,
        private readonly CurrencyResolver $currencies,
        private readonly FiatCatalog $catalog,
        private readonly ApiClient $api,
        private readonly Settings $settings,
        private readonly Platform $platform,
        private readonly Logger $logger,
        private readonly Clock $clock,
    ) {
    }

    public function start(int $invoiceId, ?int $clientId): CreateResult
    {
        $invoice = $this->invoices->find($invoiceId);
        if ($invoice === null || $clientId === null || $invoice->clientId !== $clientId) {
            return new CreateResult(CreateOutcome::Forbidden);
        }
        if (!$this->isPayable($invoice)) {
            return new CreateResult(CreateOutcome::NotPayable);
        }
        if (!$this->settings->isUsable()) {
            $this->logger->log('Error', Settings::NOT_CONFIGURED, ['invoice_id' => $invoiceId]);
            return new CreateResult(CreateOutcome::Unavailable);
        }

        $systemUrl = $this->platform->systemUrl();
        if (!str_starts_with($systemUrl, 'https://')) {
            $this->logger->log('Error', 'System URL must start with https:// (' . Settings::GENERAL_SETTINGS_PATH . ')', ['system_url' => $systemUrl]);
            return new CreateResult(CreateOutcome::Unavailable);
        }

        if (!$this->lock->acquire($invoiceId, self::LOCK_TIMEOUT)) {
            $this->logger->log('Error', 'Could not acquire the invoice lock in ' . self::LOCK_TIMEOUT . 's', ['invoice_id' => $invoiceId]);
            return new CreateResult(CreateOutcome::Unavailable);
        }
        try {
            return $this->startLocked($invoiceId, $systemUrl);
        } catch (ApiException $e) {
            if ($e->errorCode === 'unsupported_currency') {
                // Our cached list said Hex Pay accepts it: refetch the list on the next request.
                $this->catalog->forget();
            }
            $this->logger->log('Error', 'Could not create a Hex Pay payment', ['invoice_id' => $invoiceId] + Diagnostics::context($e));
            return new CreateResult(CreateOutcome::Unavailable);
        } catch (\Throwable $e) {
            $this->logger->log('Error', 'Unexpected error while creating a payment', ['invoice_id' => $invoiceId, 'error' => $e->getMessage()]);
            return new CreateResult(CreateOutcome::Unavailable);
        } finally {
            $this->lock->release($invoiceId);
        }
    }

    private function startLocked(int $invoiceId, string $systemUrl): CreateResult
    {
        // Re-read under the lock: the balance may have changed while we waited.
        $invoice = $this->invoices->find($invoiceId);
        if ($invoice === null || !$this->isPayable($invoice)) {
            return new CreateResult(CreateOutcome::NotPayable);
        }

        $target = $this->currencies->resolve($invoice);
        if ($target === null) {
            $this->currencies->reportUnsupported($invoice->currencyCode, $invoiceId);
            return new CreateResult(CreateOutcome::Unavailable);
        }

        foreach ($this->payments->forInvoice($invoiceId, [PaymentRow::OPEN], 10) as $row) {
            if (!PaymentDecision::canReuse($row, $invoice, $target, $this->settings, $this->clock->now())) {
                continue;
            }
            try {
                $status = $this->api->getPaymentStatus($row->paymentId);
            } catch (ApiException $e) {
                if (!$e->isNotFound()) {
                    throw $e;
                }
                // Hex Pay no longer knows it (Demo keeps payments in memory): create a new one below.
                $status = PaymentRow::REMOTE_NOT_FOUND;
                $this->logger->log('Info', 'Hex Pay does not know the previous payment, creating a new one', ['payment_id' => $row->paymentId, 'invoice_id' => $invoiceId]);
            }
            $this->payments->setRemoteStatus($row->paymentId, $status);
            if ($status === 'created' || $status === 'pending') {
                if (!$this->api->environment->isCheckoutUrl($row->checkoutUrl)) {
                    continue;
                }
                return new CreateResult(CreateOutcome::Reused, $row->checkoutUrl, $row->paymentId);
            }
            if ($status === 'completed') {
                return new CreateResult(CreateOutcome::Completed, '', $row->paymentId);
            }
        }

        return $this->create($invoice, $target, $systemUrl);
    }

    private function create(Invoice $invoice, PayTarget $target, string $systemUrl): CreateResult
    {
        $body = [
            'amount' => Money::forApi($target->amount, $target->scale),
            'currency' => $target->currency,
            'orderId' => (string) $invoice->id,
            'description' => 'Invoice #' . $invoice->id,
            'ttl' => $this->settings->ttl,
            // No personal data of the client here or anywhere else in the request.
            'metadata' => [
                'integration' => 'whmcs',
                'install_id' => $this->kv->installId(),
                'plugin_version' => HEXPAY_MODULE_VERSION,
                'whmcs_version' => substr($this->platform->whmcsVersion(), 0, 64),
            ],
            'webhookUrl' => Settings::callbackUrl($systemUrl, 'webhook'),
            'redirectUrl' => Settings::callbackUrl($systemUrl, 'return', $invoice->id),
        ];
        $options = $this->settings->paymentOptions();
        if ($options !== null) {
            $body['paymentOptions'] = $options;
        }

        $idempotencyKey = Uuid::v4();
        $remote = $this->api->createPayment($body, $idempotencyKey);

        $checkoutUrl = $remote['checkoutUrl'] ?? null;
        if (!$this->api->environment->isCheckoutUrl($checkoutUrl)) {
            $this->logger->log('Error', 'Hex Pay returned a checkoutUrl outside the expected domain; not redirecting the client', [
                'payment_id' => $remote['id'],
                'checkout_url' => is_string($checkoutUrl) ? substr($checkoutUrl, 0, 200) : null,
                'expected_hosts' => implode(', ', $this->api->environment->checkoutHosts()),
            ]);
            return new CreateResult(CreateOutcome::Unavailable);
        }
        $remoteAmount = $remote['amount'] ?? null;
        if (!is_string($remoteAmount) || !Money::isDecimal($remoteAmount) || !Money::equals($remoteAmount, $body['amount'], max(2, $target->scale))
            || strtoupper((string) ($remote['currency'] ?? '')) !== $target->currency) {
            $this->logger->log('Error', 'Hex Pay returned a payment with a different amount or currency', ['payment_id' => $remote['id']]);
            return new CreateResult(CreateOutcome::Unavailable);
        }

        $expiresAt = Clock::parseRfc3339($remote['timer']['expiresAt'] ?? null);

        $this->payments->insert([
            'payment_id' => (string) $remote['id'],
            'invoice_id' => $invoice->id,
            'fingerprint' => $this->settings->fingerprint(),
            'remote_status' => (string) $remote['status'],
            'invoice_currency' => $invoice->currencyCode,
            'invoice_balance' => $invoice->balance,
            'pay_amount' => $body['amount'],
            'pay_currency' => $target->currency,
            'payment_option' => $this->settings->paymentMethod,
            'checkout_url' => (string) $checkoutUrl,
            'expires_at' => $expiresAt ? Clock::toSql($expiresAt) : null,
            'idempotency_key' => $idempotencyKey,
        ]);

        $this->logger->log('Info', 'Payment created', [
            'payment_id' => $remote['id'],
            'invoice_id' => $invoice->id,
            'snapshot' => $invoice->balance . ' ' . $invoice->currencyCode . ' / ' . $body['amount'] . ' ' . $target->currency,
        ]);

        return new CreateResult(CreateOutcome::Created, (string) $checkoutUrl, (string) $remote['id']);
    }

    private function isPayable(Invoice $invoice): bool
    {
        return $invoice->isUnpaid()
            && $invoice->paymentMethod === Settings::GATEWAY
            && Money::isPositive($invoice->balance);
    }
}
