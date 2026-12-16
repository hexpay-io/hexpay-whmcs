<?php

namespace HexPay\Whmcs;

use HexPay\Whmcs\Admin\MethodList;
use HexPay\Whmcs\Api\ApiClient;
use HexPay\Whmcs\Db\InvoiceLock;
use HexPay\Whmcs\Db\InvoiceRepository;
use HexPay\Whmcs\Db\KeyValueStore;
use HexPay\Whmcs\Db\PaymentRepository;
use HexPay\Whmcs\Db\Schema;
use HexPay\Whmcs\Http\CurlHttpClient;
use HexPay\Whmcs\Http\HttpClient;
use HexPay\Whmcs\Payment\CurrencyResolver;
use HexPay\Whmcs\Payment\FiatCatalog;
use HexPay\Whmcs\Payment\PaymentCreator;
use HexPay\Whmcs\Payment\ReturnHandler;
use HexPay\Whmcs\Payment\Settlement;
use HexPay\Whmcs\Platform\Platform;
use HexPay\Whmcs\Platform\WhmcsPlatform;
use HexPay\Whmcs\Support\Clock;
use HexPay\Whmcs\Support\Lang;
use HexPay\Whmcs\Support\Logger;
use HexPay\Whmcs\Webhook\Jwks;
use HexPay\Whmcs\Webhook\WebhookHandler;
use Illuminate\Database\Connection;

/** Wires the module services for one request. */
final class Module
{
    private static ?self $instance = null;

    public readonly Settings $settings;
    public readonly Logger $logger;
    public readonly PaymentRepository $payments;
    public readonly InvoiceRepository $invoices;
    public readonly KeyValueStore $kv;
    public readonly ApiClient $api;
    public readonly FiatCatalog $fiatCatalog;
    public readonly CurrencyResolver $currencies;

    public function __construct(
        public readonly Platform $platform,
        public readonly Connection $db,
        public readonly HttpClient $http,
        public readonly Clock $clock,
    ) {
        (new Schema($db))->migrate();
        $this->settings = Settings::fromParams($platform->gatewayParams());
        $this->logger = new Logger($platform, $this->settings->token);
        $this->payments = new PaymentRepository($db, $clock);
        $this->invoices = new InvoiceRepository($db);
        $this->kv = new KeyValueStore($db, $clock);
        $this->api = new ApiClient($http, $this->settings->environment, $this->settings->token);
        $this->fiatCatalog = new FiatCatalog($this->api, $this->kv);
        $this->currencies = new CurrencyResolver($this->invoices, $this->settings, $this->fiatCatalog, $this->kv, $this->logger);
    }

    public static function instance(): self
    {
        return self::$instance ??= new self(
            new WhmcsPlatform(),
            \WHMCS\Database\Capsule::connection(),
            new CurlHttpClient(),
            new Clock(),
        );
    }

    public static function setInstance(?self $module): void
    {
        self::$instance = $module;
    }

    public function settlement(): Settlement
    {
        return new Settlement($this->payments, $this->invoices, $this->api, $this->settings, $this->platform, $this->logger, $this->clock);
    }

    public function creator(): PaymentCreator
    {
        return new PaymentCreator(
            $this->payments,
            $this->invoices,
            new InvoiceLock($this->db),
            $this->kv,
            $this->currencies,
            $this->fiatCatalog,
            $this->api,
            $this->settings,
            $this->platform,
            $this->logger,
            $this->clock,
        );
    }

    public function webhookHandler(): WebhookHandler
    {
        return new WebhookHandler(
            $this->payments,
            $this->kv,
            $this->settings->environment,
            new Jwks($this->http, $this->kv),
            $this->settlement(),
            $this->logger,
            $this->clock,
        );
    }

    public function returnHandler(): ReturnHandler
    {
        return new ReturnHandler(
            $this->payments,
            $this->invoices,
            $this->api,
            $this->settings,
            $this->settlement(),
            $this->logger,
            $this->clock,
        );
    }

    public function methodList(): MethodList
    {
        return new MethodList($this->http, $this->kv, $this->platform, $this->logger->traceId);
    }

    public function lang(): Lang
    {
        return new Lang($this->platform->language());
    }
}
