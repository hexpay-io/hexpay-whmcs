<?php

namespace HexPay\Whmcs\Db;

use HexPay\Whmcs\Support\Money;
use Illuminate\Database\Connection;

/** WHMCS invoices, currencies and transactions. */
final class InvoiceRepository
{
    public function __construct(private readonly Connection $db)
    {
    }

    public function find(int $invoiceId, bool $forUpdate = false): ?Invoice
    {
        $q = $this->db->table('tblinvoices')->where('id', $invoiceId);
        if ($forUpdate) {
            $q->lockForUpdate();
        }
        $inv = $q->first(['id', 'userid', 'status', 'total', 'paymentmethod']);
        if (!$inv) {
            return null;
        }

        $currency = $this->clientCurrency((int) $inv->userid);
        $balance = Money::round(Money::fromDb($inv->total));
        foreach ($this->db->table('tblaccounts')->where('invoiceid', $invoiceId)->get(['amountin', 'amountout']) as $tx) {
            $balance = Money::sub($balance, Money::fromDb($tx->amountin));
            $balance = Money::add($balance, Money::fromDb($tx->amountout));
        }

        return new Invoice(
            (int) $inv->id,
            (int) $inv->userid,
            (string) $inv->status,
            $balance,
            (string) $inv->paymentmethod,
            (string) ($currency->code ?? ''),
            Money::fromDb($currency->rate ?? '1'),
        );
    }

    /** @return object{id:int,code:string,rate:string}|null */
    public function currency(int $currencyId): ?object
    {
        return $this->db->table('tblcurrencies')->where('id', $currencyId)->first(['id', 'code', 'rate']);
    }

    /**
     * Any gateway counts: an admin may record the payment under another one. Used instead of
     * checkCbTransID(), which ends the script on a duplicate.
     */
    public function transactionExists(string $transactionId): bool
    {
        return $this->db->table('tblaccounts')->where('transid', $transactionId)->exists();
    }

    /** Appends a line to the invoice notes. */
    public function appendNote(int $invoiceId, string $line): void
    {
        $current = (string) $this->db->table('tblinvoices')->where('id', $invoiceId)->value('notes');
        $notes = $current === '' ? $line : rtrim($current) . "\n" . $line;
        $this->db->table('tblinvoices')->where('id', $invoiceId)->update(['notes' => $notes]);
    }

    public function clientCurrencyCode(int $clientId): string
    {
        return (string) ($this->clientCurrency($clientId)->code ?? '');
    }

    private function clientCurrency(int $clientId): ?object
    {
        $currencyId = (int) $this->db->table('tblclients')->where('id', $clientId)->value('currency');
        $currency = $currencyId ? $this->currency($currencyId) : null;
        return $currency ?? $this->db->table('tblcurrencies')->where('default', 1)->first(['id', 'code', 'rate']);
    }
}
