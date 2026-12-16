<?php

namespace HexPay\Whmcs\Admin;

use HexPay\Whmcs\Api\ApiClient;
use HexPay\Whmcs\Api\ApiException;
use HexPay\Whmcs\Db\KeyValueStore;
use HexPay\Whmcs\Http\HttpClient;
use HexPay\Whmcs\Http\Response;
use HexPay\Whmcs\Platform\Platform;
use HexPay\Whmcs\Settings;
use HexPay\Whmcs\Support\Diagnostics;
use HexPay\Whmcs\Support\Jwt;

/**
 * Payment methods enabled for the store, for the "Payment method" dropdown.
 * assets/settings.js requests them from the settings page (?action=methods) with the
 * environment and token currently in the form, so it works before the first save too.
 */
final class MethodList
{
    private const CACHE_KEY = 'payment_methods';
    private const CHECK_TOKEN = 'Check the API token of your store and that it was issued in this environment. '
        . 'Until then only "Customer choice" is available.';

    public function __construct(
        private readonly HttpClient $http,
        private readonly KeyValueStore $kv,
        private readonly Platform $platform,
        private readonly string $traceId,
    ) {
    }

    /** @param array<string,mixed> $post */
    public function handle(string $method, bool $ajax, array $post): Response
    {
        // The custom header cannot be sent cross-site without CORS, so this also covers CSRF.
        if ($method !== 'POST' || !$ajax || !$this->platform->isAdmin()) {
            return Response::json(403, ['error' => 'forbidden', 'message' => 'Log in to the WHMCS admin area.'], $this->traceId);
        }

        $saved = $this->platform->gatewayParams();
        $environment = is_string($post['environment'] ?? null) ? $post['environment'] : '';
        $token = is_string($post['token'] ?? null) ? trim($post['token']) : '';
        $useSaved = ($post['saved'] ?? '') === '1';
        if ($useSaved) {
            // The field was not edited, so it is empty or masked by WHMCS: use the saved token in the
            // environment it was saved for. Demo keeps a production token without using it.
            $savedFor = $saved['environment'] ?? '';
            $matches = $environment === $savedFor || ($savedFor === 'demo' && $environment === 'production');
            $token = $matches ? (string) ($saved['apiToken'] ?? '') : '';
        } elseif (!Jwt::looksValid($token)) {
            $token = '';
        }
        $settings = Settings::fromParams(['environment' => $environment, 'apiToken' => $token]);
        if (!$settings->hasCredentials()) {
            return $this->checkToken($useSaved);
        }

        try {
            $values = (new ApiClient($this->http, $settings->environment, $settings->token))->listPaymentMethods();
        } catch (ApiException $e) {
            if ($e->isAuth()) {
                return $this->checkToken($useSaved);
            }
            return Response::json(502, ['error' => 'api', 'message' => Diagnostics::hint($e)], $this->traceId);
        }
        sort($values); // the API order changes from request to request
        // Remembered so that hexpay_config() knows the option when WHMCS saves the form.
        $this->kv->set(self::CACHE_KEY, json_encode($values));
        $methods = array_map(static fn (string $value) => ['value' => $value, 'label' => Settings::methodLabel($value)], $values);
        return Response::json(200, ['methods' => $methods], $this->traceId);
    }

    private function checkToken(bool $forgetMethods): Response
    {
        if ($forgetMethods) {
            $this->kv->delete(self::CACHE_KEY); // the saved token does not work: its methods are outdated
        }
        return Response::json(400, ['error' => 'token', 'message' => self::CHECK_TOKEN], $this->traceId);
    }

    /** @return list<string> methods loaded last time */
    public static function cached(KeyValueStore $kv): array
    {
        return (array) json_decode((string) $kv->get(self::CACHE_KEY), true);
    }
}
