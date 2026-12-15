<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Workload;

use PDO;

/**
 * Durable store for inbound workload offers (W.5).
 *
 * Workloads are ephemeral signed tasks scheduled by capability —
 * never addressed to users, never inheriting ambient authority
 * (MeshRuntime §1). This store owns the offer lifecycle:
 * offered → accepted|rejected|cancelled, with deadline expiry.
 * Execution, leases, and result integrity land in later W.5 slices;
 * the lifecycle states are already the transport contract.
 */
final class WorkloadStore
{
    public const STATUS_OFFERED = 'offered';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_COMPLETED = 'completed';

    private PDO $db;

    public function __construct(string $dbPath)
    {
        $dir = dirname($dbPath);
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $this->db = new PDO('sqlite:'.$dbPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->db->exec('PRAGMA journal_mode = WAL');
        $this->ensureSchema();
    }

    private function ensureSchema(): void
    {
        $this->db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS workload_offers (
                id TEXT PRIMARY KEY,
                capability TEXT NOT NULL,
                from_peer_id TEXT NOT NULL,
                schema TEXT NOT NULL,
                deadline INTEGER NOT NULL,
                lease_seconds INTEGER NOT NULL DEFAULT 0,
                payload TEXT NOT NULL DEFAULT '{}',
                status TEXT NOT NULL DEFAULT 'offered',
                received_at INTEGER NOT NULL,
                decided_at INTEGER,
                decided_by TEXT,
                result TEXT
            );
            CREATE INDEX IF NOT EXISTS idx_workload_status ON workload_offers(status, deadline);
            CREATE INDEX IF NOT EXISTS idx_workload_capability ON workload_offers(capability, status);
        SQL);
        // W.5.1: result column for executed workloads — CREATE TABLE
        // IF NOT EXISTS won't retrofit existing workloads.sqlite.
        $cols = $this->db->query('PRAGMA table_info(workload_offers)')->fetchAll(PDO::FETCH_COLUMN, 1) ?: [];
        if (! in_array('result', $cols, true)) {
            $this->db->exec('ALTER TABLE workload_offers ADD COLUMN result TEXT');
        }
    }

    /**
     * Record an inbound offer. Idempotent on offer id — at-least-once
     * transport redelivery must not fork the lifecycle.
     *
     * @param  array{id: string, capability: string, from_peer_id: string, schema: string, deadline: int, lease_seconds?: int, payload?: array<string, mixed>}  $offer
     * @return 'recorded'|'duplicate'
     */
    public function recordOffer(array $offer): string
    {
        $stmt = $this->db->prepare(
            'INSERT OR IGNORE INTO workload_offers
             (id, capability, from_peer_id, schema, deadline, lease_seconds, payload, status, received_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $offer['id'],
            $offer['capability'],
            $offer['from_peer_id'],
            $offer['schema'],
            $offer['deadline'],
            $offer['lease_seconds'] ?? 0,
            json_encode($offer['payload'] ?? [], JSON_UNESCAPED_SLASHES),
            self::STATUS_OFFERED,
            time(),
        ]);

        return $stmt->rowCount() > 0 ? 'recorded' : 'duplicate';
    }

    /** @return array<int, array<string, mixed>> */
    public function listOffers(?string $status = null, int $limit = 100): array
    {
        $limit = max(1, min($limit, 500));
        if ($status !== null) {
            $stmt = $this->db->prepare(
                'SELECT * FROM workload_offers WHERE status = ? ORDER BY deadline ASC LIMIT ?'
            );
            $stmt->bindValue(1, $status);
            $stmt->bindValue(2, $limit, PDO::PARAM_INT);
            $stmt->execute();
        } else {
            $stmt = $this->db->query(
                'SELECT * FROM workload_offers ORDER BY received_at DESC LIMIT '.$limit
            );
        }

        return array_map(static fn (array $row): array => self::rowToOffer($row), $stmt->fetchAll() ?: []);
    }

    /** @return array<string, mixed>|null */
    public function getOffer(string $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM workload_offers WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        return $row === false ? null : self::rowToOffer($row);
    }

    /**
     * Operator decision on an offer. Only 'offered' can transition to
     * accepted/rejected; 'accepted' can be cancelled. Terminal states
     * are immutable — a decided offer never silently reopens.
     */
    public function decide(string $id, string $status, ?string $decidedBy = null): bool
    {
        $offer = $this->getOffer($id);
        if ($offer === null) {
            return false;
        }
        $transitions = [
            self::STATUS_OFFERED => [self::STATUS_ACCEPTED, self::STATUS_REJECTED, self::STATUS_CANCELLED],
            self::STATUS_ACCEPTED => [self::STATUS_CANCELLED, self::STATUS_COMPLETED],
        ];
        if (! in_array($status, $transitions[$offer['status']] ?? [], true)) {
            return false;
        }

        $this->db->prepare(
            'UPDATE workload_offers SET status = ?, decided_at = ?, decided_by = ? WHERE id = ?'
        )->execute([$status, time(), $decidedBy, $id]);

        return true;
    }

    /**
     * Record an execution result and mark the offer completed.
     * Only callable from 'accepted' — execution is the accepted
     * state's sole exit besides cancel/expiry.
     *
     * @param  array<string, mixed>  $result
     */
    public function completeOffer(string $id, array $result): bool
    {
        $offer = $this->getOffer($id);
        if ($offer === null || $offer['status'] !== self::STATUS_ACCEPTED) {
            return false;
        }
        $this->db->prepare(
            'UPDATE workload_offers SET status = ?, decided_at = ?, result = ? WHERE id = ?'
        )->execute([
            self::STATUS_COMPLETED,
            time(),
            json_encode($result, JSON_UNESCAPED_SLASHES),
            $id,
        ]);

        return true;
    }

    /**
     * Deadline sweep: offered/accepted work past its deadline is dead
     * — mark expired so operators see the true state, never silently
     * drop it.
     */
    public function expireStale(?int $now = null): int
    {
        $now ??= time();
        $stmt = $this->db->prepare(
            'UPDATE workload_offers SET status = ?, decided_at = ?
             WHERE status IN (?, ?) AND deadline < ?'
        );
        $stmt->execute([self::STATUS_EXPIRED, $now, self::STATUS_OFFERED, self::STATUS_ACCEPTED, $now]);

        return $stmt->rowCount();
    }

    /** @return array<string, int> */
    public function countsByStatus(): array
    {
        $out = [];
        foreach ($this->db->query('SELECT status, COUNT(*) c FROM workload_offers GROUP BY status')->fetchAll() ?: [] as $row) {
            $out[$row['status']] = (int) $row['c'];
        }

        return $out;
    }

    /** @param array<string, mixed> $row */
    private static function rowToOffer(array $row): array
    {
        return [
            'id' => $row['id'],
            'capability' => $row['capability'],
            'from_peer_id' => $row['from_peer_id'],
            'schema' => $row['schema'],
            'deadline' => (int) $row['deadline'],
            'lease_seconds' => (int) $row['lease_seconds'],
            'payload' => json_decode((string) $row['payload'], true) ?: [],
            'status' => $row['status'],
            'received_at' => (int) $row['received_at'],
            'decided_at' => $row['decided_at'] === null ? null : (int) $row['decided_at'],
            'decided_by' => $row['decided_by'],
            'result' => isset($row['result']) && $row['result'] !== null
                ? (json_decode((string) $row['result'], true) ?: [])
                : null,
        ];
    }
}
