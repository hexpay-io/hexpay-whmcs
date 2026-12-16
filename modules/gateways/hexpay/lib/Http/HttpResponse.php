<?php

namespace HexPay\Whmcs\Http;

final class HttpResponse
{
    public function __construct(public readonly int $status, public readonly string $body)
    {
    }

    /** @return array<string,mixed>|null */
    public function json(): ?array
    {
        if ($this->body === '') {
            return null;
        }
        // Big integers stay strings; amounts are strings in the API anyway.
        $data = json_decode($this->body, true, 64, JSON_BIGINT_AS_STRING);
        return is_array($data) ? $data : null;
    }
}
