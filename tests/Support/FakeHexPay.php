<?php

namespace HexPay\Whmcs\Tests\Support;

use HexPay\Whmcs\Http\HttpClient;
use HexPay\Whmcs\Http\HttpResponse;
use HexPay\Whmcs\Http\TransportException;
use HexPay\Whmcs\Support\Uuid;

/**
 * In-memory Hex Pay API following product-docs/oapi.yaml: payments, statuses,
 * idempotency, payment methods, JWKS and signed webhooks.
 */
final class FakeHexPay implements HttpClient
{
    /** @var array<string,array<string,mixed>> */
    public array $payments = [];
    /** @var array<string,string> idempotency key => payment id */
    private array $idempotency = [];
    /** @var list<array{method:string,url:string,headers:array,body:?string}> */
    public array $requests = [];
    /** @var array<string,list<int|string>> path regex => queued failures (HTTP status or "network") */
    private array $failures = [];
    /** @var array<string,string> kid => secret key */
    private array $keys = [];
    /** @var list<string> kids published in JWKS */
    public array $published = [];
    public string $checkoutHost = 'payment.hexpay.io';
    /** @var list<array{coin:string,chain:string}> */
    public array $methods = [['coin' => 'USDT', 'chain' => 'TON'], ['coin' => 'TON', 'chain' => 'TON']];
    /** Simulate "created but response lost": the next create stores the payment, then fails. */
    public bool $loseNextCreateResponse = false;
    /**
     * GET /v1/currencies/fiat answer ({symbol, name, sign, minorUnit}), EUR and USD like Demo;
     * null = endpoint not deployed (404). POST /v1/payments accepts only these fiats.
     *
     * @var list<array<string,mixed>>|null
     */
    public ?array $fiats = [
        ['symbol' => 'EUR', 'name' => 'Euro', 'sign' => '€', 'minorUnit' => 2],
        ['symbol' => 'USD', 'name' => 'US Dollar', 'sign' => '$', 'minorUnit' => 2],
    ];

    /** A well-formed token that the API answers with 401. */
    public ?string $revokedToken = null;

    public function __construct()
    {
        $this->addKey('key-1', str_repeat("\x01", 32));
    }

    public function addKey(string $kid, string $seed, bool $publish = true): void
    {
        $pair = sodium_crypto_sign_seed_keypair($seed);
        $this->keys[$kid] = sodium_crypto_sign_secretkey($pair);
        if ($publish) {
            $this->published[] = $kid;
        }
    }

    public function publicKey(string $kid): string
    {
        return sodium_crypto_sign_publickey_from_secretkey($this->keys[$kid]);
    }

    public function fail(string $pathRegex, int|string $statusOrNetwork, int $times = 1): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->failures[$pathRegex][] = $statusOrNetwork;
        }
    }

    public function count(string $method, string $pathRegex): int
    {
        return count(array_filter($this->requests, static fn ($r) => $r['method'] === $method
            && preg_match($pathRegex, (string) parse_url($r['url'], PHP_URL_PATH))));
    }

    public function request(string $method, string $url, array $headers = [], ?string $body = null): HttpResponse
    {
        $this->requests[] = compact('method', 'url', 'headers', 'body');
        $path = (string) parse_url($url, PHP_URL_PATH);

        foreach ($this->failures as $regex => $queue) {
            if ($queue && preg_match($regex, $path)) {
                $failure = array_shift($this->failures[$regex]);
                if ($failure === 'network') {
                    throw new TransportException('curl 28: timeout');
                }
                return $this->error((int) $failure, 'api_error', 'internal_error', 'Injected failure');
            }
        }

        if ($path === '/v1/webhook/keys') {
            $keys = [];
            foreach ($this->published as $kid) {
                $keys[] = [
                    'kid' => $kid,
                    'kty' => 'OKP',
                    'crv' => 'Ed25519',
                    'x' => rtrim(strtr(base64_encode($this->publicKey($kid)), '+/', '-_'), '='),
                ];
            }
            return new HttpResponse(200, json_encode(['keys' => $keys]));
        }

        // Demo is open, like the real one.
        $open = str_starts_with($url, 'https://api.demo.hexpay.io/');
        if (!$open && !str_starts_with($headers['Authorization'] ?? '', 'Bearer ')) {
            return $this->error(401, 'authentication_error', 'auth_missing', 'Missing authorization token');
        }
        if (($headers['Authorization'] ?? '') === 'Bearer revoked'
            || ($this->revokedToken !== null && $headers['Authorization'] === 'Bearer ' . $this->revokedToken)) {
            return $this->error(401, 'authentication_error', 'auth_invalid', 'Invalid authentication token');
        }

        if ($method === 'GET' && $path === '/v1/payment-methods') {
            return new HttpResponse(200, json_encode(['data' => array_map(static fn ($m) => [
                'id' => Uuid::v4(),
                'coin' => ['name' => $m['coin'], 'symbol' => $m['coin'], 'imgUrl' => 'https://assets.hexpay.io/x.svg'],
                'chain' => ['name' => $m['chain'], 'symbol' => $m['chain'], 'imgUrl' => 'https://assets.hexpay.io/x.svg'],
            ], $this->methods)]));
        }

        if ($method === 'GET' && $path === '/v1/currencies/fiat' && $this->fiats !== null) {
            return new HttpResponse(200, json_encode(['data' => $this->fiats]));
        }

        if ($method === 'POST' && $path === '/v1/payments') {
            return $this->create($headers, (string) $body);
        }

        if (preg_match('#^/v1/payments/([0-9a-f-]{36})(/status)?$#', $path, $m)) {
            $payment = $this->payments[$m[1]] ?? null;
            if ($payment === null) {
                return $this->error(404, 'not_found_error', 'payment_not_found', 'Payment not found');
            }
            $this->tick($m[1]);
            $payment = $this->payments[$m[1]];
            return new HttpResponse(200, json_encode(!empty($m[2]) ? ['status' => $payment['status']] : $payment));
        }

        return $this->error(404, 'not_found_error', 'not_found', 'Not found');
    }

    private function create(array $headers, string $body): HttpResponse
    {
        $req = json_decode($body, true);
        $key = $headers['X-Idempotency-Key'] ?? null;
        if ($key !== null && isset($this->idempotency[$key])) {
            return new HttpResponse(201, json_encode($this->payments[$this->idempotency[$key]]));
        }
        $fiats = array_column($this->fiats ?? [], 'symbol');
        if (!in_array($req['currency'] ?? '', array_merge($fiats, ['TON', 'USDT']), true)) {
            return $this->error(400, 'invalid_request_error', 'unsupported_currency', 'The specified currency is not supported', 'currency');
        }
        $id = Uuid::v4();
        $now = time();
        $preselected = isset($req['paymentOptions']['methods'][0]);
        $payment = [
            'id' => $id,
            'status' => $preselected ? 'pending' : 'created',
            'orderId' => $req['orderId'] ?? null,
            'amount' => $req['amount'],
            'currency' => $req['currency'],
            'checkoutUrl' => 'https://' . $this->checkoutHost . '/' . $id,
            'metadata' => $req['metadata'] ?? null,
            'timer' => [
                'createdAt' => gmdate('Y-m-d\TH:i:s\Z', $now),
                'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', $now + (int) ($req['ttl'] ?? 3600)),
            ],
            '_request' => $req,
        ];
        if ($preselected) {
            $payment['paymentDetails'] = $this->details($req['amount']);
        }
        $this->payments[$id] = $payment;
        if ($key !== null) {
            $this->idempotency[$key] = $id;
        }
        if ($this->loseNextCreateResponse) {
            $this->loseNextCreateResponse = false;
            throw new TransportException('curl 28: response lost');
        }
        return new HttpResponse(201, json_encode($payment));
    }

    /** Marks the payment completed (the customer paid). Works for expired payments too (late payment). */
    public function complete(string $id, string $txHash = 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2'): void
    {
        $p = &$this->payments[$id];
        $p['status'] = 'completed';
        $p['paymentDetails'] = ($p['paymentDetails'] ?? $this->details($p['amount'])) + ['transactionSignatures' => [$txHash]];
        $p['timer']['paidAt'] = gmdate('Y-m-d\TH:i:s\Z');
    }

    public function setStatus(string $id, string $status): void
    {
        $this->payments[$id]['status'] = $status;
    }

    /**
     * Signed webhook as Hex Pay sends it.
     *
     * @return array{0:string,1:array<string,string>} [raw body, lower-cased headers]
     */
    public function webhook(string $paymentId, string $signAt, string $kid = 'key-1', ?array $metadata = null): array
    {
        $p = $this->payments[$paymentId] ?? null;
        $body = json_encode([
            'payload' => [
                'paymentId' => $paymentId,
                'status' => 'completed',
                'orderId' => $p['orderId'] ?? null,
                'metadata' => $metadata ?? ($p['metadata'] ?? null),
            ],
            'signAt' => $signAt,
        ], JSON_UNESCAPED_SLASHES);
        return [$body, $this->sign($body, $kid)];
    }

    /** @return array<string,string> */
    public function sign(string $body, string $kid = 'key-1'): array
    {
        return [
            'content-type' => 'application/json',
            'x-signature' => base64_encode(sodium_crypto_sign_detached($body, $this->keys[$kid])),
            'x-signature-kid' => $kid,
        ];
    }

    private function tick(string $id): void
    {
        // Payments past expiresAt become expired unless already final.
        $p = $this->payments[$id];
        if (in_array($p['status'], ['created', 'pending'], true) && strtotime($p['timer']['expiresAt']) < time()) {
            $this->payments[$id]['status'] = 'expired';
        }
    }

    private function details(string $amount): array
    {
        return [
            'address' => 'UQBf_DO8wsBddOcMnGEOyREEHPPKMBL2F26GQFOV7FQdYY_a',
            'coinAmount' => bcadd($amount, '0.04', 2),
            'coin' => ['name' => 'Tether', 'symbol' => 'USDT', 'imgUrl' => 'https://assets.hexpay.io/coins/usdt.svg'],
            'chain' => ['name' => 'TON', 'symbol' => 'TON', 'imgUrl' => 'https://assets.hexpay.io/chains/ton.svg'],
        ];
    }

    private function error(int $status, string $type, string $code, string $message, ?string $param = null): HttpResponse
    {
        return new HttpResponse($status, json_encode(['error' => array_filter(compact('type', 'message', 'code', 'param'))]));
    }
}
