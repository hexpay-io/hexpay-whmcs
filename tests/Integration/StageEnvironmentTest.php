<?php

namespace HexPay\Whmcs\Tests\Integration;

use HexPay\Whmcs\Admin\ConfigValidator;
use HexPay\Whmcs\Payment\CreateOutcome;
use HexPay\Whmcs\Settings;
use HexPay\Whmcs\Tests\Support\TestCase;

final class StageEnvironmentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__, 2) . '/modules/gateways/hexpay.php';
        $this->hexpay->checkoutHost = 'payment.stage.hexpay.io';
    }

    public function testHiddenAndUnusableByDefault(): void
    {
        $this->assertSame(['production', 'demo'], array_keys(hexpay_config()['environment']['Options']));
        $this->assertStringContainsString('not enabled', implode(' ', $this->validateStage()));

        $result = $this->startPayment($this->createInvoice('10.00'), $this->module(['environment' => 'stage']));
        $this->assertSame(CreateOutcome::Unavailable, $result->outcome);
        $this->assertSame([], $this->hexpay->requests);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testPaysThroughStageWhenEnabled(): void
    {
        define('HEXPAY_STAGE', true);
        $this->assertSame(['production', 'demo', 'stage'], array_keys(hexpay_config()['environment']['Options']));
        $this->assertSame([], $this->validateStage());
        $this->assertStringContainsString('API token is empty', implode(' ', $this->validateStage(['apiToken' => ''])));

        $invoiceId = $this->createInvoice('10.00');
        $module = $this->module(['environment' => 'stage']);
        $payment = $this->startPayment($invoiceId, $module);
        $this->assertSame(CreateOutcome::Created, $payment->outcome);
        $this->assertSame('stage:' . self::TOKEN_SUB, $this->paymentRow($payment->paymentId)->fingerprint);

        $this->hexpay->complete($payment->paymentId, 'tx-hash-0123456789abcdef');
        $this->assertSame(200, $this->deliverWebhook($payment->paymentId, null, 'key-1', $module)->status);
        $this->assertSame('Paid', $this->invoice($invoiceId)->status);
        $this->assertStringContainsString('https://testnet.tonviewer.com/', (string) $this->invoice($invoiceId)->notes);
        foreach ($this->hexpay->requests as $request) {
            $this->assertStringStartsWith('https://api.stage.hexpay.io/', $request['url']);
        }
    }

    private function validateStage(array $overrides = []): array
    {
        $validator = new ConfigValidator($this->hexpay, static fn (string $host) => ['93.184.216.34']);
        return $validator->validate(Settings::fromParams($this->params($overrides + ['environment' => 'stage'])), 'https://billing.example.com/', time());
    }
}
