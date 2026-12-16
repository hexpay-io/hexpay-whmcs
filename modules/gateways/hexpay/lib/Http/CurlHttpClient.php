<?php

namespace HexPay\Whmcs\Http;

use HexPay\Whmcs\Support\Runtime;

final class CurlHttpClient implements HttpClient
{
    private const TIMEOUT_SECONDS = 10;
    private const CONNECT_TIMEOUT_SECONDS = 5;
    private const MAX_RESPONSE_BYTES = 1048576;

    public function request(string $method, string $url, array $headers = [], ?string $body = null): HttpResponse
    {
        if (!Runtime::curlUsable()) {
            throw new TransportException('PHP curl is not available (extension missing or curl functions disabled)');
        }

        $buffer = '';
        $ch = curl_init($url);
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_USERAGENT => 'hexpay-whmcs/' . HEXPAY_MODULE_VERSION,
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$buffer): int {
                if (strlen($buffer) + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                    return 0; // aborts the transfer
                }
                $buffer .= $chunk;
                return strlen($chunk);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        $errno = curl_errno($ch);
        unset($ch); // curl_close() is a no-op since PHP 8.0 and deprecated in 8.5

        if ($ok === false || $status === 0) {
            throw new TransportException(sprintf('HTTP request failed (curl %d: %s)', $errno, $error));
        }

        return new HttpResponse($status, $buffer);
    }
}
