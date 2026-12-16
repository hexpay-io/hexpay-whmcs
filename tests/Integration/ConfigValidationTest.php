<?php

namespace HexPay\Whmcs\Tests\Integration;

use HexPay\Whmcs\Admin\ConfigValidator;
use HexPay\Whmcs\Db\Schema;
use HexPay\Whmcs\Settings;
use HexPay\Whmcs\Tests\Support\TestCase;

final class ConfigValidationTest extends TestCase
{
    private function validate(array $overrides = [], string $systemUrl = 'https://billing.example.com/'): array
    {
        $validator = new ConfigValidator($this->hexpay, static fn (string $host) => ['93.184.216.34']);
        return $validator->validate(Settings::fromParams($this->params($overrides)), $systemUrl, time());
    }

    public function testValidConfiguration(): void
    {
        $this->assertSame([], $this->validate());
        $this->assertSame([], $this->validate(['paymentMethod' => 'USDT:TON']));
    }

    public function testValidationFetchesAcceptedCurrencies(): void
    {
        $validator = new ConfigValidator($this->hexpay, static fn (string $host) => ['93.184.216.34']);
        $this->assertSame([], $validator->validate(Settings::fromParams($this->params()), 'https://billing.example.com/', time()));
        $this->assertSame(['EUR' => 2, 'USD' => 2], $validator->fiatCurrencies);
    }

    public function testMissingCurrencyEndpointBlocksSave(): void
    {
        $this->hexpay->fiats = null;
        $this->assertStringContainsString('HTTP 404', implode(' ', $this->validate()));
    }

    public function testEmptyCurrencyListBlocksSave(): void
    {
        $this->hexpay->fiats = [];
        $this->assertStringContainsString('no accepted fiat currencies', implode(' ', $this->validate()));
    }

    public function testTokenWithoutStoreIdIsRejectedWithoutAskingTheApi(): void
    {
        $this->assertStringContainsString('API token is not valid', implode(' ', $this->validate(['apiToken' => self::makeToken('', time() + 86400)])));
        $this->assertSame([], $this->hexpay->requests);
    }

    public function testExpiredToken(): void
    {
        $errors = $this->validate(['apiToken' => self::makeToken(self::TOKEN_SUB, time() - 10)]);
        $this->assertStringContainsString('expired', implode(' ', $errors));
    }

    public function testMalformedToken(): void
    {
        $this->assertStringContainsString('API token is not valid', implode(' ', $this->validate(['apiToken' => 'abc'])));
    }

    public function testEmptyTokenIsAnErrorOnlyInProduction(): void
    {
        $this->assertStringContainsString('API token is empty', implode(' ', $this->validate(['apiToken' => ''])));
        $this->assertSame([], $this->validate(['apiToken' => '', 'environment' => 'demo']));
        $this->assertSame([], $this->validate(['apiToken' => 'abc', 'environment' => 'demo']), 'ignored in Demo');
    }

    public function testRejectedToken(): void
    {
        $revoked = self::makeToken(self::TOKEN_SUB, time() + 86400 * 100, 'Revoked Store');
        $this->hexpay->revokedToken = $revoked;
        $this->assertStringContainsString('rejected the API token', implode(' ', $this->validate(['apiToken' => $revoked])));
    }

    public function testDisabledPaymentMethod(): void
    {
        $this->hexpay->methods = [['coin' => 'TON', 'chain' => 'TON']];
        $this->assertStringContainsString('USDT · TON is not enabled', implode(' ', $this->validate(['paymentMethod' => 'USDT:TON'])));
    }

    public function testSystemUrlMustBePublicHttps(): void
    {
        $this->assertNotEmpty($this->validate([], 'http://billing.example.com/'));
        $this->assertNotEmpty($this->validate([], 'https://localhost/'));
        $this->assertNotEmpty($this->validate([], 'https://10.0.0.5/'));
        $validator = new ConfigValidator($this->hexpay, static fn (string $host) => ['192.168.1.10']);
        $this->assertSame([], $validator->validateSystemUrl('https://nat.example.com/'), 'NAT or split DNS does not block saving');
        $this->assertStringContainsString('192.168.1.10', implode(' ', $validator->warnings));
    }

    public function testSchemaIsCreatedOnceAndKeepsTheInstallId(): void
    {
        $this->module();
        $this->assertSame((string) Schema::VERSION, $this->db->table(Schema::KV)->where('k', 'schema_version')->value('v'));

        $installId = $this->db->table(Schema::KV)->where('k', 'install_id')->value('v');
        (new Schema($this->db))->migrate();
        $this->assertSame($installId, $this->db->table(Schema::KV)->where('k', 'install_id')->value('v'));
    }
}
