<?php

namespace HexPay\Whmcs\Tests\Integration;

use HexPay\Whmcs\Payment\ReturnHandler;
use HexPay\Whmcs\Tests\Support\TestCase;

final class ReturnTest extends TestCase
{
    public function testReturnAloneDoesNotMarkInvoicePaid(): void
    {
        $invoiceId = $this->createInvoice('10.00');
        $this->startPayment($invoiceId);

        $this->assertSame(ReturnHandler::RESULT_PENDING, $this->module()->returnHandler()->handle($invoiceId, 1));
        $this->assertSame('Unpaid', $this->invoice($invoiceId)->status);
        $this->assertCount(0, $this->hexpayTransactions($invoiceId));
    }

    public function testReturnClosesInvoiceWhenWebhookNeverArrived(): void
    {
        $invoiceId = $this->createInvoice('10.00');
        $payment = $this->startPayment($invoiceId);
        $this->hexpay->complete($payment->paymentId);

        $this->assertSame(ReturnHandler::RESULT_PAID, $this->module()->returnHandler()->handle($invoiceId, 1));
        $this->assertSame('Paid', $this->invoice($invoiceId)->status);
        $this->assertCount(1, $this->hexpayTransactions($invoiceId));
    }

    public function testReturnForUnknownInvoiceDoesNothing(): void
    {
        $this->assertSame(ReturnHandler::RESULT_NONE, $this->module()->returnHandler()->handle(424242, 1));
        $this->assertSame([], $this->hexpay->requests);
    }

    public function testReturnPollingIsThrottled(): void
    {
        $invoiceId = $this->createInvoice('10.00');
        $this->startPayment($invoiceId);
        $module = $this->module();

        $module->returnHandler()->handle($invoiceId, 1);
        $module->returnHandler()->handle($invoiceId, 1);
        $module->returnHandler()->handle($invoiceId, 1);

        $this->assertSame(1, $this->hexpay->count('GET', '#/status$#'));
    }

    public function testApiErrorOnReturnKeepsInvoiceUnpaidAndLogs(): void
    {
        $invoiceId = $this->createInvoice('10.00');
        $payment = $this->startPayment($invoiceId);
        $this->hexpay->complete($payment->paymentId);
        $this->hexpay->fail('#/status$#', 'network');

        $this->assertSame(ReturnHandler::RESULT_PENDING, $this->module()->returnHandler()->handle($invoiceId, 1));
        $this->assertSame('Unpaid', $this->invoice($invoiceId)->status);
        $this->assertNotEmpty($this->platform->logsWithStatus('Error'));
    }

    public function testOutcomeIsReportedOnlyToTheInvoiceOwner(): void
    {
        $paidElsewhere = $this->createInvoice('10.00', 'Paid', 1, 'banktransfer');
        $handler = $this->module()->returnHandler();

        $this->assertSame(ReturnHandler::RESULT_NONE, $handler->handle($paidElsewhere, null));
        $this->assertSame(ReturnHandler::RESULT_NONE, $handler->handle($paidElsewhere, 2));
        $this->assertSame(ReturnHandler::RESULT_PAID, $handler->handle($paidElsewhere, 1));
    }

    public function testReturnWithoutASessionStillSettlesTheInvoice(): void
    {
        $invoiceId = $this->createInvoice('10.00');
        $payment = $this->startPayment($invoiceId);
        $this->hexpay->complete($payment->paymentId);

        $this->assertSame(ReturnHandler::RESULT_NONE, $this->module()->returnHandler()->handle($invoiceId, null));
        $this->assertSame('Paid', $this->invoice($invoiceId)->status);
    }

    public function testPaymentsOfAnotherEnvironmentAreNotPolled(): void
    {
        $invoiceId = $this->createInvoice('10.00');
        $this->hexpay->checkoutHost = 'demo.hexpay.io';
        $this->startPayment($invoiceId, $this->module(['environment' => 'demo']));

        $this->hexpay->requests = [];
        $this->assertSame(ReturnHandler::RESULT_NONE, $this->module(['environment' => 'production'])->returnHandler()->handle($invoiceId, 1));
        $this->assertSame([], $this->hexpay->requests);
    }

    public function testPaymentUnknownToHexPayIsPolledAndLoggedOnce(): void
    {
        $invoiceId = $this->createInvoice('10.00');
        $this->startPayment($invoiceId);
        $this->hexpay->payments = [];

        $this->clock->freeze('now');
        $this->module()->returnHandler()->handle($invoiceId, 1);
        $this->clock->advance(60);
        $this->module()->returnHandler()->handle($invoiceId, 1);

        $this->assertSame(1, $this->hexpay->count('GET', '#/status$#'));
        $this->assertCount(1, $this->platform->logsWithStatus('Error'));
    }
}
