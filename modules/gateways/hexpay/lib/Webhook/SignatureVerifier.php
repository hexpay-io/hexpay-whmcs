<?php

namespace HexPay\Whmcs\Webhook;

/** Ed25519 verification of the raw webhook body. */
final class SignatureVerifier
{
    /**
     * @param string $rawBody   exact bytes of php://input, never re-encoded JSON
     * @param string $signature X-Signature header: standard base64 with padding
     * @param string $publicKey 32-byte Ed25519 public key
     */
    public static function verify(string $rawBody, string $signature, string $publicKey): bool
    {
        $sig = base64_decode(trim($signature), true);
        if ($sig === false || strlen($sig) !== 64 || strlen($publicKey) !== 32) {
            return false;
        }
        try {
            return sodium_crypto_sign_verify_detached($sig, $rawBody, $publicKey);
        } catch (\Throwable) {
            return false;
        }
    }
}
