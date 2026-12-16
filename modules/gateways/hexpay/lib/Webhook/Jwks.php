<?php

namespace HexPay\Whmcs\Webhook;

use HexPay\Whmcs\Api\ApiClient;
use HexPay\Whmcs\Api\ApiException;
use HexPay\Whmcs\Db\KeyValueStore;
use HexPay\Whmcs\Environment;
use HexPay\Whmcs\Http\HttpClient;
use HexPay\Whmcs\Support\Jwt;

/**
 * Webhook public keys (JWKS), cached in the database per environment for 6 hours.
 * An unknown kid forces a refresh at most once a minute.
 */
final class Jwks
{
    public const TTL = 21600;
    public const REFRESH_INTERVAL = 60;

    public function __construct(private readonly HttpClient $http, private readonly KeyValueStore $kv)
    {
    }

    /**
     * Ed25519 public key (32 raw bytes) for $kid, null when Hex Pay does not publish it.
     *
     * @throws ApiException when a refresh is needed (stale cache or unknown kid) and fails
     */
    public function publicKey(Environment $env, string $kid): ?string
    {
        $cacheKey = 'jwks:' . $env->value;
        $cached = $this->kv->getWithAge($cacheKey);
        $keys = $cached ? self::parse((array) json_decode($cached['value'], true)) : [];
        $maxAge = isset($keys[$kid]) ? self::TTL : self::REFRESH_INTERVAL;

        if ($cached === null || $cached['age'] >= $maxAge) {
            $jwks = (new ApiClient($this->http, $env, ''))->fetchJwks(); // public endpoint, no token
            $keys = self::parse($jwks);
            if ($keys === []) {
                throw new ApiException('no usable Ed25519 keys in JWKS', 200, 'bad_response');
            }
            $this->kv->set($cacheKey, json_encode($jwks));
        }
        return $keys[$kid] ?? null;
    }

    /** @return array<string,string> kid => raw public key */
    private static function parse(array $jwks): array
    {
        $out = [];
        foreach ((array) ($jwks['keys'] ?? []) as $jwk) {
            $kid = $jwk['kid'] ?? null;
            if (!is_string($kid) || $kid === '' || ($jwk['kty'] ?? '') !== 'OKP' || ($jwk['crv'] ?? '') !== 'Ed25519') {
                continue;
            }
            // `x` is base64url without padding (RFC 8037).
            $raw = is_string($jwk['x'] ?? null) ? Jwt::base64UrlDecode($jwk['x']) : null;
            if ($raw !== null && strlen($raw) === 32) {
                $out[$kid] = $raw;
            }
        }
        return $out;
    }
}
