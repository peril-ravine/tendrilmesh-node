<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Gossip;

use PDO;
use TendrilMesh\Node\Db\DbFactory;
use TendrilMesh\Node\Db\SqlDialect;

/**
 * Durable store-and-forward state for gossip (W.2).
 *
 * Owns its own SQLite database (sibling of content.sqlite) so queue
 * durability is independent of the content schema lifecycle. Three
 * tables:
 *
 * - gossip_seen: persistent message-id dedup — replaces the old
 *   in-memory set so replay protection survives restarts (§6 replay).
 * - gossip_outbound: one row per (message, target peer). Delivery
 *   state machine per MeshRuntime §4.3: queued → delivered |
 *   dead-letter. Retry uses exponential backoff; TTL expiry or
 *   exhausted attempts move the row to dead-letter, never silent drop.
 * - gossip_quarantine: inbound messages that failed validation,
 *   bounded, for operator review (poison-message handling).
 */
final class GossipStore
{
    private PDO $db;

    private SqlDialect $dialect;

    /** Backoff ceiling — a peer unreachable for an hour is effectively gone. */
    private const MAX_BACKOFF_SECONDS = 3600;

    /** Base retry delay; attempt N waits base * 2^N. */
    private const BASE_BACKOFF_SECONDS = 30;

    /** Quarantine retention — poison forensics, not an archive. */
    private const QUARANTINE_LIMIT = 500;

    /** W.2.2 admission caps — bound queue/inbox growth under flood or
     *  an authentic-but-abusive peer. "Pending" means state 'queued'
     *  on outbound queues and 'new' on the inbox. */
    private const OUTBOUND_TARGET_CAP = 500;

    private const INBOX_SENDER_CAP = 200;

    private const INBOX_TOTAL_CAP = 5000;

    private readonly int $outboundTargetCap;

    private readonly int $inboxSenderCap;

    private readonly int $inboxTotalCap;

    public function __construct(
        string $dbPath,
        ?int $outboundTargetCap = null,
        ?int $inboxSenderCap = null,
        ?int $inboxTotalCap = null,
    ) {
        $this->outboundTargetCap = $outboundTargetCap ?? self::OUTBOUND_TARGET_CAP;
        $this->inboxSenderCap = $inboxSenderCap ?? self::INBOX_SENDER_CAP;
        $this->inboxTotalCap = $inboxTotalCap ?? self::INBOX_TOTAL_CAP;
        // Y.1: path-or-DSN — TENDRILMESH_DB_DSN[_GOSSIP] selects a
        // server driver; bare paths keep the sqlite file contract.
        $spec = DbFactory::specFor('gossip', $dbPath);
        if (! DbFactory::isDsn($spec)) {
            $dir = dirname($spec);
            if (! is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
        }

        [$this->db, $this->dialect] = DbFactory::connection($spec);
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
        return $this->dialect->exec($this->db, $sql);
    }

    private function ensureSchema(): void
    {
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS gossip_seen (
                message_id TEXT PRIMARY KEY,
                from_peer TEXT,
                received_at INTEGER NOT NULL,
                expires_at INTEGER NOT NULL
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_gossip_seen_expiry ON gossip_seen (expires_at)');
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS gossip_outbound (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                message_id TEXT NOT NULL,
                target_url TEXT NOT NULL,
                payload TEXT NOT NULL,
                created_at INTEGER NOT NULL,
                next_attempt_at INTEGER NOT NULL,
                attempts INTEGER NOT NULL DEFAULT 0,
                max_attempts INTEGER NOT NULL DEFAULT 8,
                state TEXT NOT NULL DEFAULT 'queued',
                last_error TEXT,
                delivered_at INTEGER,
                UNIQUE (message_id, target_url)
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_gossip_outbound_due ON gossip_outbound (state, next_attempt_at)');
        // Mailbox class (W.2): store-and-forward application messages.
        // Outbound mirrors gossip_outbound; inbox is the durable
        // delivery point — "delivered" means durably stored here.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS mailbox_outbound (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                message_id TEXT NOT NULL,
                target_url TEXT NOT NULL,
                payload TEXT NOT NULL,
                created_at INTEGER NOT NULL,
                next_attempt_at INTEGER NOT NULL,
                attempts INTEGER NOT NULL DEFAULT 0,
                max_attempts INTEGER NOT NULL DEFAULT 8,
                state TEXT NOT NULL DEFAULT 'queued',
                last_error TEXT,
                delivered_at INTEGER,
                UNIQUE (message_id, target_url)
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_mailbox_outbound_due ON mailbox_outbound (state, next_attempt_at)');
        // W.4 state-sync outbound queue — same durable delivery
        // contract as gossip/mailbox; inbound merges straight into
        // the replication store so no inbox table is needed.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS state_outbound (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                message_id TEXT NOT NULL,
                target_url TEXT NOT NULL,
                payload TEXT NOT NULL,
                created_at INTEGER NOT NULL,
                next_attempt_at INTEGER NOT NULL,
                attempts INTEGER NOT NULL DEFAULT 0,
                max_attempts INTEGER NOT NULL DEFAULT 8,
                state TEXT NOT NULL DEFAULT 'queued',
                last_error TEXT,
                delivered_at INTEGER,
                UNIQUE (message_id, target_url)
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_state_outbound_due ON state_outbound (state, next_attempt_at)');
        // W.5 workload outbound queue — offers are lease/deadline
        // bounded, so store-and-forward only makes sense inside that
        // window; the payload deadline governs, TTL covers transit.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS workload_outbound (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                message_id TEXT NOT NULL,
                target_url TEXT NOT NULL,
                payload TEXT NOT NULL,
                created_at INTEGER NOT NULL,
                next_attempt_at INTEGER NOT NULL,
                attempts INTEGER NOT NULL DEFAULT 0,
                max_attempts INTEGER NOT NULL DEFAULT 8,
                state TEXT NOT NULL DEFAULT 'queued',
                last_error TEXT,
                delivered_at INTEGER,
                UNIQUE (message_id, target_url)
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_workload_outbound_due ON workload_outbound (state, next_attempt_at)');
        // W.3 reachability evidence: per-target delivery health. Feeds
        // stale-peer detection (sustained failure ⇒ stale) and future
        // route preference — bounded learning, never authorization.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS gossip_peer_health (
                target_url TEXT PRIMARY KEY,
                delivered INTEGER NOT NULL DEFAULT 0,
                failed INTEGER NOT NULL DEFAULT 0,
                dead_letters INTEGER NOT NULL DEFAULT 0,
                consecutive_failures INTEGER NOT NULL DEFAULT 0,
                last_success_at INTEGER,
                last_failure_at INTEGER
            )
        SQL);
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS mailbox_inbox (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                message_id TEXT NOT NULL UNIQUE,
                from_peer_id TEXT,
                to_field TEXT,
                payload TEXT NOT NULL,
                received_at INTEGER NOT NULL,
                state TEXT NOT NULL DEFAULT 'new',
                consumed_at INTEGER
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_mailbox_inbox_state ON mailbox_inbox (state, received_at)');
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS gossip_peer_keys (
                key_id TEXT PRIMARY KEY,
                public_key TEXT NOT NULL,
                box_key_id TEXT,
                from_peer TEXT,
                first_seen INTEGER NOT NULL,
                last_seen INTEGER NOT NULL
            )
        SQL);
        // Migrate pre-box-key databases.
        $keyCols = array_column($this->dialect->tableColumns($this->db, 'gossip_peer_keys'), 'name');
        if (! in_array('box_key_id', $keyCols, true)) {
            $this->exec('ALTER TABLE gossip_peer_keys ADD COLUMN box_key_id TEXT');
        }
        // W.2.1: application-ack timestamp — transport 'delivered' only
        // means the recipient's inbox stored the message; app_acked_at
        // records the local application actually consumed it.
        $mailboxCols = array_column($this->dialect->tableColumns($this->db, 'mailbox_outbound'), 'name');
        if (! in_array('app_acked_at', $mailboxCols, true)) {
            $this->exec('ALTER TABLE mailbox_outbound ADD COLUMN app_acked_at INTEGER');
        }
        // W.1.1 trusted-issuer attestations: verified third-party
        // PeerAttestation documents, latest per peer_id. Self-issued
        // attestations are NOT recorded here — they remain TOFU
        // evidence on the wire only.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS peer_attestations (
                peer_id TEXT PRIMARY KEY,
                issuer_key_id TEXT NOT NULL,
                issuer_kind TEXT NOT NULL,
                claims TEXT NOT NULL,
                iat INTEGER NOT NULL,
                exp INTEGER NOT NULL,
                recorded_at INTEGER NOT NULL
            )
        SQL);
        // W.1.2 recovery succession: a trusted issuer attests that
        // new_peer_id legitimately succeeds old_peer_id (key loss or
        // compromise recovery — MeshRuntime §6). Lets senders resolve
        // mail/route addressed to a retired peer_id.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS peer_recoveries (
                new_peer_id TEXT PRIMARY KEY,
                old_peer_id TEXT NOT NULL,
                issuer_key_id TEXT NOT NULL,
                exp INTEGER NOT NULL,
                recorded_at INTEGER NOT NULL
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_peer_recoveries_old ON peer_recoveries (old_peer_id)');
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS gossip_quarantine (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                message_id TEXT,
                reason TEXT NOT NULL,
                payload TEXT NOT NULL,
                received_at INTEGER NOT NULL
            )
        SQL);
        // W.7.0 revocation substrate: durable per-key revocation list.
        // source: 'self' (key revoked itself), 'authority' (trusted
        // governance key), 'operator' (local admin — sovereign, never
        // wire-accepted, never auto-gossiped).
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS gossip_revocations (
                key_id TEXT PRIMARY KEY,
                peer_id TEXT,
                reason TEXT,
                source TEXT NOT NULL,
                issuer TEXT,
                revoked_at INTEGER NOT NULL
            )
        SQL);
        // W.7.2 peer sanctions: block a peer *label* (from_peer_id) —
        // every key ever seen under it, present and future claims of
        // the label. Key revocation stays per-key proof-of-possession;
        // sanctions are policy and only arrive via authority claims or
        // the sovereign operator.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS gossip_sanctions (
                peer TEXT PRIMARY KEY,
                reason TEXT,
                source TEXT NOT NULL,
                issuer TEXT,
                sanctioned_at INTEGER NOT NULL
            )
        SQL);
        // W.7.4 governance-claim abuse control: honored claims relay
        // epidemic-style, so a flooding authority key would amplify
        // without bound. This append-only log rate-limits honored
        // claims per issuer; message-id dedup only stops identical
        // replays, not distinct-claim spam.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS gossip_governance_claims (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                issuer TEXT NOT NULL,
                action TEXT NOT NULL,
                claimed_at INTEGER NOT NULL
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_gov_claims_issuer ON gossip_governance_claims (issuer, claimed_at)');
        // W.8.0 signed policy rollout: versioned policy documents
        // delivered as mesh.policy/1 governance claims. Current state
        // in gossip_policies; every applied version is archived in
        // gossip_policy_history so operator rollback can restore it.
        // status: 'pending' (effective_at in future — staged
        // rollout), 'active', 'conflict' (same version, different
        // value — surfaced, never silently resolved).
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS gossip_policies (
                name TEXT PRIMARY KEY,
                version INTEGER NOT NULL,
                value TEXT NOT NULL,
                claim TEXT,
                issuer TEXT,
                source TEXT NOT NULL,
                effective_at INTEGER,
                status TEXT NOT NULL DEFAULT 'active',
                applied_at INTEGER NOT NULL
            )
        SQL);
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS gossip_policy_history (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                version INTEGER NOT NULL,
                value TEXT NOT NULL,
                issuer TEXT,
                source TEXT,
                applied_at INTEGER NOT NULL
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_policy_history ON gossip_policy_history (name, version)');
        // Xylem device peers (Workstream S): nodes that opted into
        // devicePeers sponsor pull-based mailboxes for device-held
        // peer ids. A sponsored device may not run a listener, so its
        // inbox is drained via authenticated pull requests instead of
        // the admin-only inbox endpoints.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS mesh_device_peers (
                peer_id TEXT PRIMARY KEY,
                key_id TEXT NOT NULL,
                attached_at INTEGER NOT NULL,
                last_seen INTEGER NOT NULL
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_device_peers_key ON mesh_device_peers (key_id)');
    }

    // ---- dedup (replay protection) -------------------------------------

    public function isSeen(string $messageId): bool
    {
        $this->pruneSeen();

        $stmt = $this->prepare('SELECT 1 FROM gossip_seen WHERE message_id = ?');
        $stmt->execute([$messageId]);

        return $stmt->fetchColumn() !== false;
    }

    public function markSeen(string $messageId, ?string $fromPeer = null, int $ttlSeconds = 3600): void
    {
        $now = time();
        $stmt = $this->prepare(
            'INSERT OR IGNORE INTO gossip_seen (message_id, from_peer, received_at, expires_at)
             VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([$messageId, $fromPeer, $now, $now + $ttlSeconds]);
    }

    public function pruneSeen(): int
    {
        $stmt = $this->prepare('DELETE FROM gossip_seen WHERE expires_at < ?');
        $stmt->execute([time()]);

        return $stmt->rowCount();
    }

    // ---- outbound queue --------------------------------------------------

    /**
     * Enqueue one delivery obligation per target. Idempotent on
     * (message_id, target_url) — re-announcing the same message to the
     * same peer does not duplicate work.
     *
     * @param  array<string, mixed>  $message  signed envelope
     * @param  array<int, string>  $targetUrls
     * @return int rows newly queued
     */
    public function enqueue(array $message, array $targetUrls, int $maxAttempts = 8): int
    {
        $messageId = (string) ($message['message_id'] ?? '');
        if ($messageId === '' || $targetUrls === []) {
            return 0;
        }
        $payload = json_encode($message);
        if ($payload === false) {
            return 0;
        }

        return $this->enqueueOutbound('gossip_outbound', $message, $targetUrls, $maxAttempts, 64);
    }

    /**
     * Rows due for a delivery attempt.
     *
     * @return array<int, array{id: int, message_id: string, target_url: string, payload: string, attempts: int, max_attempts: int, created_at: int}>
     */
    public function dueForDelivery(int $limit = 25): array
    {
        return $this->dueOutbound('gossip_outbound', $limit);
    }

    public function markDelivered(int $id): void
    {
        $now = time();
        $this->markOutboundDelivered('gossip_outbound', $id, $now);
        $this->recordTargetSuccess($id, $now);
    }

    /**
     * W.3 route learning: bump per-target health on a successful
     * delivery. Resolves target_url from the outbound row itself.
     */
    private function recordTargetSuccess(int $id, int $now): void
    {
        $this->prepare(
            'INSERT INTO gossip_peer_health
                (target_url, delivered, consecutive_failures, last_success_at)
             SELECT target_url, 1, 0, :now FROM gossip_outbound WHERE id = :id
             ON CONFLICT(target_url) DO UPDATE SET
                delivered = delivered + 1,
                consecutive_failures = 0,
                last_success_at = :now2'
        )->execute(['now' => $now, 'now2' => $now, 'id' => $id]);
    }

    /**
     * W.3 route learning: record a failed attempt against the target.
     */
    private function recordTargetFailure(int $id, bool $deadLetter, int $now): void
    {
        $this->prepare(
            'INSERT INTO gossip_peer_health
                (target_url, failed, dead_letters, consecutive_failures, last_failure_at)
             SELECT target_url, 1, :dl, 1, :now FROM gossip_outbound WHERE id = :id
             ON CONFLICT(target_url) DO UPDATE SET
                failed = failed + 1,
                dead_letters = dead_letters + :dl2,
                consecutive_failures = consecutive_failures + 1,
                last_failure_at = :now2'
        )->execute(['dl' => $deadLetter ? 1 : 0, 'dl2' => $deadLetter ? 1 : 0, 'now' => $now, 'now2' => $now, 'id' => $id]);
    }

    /**
     * W.3.0 relay selection: order candidate target URLs by observed
     * delivery health — proven-healthy relays first (most delivered,
     * zero consecutive failures), never-contacted targets next (new
     * seeds must not starve), failing targets last. Pure ordering:
     * callers still decide how many to use; nothing is excluded here.
     *
     * @param  array<int, string>  $urls
     * @return array<int, string>
     */
    public function rankTargets(array $urls): array
    {
        $health = $this->targetHealth();
        usort($urls, static function (string $a, string $b) use ($health): int {
            $rank = static function (?array $h): array {
                if ($h === null) {
                    return [1, 0, 0]; // unknown — middle tier
                }
                if ((int) ($h['consecutive_failures'] ?? 0) > 0) {
                    return [2, -(int) ($h['delivered'] ?? 0), (int) ($h['failed'] ?? 0)];
                }

                return [0, -(int) ($h['delivered'] ?? 0), (int) ($h['failed'] ?? 0)];
            };
            $ra = $rank($health[$a] ?? null);
            $rb = $rank($health[$b] ?? null);

            return $ra <=> $rb;
        });

        return $urls;
    }

    /**
     * Per-target delivery health for reachability evidence and route
     * preference (W.3). Keyed by target_url.
     *
     * @return array<string, array{delivered: int, failed: int, dead_letters: int, consecutive_failures: int, last_success_at: ?int, last_failure_at: ?int}>
     */
    public function targetHealth(): array
    {
        $rows = $this->query('SELECT * FROM gossip_peer_health')->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['target_url']] = [
                'delivered' => (int) $row['delivered'],
                'failed' => (int) $row['failed'],
                'dead_letters' => (int) $row['dead_letters'],
                'consecutive_failures' => (int) $row['consecutive_failures'],
                'last_success_at' => $row['last_success_at'] === null ? null : (int) $row['last_success_at'],
                'last_failure_at' => $row['last_failure_at'] === null ? null : (int) $row['last_failure_at'],
            ];
        }

        return $out;
    }

    /**
     * Record a failed attempt: exponential backoff, or dead-letter when
     * the retry budget is exhausted or the message TTL has elapsed.
     */
    public function markFailed(int $id, string $error, int $messageTtl, int $messageTimestamp): void
    {
        $deadLetter = $this->markOutboundFailed('gossip_outbound', $id, $error, $messageTtl, $messageTimestamp);
        $this->recordTargetFailure($id, $deadLetter, time());
    }

    /** Terminal failure without consuming retry budget (hop limit, corrupt payload). */
    public function markDeadLetter(int $id, string $reason): void
    {
        $this->markOutboundDeadLetter('gossip_outbound', $id, $reason);
        $this->recordTargetFailure($id, true, time());
    }

    /**
     * Queue health snapshot for observability/operator surfaces.
     *
     * @return array{queued: int, due: int, delivered: int, dead_letter: int, oldest_queued_at: ?int}
     */
    public function stats(): array
    {
        $counts = $this->query(
            'SELECT state, COUNT(*) AS n FROM gossip_outbound GROUP BY state'
        )->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
        $due = (int) $this->query(
            "SELECT COUNT(*) FROM gossip_outbound WHERE state = 'queued' AND next_attempt_at <= ".time()
        )->fetchColumn();
        $oldest = $this->query(
            "SELECT MIN(created_at) FROM gossip_outbound WHERE state = 'queued'"
        )->fetchColumn();

        return [
            'queued' => (int) ($counts['queued'] ?? 0),
            'due' => $due,
            'delivered' => (int) ($counts['delivered'] ?? 0),
            'dead_letter' => (int) ($counts['dead-letter'] ?? 0),
            'oldest_queued_at' => $oldest === false || $oldest === null ? null : (int) $oldest,
        ];
    }

    /**
     * W.9.0 mesh-health snapshot: per-queue delivery state across all
     * four durable outbound queues plus governance-plane counts.
     * Read-only aggregate for operator observability.
     *
     * @return array<string, mixed>
     */
    public function meshHealth(): array
    {
        $queues = [];
        foreach (['gossip_outbound', 'mailbox_outbound', 'state_outbound', 'workload_outbound'] as $table) {
            $queues[$table] = $this->outboundStats($table);
        }

        return [
            'queues' => $queues,
            'mailbox_inbox_new' => (int) $this->query("SELECT COUNT(*) FROM mailbox_inbox WHERE state = 'new'")->fetchColumn(),
            'quarantined' => $this->quarantineCount(),
            'peer_keys' => (int) $this->query('SELECT COUNT(*) FROM gossip_peer_keys')->fetchColumn(),
            'revocations' => (int) $this->query('SELECT COUNT(*) FROM gossip_revocations')->fetchColumn(),
            'sanctions' => (int) $this->query('SELECT COUNT(*) FROM gossip_sanctions')->fetchColumn(),
            'policies' => (int) $this->query("SELECT COUNT(*) FROM gossip_policies WHERE status = 'active'")->fetchColumn(),
            'target_health' => $this->targetHealth(),
        ];
    }

    /**
     * @return array{queued: int, due: int, delivered: int, dead_letter: int, oldest_queued_at: ?int}
     */
    private function outboundStats(string $table): array
    {
        $counts = $this->query(
            "SELECT state, COUNT(*) AS n FROM {$table} GROUP BY state"
        )->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
        $due = (int) $this->query(
            "SELECT COUNT(*) FROM {$table} WHERE state = 'queued' AND next_attempt_at <= ".time()
        )->fetchColumn();
        $oldest = $this->query(
            "SELECT MIN(created_at) FROM {$table} WHERE state = 'queued'"
        )->fetchColumn();

        return [
            'queued' => (int) ($counts['queued'] ?? 0),
            'due' => $due,
            'delivered' => (int) ($counts['delivered'] ?? 0),
            'dead_letter' => (int) ($counts['dead-letter'] ?? 0),
            'oldest_queued_at' => $oldest === false || $oldest === null ? null : (int) $oldest,
        ];
    }

    /**
     * Bound retention on terminal rows — delivered history is kept for
     * audit but capped; dead-letter rows are kept for operator action.
     */
    public function pruneDelivered(int $keep = 1000): int
    {
        $stmt = $this->prepare(
            "DELETE FROM gossip_outbound WHERE state = 'delivered' AND id NOT IN (
                SELECT id FROM gossip_outbound WHERE state = 'delivered'
                ORDER BY delivered_at DESC LIMIT ?
            )"
        );
        $stmt->bindValue(1, $keep, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->rowCount();
    }

    public function quarantineCount(): int
    {
        return (int) $this->query('SELECT COUNT(*) FROM gossip_quarantine')->fetchColumn();
    }

    // ---- mailbox transport (W.2) -------------------------------------------

    /**
     * @param  array<string, mixed>  $message
     * @param  array<int, string>  $targetUrls  resolved peer base URLs
     * @return int rows newly queued
     */
    public function enqueueMailbox(array $message, array $targetUrls, int $maxAttempts = 8): int
    {
        $messageId = (string) ($message['message_id'] ?? '');
        if ($messageId === '' || $targetUrls === []) {
            return 0;
        }
        $payload = json_encode($message);
        if ($payload === false) {
            return 0;
        }

        return $this->enqueueOutbound('mailbox_outbound', $message, $targetUrls, $maxAttempts, 16);
    }

    /** @return array<int, array<string, mixed>> */
    public function dueMailbox(int $limit = 25): array
    {
        return $this->dueOutbound('mailbox_outbound', $limit);
    }

    public function markMailboxDelivered(int $id): void
    {
        $this->markOutboundDelivered('mailbox_outbound', $id, time());
    }

    public function markMailboxFailed(int $id, string $error, int $messageTtl, int $messageTimestamp): void
    {
        $this->markOutboundFailed('mailbox_outbound', $id, $error, $messageTtl, $messageTimestamp);
    }

    public function markMailboxDeadLetter(int $id, string $reason): void
    {
        $this->markOutboundDeadLetter('mailbox_outbound', $id, $reason);
    }

    /**
     * W.2.2 inbound admission check — returns a rejection reason when
     * storing another 'new' inbox row would exceed the per-sender or
     * global pending caps, null when the message may be stored.
     * Checked BEFORE markSeen so a rejected (but authentic) message
     * can be retried once the sender's backlog drains.
     */
    public function inboxAdmission(string $fromPeerId): ?string
    {
        $total = (int) $this->query(
            "SELECT COUNT(*) FROM mailbox_inbox WHERE state = 'new'"
        )->fetchColumn();
        if ($total >= $this->inboxTotalCap) {
            return 'inbox_full';
        }
        if ($fromPeerId !== '') {
            $stmt = $this->prepare(
                "SELECT COUNT(*) FROM mailbox_inbox WHERE state = 'new' AND from_peer_id = ?"
            );
            $stmt->execute([$fromPeerId]);
            if ((int) $stmt->fetchColumn() >= $this->inboxSenderCap) {
                return 'sender_quota';
            }
        }

        return null;
    }

    /**
     * Durably store an inbound mailbox message. Returns false on
     * duplicate message_id (idempotent delivery).
     *
     * @param  array<string, mixed>  $message
     */
    public function inboxStore(array $message): bool
    {
        $stmt = $this->prepare(
            'INSERT OR IGNORE INTO mailbox_inbox
                (message_id, from_peer_id, to_field, payload, received_at)
             VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            (string) $message['message_id'],
            isset($message['from_peer_id']) ? (string) $message['from_peer_id'] : null,
            isset($message['payload']['to']) ? (string) $message['payload']['to'] : null,
            json_encode($message) ?: '',
            time(),
        ]);

        return $stmt->rowCount() > 0;
    }

    /** @return array<int, array<string, mixed>> decoded messages, oldest first */
    public function inboxPending(int $limit = 50): array
    {
        $stmt = $this->prepare(
            "SELECT payload FROM mailbox_inbox WHERE state = 'new' ORDER BY id LIMIT ?"
        );
        $stmt->bindValue(1, $limit, PDO::PARAM_INT);
        $stmt->execute();

        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $payload) {
            $decoded = json_decode((string) $payload, true);
            if (is_array($decoded)) {
                $out[] = $decoded;
            }
        }

        return $out;
    }

    /** Mark an inbox message consumed by the local application. */
    public function inboxConsume(string $messageId): bool
    {
        $stmt = $this->prepare(
            "UPDATE mailbox_inbox SET state = 'consumed', consumed_at = ? WHERE message_id = ? AND state = 'new'"
        );
        $stmt->execute([time(), $messageId]);

        return $stmt->rowCount() > 0;
    }

    /** Fetch a still-new inbox message's decoded payload (pre-consume). */
    public function inboxMessage(string $messageId): ?array
    {
        $stmt = $this->prepare(
            "SELECT payload FROM mailbox_inbox WHERE message_id = ? AND state = 'new'"
        );
        $stmt->execute([$messageId]);
        $payload = $stmt->fetchColumn();
        if (! is_string($payload)) {
            return null;
        }
        $decoded = json_decode($payload, true);

        return is_array($decoded) ? $decoded : null;
    }

    // ---- device peers (Xylem / Workstream S) ----------------------------

    /**
     * Sponsor (or refresh) a device peer's pull mailbox. Idempotent —
     * attach and every pull re-stamp last_seen.
     */
    public function sponsorDevice(string $peerId, string $keyId): void
    {
        $now = time();
        $stmt = $this->prepare(
            'INSERT INTO mesh_device_peers (peer_id, key_id, attached_at, last_seen)
             VALUES (?, ?, ?, ?)
             ON CONFLICT(peer_id) DO UPDATE SET key_id = excluded.key_id, last_seen = excluded.last_seen'
        );
        $stmt->execute([$peerId, $keyId, $now, $now]);
    }

    public function isSponsoredDevice(string $peerId): bool
    {
        $stmt = $this->prepare('SELECT 1 FROM mesh_device_peers WHERE peer_id = ?');
        $stmt->execute([$peerId]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Pending 'new' inbox rows addressed to a sponsored device peer,
     * oldest first. Same admission caps as the admin inbox apply at
     * store time — this only reads.
     *
     * @return array<int, array<string, mixed>> decoded envelope messages
     */
    public function deviceInboxPending(string $peerId, int $limit = 50): array
    {
        $stmt = $this->prepare(
            "SELECT payload FROM mailbox_inbox
             WHERE state = 'new' AND to_field = ?
             ORDER BY id LIMIT ?"
        );
        $stmt->bindValue(1, $peerId);
        $stmt->bindValue(2, $limit, PDO::PARAM_INT);
        $stmt->execute();

        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $payload) {
            $decoded = json_decode((string) $payload, true);
            if (is_array($decoded)) {
                $out[] = $decoded;
            }
        }

        return $out;
    }

    /**
     * Consume a set of inbox message ids for a device pull. Only rows
     * still 'new' transition — idempotent across retried pulls.
     *
     * @param  array<int, string>  $messageIds
     */
    public function inboxConsumeIds(array $messageIds): int
    {
        $ids = array_values(array_filter($messageIds, 'is_string'));
        if ($ids === []) {
            return 0;
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->prepare(
            "UPDATE mailbox_inbox SET state = 'consumed', consumed_at = ?
             WHERE state = 'new' AND message_id IN ({$placeholders})"
        );
        $stmt->execute([time(), ...$ids]);

        return $stmt->rowCount();
    }

    /**
     * W.2.1 application ack: the recipient's app consumed the message —
     * stamp the outbound row. Only applies to transport-delivered rows;
     * acks for relayed handoffs still count (the final recipient acks
     * the same message_id through whichever path delivered it).
     */
    public function markMailboxAppAcked(string $messageId): bool
    {
        $stmt = $this->prepare(
            "UPDATE mailbox_outbound SET app_acked_at = ? WHERE message_id = ? AND state = 'delivered' AND app_acked_at IS NULL"
        );
        $stmt->execute([time(), $messageId]);

        return $stmt->rowCount() > 0;
    }

    /** @return array{outbound_queued: int, outbound_dead_letter: int, inbox_new: int, outbound_app_acked: int} */
    public function mailboxStats(): array
    {
        return [
            'outbound_queued' => (int) $this->query("SELECT COUNT(*) FROM mailbox_outbound WHERE state = 'queued'")->fetchColumn(),
            'outbound_dead_letter' => (int) $this->query("SELECT COUNT(*) FROM mailbox_outbound WHERE state = 'dead-letter'")->fetchColumn(),
            'inbox_new' => (int) $this->query("SELECT COUNT(*) FROM mailbox_inbox WHERE state = 'new'")->fetchColumn(),
            'outbound_app_acked' => (int) $this->query('SELECT COUNT(*) FROM mailbox_outbound WHERE app_acked_at IS NOT NULL')->fetchColumn(),
        ];
    }

    // ---- state-sync transport (W.4) ----------------------------------------
    // Same durable delivery contract as gossip/mailbox. Inbound state-sync
    // messages merge directly into the replication store — no inbox table.

    /** @param array<string, mixed> $message @param array<int, string> $targetUrls */
    public function enqueueStateSync(array $message, array $targetUrls, int $maxAttempts = 8): int
    {
        return $this->enqueueOutbound('state_outbound', $message, $targetUrls, $maxAttempts, 16);
    }

    /** @return array<int, array<string, mixed>> */
    public function dueStateSync(int $limit = 25): array
    {
        return $this->dueOutbound('state_outbound', $limit);
    }

    public function markStateSyncDelivered(int $id): void
    {
        $this->markOutboundDelivered('state_outbound', $id, time());
    }

    public function markStateSyncFailed(int $id, string $error, int $messageTtl, int $messageTimestamp): void
    {
        $this->markOutboundFailed('state_outbound', $id, $error, $messageTtl, $messageTimestamp);
    }

    public function markStateSyncDeadLetter(int $id, string $reason): void
    {
        $this->markOutboundDeadLetter('state_outbound', $id, $reason);
    }

    // ---- workload transport (W.5) ------------------------------------------
    // Same durable delivery contract; inbound offers land in
    // WorkloadStore, never an inbox table here.

    /** @param array<string, mixed> $message @param array<int, string> $targetUrls */
    public function enqueueWorkload(array $message, array $targetUrls, int $maxAttempts = 8): int
    {
        return $this->enqueueOutbound('workload_outbound', $message, $targetUrls, $maxAttempts, 16);
    }

    /** @return array<int, array<string, mixed>> */
    public function dueWorkload(int $limit = 25): array
    {
        return $this->dueOutbound('workload_outbound', $limit);
    }

    public function markWorkloadDelivered(int $id): void
    {
        $this->markOutboundDelivered('workload_outbound', $id, time());
    }

    public function markWorkloadFailed(int $id, string $error, int $messageTtl, int $messageTimestamp): void
    {
        $this->markOutboundFailed('workload_outbound', $id, $error, $messageTtl, $messageTimestamp);
    }

    public function markWorkloadDeadLetter(int $id, string $reason): void
    {
        $this->markOutboundDeadLetter('workload_outbound', $id, $reason);
    }

    // ---- generic outbound delivery engine ----------------------------------
    // One queue implementation behind gossip_outbound, mailbox_outbound,
    // and state_outbound — same dedup, backoff, TTL/dead-letter contract.

    /** @param array<int, string> $targetUrls */
    private function enqueueOutbound(string $table, array $message, array $targetUrls, int $maxAttempts, int $urlCap): int
    {
        $messageId = (string) ($message['message_id'] ?? '');
        if ($messageId === '' || $targetUrls === []) {
            return 0;
        }
        $payload = json_encode($message);
        if ($payload === false) {
            return 0;
        }

        $now = time();
        $stmt = $this->prepare(
            "INSERT OR IGNORE INTO {$table}
                (message_id, target_url, payload, created_at, next_attempt_at, max_attempts)
             VALUES (?, ?, ?, ?, ?, ?)"
        );
        // W.2.2: per-target pending cap — a hot peer or a flooding
        // local producer can't grow one target's backlog without
        // bound. Over-cap targets are skipped, not evicted: the
        // message still reaches every other target.
        $pending = $this->prepare(
            "SELECT COUNT(*) FROM {$table} WHERE target_url = ? AND state = 'queued'"
        );
        $queued = 0;
        foreach (array_slice($targetUrls, 0, $urlCap) as $url) {
            $pending->execute([$url]);
            if ((int) $pending->fetchColumn() >= $this->outboundTargetCap) {
                continue;
            }
            $stmt->execute([$messageId, $url, $payload, $now, $now, $maxAttempts]);
            $queued += $stmt->rowCount();
        }

        return $queued;
    }

    /** @return array<int, array<string, mixed>> */
    private function dueOutbound(string $table, int $limit): array
    {
        $stmt = $this->prepare(
            "SELECT id, message_id, target_url, payload, attempts, max_attempts
             FROM {$table}
             WHERE state = 'queued' AND next_attempt_at <= ?
             ORDER BY id LIMIT ?"
        );
        $stmt->bindValue(1, time(), PDO::PARAM_INT);
        $stmt->bindValue(2, $limit, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    private function markOutboundDelivered(string $table, int $id, int $now): void
    {
        $this->prepare(
            "UPDATE {$table} SET state = 'delivered', delivered_at = ?, last_error = NULL WHERE id = ?"
        )->execute([$now, $id]);
    }

    /** @return bool true when the failure dead-lettered the row */
    private function markOutboundFailed(string $table, int $id, string $error, int $messageTtl, int $messageTimestamp): bool
    {
        $stmt = $this->prepare("SELECT attempts, max_attempts FROM {$table} WHERE id = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return false;
        }

        $attempts = (int) $row['attempts'] + 1;
        $expired = (time() - (int) $messageTimestamp) > $messageTtl;
        $exhausted = $attempts >= (int) $row['max_attempts'];
        $now = time();

        if ($expired || $exhausted) {
            $this->prepare(
                "UPDATE {$table} SET state = 'dead-letter', attempts = ?, last_error = ? WHERE id = ?"
            )->execute([$attempts, $error, $id]);

            return true;
        }

        $backoff = min(self::BASE_BACKOFF_SECONDS * (2 ** min($attempts, 10)), self::MAX_BACKOFF_SECONDS);
        $this->prepare(
            "UPDATE {$table} SET attempts = ?, next_attempt_at = ?, last_error = ? WHERE id = ?"
        )->execute([$attempts, $now + $backoff, $error, $id]);

        return false;
    }

    private function markOutboundDeadLetter(string $table, int $id, string $reason): void
    {
        $this->prepare(
            "UPDATE {$table} SET state = 'dead-letter', last_error = ? WHERE id = ?"
        )->execute([$reason, $id]);
    }

    // ---- peer key evidence (W.1) -----------------------------------------

    /**
     * Record a verified peer_sig key as evidence. This is TOFU-grade
     * evidence only — possession proof, not ownership trust; the
     * peer-trust model arbitrates what the key may do.
     */
    public function recordPeerKey(string $keyId, string $publicKey, ?string $fromPeer = null, ?string $boxKeyId = null): void
    {
        $now = time();
        $this->prepare(
            'INSERT INTO gossip_peer_keys (key_id, public_key, box_key_id, from_peer, first_seen, last_seen)
             VALUES (?, ?, ?, ?, ?, ?)
             ON CONFLICT(key_id) DO UPDATE SET last_seen = excluded.last_seen,
                 box_key_id = COALESCE(excluded.box_key_id, gossip_peer_keys.box_key_id),
                 from_peer = COALESCE(excluded.from_peer, gossip_peer_keys.from_peer)'
        )->execute([$keyId, $publicKey, $boxKeyId, $fromPeer, $now, $now]);
    }

    /** Look up a peer's advertised X25519 box key id by peer identifier. */
    public function boxKeyForPeer(string $peer): ?string
    {
        // Revoked signing keys take their box keys with them — a
        // revoked identity must not remain reachable for sealed mail.
        // Sanctioned labels are equally dead: no sealed mail to a
        // sanctioned peer, and keys recorded under one don't count.
        $stmt = $this->prepare(
            'SELECT k.box_key_id FROM gossip_peer_keys k
             LEFT JOIN gossip_revocations r ON r.key_id = k.key_id
             LEFT JOIN gossip_sanctions ks ON ks.peer = k.from_peer
             WHERE (k.from_peer = ? OR k.key_id = ?) AND k.box_key_id IS NOT NULL
               AND r.key_id IS NULL AND ks.peer IS NULL
               AND ? NOT IN (SELECT peer FROM gossip_sanctions)
             ORDER BY k.last_seen DESC LIMIT 1'
        );
        $stmt->execute([$peer, $peer, $peer]);
        $value = $stmt->fetchColumn();

        return $value === false || $value === null ? null : (string) $value;
    }

    /** @return array{key_id: string, public_key: string, from_peer: ?string}|null */
    public function peerKey(string $keyId): ?array
    {
        // A revoked key is dead evidence — callers (result
        // verification, capability checks) must see it as unknown.
        // So is a key recorded under a sanctioned peer label.
        if ($this->isKeyRevoked($keyId) || $this->isKeyLabelSanctioned($keyId)) {
            return null;
        }
        $stmt = $this->prepare('SELECT key_id, public_key, from_peer FROM gossip_peer_keys WHERE key_id = ?');
        $stmt->execute([$keyId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    // ---- revocations (W.7.0) ----------------------------------------------

    /**
     * Record a key revocation. 'operator' outranks wire sources —
     * a sovereign local decision can't be downgraded by a later
     * self/authority claim; other duplicates keep the first record.
     */
    public function revokeKey(string $keyId, ?string $peerId, ?string $reason, string $source, ?string $issuer = null): void
    {
        $this->prepare(
            "INSERT INTO gossip_revocations (key_id, peer_id, reason, source, issuer, revoked_at)
             VALUES (?, ?, ?, ?, ?, ?)
             ON CONFLICT(key_id) DO UPDATE SET
                 source = CASE WHEN gossip_revocations.source != 'operator' AND excluded.source = 'operator'
                               THEN 'operator' ELSE gossip_revocations.source END,
                 reason = COALESCE(gossip_revocations.reason, excluded.reason),
                 revoked_at = MIN(gossip_revocations.revoked_at, excluded.revoked_at)"
        )->execute([$keyId, $peerId, $reason, $source, $issuer, time()]);
    }

    public function isKeyRevoked(string $keyId): bool
    {
        $stmt = $this->prepare('SELECT 1 FROM gossip_revocations WHERE key_id = ?');
        $stmt->execute([$keyId]);

        return $stmt->fetchColumn() !== false;
    }

    /** Operator correction path — lift a revocation. */
    public function unrevokeKey(string $keyId): bool
    {
        $stmt = $this->prepare('DELETE FROM gossip_revocations WHERE key_id = ?');
        $stmt->execute([$keyId]);

        return $stmt->rowCount() > 0;
    }

    /** @return array<int, array<string, mixed>> */
    public function revocations(): array
    {
        return $this->query(
            'SELECT key_id, peer_id, reason, source, issuer, revoked_at
             FROM gossip_revocations ORDER BY revoked_at DESC'
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    // ---- peer sanctions (W.7.2) --------------------------------------------

    /**
     * Sanction a peer label (from_peer_id). Same source precedence as
     * revocations: 'operator' outranks wire sources and can't be
     * downgraded; other duplicates keep the first record.
     */
    public function sanctionPeer(string $peer, ?string $reason, string $source, ?string $issuer = null): void
    {
        $this->prepare(
            "INSERT INTO gossip_sanctions (peer, reason, source, issuer, sanctioned_at)
             VALUES (?, ?, ?, ?, ?)
             ON CONFLICT(peer) DO UPDATE SET
                 source = CASE WHEN gossip_sanctions.source != 'operator' AND excluded.source = 'operator'
                               THEN 'operator' ELSE gossip_sanctions.source END,
                 reason = COALESCE(gossip_sanctions.reason, excluded.reason)"
        )->execute([$peer, $reason, $source, $issuer, time()]);
    }

    /** Operator correction path — lift a sanction. */
    public function unsanctionPeer(string $peer): bool
    {
        $stmt = $this->prepare('DELETE FROM gossip_sanctions WHERE peer = ?');
        $stmt->execute([$peer]);

        return $stmt->rowCount() > 0;
    }

    public function isPeerSanctioned(string $peer): bool
    {
        $stmt = $this->prepare('SELECT 1 FROM gossip_sanctions WHERE peer = ?');
        $stmt->execute([$peer]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Is this signing key bound to a sanctioned label? A key recorded
     * under a sanctioned from_peer stays blocked even if it later
     * claims a different label — the label→key binding is sticky
     * first-seen evidence.
     */
    public function isKeyLabelSanctioned(string $keyId): bool
    {
        // The label may also BE the key id (peer_id = key id
        // convention), so check both directions.
        if ($this->isPeerSanctioned($keyId)) {
            return true;
        }
        $stmt = $this->prepare(
            'SELECT 1 FROM gossip_peer_keys k
             JOIN gossip_sanctions s ON s.peer = k.from_peer
             WHERE k.key_id = ? LIMIT 1'
        );
        $stmt->execute([$keyId]);

        return $stmt->fetchColumn() !== false;
    }

    /** @return array<int, array<string, mixed>> */
    public function sanctions(): array
    {
        return $this->query(
            'SELECT peer, reason, source, issuer, sanctioned_at
             FROM gossip_sanctions ORDER BY sanctioned_at DESC'
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    // ---- trusted-issuer attestations + recovery (W.1.1/W.1.2) --------------

    /**
     * Record a verified trusted-issuer attestation (latest wins per
     * peer_id — attestations are point-in-time statements, iat orders
     * them). Callers must have already verified signature + issuer
     * trust; this store trusts its input.
     */
    public function recordAttestation(array $attestation): void
    {
        $peerId = (string) ($attestation['peer_id'] ?? '');
        $issuer = $attestation['issuer'] ?? [];
        $issuerKeyId = is_array($issuer) ? (string) ($issuer['key_id'] ?? '') : '';
        $issuerKind = is_array($issuer) ? (string) ($issuer['kind'] ?? '') : '';
        if ($peerId === '' || $issuerKeyId === '') {
            return;
        }
        $iat = (int) ($attestation['iat'] ?? 0);
        // Never regress to an older attestation.
        $stmt = $this->prepare(
            'INSERT INTO peer_attestations (peer_id, issuer_key_id, issuer_kind, claims, iat, exp, recorded_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT(peer_id) DO UPDATE SET
                issuer_key_id = excluded.issuer_key_id,
                issuer_kind = excluded.issuer_kind,
                claims = excluded.claims,
                iat = excluded.iat,
                exp = excluded.exp,
                recorded_at = excluded.recorded_at
             WHERE excluded.iat >= peer_attestations.iat'
        );
        $stmt->execute([
            $peerId, $issuerKeyId, $issuerKind,
            json_encode($attestation, JSON_UNESCAPED_SLASHES),
            $iat, (int) ($attestation['exp'] ?? 0), time(),
        ]);
    }

    /** @return array<int, array<string, mixed>> unexpired attestations */
    public function attestations(): array
    {
        $stmt = $this->prepare(
            'SELECT peer_id, issuer_key_id, issuer_kind, claims, iat, exp, recorded_at
             FROM peer_attestations WHERE exp > ? ORDER BY recorded_at DESC'
        );
        $stmt->execute([time()]);

        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $claims = json_decode((string) $row['claims'], true);
            $row['claims'] = is_array($claims) ? $claims : [];
            $out[] = $row;
        }

        return $out;
    }

    /**
     * Record a trusted-issuer recovery succession: new_peer_id
     * legitimately succeeds old_peer_id. Latest attestation wins.
     */
    public function recordRecovery(string $newPeerId, string $oldPeerId, string $issuerKeyId, int $exp): void
    {
        if ($newPeerId === '' || $oldPeerId === '' || $newPeerId === $oldPeerId) {
            return;
        }
        $this->prepare(
            'INSERT INTO peer_recoveries (new_peer_id, old_peer_id, issuer_key_id, exp, recorded_at)
             VALUES (?, ?, ?, ?, ?)
             ON CONFLICT(new_peer_id) DO UPDATE SET
                old_peer_id = excluded.old_peer_id,
                issuer_key_id = excluded.issuer_key_id,
                exp = excluded.exp,
                recorded_at = excluded.recorded_at'
        )->execute([$newPeerId, $oldPeerId, $issuerKeyId, $exp, time()]);
    }

    /**
     * The unexpired successor for a retired/compromised peer_id, if a
     * trusted issuer has attested one. Senders use this to resolve
     * routes/mail addressed to the old id.
     */
    public function successorFor(string $oldPeerId): ?string
    {
        $stmt = $this->prepare(
            'SELECT new_peer_id FROM peer_recoveries WHERE old_peer_id = ? AND exp > ?'
        );
        $stmt->execute([$oldPeerId, time()]);
        $id = $stmt->fetchColumn();

        return is_string($id) && $id !== '' ? $id : null;
    }

    /** Does an unexpired recovery attest that $oldPeerId → $newPeerId? */
    public function hasRecovery(string $oldPeerId, string $newPeerId): bool
    {
        $stmt = $this->prepare(
            'SELECT 1 FROM peer_recoveries WHERE old_peer_id = ? AND new_peer_id = ? AND exp > ?'
        );
        $stmt->execute([$oldPeerId, $newPeerId, time()]);

        return $stmt->fetchColumn() !== false;
    }

    /** @return array<int, array<string, mixed>> unexpired recoveries */
    public function recoveries(): array
    {
        return $this->query(
            'SELECT new_peer_id, old_peer_id, issuer_key_id, exp, recorded_at
             FROM peer_recoveries WHERE exp > '.time().' ORDER BY recorded_at DESC'
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    // ---- governance claim rate limiting (W.7.4) ----------------------------

    /** Honored governance claims allowed per issuer per window. */
    private const GOVERNANCE_CLAIM_LIMIT = 120;

    private const GOVERNANCE_CLAIM_WINDOW = 3600;

    /**
     * May this issuer have another honored claim right now? Checked
     * BEFORE applying — a flooded issuer's claims are accepted-but-
     * ignored (detail 'rate_limited') and never relayed.
     */
    public function governanceRateOk(string $issuer): bool
    {
        $stmt = $this->prepare(
            'SELECT COUNT(*) FROM gossip_governance_claims
             WHERE issuer = ? AND claimed_at > ?'
        );
        $stmt->execute([$issuer, time() - self::GOVERNANCE_CLAIM_WINDOW]);

        return (int) $stmt->fetchColumn() < self::GOVERNANCE_CLAIM_LIMIT;
    }

    /** Record an honored claim against the issuer's rate budget. */
    public function logGovernanceClaim(string $issuer, string $action): void
    {
        $this->prepare(
            'INSERT INTO gossip_governance_claims (issuer, action, claimed_at) VALUES (?, ?, ?)'
        )->execute([$issuer, $action, time()]);
        // Bound the log — rows older than two windows are dead weight.
        $this->exec(
            'DELETE FROM gossip_governance_claims WHERE claimed_at < '.(time() - 2 * self::GOVERNANCE_CLAIM_WINDOW)
        );
    }

    // ---- peer impact evidence (W.7.5) --------------------------------------

    /**
     * Remediation evidence for a peer label (from_peer_id) or key
     * id: everything this node has durably observed about it —
     * bound keys, enforcement entries, mailbox traffic, accepted
     * gossip volume, and governance claims it issued. Read-only;
     * the operator uses it to decide sanction/revoke/rollback.
     *
     * @return array<string, mixed>
     */
    public function peerImpact(string $peer): array
    {
        // Keys bound to this label — or the label IS a key id.
        $keys = $this->prepare(
            'SELECT key_id, box_key_id, from_peer, first_seen, last_seen
             FROM gossip_peer_keys WHERE from_peer = ? OR key_id = ?'
        );
        $keys->execute([$peer, $peer]);
        $keyRows = $keys->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $keyIds = array_column($keyRows, 'key_id');

        $inKeys = $keyIds === [] ? "''" : implode(',', array_fill(0, count($keyIds), '?'));

        $revoked = $this->prepare(
            "SELECT key_id, peer_id, reason, source, revoked_at FROM gossip_revocations
             WHERE peer_id = ? OR key_id IN ({$inKeys})"
        );
        $revoked->execute([$peer, ...$keyIds]);

        $sanctioned = $this->prepare('SELECT peer, reason, source, sanctioned_at FROM gossip_sanctions WHERE peer = ?');
        $sanctioned->execute([$peer]);

        $mailbox = $this->prepare(
            'SELECT state, COUNT(*) AS n FROM mailbox_inbox WHERE from_peer_id = ? GROUP BY state'
        );
        $mailbox->execute([$peer]);

        $seen = $this->prepare('SELECT COUNT(*) FROM gossip_seen WHERE from_peer = ?');
        $seen->execute([$peer]);

        $claims = $this->prepare(
            "SELECT action, COUNT(*) AS n, MAX(claimed_at) AS last_at FROM gossip_governance_claims
             WHERE issuer IN ({$inKeys}) GROUP BY action"
        );
        $claims->execute($keyIds);

        return [
            'peer' => $peer,
            'keys' => $keyRows,
            'revocations' => $revoked->fetchAll(PDO::FETCH_ASSOC) ?: [],
            'sanctions' => $sanctioned->fetchAll(PDO::FETCH_ASSOC) ?: [],
            'mailbox' => $mailbox->fetchAll(PDO::FETCH_KEY_PAIR) ?: [],
            'gossip_seen' => (int) $seen->fetchColumn(),
            'governance_claims' => $claims->fetchAll(PDO::FETCH_ASSOC) ?: [],
        ];
    }

    // ---- signed policy rollout (W.8.0) -------------------------------------

    /**
     * Apply a versioned policy claim. Version-monotonic: only a
     * strictly newer version replaces the current one; an older
     * version is 'stale', a same-version different-value is
     * 'conflict' (surfaced, never auto-resolved), identical
     * re-delivery is 'duplicate'.
     *
     * @return 'applied'|'pending'|'stale'|'conflict'|'duplicate'
     */
    public function applyPolicy(string $name, int $version, string $valueJson, ?string $claimJson, string $issuer, string $source, ?int $effectiveAt = null): string
    {
        $now = time();
        $status = $effectiveAt !== null && $effectiveAt > $now ? 'pending' : 'active';
        $outcome = 'applied';
        $this->db->beginTransaction();
        try {
            $stmt = $this->prepare('SELECT version, value, status FROM gossip_policies WHERE name = ?');
            $stmt->execute([$name]);
            $current = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($current === false) {
                $this->prepare(
                    'INSERT INTO gossip_policies (name, version, value, claim, issuer, source, effective_at, status, applied_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
                )->execute([$name, $version, $valueJson, $claimJson, $issuer, $source, $effectiveAt, $status, $now]);
            } elseif ($version < (int) $current['version']) {
                $outcome = 'stale';
            } elseif ($version === (int) $current['version']) {
                $outcome = $current['value'] === $valueJson ? 'duplicate' : 'conflict';
            } else {
                // Newer version wins — archive the displaced one.
                $this->prepare(
                    'INSERT INTO gossip_policy_history (name, version, value, issuer, source, applied_at)
                     VALUES (?, ?, ?, ?, ?, ?)'
                )->execute([$name, (int) $current['version'], $current['value'], $issuer, $source, $now]);
                $this->prepare(
                    'UPDATE gossip_policies SET version = ?, value = ?, claim = ?, issuer = ?, source = ?, effective_at = ?, status = ?, applied_at = ?
                     WHERE name = ?'
                )->execute([$version, $valueJson, $claimJson, $issuer, $source, $effectiveAt, $status, $now, $name]);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        return $outcome === 'applied' && $status === 'pending' ? 'pending' : $outcome;
    }

    /** Operator-set local policy (no wire) — same monotonic rules. */
    public function setLocalPolicy(string $name, string $valueJson, string $issuer = 'operator'): string
    {
        $stmt = $this->prepare('SELECT version FROM gossip_policies WHERE name = ?');
        $stmt->execute([$name]);
        $current = $stmt->fetchColumn();
        $version = $current === false ? 1 : (int) $current + 1;

        return $this->applyPolicy($name, $version, $valueJson, null, $issuer, 'operator');
    }

    /**
     * Operator rollback: restore the most recent archived version as
     * a NEW current version (version+1) — wire claims with lower
     * versions correctly read as stale afterwards.
     */
    public function rollbackPolicy(string $name): bool
    {
        $stmt = $this->prepare(
            'SELECT version, value FROM gossip_policy_history
             WHERE name = ? ORDER BY version DESC, id DESC LIMIT 1'
        );
        $stmt->execute([$name]);
        $prev = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($prev === false) {
            return false;
        }
        $this->setLocalPolicy($name, (string) $prev['value']);

        return true;
    }

    /** Activate pending policies whose effective_at has arrived. */
    public function activateDuePolicies(?int $now = null): int
    {
        $stmt = $this->prepare(
            "UPDATE gossip_policies SET status = 'active'
             WHERE status = 'pending' AND effective_at IS NOT NULL AND effective_at <= ?"
        );
        $stmt->execute([$now ?? time()]);

        return $stmt->rowCount();
    }

    /** @return array<int, array<string, mixed>> all policies incl. pending */
    public function policies(): array
    {
        return $this->query(
            'SELECT name, version, value, issuer, source, effective_at, status, applied_at
             FROM gossip_policies ORDER BY name'
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return array<int, array<string, mixed>> archived versions, newest first */
    public function policyHistory(string $name): array
    {
        $stmt = $this->prepare(
            'SELECT version, value, issuer, source, applied_at
             FROM gossip_policy_history WHERE name = ? ORDER BY version DESC, id DESC LIMIT 50'
        );
        $stmt->execute([$name]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** Current active policy value decoded, or null. */
    public function policyValue(string $name): mixed
    {
        $stmt = $this->prepare(
            "SELECT value FROM gossip_policies WHERE name = ? AND status = 'active'"
        );
        $stmt->execute([$name]);
        $value = $stmt->fetchColumn();

        return $value === false ? null : json_decode((string) $value, true);
    }

    // ---- quarantine --------------------------------------------------------

    public function quarantine(array $message, string $reason): void
    {
        $this->prepare(
            'INSERT INTO gossip_quarantine (message_id, reason, payload, received_at)
             VALUES (?, ?, ?, ?)'
        )->execute([
            isset($message['message_id']) ? (string) $message['message_id'] : null,
            $reason,
            json_encode($message) ?: '',
            time(),
        ]);
        // Bound the table — oldest poison drops first.
        $this->exec(
            'DELETE FROM gossip_quarantine WHERE id NOT IN (
                SELECT id FROM gossip_quarantine ORDER BY id DESC LIMIT '.self::QUARANTINE_LIMIT.'
            )'
        );
    }
}
