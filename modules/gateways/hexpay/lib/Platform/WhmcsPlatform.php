<?php

namespace HexPay\Whmcs\Platform;

use HexPay\Whmcs\Settings;
use WHMCS\Authentication\CurrentUser;

/** Platform backed by the running WHMCS installation. */
final class WhmcsPlatform implements Platform
{
    private ?array $params = null;

    public function gatewayParams(): array
    {
        if ($this->params === null) {
            self::need('getGatewayVariables', 'gatewayfunctions.php');
            $this->params = (array) getGatewayVariables(Settings::GATEWAY);
        }
        return $this->params;
    }

    public function systemUrl(): string
    {
        $url = trim((string) \WHMCS\Config\Setting::getValue('SystemURL'));
        return $url === '' ? '' : rtrim($url, '/') . '/';
    }

    public function whmcsVersion(): string
    {
        return (string) ($GLOBALS['CONFIG']['Version'] ?? '');
    }

    public function currentClientId(): ?int
    {
        $client = (new CurrentUser())->client();
        return $client ? (int) $client->id : null;
    }

    public function isAdmin(): bool
    {
        return (new CurrentUser())->isAuthenticatedAdmin();
    }

    public function csrfToken(): string
    {
        return (string) generate_token('plain');
    }

    public function checkCsrfToken(): bool
    {
        try {
            // Throws (or ends the script, depending on the version) on an invalid token.
            check_token('WHMCS.default');
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    public function addInvoicePayment(int $invoiceId, string $transactionId, string $amount): void
    {
        self::need('addInvoicePayment', 'invoicefunctions.php');
        // Amount is always explicit: an empty amount would make WHMCS close the whole balance.
        addInvoicePayment($invoiceId, $transactionId, $amount, '0', Settings::GATEWAY);
    }

    public function logTransaction(array|string $data, string $status): void
    {
        self::need('logTransaction', 'gatewayfunctions.php');
        logTransaction($this->gatewayParams()['name'] ?? Settings::GATEWAY, $data, $status);
    }

    public function sendAdminEmail(string $subject, string $message): void
    {
        localAPI('SendAdminEmail', [
            'customsubject' => $subject,
            'custommessage' => nl2br(htmlspecialchars($message, ENT_QUOTES, 'UTF-8')),
            'type' => 'system',
        ]);
    }

    public function language(): string
    {
        return (string) ($_SESSION['Language'] ?? $GLOBALS['CONFIG']['Language'] ?? 'english');
    }

    /** WHMCS loads some of its includes only on the pages that use them. */
    private static function need(string $function, string $include): void
    {
        if (!function_exists($function)) {
            require_once ROOTDIR . '/includes/' . $include;
        }
    }
}
