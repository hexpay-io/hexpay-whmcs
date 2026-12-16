<?php

namespace HexPay\Whmcs\Payment;

use HexPay\Whmcs\Api\ApiClient;
use HexPay\Whmcs\Api\ApiException;
use HexPay\Whmcs\Db\KeyValueStore;
use HexPay\Whmcs\Environment;
use HexPay\Whmcs\Support\Diagnostics;

/**
 * Fiat currencies Hex Pay accepts (GET /v1/currencies/fiat), cached per environment.
 *
 * - Refreshed once a day and on settings save.
 * - A failed refresh is retried at most every 15 minutes, so a down API does not slow down
 *   every checkout page; meanwhile the last known list stays in use.
 * - There is no built-in list: until Hex Pay has answered once, no currency is payable.
 */
final class FiatCatalog
{
    public const TTL = 86400;
    public const RETRY_INTERVAL = 900;

    /** @var array<string,int>|null per-request memo */
    private ?array $memo = null;
    private readonly string $env;

    public function __construct(private readonly ApiClient $api, private readonly KeyValueStore $kv)
    {
        $this->env = $api->environment->value;
    }

    /** @return array<string,int> symbol => minor unit (decimal places), sorted by symbol */
    public function currencies(): array
    {
        return $this->memo ??= $this->load();
    }

    /** @param array<string,int> $list normalized list */
    public static function save(KeyValueStore $kv, Environment $env, array $list): void
    {
        $kv->set('fiat:' . $env->value, json_encode($list));
        $kv->delete('fiat_error:' . $env->value);
    }

    /** Admin hint from the last failed fetch, '' when the last fetch worked. */
    public function lastError(): string
    {
        return (string) $this->kv->get('fiat_error:' . $this->env);
    }

    /** Makes the next request refetch (Hex Pay rejected a currency the cache said it accepts). */
    public function forget(): void
    {
        $this->kv->delete('fiat:' . $this->env);
        $this->kv->resetThrottle('fiat_fetch:' . $this->env);
        $this->memo = null;
    }

    public function accepts(string $code): bool
    {
        return isset($this->currencies()[strtoupper($code)]);
    }

    /** Decimal places of an accepted currency. */
    public function minorUnit(string $code): int
    {
        return $this->currencies()[$code];
    }

    /** "EUR, RUB or USD" for admin hints, '' when the list is not known yet. */
    public function describe(): string
    {
        $codes = array_keys($this->currencies());
        $last = array_pop($codes);
        return $codes ? implode(', ', $codes) . ' or ' . $last : (string) $last;
    }

    /**
     * @param array<mixed> $items `data` of the API response
     * @return array<string,int>
     */
    public static function normalize(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            $symbol = $item['symbol'] ?? null;
            $minor = $item['minorUnit'] ?? null;
            // ISO 4217 code; minor units 0-4 cover every currency in use (JPY 0, USD 2, KWD 3, CLF 4).
            if (is_string($symbol) && preg_match('/^[A-Z]{3}$/D', $symbol) && is_int($minor) && $minor >= 0 && $minor <= 4) {
                $out[$symbol] = $minor;
            }
        }
        ksort($out);
        return $out;
    }

    /** @return array<string,int> */
    private function load(): array
    {
        $cached = $this->kv->getWithAge('fiat:' . $this->env);
        $list = $cached ? (array) json_decode($cached['value'], true) : [];
        if ($cached && $cached['age'] < self::TTL) {
            return $list;
        }
        if ($this->kv->throttle('fiat_fetch:' . $this->env, self::RETRY_INTERVAL)) {
            try {
                $fresh = self::normalize($this->api->listFiatCurrencies());
                if ($fresh === []) {
                    throw new ApiException('no usable fiat currencies', 200, 'bad_response');
                }
                self::save($this->kv, $this->api->environment, $fresh);
                return $fresh;
            } catch (ApiException $e) {
                $this->kv->set('fiat_error:' . $this->env, Diagnostics::hint($e));
            }
        }
        return $list;
    }
}
