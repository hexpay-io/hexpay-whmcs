<?php

namespace HexPay\Whmcs\Db;

use HexPay\Whmcs\Support\Clock;
use HexPay\Whmcs\Support\Uuid;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;

/**
 * Module tables. Checked on every request (one query), created or migrated when the stored
 * schema version is older. Never dropped.
 */
final class Schema
{
    public const PAYMENTS = 'mod_hexpay_payments';
    public const KV = 'mod_hexpay_kv';
    public const VERSION = 1;

    private readonly KeyValueStore $kv;

    public function __construct(private readonly Connection $db)
    {
        $this->kv = new KeyValueStore($db, new Clock());
    }

    public function migrate(): void
    {
        try {
            if ((int) $this->kv->get('schema_version') >= self::VERSION) {
                return;
            }
        } catch (QueryException) {
            // No tables yet.
        }

        $schema = $this->db->getSchemaBuilder();

        if (!$schema->hasTable(self::KV)) {
            $schema->create(self::KV, function (Blueprint $t) {
                $t->string('k', 64)->primary();
                $t->mediumText('v')->nullable();
                $t->dateTime('updated_at')->nullable();
            });
        }

        $this->kv->add('install_id', Uuid::v4());

        if (!$schema->hasTable(self::PAYMENTS)) {
            $schema->create(self::PAYMENTS, function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->string('payment_id', 64)->unique();
                $t->unsignedInteger('invoice_id')->index();
                $t->string('fingerprint', 128);
                // open | settling | settled | manual_review
                $t->string('state', 20)->default('open');
                // last status seen at Hex Pay: created | pending | completed | expired | cancelled | not_found
                $t->string('remote_status', 20)->default('created');
                // Snapshot taken when the payment was created.
                $t->string('invoice_currency', 8);
                $t->string('invoice_balance', 32);
                $t->string('pay_amount', 32);
                $t->string('pay_currency', 8);
                $t->string('payment_option', 32);
                $t->string('checkout_url', 512);
                $t->dateTime('expires_at')->nullable();
                $t->string('idempotency_key', 36);
                $t->text('tx_hashes')->nullable();
                $t->string('review_reason', 255)->nullable();
                $t->dateTime('settling_at')->nullable();
                $t->dateTime('settled_at')->nullable();
                $t->dateTime('last_polled_at')->nullable();
                $t->dateTime('created_at')->nullable();
                $t->dateTime('updated_at')->nullable();
                $t->index(['invoice_id', 'state']);
            });
        }
        // Future migrations go here, each guarded by the stored version.

        $this->kv->set('schema_version', (string) self::VERSION);
    }
}
