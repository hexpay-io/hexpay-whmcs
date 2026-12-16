<?php

namespace HexPay\Whmcs\Api;

use HexPay\Whmcs\Environment;
use HexPay\Whmcs\Http\HttpClient;
use HexPay\Whmcs\Http\TransportException;
use HexPay\Whmcs\Settings;
use HexPay\Whmcs\Support\Uuid;

/** Hex Pay Merchant API v1. */
final class ApiClient
{
    public function __construct(
        private readonly HttpClient $http,
        public readonly Environment $environment,
        private readonly string $token,
    ) {
    }

    /**
     * POST /v1/payments. On a network error the request is retried once with the
     * same idempotency key, so a payment that was created but whose response got
     * lost is returned instead of being duplicated.
     *
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    public function createPayment(array $body, string $idempotencyKey): array
    {
        $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $headers = ['Content-Type' => 'application/json', 'X-Idempotency-Key' => $idempotencyKey];
        try {
            $payment = $this->request('POST', '/v1/payments', $headers, $json);
        } catch (ApiException $e) {
            if ($e->httpStatus !== 0) {
                throw $e;
            }
            $payment = $this->request('POST', '/v1/payments', $headers, $json);
        }
        return $this->expectPayment($payment);
    }

    /** @return array<string,mixed> */
    public function getPayment(string $paymentId): array
    {
        return $this->expectPayment($this->request('GET', '/v1/payments/' . rawurlencode($paymentId)));
    }

    public function getPaymentStatus(string $paymentId): string
    {
        $status = $this->request('GET', '/v1/payments/' . rawurlencode($paymentId) . '/status')['status'] ?? null;
        if (!in_array($status, ['created', 'pending', 'completed', 'expired', 'cancelled'], true)) {
            throw new ApiException('unexpected payment status', 200, 'bad_response');
        }
        return $status;
    }

    /** @return list<string> methods enabled for the store, "COIN:CHAIN" */
    public function listPaymentMethods(): array
    {
        $methods = [];
        foreach ($this->requestList('/v1/payment-methods') as $item) {
            $method = ($item['coin']['symbol'] ?? '') . ':' . ($item['chain']['symbol'] ?? '');
            if (Settings::isMethod($method)) {
                $methods[] = $method;
            }
        }
        return array_values(array_unique($methods));
    }

    /** @return list<array<string,mixed>> raw items ({symbol, name, sign, minorUnit}) */
    public function listFiatCurrencies(): array
    {
        return $this->requestList('/v1/currencies/fiat');
    }

    /** @return array<string,mixed> */
    public function fetchJwks(): array
    {
        return $this->request('GET', '/v1/webhook/keys');
    }

    /** @return list<array<string,mixed>> */
    private function requestList(string $path): array
    {
        $items = $this->request('GET', $path)['data'] ?? null;
        if (!is_array($items)) {
            throw new ApiException('unexpected list', 200, 'bad_response');
        }
        return array_values(array_filter($items, 'is_array'));
    }

    /**
     * @param array<string,string> $headers
     * @return array<string,mixed>
     */
    private function request(string $method, string $path, array $headers = [], ?string $body = null): array
    {
        $headers['Accept'] = 'application/json';
        if ($this->token !== '') {
            $headers['Authorization'] = 'Bearer ' . $this->token;
        }
        try {
            $response = $this->http->request($method, $this->environment->apiUrl($path), $headers, $body);
        } catch (TransportException $e) {
            throw new ApiException($e->getMessage(), 0, 'network_error');
        }

        $data = $response->json();
        if ($response->status < 200 || $response->status >= 300) {
            $error = is_array($data['error'] ?? null) ? $data['error'] : [];
            $field = static fn (string $name) => is_string($error[$name] ?? null) ? $error[$name] : '';
            throw new ApiException(
                $field('message') ?: 'HTTP ' . $response->status,
                $response->status,
                $field('code'),
                $field('type'),
                $field('param'),
            );
        }
        if ($data === null) {
            throw new ApiException('not JSON', $response->status, 'bad_response');
        }
        return $data;
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private function expectPayment(array $data): array
    {
        if (!Uuid::isValid($data['id'] ?? null) || !is_string($data['status'] ?? null)) {
            throw new ApiException('unexpected payment object', 200, 'bad_response');
        }
        return $data;
    }
}
