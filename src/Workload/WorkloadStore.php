<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Workload;

use PDO;
use TendrilMesh\Node\Db\DbFactory;
use TendrilMesh\Node\Db\SqlDialect;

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

    /** W.5.4 admission limits — all operator-tunable, sane defaults. */
    private const DEFAULT_LIMITS = [
        'per_peer_concurrent' => 4,   // accepted offers outstanding per peer
        'global_concurrent' => 16,    // accepted offers outstanding node-wide
        'per_peer_offers_24h' => 50,  // inbound offers per peer per day (spam bound)
    ];

    /**
     * W.5.5 lease defaults: an accepted offer holds its capacity slot
     * for lease_seconds (submitter-requested) or this default when 0,
     * always bounded by the offer deadline. Silence past the lease
     * fences the work — it can no longer complete.
     */
    private const DEFAULT_LEASE_SECONDS = 300;

    private PDO $db;

    private SqlDialect $dialect;

    /** @var array<string, int> */
    private array $limits;

    /** @param array<string, int> $limits overrides merged over DEFAULT_LIMITS */
    public function __construct(string $dbPath, array $limits = [])
    {
        $this->limits = $limits + self::DEFAULT_LIMITS;
        $spec = DbFactory::specFor('workload', $dbPath);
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
                result TEXT,
                ref TEXT
            );
            CREATE INDEX IF NOT EXISTS idx_workload_status ON workload_offers(status, deadline);
            CREATE INDEX IF NOT EXISTS idx_workload_capability ON workload_offers(capability, status);
            -- W.5.2: outbound offers this node submitted — result
            -- correlation lives here until a workload.result arrives
            -- or the deadline passes.
            CREATE TABLE IF NOT EXISTS workload_sent (
                ref TEXT PRIMARY KEY,
                capability TEXT NOT NULL,
                target_urls TEXT NOT NULL,
                offer_id TEXT,
                payload TEXT NOT NULL DEFAULT '{}',
                status TEXT NOT NULL DEFAULT 'awaiting_result',
                result TEXT,
                sent_at INTEGER NOT NULL,
                resolved_at INTEGER,
                verified INTEGER
            );
            CREATE INDEX IF NOT EXISTS idx_workload_sent_status ON workload_sent(status, sent_at);
        SQL);
        // W.5.1: result column for executed workloads — CREATE TABLE
        // IF NOT EXISTS won't retrofit existing workloads.sqlite.
        $cols = array_column($this->dialect->tableColumns($this->db, 'workload_offers'), 'name');
        if (! in_array('result', $cols, true)) {
            $this->exec('ALTER TABLE workload_offers ADD COLUMN result TEXT');
        }
        if (! in_array('ref', $cols, true)) {
            $this->exec('ALTER TABLE workload_offers ADD COLUMN ref TEXT');
        }
        // W.5.5: lease fencing — accepted offers carry an expiry the
        // executor must heartbeat to keep alive.
        if (! in_array('lease_expires_at', $cols, true)) {
            $this->exec('ALTER TABLE workload_offers ADD COLUMN lease_expires_at INTEGER');
        }
        // W.5.7: delivery guarantee the submitter asked for —
        // audit visibility; the sender's outbound row enforces it.
        if (! in_array('delivery', $cols, true)) {
            $this->exec("ALTER TABLE workload_offers ADD COLUMN delivery TEXT NOT NULL DEFAULT 'at_least_once'");
        }
        // workload_sent gets its own retrofit check.
        $sentCols = array_column($this->dialect->tableColumns($this->db, 'workload_sent'), 'name');
        if (! in_array('verified', $sentCols, true)) {
            $this->exec('ALTER TABLE workload_sent ADD COLUMN verified INTEGER');
        }
        // W.7.1: capability grant block (mesh.capgrant/1) + executor-
        // side verification tri-state (NULL = none presented/unknown,
        // 0 = invalid, 1 = verified).
        if (! in_array('grant', $cols, true)) {
            $this->exec('ALTER TABLE workload_offers ADD COLUMN grant TEXT');
        }
        if (! in_array('grant_verified', $cols, true)) {
            $this->exec('ALTER TABLE workload_offers ADD COLUMN grant_verified INTEGER');
        }
    }

    /**
     * Record an inbound offer. Idempotent on offer id — at-least-once
     * transport redelivery must not fork the lifecycle.
     *
     * @param  array{id: string, capability: string, from_peer_id: string, schema: string, deadline: int, lease_seconds?: int, ref?: ?string, payload?: array<string, mixed>}  $offer
     * @return 'recorded'|'duplicate'|'quota_exceeded'
     */
    public function recordOffer(array $offer): string
    {
        // W.5.4 spam bound: offers per peer per 24h — transport dedup
        // covers replays, this covers volume.
        $cap = $this->limits['per_peer_offers_24h'];
        if ($cap > 0) {
            $stmt = $this->prepare(
                'SELECT COUNT(*) FROM workload_offers WHERE from_peer_id = ? AND received_at > ?'
            );
            $stmt->execute([$offer['from_peer_id'], time() - 86400]);
            if ((int) $stmt->fetchColumn() >= $cap) {
                return 'quota_exceeded';
            }
        }

        $delivery = $offer['delivery'] ?? 'at_least_once';
        if (! in_array($delivery, ['at_least_once', 'at_most_once'], true)) {
            $delivery = 'at_least_once';
        }

        $stmt = $this->prepare(
            'INSERT OR IGNORE INTO workload_offers
             (id, capability, from_peer_id, schema, deadline, lease_seconds, payload, status, received_at, ref, delivery, grant)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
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
            $offer['ref'] ?? null,
            $delivery,
            isset($offer['grant']) && is_array($offer['grant'])
                ? json_encode($offer['grant'], JSON_UNESCAPED_SLASHES) : null,
        ]);

        return $stmt->rowCount() > 0 ? 'recorded' : 'duplicate';
    }

    /**
     * W.7.1: record the executor's grant verification outcome.
     * Tri-state like workload_sent.verified — null (none/unknown),
     * false (invalid), true (verified). Only meaningful while the
     * offer is still 'offered'.
     */
    public function setGrantVerification(string $id, ?bool $verified): void
    {
        $this->prepare(
            'UPDATE workload_offers SET grant_verified = ? WHERE id = ? AND status = ?'
        )->execute([
            $verified === null ? null : ($verified ? 1 : 0),
            $id,
            self::STATUS_OFFERED,
        ]);
    }

    /** @return array<int, array<string, mixed>> */
    public function listOffers(?string $status = null, int $limit = 100): array
    {
        $limit = max(1, min($limit, 500));
        if ($status !== null) {
            $stmt = $this->prepare(
                'SELECT * FROM workload_offers WHERE status = ? ORDER BY deadline ASC LIMIT ?'
            );
            $stmt->bindValue(1, $status);
            $stmt->bindValue(2, $limit, PDO::PARAM_INT);
            $stmt->execute();
        } else {
            $stmt = $this->query(
                'SELECT * FROM workload_offers ORDER BY received_at DESC LIMIT '.$limit
            );
        }

        return array_map(static fn (array $row): array => self::rowToOffer($row), $stmt->fetchAll() ?: []);
    }

    /** @return array<string, mixed>|null */
    public function getOffer(string $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM workload_offers WHERE id = ?');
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

        $this->prepare(
            'UPDATE workload_offers SET status = ?, decided_at = ?, decided_by = ? WHERE id = ?'
        )->execute([$status, time(), $decidedBy, $id]);

        // W.5.5: accepting arms the lease — the executor must
        // heartbeat before lease_expires_at or the work is fenced.
        if ($status === self::STATUS_ACCEPTED) {
            $this->prepare(
                'UPDATE workload_offers SET lease_expires_at = ? WHERE id = ?'
            )->execute([$this->leaseExpiry($offer, time()), $id]);
        }

        return true;
    }

    /**
     * Lease duration for an offer: the submitter-requested
     * lease_seconds, or the default when unset/0.
     */
    private function leaseDuration(array $offer): int
    {
        $requested = (int) ($offer['lease_seconds'] ?? 0);

        return $requested > 0 ? $requested : self::DEFAULT_LEASE_SECONDS;
    }

    /** Lease expiry is always bounded by the offer deadline. */
    private function leaseExpiry(array $offer, int $now): int
    {
        return min($now + $this->leaseDuration($offer), (int) $offer['deadline']);
    }

    /**
     * W.5.5 executor heartbeat: renews the lease on accepted work.
     * Fenced work (lease already lapsed) cannot be revived — the
     * sweep or completion path owns the transition to expired.
     */
    public function heartbeatOffer(string $id, ?int $now = null): bool
    {
        $now ??= time();
        $offer = $this->getOffer($id);
        if ($offer === null
            || $offer['status'] !== self::STATUS_ACCEPTED
            || $offer['lease_expires_at'] === null
            || (int) $offer['lease_expires_at'] <= $now) {
            return false;
        }

        $this->prepare(
            'UPDATE workload_offers SET lease_expires_at = ? WHERE id = ?'
        )->execute([$this->leaseExpiry($offer, $now), $id]);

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
        // W.5.5 fencing: a lapsed lease means the executor lost the
        // right to complete — expire the offer, never accept the
        // result silently.
        if ($offer['lease_expires_at'] !== null && (int) $offer['lease_expires_at'] < time()) {
            $this->prepare(
                'UPDATE workload_offers SET status = ?, decided_at = ? WHERE id = ?'
            )->execute([self::STATUS_EXPIRED, time(), $id]);

            return false;
        }
        $this->prepare(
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
        $stmt = $this->prepare(
            'UPDATE workload_offers SET status = ?, decided_at = ?
             WHERE status IN (?, ?) AND deadline < ?'
        );
        $stmt->execute([self::STATUS_EXPIRED, $now, self::STATUS_OFFERED, self::STATUS_ACCEPTED, $now]);
        $expired = $stmt->rowCount();

        // W.5.5 lease sweep: accepted work whose lease lapsed is
        // fenced — silence forfeits the right to complete. Offers
        // accepted before leases existed (NULL) are deadline-bound
        // only.
        $stmt = $this->prepare(
            'UPDATE workload_offers SET status = ?, decided_at = ?
             WHERE status = ? AND lease_expires_at IS NOT NULL AND lease_expires_at < ?'
        );
        $stmt->execute([self::STATUS_EXPIRED, $now, self::STATUS_ACCEPTED, $now]);

        return $expired + $stmt->rowCount();
    }

    /**
     * W.5.4 admission check for the accept transition: returns the
     * exceeded limit name, or null when the offer may be accepted.
     * 'accepted' is the only status that consumes execution capacity —
     * offered/rejected/expired offers are free.
     */
    public function acceptLimitReason(string $fromPeerId): ?string
    {
        $perPeer = $this->limits['per_peer_concurrent'];
        if ($perPeer > 0) {
            $stmt = $this->prepare(
                'SELECT COUNT(*) FROM workload_offers WHERE status = ? AND from_peer_id = ?'
            );
            $stmt->execute([self::STATUS_ACCEPTED, $fromPeerId]);
            if ((int) $stmt->fetchColumn() >= $perPeer) {
                return 'per_peer_concurrent_limit';
            }
        }

        $global = $this->limits['global_concurrent'];
        if ($global > 0) {
            $count = (int) $this->query(
                'SELECT COUNT(*) FROM workload_offers WHERE status = '.self::quote(self::STATUS_ACCEPTED)
            )->fetchColumn();
            if ($count >= $global) {
                return 'global_concurrent_limit';
            }
        }

        return null;
    }

    private static function quote(string $value): string
    {
        return "'".str_replace("'", "''", $value)."'";
    }

    /** @return array<string, int> */
    public function countsByStatus(): array
    {
        $out = [];
        foreach ($this->query('SELECT status, COUNT(*) c FROM workload_offers GROUP BY status')->fetchAll() ?: [] as $row) {
            $out[$row['status']] = (int) $row['c'];
        }

        return $out;
    }

    /**
     * W.7.5 remediation evidence: workload offers received from one
     * peer label, counted by status.
     *
     * @return array<string, int>
     */
    public function peerOfferCounts(string $fromPeerId): array
    {
        $stmt = $this->prepare(
            'SELECT status, COUNT(*) c FROM workload_offers WHERE from_peer_id = ? GROUP BY status'
        );
        $stmt->execute([$fromPeerId]);
        $out = [];
        foreach ($stmt->fetchAll() ?: [] as $row) {
            $out[$row['status']] = (int) $row['c'];
        }

        return $out;
    }

    // ---- outbound offer tracking (W.5.2) ------------------------------------

    /**
     * Record a submitted offer awaiting its result. ref is the
     * caller-generated correlation id echoed back in workload.result.
     *
     * @param  array<int, string>  $targetUrls
     * @param  array<string, mixed>  $payload
     */
    public function recordSent(string $ref, string $capability, array $targetUrls, ?string $offerId, array $payload): void
    {
        $this->prepare(
            'INSERT OR IGNORE INTO workload_sent (ref, capability, target_urls, offer_id, payload, status, sent_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $ref,
            $capability,
            json_encode($targetUrls, JSON_UNESCAPED_SLASHES),
            $offerId,
            json_encode($payload, JSON_UNESCAPED_SLASHES),
            'awaiting_result',
            time(),
        ]);
    }

    /**
     * Resolve a sent offer with an inbound workload.result. Matches
     * on ref first, offer_id second (executor may only echo one).
     *
     * @param  array<string, mixed>  $result
     * @param  bool|null  $verified  executor signature check outcome —
     *                               null = unverifiable (no executor block
     *                               or unknown key), never silently true
     */
    public function resolveSent(array $result, ?bool $verified = null): bool
    {
        $ref = isset($result['ref']) && is_string($result['ref']) ? $result['ref'] : null;
        $offerId = isset($result['offer_id']) && is_string($result['offer_id']) ? $result['offer_id'] : null;

        $row = null;
        if ($ref !== null) {
            $stmt = $this->prepare('SELECT ref, status FROM workload_sent WHERE ref = ?');
            $stmt->execute([$ref]);
            $row = $stmt->fetch() ?: null;
        }
        if ($row === null && $offerId !== null) {
            $stmt = $this->prepare('SELECT ref, status FROM workload_sent WHERE offer_id = ?');
            $stmt->execute([$offerId]);
            $row = $stmt->fetch() ?: null;
        }
        if ($row === null || $row['status'] !== 'awaiting_result') {
            return false;
        }

        $this->prepare(
            "UPDATE workload_sent SET status = 'resolved', result = ?, resolved_at = ?, verified = ? WHERE ref = ?"
        )->execute([
            json_encode($result, JSON_UNESCAPED_SLASHES),
            time(),
            $verified === null ? null : ($verified ? 1 : 0),
            $row['ref'],
        ]);

        return true;
    }

    /** Sent offers still awaiting a result. */
    public function sentAwaiting(int $limit = 100): array
    {
        return $this->query(
            "SELECT * FROM workload_sent WHERE status = 'awaiting_result' ORDER BY sent_at ASC LIMIT ".min($limit, 500)
        )->fetchAll() ?: [];
    }

    /**
     * Deadline sweep for sent offers: awaiting_result past its
     * payload deadline (+grace) means the result never came — mark
     * expired rather than pretending success.
     */
    public function expireSentStale(): int
    {
        $now = time();
        $count = 0;
        foreach ($this->sentAwaiting(500) as $row) {
            $payload = json_decode((string) $row['payload'], true) ?: [];
            $deadline = (int) ($payload['deadline'] ?? 0);
            // 10-minute grace for transit + execution overrun.
            if ($deadline > 0 && $now > $deadline + 600) {
                $this->prepare(
                    "UPDATE workload_sent SET status = 'expired', resolved_at = ? WHERE ref = ?"
                )->execute([$now, $row['ref']]);
                $count++;
            }
        }

        return $count;
    }

    /** @return array<int, array<string, mixed>> */
    public function listSent(?string $status = null, int $limit = 100): array
    {
        $limit = max(1, min($limit, 500));
        if ($status !== null) {
            $stmt = $this->prepare('SELECT * FROM workload_sent WHERE status = ? ORDER BY sent_at DESC LIMIT ?');
            $stmt->bindValue(1, $status);
            $stmt->bindValue(2, $limit, PDO::PARAM_INT);
            $stmt->execute();
        } else {
            $stmt = $this->query('SELECT * FROM workload_sent ORDER BY sent_at DESC LIMIT '.$limit);
        }

        return array_map(static function (array $row): array {
            return [
                'ref' => $row['ref'],
                'capability' => $row['capability'],
                'target_urls' => json_decode((string) $row['target_urls'], true) ?: [],
                'offer_id' => $row['offer_id'],
                'payload' => json_decode((string) $row['payload'], true) ?: [],
                'status' => $row['status'],
                'result' => $row['result'] === null ? null : (json_decode((string) $row['result'], true) ?: []),
                'verified' => $row['verified'] === null ? null : (bool) $row['verified'],
                'sent_at' => (int) $row['sent_at'],
                'resolved_at' => $row['resolved_at'] === null ? null : (int) $row['resolved_at'],
            ];
        }, $stmt->fetchAll() ?: []);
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
            'ref' => $row['ref'] ?? null,
            'lease_expires_at' => isset($row['lease_expires_at']) && $row['lease_expires_at'] !== null
                ? (int) $row['lease_expires_at']
                : null,
            'delivery' => $row['delivery'] ?? 'at_least_once',
            'grant' => isset($row['grant']) && $row['grant'] !== null
                ? (json_decode((string) $row['grant'], true) ?: null)
                : null,
            'grant_verified' => ! isset($row['grant_verified']) || $row['grant_verified'] === null
                ? null
                : (bool) $row['grant_verified'],
            'result' => isset($row['result']) && $row['result'] !== null
                ? (json_decode((string) $row['result'], true) ?: [])
                : null,
        ];
    }
}
