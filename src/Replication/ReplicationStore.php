<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Replication;

use PDO;
use TendrilMesh\Node\Db\DbFactory;
use TendrilMesh\Node\Db\SqlDialect;

/**
 * Durable store for replicated records + surfaced merge conflicts
 * (W.4). Own sqlite file (replication.sqlite) — replication state is
 * mesh-plane data, independent of content.sqlite.
 *
 * Merge contract (per roadmap W.4 — no single protocol imposed):
 * - remote dominates local  → apply remote
 * - local dominates remote  → ignore (stale)
 * - equal causality         → dedup; divergent payloads → conflict
 * - concurrent              → per-record-type policy:
 *     'lww'    deterministic winner by HLC, conflict still logged
 *     'reject' keep local, conflict logged
 *     default  'lww'
 * Conflicts are ALWAYS recorded in replication_conflicts for operator
 * review — a deterministic winner is never a silent one.
 */
final class ReplicationStore
{
    public const POLICY_LWW = 'lww';

    public const POLICY_REJECT = 'reject';

    private PDO $db;

    private SqlDialect $dialect;

    /** @var array<string, string> record_type → merge policy */
    private array $policies;

    /** @param array<string, string> $policies */
    public function __construct(string $dbPath, array $policies = [], private readonly string $selfPeerId = '')
    {
        $this->policies = $policies + ['*' => self::POLICY_LWW];
        $spec = DbFactory::specFor('replication', $dbPath);
        if (! DbFactory::isDsn($spec)) {
            $dir = dirname($spec);
            if (! is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
        }
        [$this->db, $this->dialect] = DbFactory::connection($spec, [
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        if ($this->dialect->driver === 'sqlite') {
            $this->exec('PRAGMA journal_mode = WAL');
        }
        $this->ensureSchema();
    }

    private function prepare(string $sql): \PDOStatement
    {
        return $this->db->prepare($this->dialect->translate($sql));
    }

    private function query(string $sql): \PDOStatement|false
    {
        return $this->db->query($this->dialect->translate($sql));
    }

    private function exec(string $sql): int|false
    {
        return $this->db->exec($this->dialect->translate($sql));
    }

    private function ensureSchema(): void
    {
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS replicated_records (
                record_type TEXT NOT NULL,
                record_id TEXT NOT NULL,
                hlc TEXT NOT NULL,
                hlc_physical INTEGER NOT NULL,
                hlc_logical INTEGER NOT NULL,
                vclock TEXT NOT NULL,
                payload TEXT NOT NULL,
                tombstone INTEGER NOT NULL DEFAULT 0,
                origin TEXT,
                owner TEXT,
                expires_at INTEGER,
                updated_by TEXT,
                updated_at INTEGER NOT NULL,
                PRIMARY KEY (record_type, record_id)
            )
        SQL);
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS replication_conflicts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                record_type TEXT NOT NULL,
                record_id TEXT NOT NULL,
                local_payload TEXT NOT NULL,
                remote_payload TEXT NOT NULL,
                local_causality TEXT NOT NULL,
                remote_causality TEXT NOT NULL,
                resolution TEXT NOT NULL,
                created_at INTEGER NOT NULL
            )
        SQL);
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS replication_meta (
                key TEXT PRIMARY KEY,
                value TEXT NOT NULL
            )
        SQL);
    }

    // ------------------------------------------------------------------
    // HLC persistence — the clock must survive restarts or stamps go
    // backwards and causality inverts.
    // ------------------------------------------------------------------

    /** @return array{physical: int, logical: int} */
    public function lastHlc(): array
    {
        $row = $this->query("SELECT value FROM replication_meta WHERE key = 'hlc'")->fetch();
        if ($row === false) {
            return ['physical' => 0, 'logical' => 0];
        }
        [$p, $l] = array_pad(explode('.', (string) $row['value'], 2), 2, '0');

        return ['physical' => (int) $p, 'logical' => (int) $l];
    }

    private function saveHlc(int $physical, int $logical): void
    {
        $this->prepare(
            "INSERT INTO replication_meta (key, value) VALUES ('hlc', ?)
             ON CONFLICT(key) DO UPDATE SET value = excluded.value"
        )->execute(["{$physical}.{$logical}"]);
    }

    // ------------------------------------------------------------------
    // Local writes — the replication API surface for node-local records
    // that opt in. Returns the stamped record for outbound sync.
    // ------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $payload
     */
    public function writeLocal(
        string $recordType,
        string $recordId,
        array $payload,
        bool $tombstone = false,
        ?string $owner = null,
        ?int $expiresAt = null,
    ): ReplicatedRecord {
        $last = $this->lastHlc();
        $existing = $this->record($recordType, $recordId);
        $baseVclock = $existing !== null
            ? $existing['causality']->toArray()['vclock']
            : [];

        $tick = Causality::tick($this->selfPeerId !== '' ? $this->selfPeerId : 'local', $last['physical'], $last['logical'], $baseVclock);
        $this->saveHlc($tick['physical'], $tick['logical']);

        $record = new ReplicatedRecord(
            recordType: $recordType,
            recordId: $recordId,
            causality: $tick['stamp'],
            payload: $payload,
            tombstone: $tombstone,
            origin: $this->selfPeerId !== '' ? $this->selfPeerId : null,
            owner: $owner,
            expiresAt: $expiresAt,
            updatedBy: $this->selfPeerId !== '' ? $this->selfPeerId : null,
        );

        $this->upsert($record);

        return $record;
    }

    /**
     * Apply a remote record through the merge engine.
     *
     * @return 'applied'|'ignored_stale'|'duplicate'|'conflict_lww'|'conflict_rejected'|'expired'
     */
    public function applyRemote(ReplicatedRecord $remote): string
    {
        if ($remote->isExpired(time())) {
            return 'expired';
        }
        // HLC observe: never let our clock fall behind a stamp we've seen.
        $hlc = $remote->causality->toArray()['hlc'];
        [$p, $l] = array_pad(explode('.', $hlc, 2), 2, '0');
        $last = $this->lastHlc();
        if ((int) $p > $last['physical'] || ((int) $p === $last['physical'] && (int) $l > $last['logical'])) {
            $this->saveHlc((int) $p, (int) $l);
        }

        $local = $this->record($remote->recordType, $remote->recordId);
        if ($local === null) {
            $this->upsert($remote);

            return 'applied';
        }

        $cmp = $remote->causality->compare($local['causality']);

        return match ($cmp) {
            'dominated' => 'ignored_stale',
            'equal' => $this->resolveEqual($local, $remote),
            'dominates' => $this->applyDominating($local, $remote),
            'concurrent' => $this->resolveConcurrent($local, $remote),
            default => 'ignored_stale',
        };
    }

    /** @param array{causality: Causality, record: ReplicatedRecord} $local */
    private function resolveEqual(array $local, ReplicatedRecord $remote): string
    {
        // Same causality = same version. Divergent payloads mean two
        // writers stamped identically — surface, don't pick silently.
        if ($local['record']->payload === $remote->payload
            && $local['record']->tombstone === $remote->tombstone) {
            return 'duplicate';
        }
        $this->logConflict($local['record'], $remote, 'divergent_same_version', 'kept_local');

        return 'conflict_rejected';
    }

    private function applyDominating(array $local, ReplicatedRecord $remote): string
    {
        $this->upsert($remote);

        return 'applied';
    }

    private function resolveConcurrent(array $local, ReplicatedRecord $remote): string
    {
        $policy = $this->policies[$remote->recordType] ?? $this->policies['*'] ?? self::POLICY_LWW;

        if ($policy === self::POLICY_REJECT) {
            $this->logConflict($local['record'], $remote, 'concurrent', 'kept_local');

            return 'conflict_rejected';
        }

        // LWW: deterministic winner by HLC — but the conflict is still
        // logged so operators can see the divergence happened.
        $winner = $remote->causality->compareHlc($local['causality']) > 0 ? $remote : $local['record'];
        $this->logConflict($local['record'], $remote, 'concurrent', $winner === $remote ? 'remote_won' : 'local_won');
        if ($winner === $remote) {
            $this->upsert($remote);

            return 'conflict_lww';
        }

        return 'conflict_rejected';
    }

    private function logConflict(ReplicatedRecord $local, ReplicatedRecord $remote, string $kind, string $resolution): void
    {
        $this->prepare(
            'INSERT INTO replication_conflicts
                (record_type, record_id, local_payload, remote_payload, local_causality, remote_causality, resolution, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $remote->recordType,
            $remote->recordId,
            json_encode($local->payload),
            json_encode($remote->payload),
            json_encode($local->causality->toArray()),
            json_encode($remote->causality->toArray()),
            $kind.':'.$resolution,
            time(),
        ]);
    }

    // ------------------------------------------------------------------
    // Reads
    // ------------------------------------------------------------------

    private function upsert(ReplicatedRecord $record): void
    {
        $causality = $record->causality->toArray();
        $this->prepare(
            'INSERT INTO replicated_records
                (record_type, record_id, hlc, hlc_physical, hlc_logical, vclock, payload,
                 tombstone, origin, owner, expires_at, updated_by, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT(record_type, record_id) DO UPDATE SET
                hlc = excluded.hlc, hlc_physical = excluded.hlc_physical,
                hlc_logical = excluded.hlc_logical, vclock = excluded.vclock,
                payload = excluded.payload, tombstone = excluded.tombstone,
                origin = excluded.origin, owner = excluded.owner,
                expires_at = excluded.expires_at, updated_by = excluded.updated_by,
                updated_at = excluded.updated_at'
        )->execute([
            $record->recordType,
            $record->recordId,
            $causality['hlc'],
            $record->causality->physical,
            $record->causality->logical,
            json_encode($causality['vclock']),
            json_encode($record->payload),
            $record->tombstone ? 1 : 0,
            $record->origin,
            $record->owner,
            $record->expiresAt,
            $record->updatedBy,
            time(),
        ]);
    }

    /**
     * @return array{causality: Causality, record: ReplicatedRecord}|null
     */
    public function record(string $recordType, string $recordId): ?array
    {
        $stmt = $this->prepare(
            'SELECT * FROM replicated_records WHERE record_type = ? AND record_id = ?'
        );
        $stmt->execute([$recordType, $recordId]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }

        $record = self::rowToRecord($row);

        return $record === null ? null : ['causality' => $record->causality, 'record' => $record];
    }

    /** @return array<int, array<string, mixed>> */
    public function records(string $recordType, int $limit = 500): array
    {
        $stmt = $this->prepare(
            'SELECT * FROM replicated_records WHERE record_type = ? ORDER BY updated_at DESC LIMIT ?'
        );
        $stmt->bindValue(1, $recordType);
        $stmt->bindValue(2, $limit, PDO::PARAM_INT);
        $stmt->execute();

        return array_values(array_filter(array_map(
            fn (array $row): ?array => self::rowToRecord($row)?->toArray(),
            $stmt->fetchAll() ?: []
        )));
    }

    /** Records that dominate nothing locally — candidates for outbound sync. */
    public function pendingSync(string $recordType, ?string $sinceHlc = null, int $limit = 200): array
    {
        $stmt = $this->prepare(
            'SELECT * FROM replicated_records WHERE record_type = ? ORDER BY hlc_physical, hlc_logical LIMIT ?'
        );
        $stmt->bindValue(1, $recordType);
        $stmt->bindValue(2, $limit, PDO::PARAM_INT);
        $stmt->execute();

        $out = [];
        foreach ($stmt->fetchAll() ?: [] as $row) {
            $record = self::rowToRecord($row);
            if ($record !== null) {
                $out[] = $record->toArray();
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $row */
    private static function rowToRecord(array $row): ?ReplicatedRecord
    {
        return ReplicatedRecord::fromArray([
            'record_type' => $row['record_type'],
            'record_id' => $row['record_id'],
            'causality' => [
                'hlc' => $row['hlc'],
                'vclock' => json_decode((string) $row['vclock'], true) ?: [],
            ],
            'payload' => json_decode((string) $row['payload'], true) ?: [],
            'tombstone' => (bool) $row['tombstone'],
            'origin' => $row['origin'],
            'owner' => $row['owner'],
            'expires_at' => $row['expires_at'],
            'updated_by' => $row['updated_by'],
        ]);
    }

    /** Distinct replicated record types present locally. */
    public function recordTypes(): array
    {
        return array_values(array_map(
            'strval',
            $this->query('SELECT DISTINCT record_type FROM replicated_records ORDER BY record_type')
                ->fetchAll(PDO::FETCH_COLUMN) ?: []
        ));
    }

    /**
     * Deterministic digest of a record type's full causal state —
     * anti-entropy comparison. Covers live + tombstoned records; any
     * divergence in membership, hlc, vclock, or tombstone flag changes
     * the digest. Does NOT hash payload bytes (payload follows the
     * causal metadata — a payload-only divergence without causal
     * divergence is a bug the merge engine already prevents).
     */
    public function digest(string $recordType): string
    {
        $stmt = $this->prepare(
            'SELECT record_id, hlc, vclock, tombstone FROM replicated_records WHERE record_type = ? ORDER BY record_id'
        );
        $stmt->bindValue(1, $recordType);
        $stmt->execute();

        $ctx = hash_init('sha256');
        foreach ($stmt->fetchAll() ?: [] as $row) {
            hash_update($ctx, implode('|', [
                $row['record_id'],
                $row['hlc'],
                (string) $row['vclock'],
                (string) (int) $row['tombstone'],
            ])."\n");
        }

        return hash_final($ctx);
    }

    /** @return array<int, array<string, mixed>> */
    public function conflicts(int $limit = 100): array
    {
        return $this->query(
            'SELECT * FROM replication_conflicts ORDER BY id DESC LIMIT '.min($limit, 500)
        )->fetchAll() ?: [];
    }

    public function conflictCount(): int
    {
        return (int) $this->query('SELECT COUNT(*) FROM replication_conflicts')->fetchColumn();
    }

    /**
     * Consistent snapshot of replicated state (W.4.2): every record
     * row plus the local HLC. Records are causal state, so export is
     * just a full table read — no separate snapshot log exists.
     *
     * @return array{hlc: array{physical: int, logical: int}, records: array<int, array<string, mixed>>}
     */
    public function exportSnapshot(): array
    {
        $records = [];
        foreach ($this->query('SELECT * FROM replicated_records ORDER BY record_type, record_id')->fetchAll() ?: [] as $row) {
            $record = self::rowToRecord($row);
            if ($record !== null) {
                $records[] = $record->toArray();
            }
        }

        return ['hlc' => $this->lastHlc(), 'records' => $records];
    }

    /**
     * Restore a snapshot through the merge engine — never a blind
     * overwrite. Each record goes through applyRemote so causality,
     * tombstones, conflicts, and expiry behave identically to wire
     * replication. The snapshot's HLC is adopted only if it dominates
     * the local clock (a stale snapshot can't rewind causality).
     *
     * @param  array{hlc?: array{physical?: int, logical?: int}, records?: array<int, mixed>}  $snapshot
     * @return array{applied: int, skipped: int, conflicts: int}
     */
    public function importSnapshot(array $snapshot): array
    {
        $counts = ['applied' => 0, 'skipped' => 0, 'conflicts' => 0];
        foreach (($snapshot['records'] ?? []) as $row) {
            if (! is_array($row)) {
                $counts['skipped']++;

                continue;
            }
            $record = ReplicatedRecord::fromArray($row);
            if ($record === null) {
                $counts['skipped']++;

                continue;
            }
            $outcome = $this->applyRemote($record);
            if (str_starts_with($outcome, 'conflict')) {
                $counts['conflicts']++;
            } elseif ($outcome === 'applied') {
                $counts['applied']++;
            } else {
                $counts['skipped']++;
            }
        }

        $snapHlc = $snapshot['hlc'] ?? null;
        if (is_array($snapHlc) && isset($snapHlc['physical'], $snapHlc['logical'])) {
            $sp = (int) $snapHlc['physical'];
            $sl = (int) $snapHlc['logical'];
            $local = $this->lastHlc();
            // Adopt only a dominating clock — a stale snapshot must
            // not rewind causality.
            if ($sp > $local['physical'] || ($sp === $local['physical'] && $sl > $local['logical'])) {
                $this->saveHlc($sp, $sl);
            }
        }

        return $counts;
    }
}
