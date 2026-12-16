<?php

namespace HexPay\Whmcs\Tests\Integration;

use HexPay\Whmcs\Db\InvoiceLock;
use HexPay\Whmcs\Payment\CreateOutcome;
use HexPay\Whmcs\Tests\Support\TestCase;

final class PaymentCreationTest extends TestCase
{
    public function testCreatesPaymentWithSnapshotAndMetadata(): void
    {
        $invoiceId = $this->createInvoice('100.00');

        $result = $this->startPayment($invoiceId);

        $this->assertSame(CreateOutcome::Created, $result->outcome);
        $this->assertStringStartsWith('https://payment.hexpay.io/', $result->checkoutUrl);

        $req = $this->hexpay->payments[$result->paymentId]['_request'];
        $this->assertSame('100.00', $req['amount']);
        $this->assertSame('USD', $req['currency']);
        $this->assertSame((string) $invoiceId, $req['orderId']);
        $this->assertSame(7200, $req['ttl']);
        $this->assertArrayNotHasKey('paymentOptions', $req, 'Customer choice');
        $this->assertSame('whmcs', $req['metadata']['integration']);
        $this->assertSame(HEXPAY_MODULE_VERSION, $req['metadata']['plugin_version']);
        $this->assertSame('8.13.1-release.1', $req['metadata']['whmcs_version']);
        $this->assertNotEmpty($req['metadata']['install_id']);
        $this->assertSame('https://billing.example.com/modules/gateways/callback/hexpay.php?action=webhook', $req['webhookUrl']);
        $this->assertSame('https://billing.example.com/modules/gateways/callback/hexpay.php?action=return&invoiceid=' . $invoiceId, $req['redirectUrl']);

        // No personal data of the client goes to Hex Pay.
        $this->assertStringNotContainsString('client@example.com', json_encode($req));

        $create = array_values(array_filter($this->hexpay->requests, fn ($r) => $r['method'] === 'POST'))[0];
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $create['headers']['X-Idempotency-Key']);

        $row = $this->paymentRow($result->paymentId);
        $this->assertSame('100.00', $row->invoice_balance);
        $this->assertSame('USD', $row->invoice_currency);
        $this->assertSame('100.00', $row->pay_amount);
        $this->assertSame('USD', $row->pay_currency);
        $this->assertSame('production:' . self::TOKEN_SUB, $row->fingerprint);
    }

    public function testPreselectedMethodIsSent(): void
    {
        $invoiceId = $this->createInvoice('10.00');
        $result = $this->startPayment($invoiceId, $this->module(['paymentMethod' => 'USDT:TON']));

        $req = $this->hexpay->payments[$result->paymentId]['_request'];
        $this->assertSame(['methods' => [['coin' => 'USDT', 'chain' => 'TON']]], $req['paymentOptions']);
    }

    public function testReopeningInvoiceReusesLivePaymentWhileBalanceUnchanged(): void
    {
        $invoiceId = $this->createInvoice('100.00');
        $first = $this->startPayment($invoiceId);
        $second = $this->startPayment($invoiceId);

        $this->assertSame(CreateOutcome::Reused, $second->outcome);
        $this->assertSame($first->paymentId, $second->paymentId);
        $this->assertCount(1, $this->hexpay->payments);
    }

    public function testBalanceChangeCreatesNewPaymentAndKeepsOldOne(): void
    {
        $invoiceId = $this->createInvoice('100.00');
        $first = $this->startPayment($invoiceId);
        $this->addOtherPayment($invoiceId, '40.00');

        $second = $this->startPayment($invoiceId);

        $this->assertSame(CreateOutcome::Created, $second->outcome);
        $this->assertNotSame($first->paymentId, $second->paymentId);
        $this->assertSame('60.00', $this->hexpay->payments[$second->paymentId]['amount']);
        $this->assertNotNull($this->paymentRow($first->paymentId), 'old payment row stays for a late completed');
        $this->assertSame(0, $this->hexpay->count('POST', '#/cancel$#'));
    }

    public function testExpiredPaymentIsNotReused(): void
    {
        $invoiceId = $this->createInvoice('100.00');
        $first = $this->startPayment($invoiceId);
        $this->hexpay->setStatus($first->paymentId, 'expired');

        $second = $this->startPayment($invoiceId);

        $this->assertSame(CreateOutcome::Created, $second->outcome);
        $this->assertNotSame($first->paymentId, $second->paymentId);
    }

    public function testPaymentAlmostExpiredIsNotReused(): void
    {
        $invoiceId = $this->createInvoice('100.00');
        $first = $this->startPayment($invoiceId);
        $this->clock->freeze($this->clock->now()->modify('+7150 seconds'));

        $second = $this->startPayment($invoiceId);
        $this->assertNotSame($first->paymentId, $second->paymentId);
    }

    /** @dataProvider notUnpaid */
    public function testNoPaymentForInvoiceNotUnpaid(string $status): void
    {
        $invoiceId = $this->createInvoice('100.00', $status);

        $this->assertSame(CreateOutcome::NotPayable, $this->startPayment($invoiceId)->outcome);
        $this->assertSame(0, $this->hexpay->count('POST', '#/v1/payments$#'));
    }

    public static function notUnpaid(): array
    {
        return [['Paid'], ['Cancelled'], ['Collections'], ['Draft'], ['Refunded'], ['Payment Pending']];
    }

    public function testInvoiceOfAnotherClientIsForbidden(): void
    {
        $invoiceId = $this->createInvoice('100.00', 'Unpaid', 2);

        $this->assertSame(CreateOutcome::Forbidden, $this->startPayment($invoiceId)->outcome);
        $this->assertSame(CreateOutcome::Forbidden, $this->module()->creator()->start($invoiceId, null)->outcome);
        $this->assertSame(0, $this->hexpay->count('POST', '#/v1/payments$#'));
    }

    public function testInvoiceOnAnotherGatewayIsNotPayable(): void
    {
        $invoiceId = $this->createInvoice('100.00', 'Unpaid', 1, 'paypal');
        $this->assertSame(CreateOutcome::NotPayable, $this->startPayment($invoiceId)->outcome);
    }

    public function testConvertToForProcessingPaysUnsupportedCurrencyAndClosesExactAmount(): void
    {
        $this->setClientCurrency(1, 3); // RUB, not accepted by Hex Pay
        $invoiceId = $this->createInvoice('9000.00');
        $module = $this->module(['convertto' => '1']); // convert to USD

        $result = $this->startPayment($invoiceId, $module);

        $this->assertSame(CreateOutcome::Created, $result->outcome);
        $req = $this->hexpay->payments[$result->paymentId]['_request'];
        $this->assertSame('100.00', $req['amount']);
        $this->assertSame('USD', $req['currency']);

        $this->hexpay->complete($result->paymentId);
        $this->assertSame(200, $this->deliverWebhook($result->paymentId, null, 'key-1', $module)->status);

        $tx = $this->hexpayTransactions($invoiceId);
        $this->assertCount(1, $tx);
        $this->assertSame(0, bccomp((string) $tx[0]->amountin, '9000.00', 2), 'credited in invoice currency');
        $this->assertSame('Paid', $this->invoice($invoiceId)->status);
    }

    public function testUnsupportedCurrencyWithoutConversionIsUnavailableWithAdminHint(): void
    {
        $this->setClientCurrency(1, 3);
        $invoiceId = $this->createInvoice('9000.00');

        $this->assertSame(CreateOutcome::Unavailable, $this->startPayment($invoiceId)->outcome);
        $this->assertSame(0, $this->hexpay->count('POST', '#/v1/payments$#'));
        $this->assertStringContainsString('Convert To For Processing', $this->platform->logText());

        $html = hexpay_link(['invoiceid' => $invoiceId]);
        $this->assertStringContainsString('temporarily unavailable', $html);
        $this->assertStringNotContainsString('<form', $html);
    }

    public function testApiUnsupportedCurrencyShowsUnavailableAndHintsAdmin(): void
    {
        $invoiceId = $this->createInvoice('10.00');
        $this->hexpay->fail('#/v1/payments$#', 400);

        $this->assertSame(CreateOutcome::Unavailable, $this->startPayment($invoiceId)->outcome);
        $this->assertNotEmpty($this->platform->logsWithStatus('Error'));
    }

    public function testCheckoutUrlOnForeignDomainIsNotGivenToClient(): void
    {
        $this->hexpay->checkoutHost = 'evil.example.com';
        $invoiceId = $this->createInvoice('10.00');

        $this->assertSame(CreateOutcome::Unavailable, $this->startPayment($invoiceId)->outcome);
    }

    public function testDemoEnvironmentUsesDemoCheckoutDomain(): void
    {
        $this->hexpay->checkoutHost = 'demo.hexpay.io';
        $invoiceId = $this->createInvoice('10.00');
        $module = $this->module(['environment' => 'demo']);

        $result = $this->startPayment($invoiceId, $module);

        $this->assertSame(CreateOutcome::Created, $result->outcome);
        $this->assertStringStartsWith('https://api.demo.hexpay.io/', $this->hexpay->requests[0]['url']);
    }

    public function testDemoNeedsNoTokenAndNeverSendsASavedOne(): void
    {
        $this->hexpay->checkoutHost = 'demo.hexpay.io';
        foreach (['', $this->token] as $saved) {
            $this->hexpay->requests = [];
            $invoiceId = $this->createInvoice('10.00');
            $module = $this->module(['environment' => 'demo', 'apiToken' => $saved]);

            $this->assertSame(CreateOutcome::Created, $this->startPayment($invoiceId, $module)->outcome);
            $this->assertNotEmpty($this->hexpay->requests);
            foreach ($this->hexpay->requests as $request) {
                $this->assertArrayNotHasKey('Authorization', $request['headers']);
            }
        }
        $this->assertStringNotContainsString('not configured', $this->platform->logText());
    }

    public function testProductionWithoutTokenIsUnavailable(): void
    {
        $invoiceId = $this->createInvoice('10.00');

        $this->assertSame(CreateOutcome::Unavailable, $this->startPayment($invoiceId, $this->module(['apiToken' => '']))->outcome);
        $this->assertSame([], $this->hexpay->requests);
    }

    public function testLostCreateResponseIsRetriedWithSameIdempotencyKey(): void
    {
        $invoiceId = $this->createInvoice('10.00');
        $this->hexpay->loseNextCreateResponse = true;

        $result = $this->startPayment($invoiceId);

        $this->assertSame(CreateOutcome::Created, $result->outcome);
        $this->assertCount(1, $this->hexpay->payments, 'no duplicate payment at Hex Pay');
        $posts = array_values(array_filter($this->hexpay->requests, fn ($r) => $r['method'] === 'POST'));
        $this->assertCount(2, $posts);
        $this->assertSame($posts[0]['headers']['X-Idempotency-Key'], $posts[1]['headers']['X-Idempotency-Key']);
    }

    public function testBusyInvoiceLockShowsUnavailable(): void
    {
        $invoiceId = $this->createInvoice('10.00');
        $lock = new InvoiceLock($this->db);
        $this->assertTrue($lock->acquire($invoiceId, 0));
        try {
            $this->assertSame(CreateOutcome::Unavailable, $this->startPayment($invoiceId)->outcome);
        } finally {
            $lock->release($invoiceId);
        }
        $this->assertSame(CreateOutcome::Created, $this->startPayment($invoiceId)->outcome);
    }

    public function testRevokedTokenIsReportedToAdminWithoutLeakingIt(): void
    {
        $invoiceId = $this->createInvoice('10.00');
        $module = $this->module(['apiToken' => 'revoked']);

        $this->assertSame(CreateOutcome::Unavailable, $this->startPayment($invoiceId, $module)->outcome);
        $this->assertStringContainsString('Issue a new token', $this->platform->logText());
    }

    public function testTokenNeverAppearsInLogsOrClientHtml(): void
    {
        $invoiceId = $this->createInvoice('10.00');
        $this->hexpay->fail('#/v1/payments$#', 500);
        $module = $this->module();
        $module->logger->log('Error', 'debug ' . $this->token, ['authorization' => 'Bearer ' . $this->token]);
        $this->startPayment($invoiceId, $module);

        $html = hexpay_link(['invoiceid' => $invoiceId]);

        $this->assertStringNotContainsString($this->token, $this->platform->logText());
        $this->assertStringNotContainsString($this->token, $html);
        $this->assertStringContainsString(substr($this->token, -4), $this->platform->logText(), 'masked to the last 4 chars');
    }

    public function testLinkRendersButtonWithoutCreatingPayment(): void
    {
        $invoiceId = $this->createInvoice('10.00');
        $this->module();

        $html = hexpay_link(['invoiceid' => $invoiceId]);

        $this->assertStringContainsString('Pay with crypto', $html);
        $this->assertStringContainsString('action=pay', $html);
        $this->assertStringContainsString('name="token" value="csrf-token-123"', $html);
        $this->assertStringContainsString('hexpay-btn--auto', $html);
        $this->assertStringContainsString('<script>', $html, 'Auto theme ships the contrast script');
        $this->assertStringContainsString('hexpayScheme', $html);
        $this->assertStringContainsString('<svg', $html);
        $this->assertSame(0, $this->hexpay->count('POST', '#^/v1/payments#'), '_link never creates a payment');
        $this->assertSame(0, $this->hexpay->count('GET', '#^/v1/payments#'), '_link never reads payments');
    }

    public function testLinkShowsPendingMessageAfterReturn(): void
    {
        $invoiceId = $this->createInvoice('10.00');
        $this->module();
        $_GET['hexpay'] = 'pending';
        try {
            $html = hexpay_link(['invoiceid' => $invoiceId]);
        } finally {
            unset($_GET['hexpay']);
        }
        $this->assertStringContainsString('If you have already paid, confirmation may take some time.', $html);
    }

    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__, 2) . '/modules/gateways/hexpay.php';
    }

    public function testPaymentUnknownToHexPayIsReplacedByANewOne(): void
    {
        $invoiceId = $this->createInvoice('100.00');
        $first = $this->startPayment($invoiceId);
        $this->hexpay->payments = []; // Demo server restarted

        $second = $this->startPayment($invoiceId);

        $this->assertSame(CreateOutcome::Created, $second->outcome);
        $this->assertNotSame($first->paymentId, $second->paymentId);
        $this->assertSame('not_found', $this->paymentRow($first->paymentId)->remote_status);
        $this->assertSame(CreateOutcome::Reused, $this->startPayment($invoiceId)->outcome);
    }

    public function testTemporaryStatusErrorDoesNotCreateASecondPayment(): void
    {
        $invoiceId = $this->createInvoice('100.00');
        $this->startPayment($invoiceId);
        $this->hexpay->fail('#/status$#', 502);

        $this->assertSame(CreateOutcome::Unavailable, $this->startPayment($invoiceId)->outcome);
        $this->assertCount(1, $this->hexpay->payments);
    }

    public function testCheckoutUrlLongerThanItsColumnIsRejected(): void
    {
        $env = \HexPay\Whmcs\Environment::fromName('production');
        $base = 'https://payment.hexpay.io/';
        $this->assertTrue($env->isCheckoutUrl($base . str_repeat('a', 512 - strlen($base))));
        $this->assertFalse($env->isCheckoutUrl($base . str_repeat('a', 513 - strlen($base))));
    }
}
