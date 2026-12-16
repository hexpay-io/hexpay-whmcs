<?php

namespace HexPay\Whmcs\Tests\Integration;

use HexPay\Whmcs\Db\PaymentRow;
use HexPay\Whmcs\Db\Schema;
use HexPay\Whmcs\Tests\Support\TestCase;

final class WebhookTest extends TestCase
{
    public function testCompletedWebhookPaysInvoiceWithSnapshotAmountAndNotesTxHash(): void
    {
        $invoiceId = $this->createInvoice('100.00');
        $payment = $this->startPayment($invoiceId);
        $this->hexpay->complete($payment->paymentId, 'tx-hash-0123456789abcdef');

        $response = $this->deliverWebhook($payment->paymentId);

        $this->assertSame(200, $response->status);
        $this->assertSame('no-store', $response->headers['Cache-Control']);
        $this->assertNotEmpty($response->headers['X-Hexpay-Trace-Id']);
        $this->assertSame('Paid', $this->invoice($invoiceId)->status);

        $tx = $this->hexpayTransactions($invoiceId);
        $this->assertCount(1, $tx);
        $this->assertSame($payment->paymentId, $tx[0]->transid);
        $this->assertSame(0, bccomp((string) $tx[0]->amountin, '100.00', 2));

        $notes = (string) $this->invoice($invoiceId)->notes;
        $this->assertStringContainsString('https://tonviewer.com/transaction/tx-hash-0123456789abcdef', $notes);
        $this->assertSame(PaymentRow::SETTLED, $this->paymentRow($payment->paymentId)->state);

        // The trace id of the response is in the Gateway Log.
        $this->assertStringContainsString($response->headers['X-Hexpay-Trace-Id'], $this->platform->logText());
    }

    public function testRepeatedDeliveryDoesNotCreateSecondTransaction(): void
    {
        $invoiceId = $this->createInvoice('50.00');
        $payment = $this->startPayment($invoiceId);
        $this->hexpay->complete($payment->paymentId);

        $this->assertSame(200, $this->deliverWebhook($payment->paymentId)->status);
        $second = $this->deliverWebhook($payment->paymentId);
        $third = $this->deliverWebhook($payment->paymentId);

        $this->assertSame(200, $second->status);
        $this->assertSame(200, $third->status);
        $this->assertCount(1, $this->hexpayTransactions($invoiceId));
        $this->assertCount(1, $this->platform->payments);
    }

    public function testWebhookRaceWithClientReturnCreditsOnce(): void
    {
        $invoiceId = $this->createInvoice('75.00');
        $payment = $this->startPayment($invoiceId);
        $this->hexpay->complete($payment->paymentId);

        // Client returns first, then the webhook, then the client refreshes.
        $this->assertSame('paid', $this->module()->returnHandler()->handle($invoiceId, 1));
        $this->assertSame(200, $this->deliverWebhook($payment->paymentId)->status);
        $this->clock->freeze($this->clock->now()->modify('+10 seconds'));
        $this->module()->returnHandler()->handle($invoiceId, 1);

        $this->assertCount(1, $this->hexpayTransactions($invoiceId));
    }

    public function testConcurrentSettlementInProgressAsksForRetry(): void
    {
        $invoiceId = $this->createInvoice('75.00');
        $payment = $this->startPayment($invoiceId);
        $this->hexpay->complete($payment->paymentId);

        // Another process moved the payment to `settling` a moment ago and has not finished.
        $this->db->table(Schema::PAYMENTS)->where('payment_id', $payment->paymentId)
            ->update(['state' => PaymentRow::SETTLING, 'settling_at' => $this->clock->sqlNow()]);

        $this->assertSame(503, $this->deliverWebhook($payment->paymentId)->status);
        $this->assertCount(0, $this->hexpayTransactions($invoiceId));

        // That process crashed: after the stale timeout the retry completes the job exactly once.
        $this->clock->freeze($this->clock->now()->modify('+130 seconds'));
        $this->assertSame(200, $this->deliverWebhook($payment->paymentId, gmdate('Y-m-d\TH:i:s\Z', $this->clock->now()->getTimestamp()))->status);
        $this->assertCount(1, $this->hexpayTransactions($invoiceId));
    }

    public function testInvalidSignatureIsRejected(): void
    {
        $invoiceId = $this->createInvoice();
        $payment = $this->startPayment($invoiceId);
        $this->hexpay->complete($payment->paymentId);
        [$body, $headers] = $this->hexpay->webhook($payment->paymentId, gmdate('Y-m-d\TH:i:s\Z'));
        $headers['x-signature'] = base64_encode(str_repeat("\0", 64));

        $response = $this->module()->webhookHandler()->handle('POST', $body, $headers);

        $this->assertSame(401, $response->status);
        $this->assertSame('Unpaid', $this->invoice($invoiceId)->status);
        $this->assertCount(0, $this->hexpayTransactions($invoiceId));
    }

    public function testTamperedBodyIsRejected(): void
    {
        $invoiceId = $this->createInvoice();
        $payment = $this->startPayment($invoiceId);
        $this->hexpay->complete($payment->paymentId);
        [$body, $headers] = $this->hexpay->webhook($payment->paymentId, gmdate('Y-m-d\TH:i:s\Z'));
        // Same JSON semantics, different bytes: a re-encoded body must not verify either.
        $tampered = json_encode(json_decode($body, true), JSON_PRETTY_PRINT);

        $this->assertSame(401, $this->module()->webhookHandler()->handle('POST', $tampered, $headers)->status);
        $this->assertSame('Unpaid', $this->invoice($invoiceId)->status);
    }

    public function testStaleOrFutureSignAtIsRejected(): void
    {
        $invoiceId = $this->createInvoice();
        $payment = $this->startPayment($invoiceId);
        $this->hexpay->complete($payment->paymentId);
        $now = $this->clock->now()->getTimestamp();

        $this->assertSame(401, $this->deliverWebhook($payment->paymentId, gmdate('Y-m-d\TH:i:s\Z', $now - 301))->status);
        $this->assertSame(401, $this->deliverWebhook($payment->paymentId, gmdate('Y-m-d\TH:i:s\Z', $now + 301))->status);
        $this->assertSame('Unpaid', $this->invoice($invoiceId)->status);

        $this->assertSame(200, $this->deliverWebhook($payment->paymentId, gmdate('Y-m-d\TH:i:s\Z', $now - 299))->status);
        $this->assertSame('Paid', $this->invoice($invoiceId)->status);
    }

    public function testUnknownKidIsRejectedAfterOneJwksRefresh(): void
    {
        $invoiceId = $this->createInvoice();
        $payment = $this->startPayment($invoiceId);
        $this->hexpay->complete($payment->paymentId);
        $this->hexpay->addKey('rogue', str_repeat("\x09", 32), publish: false);

        $this->assertSame(200, $this->deliverWebhook($this->otherPayment(), null)->status); // warms the JWKS cache
        $fetches = $this->hexpay->count('GET', '#/v1/webhook/keys#');

        $this->clock->freeze($this->clock->now()->modify('+61 seconds'));
        $signAt = gmdate('Y-m-d\TH:i:s\Z', $this->clock->now()->getTimestamp());
        $this->assertSame(401, $this->deliverWebhook($payment->paymentId, $signAt, 'rogue')->status);
        $this->assertSame($fetches + 1, $this->hexpay->count('GET', '#/v1/webhook/keys#'), 'unknown kid triggers one refresh');

        // Within a minute another unknown kid does not hit the JWKS endpoint again.
        $this->assertSame(401, $this->deliverWebhook($payment->paymentId, $signAt, 'rogue')->status);
        $this->assertSame($fetches + 1, $this->hexpay->count('GET', '#/v1/webhook/keys#'));
        $this->assertSame('Unpaid', $this->invoice($invoiceId)->status);
    }

    public function testRotatedKeyIsPickedUpByRefresh(): void
    {
        $invoiceId = $this->createInvoice();
        $payment = $this->startPayment($invoiceId);
        $this->hexpay->complete($payment->paymentId);

        $this->assertSame(200, $this->deliverWebhook($this->otherPayment())->status); // cache holds key-1 only
        $this->hexpay->addKey('key-2', str_repeat("\x02", 32));

        $this->clock->freeze($this->clock->now()->modify('+61 seconds'));
        $signAt = gmdate('Y-m-d\TH:i:s\Z', $this->clock->now()->getTimestamp());
        $this->assertSame(200, $this->deliverWebhook($payment->paymentId, $signAt, 'key-2')->status);
        $this->assertSame('Paid', $this->invoice($invoiceId)->status);
    }

    public function testJwksCachedBetweenWebhooks(): void
    {
        $this->deliverWebhook($this->otherPayment());
        $this->deliverWebhook($this->otherPayment());
        $this->deliverWebhook($this->otherPayment());
        $this->assertSame(1, $this->hexpay->count('GET', '#/v1/webhook/keys#'));
    }

    public function testJwksUnavailableReturns500(): void
    {
        $invoiceId = $this->createInvoice();
        $payment = $this->startPayment($invoiceId);
        $this->hexpay->complete($payment->paymentId);
        $this->hexpay->fail('#/v1/webhook/keys#', 'network');

        $this->assertSame(500, $this->deliverWebhook($payment->paymentId)->status);
        $this->assertSame('Unpaid', $this->invoice($invoiceId)->status);
    }

    public function testOurWebhookBeforeRowIsStoredAsksForRetry(): void
    {
        $module = $this->module();
        $id = $this->createRemoteOnly(['integration' => 'whmcs', 'install_id' => $module->kv->installId()]);

        $this->assertSame(503, $this->deliverWebhook($id, null, 'key-1', $module)->status);
    }

    public function testForeignWebhookIsAcknowledgedAndIgnored(): void
    {
        $id = $this->createRemoteOnly(['integration' => 'whmcs', 'install_id' => 'another-install']);
        $this->assertSame(200, $this->deliverWebhook($id)->status);

        $id = $this->createRemoteOnly(null);
        $this->assertSame(200, $this->deliverWebhook($id)->status);
    }

    public function testApiOutageDuringSettlementAsksForRetry(): void
    {
        $invoiceId = $this->createInvoice();
        $payment = $this->startPayment($invoiceId);
        $this->hexpay->complete($payment->paymentId);
        $this->hexpay->fail('#^/v1/payments/[0-9a-f-]+$#', 502);

        $this->assertSame(503, $this->deliverWebhook($payment->paymentId)->status);
        $this->assertSame('Unpaid', $this->invoice($invoiceId)->status);

        $this->assertSame(200, $this->deliverWebhook($payment->paymentId)->status);
        $this->assertSame('Paid', $this->invoice($invoiceId)->status);
    }

    public function testDuplicateCheckFailureDoesNotCredit(): void
    {
        $invoiceId = $this->createInvoice();
        $payment = $this->startPayment($invoiceId);
        $this->hexpay->complete($payment->paymentId);
        $this->platform->failAddPayment = new \RuntimeException('WHMCS database gone');

        $this->assertSame(503, $this->deliverWebhook($payment->paymentId)->status);
        $this->assertSame('Unpaid', $this->invoice($invoiceId)->status);
        $this->assertCount(0, $this->hexpayTransactions($invoiceId));
    }

    public function testRejectsOversizedBodyAndNonPost(): void
    {
        $handler = $this->module()->webhookHandler();
        $this->assertSame(413, $handler->handle('POST', str_repeat('x', 65537), ['x-signature' => 'a', 'x-signature-kid' => 'b'])->status);
        $this->assertSame(405, $handler->handle('GET', '', [])->status);
        $this->assertSame(400, $handler->handle('POST', '{}', [])->status);
    }

    private function otherPayment(): string
    {
        return $this->createRemoteOnly(null);
    }

    /** A completed payment that exists at Hex Pay but not in our table. */
    private function createRemoteOnly(?array $metadata): string
    {
        $id = \HexPay\Whmcs\Support\Uuid::v4();
        $this->hexpay->payments[$id] = [
            'id' => $id, 'status' => 'completed', 'orderId' => '999', 'amount' => '1.00', 'currency' => 'USD',
            'checkoutUrl' => 'https://payment.hexpay.io/' . $id, 'metadata' => $metadata,
            'timer' => ['createdAt' => gmdate('Y-m-d\TH:i:s\Z'), 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600)],
        ];
        return $id;
    }
}
