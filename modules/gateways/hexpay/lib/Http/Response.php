<?php

namespace HexPay\Whmcs\Http;

/** Response produced by a handler; the entry script sends it. */
final class Response
{
    /** @param array<string,string> $headers */
    public function __construct(
        public readonly int $status,
        public readonly string $body = '',
        public readonly array $headers = [],
    ) {
    }

    public static function json(int $status, array $data, string $traceId): self
    {
        return new self($status, (string) json_encode($data + ['traceId' => $traceId]), [
            'Content-Type' => 'application/json',
            'Cache-Control' => 'no-store',
            'X-Hexpay-Trace-Id' => $traceId,
        ]);
    }

    public static function redirect(string $url, string $traceId = ''): self
    {
        $headers = ['Location' => $url, 'Cache-Control' => 'no-store'];
        if ($traceId !== '') {
            $headers['X-Hexpay-Trace-Id'] = $traceId;
        }
        return new self(303, '', $headers);
    }

    public function send(): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            foreach ($this->headers as $name => $value) {
                header($name . ': ' . str_replace(["\r", "\n"], '', $value));
            }
        }
        echo $this->body;
    }
}
