<?php

namespace HexPay\Whmcs\Tests\Webhook;

use HexPay\Whmcs\Db\PaymentRow;
use HexPay\Whmcs\Db\Schema;
use HexPay\Whmcs\Http\HttpClient;
use HexPay\Whmcs\Http\HttpResponse;
use HexPay\Whmcs\Http\TransportException;
use HexPay\Whmcs\Module;
use HexPay\Whmcs\Support\Clock;
use HexPay\Whmcs\Tests\Support\TestCase;
use HexPay\Whmcs\Webhook\SignatureVerifier;

/**
 * A real webhook captured from the Hex Pay Demo environment (see tests/fixtures/README.md).
 * Proves our verification works on bytes signed by Hex Pay itself, not only by our own test signer.
 */
final class DemoFixtureTest extends TestCase
{
    private const DIR = __DIR__ . '/../fixtures/webhooks/demo';
    private const NAME = 'webhook_1795980313';
    private const BODY_SHA256 = 'c2230dbe63176fbc6bfefc48d65a0436922bc8f0167aa716f0f240fb9c255ba5';
    private const PAYMENT_ID = '01a228c4-58b2-7353-9f92-fd6edf402fa6';

    private string $body;
    /** @var array<string,string> lower-cased */
    private array $headers;
    private string $signAt;
    private OfflineJwks $http;

    protected function setUp(): void
    {
        parent::setUp();
        $this->body = (string) file_get_contents(self::DIR . '/' . self::NAME . '.body');
        $this->headers = array_change_key_case(json_decode((string) file_get_contents(self::DIR . '/' . self::NAME . '.headers.json'), true));
        $this->signAt = json_decode($this->body, true)['signAt'];
        $this->http = new OfflineJwks((string) file_get_contents(self::DIR . '/jwks.json'));
        $this->clock->freeze((string) Clock::parseRfc3339($this->signAt)?->format('Y-m-d H:i:s.u'));
    }

    public function testFixtureBodyIsUntouched(): void
    {
        $this->assertSame(self::BODY_SHA256, hash('sha256', $this->body), 'the .body file must never be edited or re-saved');
    }

    public function testSignAtWithNanosecondsIsParsed(): void
    {
        $this->assertSame('2026-11-29T19:25:13.139100865Z', $this->signAt);
        $parsed = Clock::parseRfc3339($this->signAt);
        $this->assertNotNull($parsed);
        $this->assertSame('2026-11-29 19:25:13.139100', $parsed->format('Y-m-d H:i:s.u'));
    }

    public function testRealSignatureIsAcceptedAndPayloadParsed(): void
    {
        $response = $this->handler()->handle('POST', $this->body, $this->headers);

        // 401 would mean the signature was rejected. 200 "not_ours": verified and parsed,
        // but the payment is not in this WHMCS (it was created by hand for the capture).
        $this->assertSame(200, $response->status);
        $this->assertSame('not_ours', json_decode($response->body, true)['result']);
        $this->assertSame(1, $this->http->jwksFetches, 'JWKS from the fixture file, no network');

        $payload = json_decode($this->body, true)['payload'];
        $this->assertSame(self::PAYMENT_ID, $payload['paymentId']);
        $this->assertSame('fixture-1', $payload['orderId']);
        $this->assertSame('completed', $payload['status']);
        $this->assertStringContainsString(self::PAYMENT_ID, $this->platform->logText());
    }

    public function testVerifierDirectlyWithFixtureKey(): void
    {
        $jwks = json_decode((string) file_get_contents(self::DIR . '/jwks.json'), true);
        $key = array_values(array_filter($jwks['keys'], fn ($k) => $k['kid'] === $this->headers['x-signature-kid']))[0];
        $publicKey = base64_decode(strtr($key['x'], '-_', '+/') . '=', true);

        $this->assertSame(32, strlen($publicKey));
        $this->assertTrue(SignatureVerifier::verify($this->body, $this->headers['x-signature'], $publicKey));
    }

    public function testOneChangedByteIsRejected(): void
    {
        $tampered = $this->body;
        $pos = strpos($tampered, 'fixture-1');
        $tampered[$pos + 8] = '2'; // orderId fixture-1 -> fixture-2

        $this->assertSame(401, $this->handler()->handle('POST', $tampered, $this->headers)->status);
    }

    public function testOtherPublishedKidIsRejected(): void
    {
        // The second real key from the same JWKS: known kid, wrong key for this signature.
        $headers = ['x-signature-kid' => '20251208-a6dc5e671b'] + $this->headers;

        $this->assertSame(401, $this->handler()->handle('POST', $this->body, $headers)->status);
    }

    public function testUnknownKidIsRejected(): void
    {
        $headers = ['x-signature-kid' => 'not-a-real-kid'] + $this->headers;

        $this->assertSame(401, $this->handler()->handle('POST', $this->body, $headers)->status);
    }

    public function testClockOverFiveMinutesAfterSignAtIsRejected(): void
    {
        $this->clock->advance(301);

        $this->assertSame(401, $this->handler()->handle('POST', $this->body, $this->headers)->status);
    }

    public function testValidWebhookForUnknownPaymentDoesNotTouchInvoices(): void
    {
        // Demo and production share the same JWKS today, so a Demo webhook verifies on a
        // production WHMCS too. It must be matched only by paymentId in our table.
        $invoiceId = $this->createInvoice('10.00');
        $this->db->table('tblinvoices')->where('id', $invoiceId)->update(['notes' => '']);

        $response = $this->handler('production')->handle('POST', $this->body, $this->headers);

        $this->assertSame(200, $response->status);
        $this->assertSame('Unpaid', $this->invoice($invoiceId)->status);
        $this->assertSame('', (string) $this->invoice($invoiceId)->notes);
        $this->assertCount(0, $this->platform->payments);
        $this->assertStringContainsString('does not belong to this WHMCS', $this->platform->logText());
    }

    public function testDemoPaymentRowSeenFromProductionGoesToManualReview(): void
    {
        // The payment is ours but was created while the gateway was in Demo; the admin has
        // since switched to Production. Never credit it automatically.
        $invoiceId = $this->createInvoice('10.00');
        (new Schema($this->db))->migrate();
        $now = $this->clock->sqlNow();
        $this->db->table(Schema::PAYMENTS)->insert([
            'payment_id' => self::PAYMENT_ID, 'invoice_id' => $invoiceId, 'fingerprint' => 'demo:' . self::TOKEN_SUB,
            'state' => PaymentRow::OPEN, 'remote_status' => 'pending', 'invoice_currency' => 'USD',
            'invoice_balance' => '10.00', 'pay_amount' => '10.00', 'pay_currency' => 'USD',
            'payment_option' => 'customer_choice', 'checkout_url' => 'https://demo.hexpay.io/' . self::PAYMENT_ID,
            'idempotency_key' => '00000000-0000-4000-8000-000000000000', 'created_at' => $now, 'updated_at' => $now,
        ]);

        $response = $this->handler('production')->handle('POST', $this->body, $this->headers);

        $this->assertSame(200, $response->status);
        $this->assertSame(PaymentRow::MANUAL_REVIEW, $this->paymentRow(self::PAYMENT_ID)->state);
        $this->assertSame('Unpaid', $this->invoice($invoiceId)->status);
        $this->assertCount(0, $this->platform->payments);
        $this->assertCount(1, $this->platform->emails);
    }

    private function handler(string $environment = 'demo'): \HexPay\Whmcs\Webhook\WebhookHandler
    {
        $this->platform->params = $this->params(['environment' => $environment]);
        $module = new Module($this->platform, $this->db, $this->http, $this->clock);
        Module::setInstance($module);
        return $module->webhookHandler();
    }
}

/** Serves the JWKS snapshot from the fixture; any other request fails (no network in this test). */
final class OfflineJwks implements HttpClient
{
    public int $jwksFetches = 0;

    public function __construct(private readonly string $jwks)
    {
    }

    public function request(string $method, string $url, array $headers = [], ?string $body = null): HttpResponse
    {
        if (str_ends_with((string) parse_url($url, PHP_URL_PATH), '/v1/webhook/keys')) {
            $this->jwksFetches++;
            return new HttpResponse(200, $this->jwks);
        }
        throw new TransportException('network disabled in fixture tests: ' . $method . ' ' . $url);
    }
}
