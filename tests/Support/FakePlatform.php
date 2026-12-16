<?php

namespace HexPay\Whmcs\Tests\Support;

use HexPay\Whmcs\Platform\Platform;
use Illuminate\Database\Connection;

/**
 * In-memory WHMCS. addInvoicePayment() mimics WHMCS: inserts into tblaccounts
 * and marks the invoice Paid once the balance reaches zero.
 */
final class FakePlatform implements Platform
{
    /** @var list<array{status:string,data:mixed}> */
    public array $log = [];
    /** @var list<array{subject:string,message:string}> */
    public array $emails = [];
    /** @var list<array{invoice:int,transid:string,amount:string}> */
    public array $payments = [];

    public array $params;
    public string $systemUrl = 'https://billing.example.com/';
    public ?int $clientId = 1;
    public bool $csrfValid = true;
    public bool $admin = false;
    public ?\Throwable $failAddPayment = null;

    public function __construct(private readonly Connection $db, array $params = [])
    {
        $this->params = $params;
    }

    public function gatewayParams(): array
    {
        return $this->params;
    }

    public function systemUrl(): string
    {
        return $this->systemUrl;
    }

    public function whmcsVersion(): string
    {
        return '8.13.1-release.1';
    }

    public function currentClientId(): ?int
    {
        return $this->clientId;
    }

    public function isAdmin(): bool
    {
        return $this->admin;
    }

    public function csrfToken(): string
    {
        return 'csrf-token-123';
    }

    public function checkCsrfToken(): bool
    {
        return $this->csrfValid;
    }

    public function addInvoicePayment(int $invoiceId, string $transactionId, string $amount): void
    {
        if ($this->failAddPayment) {
            throw $this->failAddPayment;
        }
        if ($amount === '' || !is_numeric($amount)) {
            throw new \LogicException('addInvoicePayment called without an explicit amount');
        }
        $this->payments[] = ['invoice' => $invoiceId, 'transid' => $transactionId, 'amount' => $amount];
        $this->db->table('tblaccounts')->insert([
            'userid' => (int) $this->db->table('tblinvoices')->where('id', $invoiceId)->value('userid'),
            'gateway' => 'hexpay',
            'date' => gmdate('Y-m-d H:i:s'),
            'description' => 'Invoice Payment',
            'amountin' => $amount,
            'amountout' => '0',
            'fees' => '0',
            'transid' => $transactionId,
            'invoiceid' => $invoiceId,
        ]);
        $total = (string) $this->db->table('tblinvoices')->where('id', $invoiceId)->value('total');
        $paid = (string) $this->db->table('tblaccounts')->where('invoiceid', $invoiceId)->sum('amountin');
        if (bccomp($paid, $total, 2) >= 0) {
            $this->db->table('tblinvoices')->where('id', $invoiceId)->update(['status' => 'Paid']);
        }
    }

    public function logTransaction(array|string $data, string $status): void
    {
        $this->log[] = ['status' => $status, 'data' => $data];
    }

    public function sendAdminEmail(string $subject, string $message): void
    {
        $this->emails[] = ['subject' => $subject, 'message' => $message];
    }

    public function language(): string
    {
        return 'english';
    }

    public function logText(): string
    {
        return json_encode($this->log, JSON_UNESCAPED_SLASHES) ?: '';
    }

    /** @return list<array{status:string,data:mixed}> */
    public function logsWithStatus(string $status): array
    {
        return array_values(array_filter($this->log, static fn ($e) => $e['status'] === $status));
    }
}
