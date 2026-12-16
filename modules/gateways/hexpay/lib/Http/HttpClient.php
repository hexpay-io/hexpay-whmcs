<?php

namespace HexPay\Whmcs\Http;

interface HttpClient
{
    /**
     * @param array<string,string> $headers
     * @throws TransportException on network errors and timeouts
     */
    public function request(string $method, string $url, array $headers = [], ?string $body = null): HttpResponse;
}
