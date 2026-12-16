<?php

namespace HexPay\Whmcs\Tests\Integration;

use HexPay\Whmcs\Payment\CreateOutcome;
use HexPay\Whmcs\Payment\FiatCatalog;
use HexPay\Whmcs\Tests\Support\TestCase;

/** Accepted fiat currencies come only from GET /v1/currencies/fiat (cached); no built-in list. */
final class FiatCurrenciesTest extends TestCase
{
    private const LIST = [
        ['symbol' => 'EUR', 'name' => 'Euro', 'sign' => '€', 'minorUnit' => 2],
        ['symbol' => 'RUB', 'name' => 'Russian Ruble', 'sign' => '₽', 'minorUnit' => 2],
        ['symbol' => 'USD', 'name' => 'US Dollar', 'sign' => '$', 'minorUnit' => 2],
    ];

    public function testNothingIsPayableUntilHexPayReturnsTheList(): void
    {
        $this->hexpay->fiats = null; // endpoint not deployed
        $module = $this->module();
        $this->assertSame([], $module->fiatCatalog->currencies());
        $this->assertFalse($module->currencies->canPay('USD'), 'no built-in USD/EUR');

        $result = $this->startPayment($this->createInvoice('10.00'), $module);
        $this->assertSame(CreateOutcome::Unavailable, $result->outcome);
        $this->assertSame(0, $this->hexpay->count('POST', '#^/v1/payments$#'));
        $this->assertStringContainsString('Hex Pay has not returned its list of accepted currencies yet', $this->platform->logText());
    }

    public function testUnsupportedCurrencyHintListsAcceptedOnes(): void
    {
        $this->setClientCurrency(1, 3); // RUB, not in the default EUR/USD list
        $result = $this->startPayment($this->createInvoice('9000.00'));
        $this->assertSame(CreateOutcome::Unavailable, $result->outcome);
        $this->assertStringContainsString('Currency RUB is not accepted by Hex Pay. Set \\"Convert To For Processing\\" to EUR or USD', $this->platform->logText());
    }

    public function testFailedFetchIsRetriedAtMostEvery15Minutes(): void
    {
        $this->hexpay->fiats = null;
        $this->clock->freeze('2026-12-15 10:00:00');
        $this->module()->fiatCatalog->currencies();
        $this->module()->fiatCatalog->currencies();
        $this->assertSame(1, $this->fiatCalls(), 'second request does not hit the API again');

        $this->clock->advance(FiatCatalog::RETRY_INTERVAL);
        $this->hexpay->fiats = self::LIST;
        $this->assertArrayHasKey('RUB', $this->module()->fiatCatalog->currencies());
        $this->assertSame(2, $this->fiatCalls());
    }

    public function testNewCurrencyIsPaidDirectlyWithoutConvertTo(): void
    {
        $this->hexpay->fiats = self::LIST;
        $this->setClientCurrency(1, 3); // RUB
        $result = $this->startPayment($this->createInvoice('9000.00'));

        $this->assertSame(CreateOutcome::Created, $result->outcome);
        $req = $this->hexpay->payments[$result->paymentId]['_request'];
        $this->assertSame('RUB', $req['currency']);
        $this->assertSame('9000.00', $req['amount']);
    }

    public function testListIsCachedForADayThenRefreshed(): void
    {
        $this->clock->freeze('2026-12-15 10:00:00');
        $this->hexpay->fiats = self::LIST;
        $this->module()->fiatCatalog->currencies();

        $this->clock->advance(FiatCatalog::TTL - 1);
        $this->module()->fiatCatalog->currencies();
        $this->assertSame(1, $this->fiatCalls());

        $this->clock->advance(1);
        $this->hexpay->fiats = [['symbol' => 'USD', 'name' => 'US Dollar', 'sign' => '$', 'minorUnit' => 2]];
        $this->assertSame(['USD' => 2], $this->module()->fiatCatalog->currencies());
        $this->assertSame(2, $this->fiatCalls());
    }

    public function testApiDownKeepsTheLastKnownList(): void
    {
        $this->clock->freeze('2026-12-15 10:00:00');
        $this->hexpay->fiats = self::LIST;
        $this->module()->fiatCatalog->currencies();

        $this->clock->advance(FiatCatalog::TTL + 1);
        $this->hexpay->fail('#^/v1/currencies/fiat$#', 503);
        $this->assertArrayHasKey('RUB', $this->module()->fiatCatalog->currencies(), 'stale list, not the USD/EUR fallback');
    }

    public function testEmptyOrMalformedListIsIgnored(): void
    {
        $this->hexpay->fiats = [];
        $this->assertSame([], $this->module()->fiatCatalog->currencies());

        $this->assertSame(['USD' => 2], FiatCatalog::normalize([
            ['symbol' => 'USD', 'minorUnit' => 2],
            ['symbol' => 'usd', 'minorUnit' => 2],
            ['symbol' => 'XXXX', 'minorUnit' => 2],
            ['symbol' => 'EUR', 'minorUnit' => '2'],
            ['symbol' => 'JPY', 'minorUnit' => 9],
            'junk',
        ]));
    }

    public function testAmountIsRoundedToTheMinorUnit(): void
    {
        $this->hexpay->fiats = array_merge(self::LIST, [['symbol' => 'JPY', 'name' => 'Yen', 'sign' => '¥', 'minorUnit' => 0]]);
        $this->setClientCurrency(1, 4); // JPY
        $result = $this->startPayment($this->createInvoice('1500.50'));

        $this->assertSame(CreateOutcome::Created, $result->outcome);
        $this->assertSame('1501', $this->hexpay->payments[$result->paymentId]['_request']['amount']);
        $this->assertSame('1500.50', (string) $this->paymentRow($result->paymentId)->invoice_balance, 'credited in full');
    }

    public function testRejectedCurrencyMakesTheNextRequestRefetch(): void
    {
        $this->clock->freeze('2026-12-15 10:00:00');
        $this->hexpay->fiats = self::LIST;
        $this->module()->fiatCatalog->currencies();

        // Hex Pay disabled RUB, our cache does not know yet.
        $this->hexpay->fiats = [self::LIST[0], self::LIST[2]];
        $this->setClientCurrency(1, 3);
        $result = $this->startPayment($this->createInvoice('9000.00'));
        $this->assertSame(CreateOutcome::Unavailable, $result->outcome);

        $this->assertArrayNotHasKey('RUB', $this->module()->fiatCatalog->currencies());
        $this->assertSame(2, $this->fiatCalls());
    }

    public function testCheckoutHidesGatewayOnlyForCurrenciesOutsideTheList(): void
    {
        $this->hexpay->fiats = self::LIST;
        $resolver = $this->module()->currencies;
        $this->assertTrue($resolver->canPay('RUB'));
        $this->assertFalse($resolver->canPay('JPY'));
        $this->assertStringContainsString('EUR, RUB or USD', $resolver->unsupportedHint('JPY'));
    }

    private function fiatCalls(): int
    {
        return $this->hexpay->count('GET', '#^/v1/currencies/fiat$#');
    }
}
