<?php

namespace HexPay\Whmcs\Db;

use HexPay\Whmcs\Support\Clock;
use Illuminate\Database\Connection;

final class PaymentRepository
{
    public function __construct(private readonly Connection $db, private readonly Clock $clock)
    {
    }

    /**
     * @template T
     * @param \Closure(): T $callback
     * @return T
     */
    public function transaction(\Closure $callback): mixed
    {
        return $this->db->transaction($callback);
    }

    public function find(string $paymentId, bool $forUpdate = false): ?PaymentRow
    {
        $q = $this->db->table(Schema::PAYMENTS)->where('payment_id', $paymentId);
        if ($forUpdate) {
            $q->lockForUpdate();
        }
        $row = $q->first();
        return $row ? PaymentRow::fromDb($row) : null;
    }

    /**
     * @param list<string> $states
     * @return list<PaymentRow> newest first
     */
    public function forInvoice(int $invoiceId, array $states, int $limit): array
    {
        return $this->db->table(Schema::PAYMENTS)
            ->where('invoice_id', $invoiceId)
            ->whereIn('state', $states)
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(PaymentRow::fromDb(...))
            ->all();
    }

    /** @param array<string,mixed> $data */
    public function insert(array $data): void
    {
        $now = $this->clock->sqlNow();
        $this->db->table(Schema::PAYMENTS)->insert($data + [
            'state' => PaymentRow::OPEN,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /** @param array<string,mixed> $data */
    public function update(string $paymentId, array $data): void
    {
        $this->db->table(Schema::PAYMENTS)
            ->where('payment_id', $paymentId)
            ->update($data + ['updated_at' => $this->clock->sqlNow()]);
    }

    /**
     * Moves an unfinished payment to manual review. False when it was already final,
     * so that only one of several concurrent processes notifies the admin.
     *
     * @param list<string> $hashes
     */
    public function moveToManualReview(string $paymentId, string $reason, array $hashes): bool
    {
        return $this->db->table(Schema::PAYMENTS)
            ->where('payment_id', $paymentId)
            ->whereIn('state', [PaymentRow::OPEN, PaymentRow::SETTLING])
            ->update([
                'state' => PaymentRow::MANUAL_REVIEW,
                'review_reason' => substr($reason, 0, 255),
                'tx_hashes' => $hashes ? json_encode($hashes) : null,
                'updated_at' => $this->clock->sqlNow(),
            ]) > 0;
    }

    public function setRemoteStatus(string $paymentId, string $status): void
    {
        $this->update($paymentId, ['remote_status' => $status, 'last_polled_at' => $this->clock->sqlNow()]);
    }

    /** Payments moved to manual review since $since (SQL datetime, UTC). */
    public function countManualReviewSince(string $since): int
    {
        return $this->db->table(Schema::PAYMENTS)
            ->where('state', PaymentRow::MANUAL_REVIEW)
            ->where('updated_at', '>=', $since)
            ->count();
    }
}
