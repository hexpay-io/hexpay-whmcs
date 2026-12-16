<?php

namespace HexPay\Whmcs\Tests\Support;

use HexPay\Whmcs\Db\Schema;
use HexPay\Whmcs\Http\Response;
use HexPay\Whmcs\Module;
use HexPay\Whmcs\Payment\CreateResult;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;

/**
 * Fresh SQLite database with the WHMCS tables the module touches, a fake WHMCS
 * platform and a fake Hex Pay API.
 */
abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    public const TOKEN_SUB = '0b9c3a2e-7d41-4f7e-9a51-1f2e3d4c5b6a';

    protected Connection $db;
    protected FakePlatform $platform;
    protected FakeHexPay $hexpay;
    protected FrozenClock $clock;
    protected string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $capsule->setAsGlobal();
        $this->db = $capsule->getConnection();
        // MySQL named locks, which SQLite lacks.
        $locks = [];
        $this->db->getPdo()->sqliteCreateFunction('GET_LOCK', static function (string $name) use (&$locks): int {
            return isset($locks[$name]) ? 0 : (int) ($locks[$name] = true);
        });
        $this->db->getPdo()->sqliteCreateFunction('RELEASE_LOCK', static function (string $name) use (&$locks): int {
            unset($locks[$name]);
            return 1;
        });
        $this->createWhmcsTables();

        $this->token = self::makeToken(self::TOKEN_SUB, time() + 300 * 86400);
        $this->platform = new FakePlatform($this->db, $this->params());
        $this->hexpay = new FakeHexPay();
        $this->clock = new FrozenClock();
    }

    protected function tearDown(): void
    {
        Module::setInstance(null);
        parent::tearDown();
    }

    /** @return array<string,mixed> */
    protected function params(array $overrides = []): array
    {
        return $overrides + [
            'type' => 'Invoices',
            'name' => 'Hex Pay (Crypto)',
            'apiToken' => $this->token,
            'environment' => 'production',
            'paymentMethod' => 'customer_choice',
            'paymentTtl' => '7200',
            'buttonTheme' => 'auto',
            'convertto' => '',
        ];
    }

    protected function module(array $paramOverrides = []): Module
    {
        if ($paramOverrides) {
            $this->platform->params = $this->params($paramOverrides);
        }
        $module = new Module($this->platform, $this->db, $this->hexpay, $this->clock);
        Module::setInstance($module);
        return $module;
    }

    public static function makeToken(string $sub, int $exp, string $aud = 'Test Store'): string
    {
        $b64 = static fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        return $b64('{"alg":"EdDSA","typ":"JWT"}') . '.'
            . $b64(json_encode(['sub' => $sub, 'aud' => $aud, 'exp' => $exp, 'iat' => $exp - 365 * 86400])) . '.'
            . $b64(str_repeat('s', 64));
    }

    protected function createInvoice(string $total = '100.00', string $status = 'Unpaid', int $clientId = 1, string $method = 'hexpay'): int
    {
        return (int) $this->db->table('tblinvoices')->insertGetId([
            'userid' => $clientId,
            'status' => $status,
            'total' => $total,
            'paymentmethod' => $method,
            'notes' => '',
        ]);
    }

    protected function invoice(int $id): object
    {
        return $this->db->table('tblinvoices')->where('id', $id)->first();
    }

    protected function setClientCurrency(int $clientId, int $currencyId): void
    {
        $this->db->table('tblclients')->where('id', $clientId)->update(['currency' => $currencyId]);
    }

    /** Client pays $amount through another gateway (e.g. bank transfer) to change the balance. */
    protected function addOtherPayment(int $invoiceId, string $amount): void
    {
        $this->db->table('tblaccounts')->insert([
            'userid' => 1, 'gateway' => 'banktransfer', 'date' => gmdate('Y-m-d H:i:s'), 'description' => 'partial',
            'amountin' => $amount, 'amountout' => '0', 'fees' => '0', 'transid' => 'bank-' . uniqid(), 'invoiceid' => $invoiceId,
        ]);
    }

    protected function startPayment(int $invoiceId, ?Module $module = null): CreateResult
    {
        return ($module ?? $this->module())->creator()->start($invoiceId, $this->platform->clientId);
    }

    protected function deliverWebhook(string $paymentId, ?string $signAt = null, string $kid = 'key-1', ?Module $module = null): Response
    {
        [$body, $headers] = $this->hexpay->webhook($paymentId, $signAt ?? gmdate('Y-m-d\TH:i:s\Z'), $kid);
        return ($module ?? $this->module())->webhookHandler()->handle('POST', $body, $headers);
    }

    protected function hexpayTransactions(int $invoiceId): array
    {
        return $this->db->table('tblaccounts')->where('invoiceid', $invoiceId)->where('gateway', 'hexpay')->get()->all();
    }

    protected function paymentRow(string $paymentId): ?object
    {
        return $this->db->table(Schema::PAYMENTS)->where('payment_id', $paymentId)->first();
    }

    private function createWhmcsTables(): void
    {
        $schema = $this->db->getSchemaBuilder();
        $schema->create('tblcurrencies', function (Blueprint $t) {
            $t->increments('id');
            $t->string('code', 8);
            $t->decimal('rate', 10, 5);
            $t->integer('default')->default(0);
        });
        $schema->create('tblclients', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('currency');
            $t->string('email')->nullable();
        });
        $schema->create('tblinvoices', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('userid');
            $t->string('status', 20);
            $t->decimal('total', 16, 2);
            $t->string('paymentmethod', 64);
            $t->text('notes')->nullable();
        });
        $schema->create('tblaccounts', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('userid');
            $t->string('gateway', 64);
            $t->dateTime('date');
            $t->string('description');
            $t->decimal('amountin', 16, 2);
            $t->decimal('amountout', 16, 2);
            $t->decimal('fees', 16, 2);
            $t->string('transid', 255);
            $t->integer('invoiceid');
        });
        $schema->create('tblpaymentgateways', function (Blueprint $t) {
            $t->string('gateway', 64);
            $t->string('setting', 64);
            $t->text('value')->nullable();
        });

        $this->db->table('tblcurrencies')->insert([
            ['id' => 1, 'code' => 'USD', 'rate' => '1.00000', 'default' => 1],
            ['id' => 2, 'code' => 'EUR', 'rate' => '0.92000', 'default' => 0],
            ['id' => 3, 'code' => 'RUB', 'rate' => '90.00000', 'default' => 0],
            ['id' => 4, 'code' => 'JPY', 'rate' => '150.00000', 'default' => 0],
        ]);
        $this->db->table('tblclients')->insert([
            ['id' => 1, 'currency' => 1, 'email' => 'client@example.com'],
            ['id' => 2, 'currency' => 1, 'email' => 'other@example.com'],
        ]);
        $this->db->table('tblpaymentgateways')->insert(['gateway' => 'hexpay', 'setting' => 'type', 'value' => 'Invoices']);
    }
}
