<?php

namespace HexPay\Whmcs\Support;

use HexPay\Whmcs\Platform\Platform;

/**
 * Gateway Log writer. Every entry carries the request trace id; the API token
 * and anything that looks like a bearer token is masked to its last 4 characters.
 */
final class Logger
{
    /** Short random id that links log entries with the webhook response. */
    public readonly string $traceId;

    public function __construct(private readonly Platform $platform, private readonly string $token)
    {
        $this->traceId = bin2hex(random_bytes(8));
    }

    /** @param array<string,mixed> $data */
    public function log(string $status, string $message, array $data = []): void
    {
        $entry = ['trace_id' => $this->traceId, 'message' => $message] + $data;
        try {
            $this->platform->logTransaction($this->sanitize($entry), $status);
        } catch (\Throwable) {
            // Logging must never break payment processing.
        }
    }

    private function sanitize(mixed $value): mixed
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = is_string($k) && preg_match('/token|authorization|secret|password/i', $k) && is_string($v)
                    ? Jwt::mask($v)
                    : $this->sanitize($v);
            }
            return $out;
        }
        if (!is_string($value)) {
            return $value;
        }
        if ($this->token !== '' && str_contains($value, $this->token)) {
            $value = str_replace($this->token, Jwt::mask($this->token), $value);
        }
        // Any other JWT-looking string.
        return (string) preg_replace_callback(
            '/eyJ[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]{5,}/',
            static fn (array $m) => Jwt::mask($m[0]),
            $value,
        );
    }
}
