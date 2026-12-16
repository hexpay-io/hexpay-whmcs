<?php

namespace HexPay\Whmcs\Tests\Integration;

use HexPay\Whmcs\Db\PaymentRow;
use HexPay\Whmcs\Payment\SettleOutcome;
use HexPay\Whmcs\Tests\Support\TestCase;

final class SettlementTest extends TestCase
{
    public function testLateCompletedOnExpiredPaymentPaysUnpaidInvoice(): void
    {
        $invoiceId = $this->createInvoice('40.00');
        $payment = $this->startPayment($invoiceId);
        $this->hexpay->setStatus($payment->paymentId, 'expired');
        $this->module()->returnHandler()->handle($invoiceId, 1); // we saw it expire

        $this->hexpay->complete($payment->paymentId); // money arrived late
        $this->assertSame(200, $this->deliverWebhook($payment->paymentId)->status);

        $this->assertSame('Paid', $this->invoice($invoiceId)->status);
        $this->assertCount(1, $this->hexpayTransactions($invoiceId));
    }

    public function testCreditsSnapshotBalanceEvenIfBalanceChangedSince(): void
    {
        $invoiceId = $this->createInvoice('100.00');
        $payment = $this->startPayment($invoiceId);
        $this->addOtherPayment($invoiceId, '30.00'); // client also paid 30 by bank meanwhile
        $this->hexpay->complete($payment->paymentId);

        $this->deliverWebhook($payment->paymentId);

        $tx = $this->hexpayTransactions($invoiceId);
        $this->assertCount(1, $tx);
        $this->assertSame(0, bccomp((string) $tx[0]->amountin, '100.00', 2), 'snapshot amount, overpayment is handled by WHMCS');
    }

    /** @dataProvider closedInvoiceStatuses */
    public function testCompletedOnClosedInvoiceGoesToManualReview(string $status): void
    {
        $invoiceId = $this->createInvoice('20.00');
        $payment = $this->startPayment($invoiceId);
        $this->db->table('tblinvoices')->where('id', $invoiceId)->update(['status' => $status]);
        $this->hexpay->complete($payment->paymentId, 'deadbeefcafebabe0001');

        $response = $this->deliverWebhook($payment->paymentId);

        $this->assertSame(200, $response->status, 'final outcome, no redelivery');
        $this->assertSame($status, $this->invoice($invoiceId)->status, 'never rolled back or changed');
        $this->assertCount(0, $this->hexpayTransactions($invoiceId));
        $this->assertManualReviewNotified($payment->paymentId, $invoiceId, 'deadbeefcafebabe0001');
    }

    public static function closedInvoiceStatuses(): array
    {
        return [['Paid'], ['Cancelled'], ['Collections'], ['Refunded']];
    }

    public function testCompletedOnDeletedInvoiceGoesToManualReview(): void
    {
        $invoiceId = $this->createInvoice('20.00');
        $payment = $this->startPayment($invoiceId);
        $this->db->table('tblinvoices')->where('id', $invoiceId)->delete();
        $this->hexpay->complete($payment->paymentId, 'deadbeefcafebabe0002');

        $this->assertSame(200, $this->deliverWebhook($payment->paymentId)->status);
        $this->assertSame(PaymentRow::MANUAL_REVIEW, $this->paymentRow($payment->paymentId)->state);
        $this->assertCount(1, $this->platform->emails);
        $this->assertStringContainsString('deleted', $this->platform->emails[0]['message']);
    }

    public function testInvoiceCurrencyChangeGoesToManualReview(): void
    {
        $invoiceId = $this->createInvoice('20.00');
        $payment = $this->startPayment($invoiceId);
        $this->setClientCurrency(1, 2); // USD -> EUR
        $this->hexpay->complete($payment->paymentId);

        $this->deliverWebhook($payment->paymentId);

        $this->assertSame('Unpaid', $this->invoice($invoiceId)->status);
        $this->assertSame(PaymentRow::MANUAL_REVIEW, $this->paymentRow($payment->paymentId)->state);
    }

    public function testStoreChangeGoesToManualReview(): void
    {
        $invoiceId = $this->createInvoice('20.00');
        $payment = $this->startPayment($invoiceId);
        $this->hexpay->complete($payment->paymentId);

        // Admin pasted a token of another store.
        $module = $this->module(['apiToken' => self::makeToken('11111111-2222-4333-8444-555555555555', time() + 86400 * 200)]);
        $result = $module->settlement()->settle($payment->paymentId, 'webhook');

        $this->assertSame(SettleOutcome::ManualReview, $result);
        $this->assertSame('Unpaid', $this->invoice($invoiceId)->status);
        $this->assertCount(1, $this->platform->emails);
    }

    public function testManualReviewIsNotifiedOnlyOnce(): void
    {
        $invoiceId = $this->createInvoice('20.00');
        $payment = $this->startPayment($invoiceId);
        $this->db->table('tblinvoices')->where('id', $invoiceId)->update(['status' => 'Cancelled']);
        $this->hexpay->complete($payment->paymentId);

        $this->deliverWebhook($payment->paymentId);
        $this->deliverWebhook($payment->paymentId);

        $this->assertCount(1, $this->platform->emails);
    }

    public function testSecondCompletedPaymentForPaidInvoiceGoesToManualReview(): void
    {
        $invoiceId = $this->createInvoice('20.00');
        $first = $this->startPayment($invoiceId);
        $this->hexpay->setStatus($first->paymentId, 'expired');
        $this->module()->returnHandler()->handle($invoiceId, 1);
        $second = $this->startPayment($invoiceId);
        $this->assertNotSame($first->paymentId, $second->paymentId);

        $this->hexpay->complete($second->paymentId);
        $this->deliverWebhook($second->paymentId);
        $this->hexpay->complete($first->paymentId); // late payment of the old one

        $this->deliverWebhook($first->paymentId);

        $this->assertCount(1, $this->hexpayTransactions($invoiceId));
        $this->assertSame(PaymentRow::MANUAL_REVIEW, $this->paymentRow($first->paymentId)->state);
    }

    public function testAmountAlwaysExplicitInAddInvoicePayment(): void
    {
        $invoiceId = $this->createInvoice('12.34');
        $payment = $this->startPayment($invoiceId);
        $this->hexpay->complete($payment->paymentId);
        $this->deliverWebhook($payment->paymentId);

        $this->assertSame('12.34', $this->platform->payments[0]['amount']);
    }

    private function assertManualReviewNotified(string $paymentId, int $invoiceId, string $txHash): void
    {
        $this->assertSame(PaymentRow::MANUAL_REVIEW, $this->paymentRow($paymentId)->state);
        $this->assertCount(1, $this->platform->emails, 'admin email');
        $this->assertStringContainsString($paymentId, $this->platform->emails[0]['message']);
        $this->assertStringContainsString($txHash, $this->platform->emails[0]['message']);
        $this->assertNotEmpty($this->platform->logsWithStatus('Manual Review'), 'gateway log entry');
        $this->assertStringContainsString($txHash, (string) $this->invoice($invoiceId)->notes, 'invoice note');
    }

    public function testTransactionRecordedUnderAnotherGatewayIsADuplicate(): void
    {
        $invoiceId = $this->createInvoice('100.00');
        $payment = $this->startPayment($invoiceId);
        // Admin recorded a partial payment with the same Transaction ID under another gateway.
        $this->addOtherPayment($invoiceId, '40.00');
        $this->db->table('tblaccounts')->where('invoiceid', $invoiceId)->update(['transid' => $payment->paymentId]);
        $this->hexpay->complete($payment->paymentId);

        $response = $this->deliverWebhook($payment->paymentId);

        $this->assertSame(200, $response->status);
        $this->assertSame(PaymentRow::SETTLED, $this->paymentRow($payment->paymentId)->state);
        $this->assertCount(0, $this->platform->payments, 'not credited twice');
    }

    public function testManualReviewNeverOverwritesAFinishedPayment(): void
    {
        $payment = $this->startPayment($this->createInvoice('20.00'));
        $payments = $this->module()->payments;

        $this->assertTrue($payments->moveToManualReview($payment->paymentId, 'first', []));
        $this->assertFalse($payments->moveToManualReview($payment->paymentId, 'second', []), 'only one process notifies');

        $payments->update($payment->paymentId, ['state' => PaymentRow::SETTLED]);
        $this->assertFalse($payments->moveToManualReview($payment->paymentId, 'late', []));
        $this->assertSame(PaymentRow::SETTLED, $this->paymentRow($payment->paymentId)->state);
    }

    public function testDifferenceInTheThirdDecimalGoesToManualReview(): void
    {
        $this->hexpay->fiats[] = ['symbol' => 'KWD', 'name' => 'Kuwaiti Dinar', 'sign' => 'KD', 'minorUnit' => 3];
        $this->db->table('tblcurrencies')->insert(['id' => 5, 'code' => 'KWD', 'rate' => '0.30740', 'default' => 0]);
        $this->setClientCurrency(1, 3); // 360 RUB = 4 USD = 1.2296 KWD
        $invoiceId = $this->createInvoice('360.00');
        $payment = $this->startPayment($invoiceId, $this->module(['convertto' => '5']));
        $this->assertSame('1.230', $this->paymentRow($payment->paymentId)->pay_amount);
        $this->hexpay->complete($payment->paymentId);
        $this->hexpay->payments[$payment->paymentId]['amount'] = '1.239';

        $this->deliverWebhook($payment->paymentId);

        $this->assertSame(PaymentRow::MANUAL_REVIEW, $this->paymentRow($payment->paymentId)->state);
        $this->assertSame('Unpaid', $this->invoice($invoiceId)->status);
    }
}
