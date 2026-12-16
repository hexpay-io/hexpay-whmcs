<?php

namespace HexPay\Whmcs\Webhook;

use HexPay\Whmcs\Api\ApiException;
use HexPay\Whmcs\Db\KeyValueStore;
use HexPay\Whmcs\Db\PaymentRepository;
use HexPay\Whmcs\Environment;
use HexPay\Whmcs\Http\Response;
use HexPay\Whmcs\Payment\SettleOutcome;
use HexPay\Whmcs\Payment\Settlement;
use HexPay\Whmcs\Support\Clock;
use HexPay\Whmcs\Support\Diagnostics;
use HexPay\Whmcs\Support\Logger;
use HexPay\Whmcs\Support\Runtime;
use HexPay\Whmcs\Support\Uuid;

/**
 * Hex Pay `completed` webhook.
 *
 * Response codes follow Hex Pay retry semantics (any non-2xx is retried):
 *  - 4xx: forged or malformed request (bad signature, stale signAt, unknown kid);
 *  - 5xx: temporary failure on our side (database, JWKS or API unavailable,
 *         our payment row not written yet): Hex Pay should deliver again;
 *  - 200: processed, duplicate, final manual review, or not our payment.
 */
final class WebhookHandler
{
    public const MAX_BODY_BYTES = 65536;
    /**
     * Allowed |now - signAt|. Wide enough for an inaccurate server clock; a replay within
     * the window is harmless, since settlement is idempotent and re-checks with the API.
     */
    public const MAX_CLOCK_DIFF_SECONDS = 300;

    public function __construct(
        private readonly PaymentRepository $payments,
        private readonly KeyValueStore $kv,
        private readonly Environment $currentEnv,
        private readonly Jwks $jwks,
        private readonly Settlement $settlement,
        private readonly Logger $logger,
        private readonly Clock $clock,
    ) {
    }

    /** @param array<string,string> $headers lower-cased header names */
    public function handle(string $method, string $rawBody, array $headers): Response
    {
        $trace = $this->logger->traceId;

        if ($method !== 'POST') {
            return Response::json(405, ['error' => 'method_not_allowed'], $trace);
        }
        if (strlen($rawBody) > self::MAX_BODY_BYTES) {
            return $this->reject(413, 'body_too_large', 'Webhook body exceeds 64 KB');
        }

        $signature = $headers['x-signature'] ?? '';
        $kid = $headers['x-signature-kid'] ?? '';
        if ($signature === '' || $kid === '' || strlen($kid) > 128) {
            return $this->reject(400, 'missing_signature', 'X-Signature or X-Signature-Kid header is missing');
        }

        // Parsed only to pick the environment's key set; nothing is trusted before verification.
        $data = json_decode($rawBody, true, 16);
        $paymentId = is_array($data) && is_array($data['payload'] ?? null) ? ($data['payload']['paymentId'] ?? null) : null;
        if (!Uuid::isValid($paymentId)) {
            return $this->reject(400, 'bad_payload', 'Webhook body is not a valid Hex Pay payload');
        }

        try {
            $row = $this->payments->find($paymentId);
        } catch (\Throwable $e) {
            $this->logger->log('Error', 'Webhook: database unavailable', ['payment_id' => $paymentId, 'error' => $e->getMessage()]);
            return Response::json(503, ['error' => 'temporarily_unavailable'], $trace);
        }

        try {
            $publicKey = $this->jwks->publicKey($row?->environment() ?? $this->currentEnv, $kid);
        } catch (\Throwable $e) {
            $this->logger->log('Error', 'Webhook: signing keys unavailable, Hex Pay will retry', ['payment_id' => $paymentId]
                + ($e instanceof ApiException ? Diagnostics::context($e) : ['error' => $e->getMessage()]));
            return Response::json(500, ['error' => 'jwks_unavailable'], $trace);
        }
        if ($publicKey === null) {
            return $this->reject(401, 'unknown_kid', 'Webhook signed with unknown key id ' . substr($kid, 0, 64), $paymentId);
        }
        if (!SignatureVerifier::verify($rawBody, $signature, $publicKey)) {
            return $this->reject(401, 'bad_signature', 'Webhook signature is invalid', $paymentId);
        }

        // Verified from here on.
        $signAt = Clock::parseRfc3339($data['signAt'] ?? null);
        if ($signAt === null) {
            return $this->reject(400, 'bad_sign_at', 'signAt is missing or malformed', $paymentId);
        }
        $age = $this->clock->now()->getTimestamp() - $signAt->getTimestamp();
        if (abs($age) > self::MAX_CLOCK_DIFF_SECONDS) {
            return $this->reject(401, 'stale', 'signAt is ' . $age . 's off; check the server clock (NTP) if this repeats', $paymentId);
        }

        $payload = $data['payload'];
        if (($payload['status'] ?? null) !== 'completed') {
            $this->logger->log('Info', 'Webhook ignored: status is not completed', ['payment_id' => $paymentId]);
            return Response::json(200, ['result' => 'ignored'], $trace);
        }

        if ($row === null) {
            $metadata = is_array($payload['metadata'] ?? null) ? $payload['metadata'] : [];
            $ours = ($metadata['integration'] ?? null) === 'whmcs'
                && is_string($metadata['install_id'] ?? null)
                && hash_equals($this->kv->installId(), $metadata['install_id']);
            if ($ours) {
                // Our payment whose row is not stored yet (or the insert failed): ask for redelivery.
                $this->logger->log('Info', 'Webhook for a payment not stored yet; asking Hex Pay to retry', ['payment_id' => $paymentId]);
                return Response::json(503, ['error' => 'payment_not_stored_yet'], $trace);
            }
            $this->logger->log('Info', 'Webhook ignored: payment does not belong to this WHMCS', ['payment_id' => $paymentId]);
            return Response::json(200, ['result' => 'not_ours'], $trace);
        }

        $outcome = $this->settlement->settle($paymentId, 'webhook');
        return $outcome === SettleOutcome::Retry
            ? Response::json(503, ['error' => 'retry_later'], $trace)
            : Response::json(200, ['result' => $outcome->value], $trace);
    }

    private function reject(int $status, string $code, string $message, ?string $paymentId = null): Response
    {
        $this->logger->log('Rejected', 'Webhook rejected: ' . $message, array_filter(['payment_id' => $paymentId, 'code' => $code]));
        return Response::json($status, ['error' => $code], $this->logger->traceId);
    }

    /**
     * Request headers with lower-cased names: getallheaders() when available,
     * $_SERVER otherwise.
     *
     * @return array<string,string>
     */
    public static function requestHeaders(): array
    {
        $out = [];
        $raw = Runtime::available('getallheaders') ? getallheaders() : [];
        foreach ($raw as $name => $value) {
            $out[strtolower((string) $name)] = (string) $value;
        }
        foreach ($_SERVER as $key => $value) {
            if (is_string($key) && str_starts_with($key, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr($key, 5)));
                $out[$name] ??= (string) $value;
            }
        }
        return $out;
    }

    /** Reads at most MAX_BODY_BYTES + 1 bytes of the raw request body. */
    public static function readBody(): string
    {
        return (string) @file_get_contents('php://input', false, null, 0, self::MAX_BODY_BYTES + 1);
    }
}
