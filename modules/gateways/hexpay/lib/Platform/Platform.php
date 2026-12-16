<?php

namespace HexPay\Whmcs\Platform;

/**
 * Everything the module needs from WHMCS besides the database.
 * The real implementation calls WHMCS functions; tests use a fake.
 */
interface Platform
{
    /** @return array<string,mixed> getGatewayVariables('hexpay') */
    public function gatewayParams(): array;

    /** Configured System URL with a trailing slash. */
    public function systemUrl(): string;

    public function whmcsVersion(): string;

    /** Client id of the logged-in client, null for guests. */
    public function currentClientId(): ?int;

    /** True when the request comes from a logged-in WHMCS admin. */
    public function isAdmin(): bool;

    public function csrfToken(): string;

    public function checkCsrfToken(): bool;

    /** Credits the invoice. $amount is a decimal string in the invoice currency. */
    public function addInvoicePayment(int $invoiceId, string $transactionId, string $amount): void;

    /** Writes to the Gateway Log (Billing > Gateway Log). */
    public function logTransaction(array|string $data, string $status): void;

    public function sendAdminEmail(string $subject, string $message): void;

    /** Client area language, e.g. "english". */
    public function language(): string;
}
