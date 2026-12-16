<?php

namespace HexPay\Whmcs\Tests\Integration;

use HexPay\Whmcs\Http\Response;
use HexPay\Whmcs\Tests\Support\TestCase;

final class MethodListTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__, 2) . '/modules/gateways/hexpay.php';
        $this->platform->admin = true;
        $this->hexpay->methods = [['coin' => 'USDT', 'chain' => 'TON'], ['coin' => 'NOT', 'chain' => 'TON'], ['coin' => '<b>', 'chain' => 'TON']];
    }

    private function request(array $post, string $method = 'POST', bool $ajax = true): Response
    {
        return $this->module()->methodList()->handle($method, $ajax, $post);
    }

    private function authorization(): ?string
    {
        return $this->hexpay->requests[0]['headers']['Authorization'] ?? null;
    }

    public function testReturnsMethodsOfTheStoreAndRemembersThem(): void
    {
        $response = $this->request(['environment' => 'production', 'token' => $this->token]);

        $this->assertSame(200, $response->status);
        $this->assertSame([
            ['value' => 'NOT:TON', 'label' => 'NOT · TON'],
            ['value' => 'USDT:TON', 'label' => 'USDT · TON'],
        ], json_decode($response->body, true)['methods']);
        $this->assertSame(
            ['customer_choice' => 'Customer choice', 'NOT:TON' => 'NOT · TON', 'USDT:TON' => 'USDT · TON'],
            hexpay_config()['paymentMethod']['Options'],
        );
    }

    public function testOnlyForAdminsFromTheSettingsPage(): void
    {
        $post = ['environment' => 'production', 'token' => $this->token];
        $this->assertSame(403, $this->request($post, 'GET')->status);
        $this->assertSame(403, $this->request($post, 'POST', false)->status);
        $this->platform->admin = false;
        $this->assertSame(403, $this->request($post)->status);
        $this->assertSame([], $this->hexpay->requests);
    }

    public function testMaskedTokenFallsBackToTheSavedOneInTheSameEnvironmentOnly(): void
    {
        $response = $this->request(['environment' => 'production', 'token' => '********', 'saved' => '1']);
        $this->assertSame(200, $response->status);
        $this->assertSame('Bearer ' . $this->token, $this->authorization());
        $this->assertStringNotContainsString($this->token, $response->body);

        $this->hexpay->requests = [];
        $this->assertSame(200, $this->request(['environment' => 'demo', 'token' => $this->token])->status);
        $this->assertNull($this->authorization(), 'Demo gets no token');

        $this->hexpay->requests = [];
        $this->platform->params = $this->params(['environment' => 'stage']);
        $this->assertSame(400, $this->request(['environment' => 'production', 'saved' => '1'])->status);
        $this->assertSame([], $this->hexpay->requests);
    }

    public function testRejectedTokenLeavesOnlyCustomerChoice(): void
    {
        $this->hexpay->revokedToken = $this->token;
        $response = $this->request(['environment' => 'production', 'saved' => '1']);
        $this->assertTokenProblem($response);
        $this->assertSame(['customer_choice'], array_keys(hexpay_config()['paymentMethod']['Options']), 'old list is forgotten');
    }

    public function testEditedTokenIsNeverReplacedByTheSavedOne(): void
    {
        foreach (['', 'garbage', '********'] as $token) {
            $this->request(['environment' => 'production', 'token' => $this->token]);
            $this->hexpay->requests = [];

            $this->assertTokenProblem($this->request(['environment' => 'production', 'token' => $token]));
            $this->assertSame([], $this->hexpay->requests);
        }
    }

    public function testEditedTokenDoesNotForgetMethodsOfTheSavedOne(): void
    {
        $this->request(['environment' => 'production', 'saved' => '1']);
        $this->request(['environment' => 'production', 'token' => 'garbage']);
        $this->assertCount(3, hexpay_config()['paymentMethod']['Options']);
    }

    public function testSwitchingFromDemoBackToProductionUsesTheSavedToken(): void
    {
        $this->platform->params = $this->params(['environment' => 'demo']);
        $this->assertSame(200, $this->request(['environment' => 'production', 'saved' => '1'])->status);
        $this->assertSame('Bearer ' . $this->token, $this->authorization());
    }

    private function assertTokenProblem(Response $response): void
    {
        $this->assertSame(400, $response->status);
        $body = json_decode($response->body, true);
        $this->assertSame('token', $body['error']);
        $this->assertStringContainsString('Check the API token of your store', $body['message']);
    }

    public function testSavedMethodStaysInTheListWithoutCache(): void
    {
        $this->assertSame(['customer_choice'], array_keys(hexpay_config()['paymentMethod']['Options']));
        $this->db->table('tblpaymentgateways')->insert(['gateway' => 'hexpay', 'setting' => 'paymentMethod', 'value' => 'DOGS:TON']);
        $this->assertSame(['customer_choice', 'DOGS:TON'], array_keys(hexpay_config()['paymentMethod']['Options']));
    }

    public function testAnyListedMethodIsPreselectedInThePayment(): void
    {
        $result = $this->startPayment($this->createInvoice('10.00'), $this->module(['paymentMethod' => 'NOT:TON']));
        $request = $this->hexpay->payments[$result->paymentId]['_request'];
        $this->assertSame(['methods' => [['coin' => 'NOT', 'chain' => 'TON']]], $request['paymentOptions']);
    }
}
