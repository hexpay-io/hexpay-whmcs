<?php

namespace HexPay\Whmcs\Db;

use HexPay\Whmcs\Support\Clock;
use Illuminate\Database\Connection;

/** Small key-value table: install id, schema version, JWKS cache, throttles. */
final class KeyValueStore
{
    public function __construct(private readonly Connection $db, private readonly Clock $clock)
    {
    }

    public function get(string $key): ?string
    {
        $value = $this->db->table(Schema::KV)->where('k', $key)->value('v');
        return $value === null ? null : (string) $value;
    }

    /** @return array{value: string, age: int}|null age in seconds since the last write */
    public function getWithAge(string $key): ?array
    {
        $row = $this->db->table(Schema::KV)->where('k', $key)->first();
        $at = Clock::fromSql($row->updated_at ?? null);
        return $at === null ? null : [
            'value' => (string) $row->v,
            'age' => $this->clock->now()->getTimestamp() - $at->getTimestamp(),
        ];
    }

    public function set(string $key, string $value): void
    {
        // Neither updateOrInsert(), which fails when two requests insert the key at once,
        // nor upsert(), which older Illuminate versions do not have.
        $updated = $this->db->table(Schema::KV)->where('k', $key)->update(['v' => $value, 'updated_at' => $this->clock->sqlNow()]);
        if ($updated === 0) {
            $this->add($key, $value);
        }
    }

    /** Inserts the key unless it exists; true when this call inserted it. */
    public function add(string $key, string $value): bool
    {
        return $this->db->table(Schema::KV)
            ->insertOrIgnore(['k' => $key, 'v' => $value, 'updated_at' => $this->clock->sqlNow()]) > 0;
    }

    public function delete(string $key): void
    {
        $this->db->table(Schema::KV)->where('k', $key)->delete();
    }

    public function installId(): string
    {
        return (string) $this->get('install_id');
    }

    /**
     * Returns true at most once per $seconds for the given key (log throttling).
     * Atomic: of several concurrent requests only one gets true.
     */
    public function throttle(string $key, int $seconds): bool
    {
        $key = 'throttle:' . $key;
        $due = Clock::toSql($this->clock->now()->modify("-{$seconds} seconds"));
        $taken = $this->db->table(Schema::KV)->where('k', $key)->where('updated_at', '<=', $due)->update(['updated_at' => $this->clock->sqlNow()]);
        return $taken > 0 || $this->add($key, '1');
    }

    public function resetThrottle(string $key): void
    {
        $this->delete('throttle:' . $key);
    }
}
