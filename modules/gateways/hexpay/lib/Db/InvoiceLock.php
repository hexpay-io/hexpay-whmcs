<?php

namespace HexPay\Whmcs\Db;

use Illuminate\Database\Connection;

/**
 * Serialises payment creation per invoice with a MySQL named lock. Unlike
 * SELECT ... FOR UPDATE it does not block the invoice row, so a slow API call never holds
 * up WHMCS itself. MySQL releases the lock when the connection closes.
 */
final class InvoiceLock
{
    public function __construct(private readonly Connection $db)
    {
    }

    public function acquire(int $invoiceId, int $timeoutSeconds): bool
    {
        $row = $this->db->selectOne('SELECT GET_LOCK(?, ?) AS acquired', [$this->name($invoiceId), $timeoutSeconds]);
        return (int) $row->acquired === 1;
    }

    public function release(int $invoiceId): void
    {
        $this->db->selectOne('SELECT RELEASE_LOCK(?) AS released', [$this->name($invoiceId)]);
    }

    /** Lock names are server-wide, so the name includes the database (several WHMCS on one server). */
    private function name(int $invoiceId): string
    {
        return 'hexpay_' . substr(md5((string) $this->db->getDatabaseName()), 0, 12) . '_invoice_' . $invoiceId;
    }
}
