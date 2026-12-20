<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Resource;

use PDO;
use TendrilMesh\Core\Identity\CanonicalJson;
use TendrilMesh\Node\Db\DbFactory;
use TendrilMesh\Node\Db\SqlDialect;

/**
 * W.6 mesh resource registry: content-addressed, chunked, verified.
 *
 * A resource is a file described by a signed-transfer manifest —
 * schema 'mesh.resource/1' — listing per-chunk sha256 hashes plus a
 * whole-file hash, origin/license/permission/expiry metadata, and
 * the origin peer. Chunk bytes live in a content-addressed blob
 * store (storage/blobs/<sha256>) so identical chunks across
 * resources deduplicate for free.
 *
 * This store owns publication + serving. Replica fetch/assembly is
 * the fetcher's job (CLI/peer) — every chunk and the assembled file
 * are hash-verified against the manifest before use.
 */
final class ResourceStore
{
    public const CHUNK_SIZE = 262144; // 256 KiB

    public const MAX_SIZE = 67108864; // 64 MiB per resource

    private PDO $db;

    private SqlDialect $dialect;

    private string $blobDir;

    /** @var array{max_resources: int, max_bytes: int, allow: list<string>, deny: list<string>} */
    private array $policy;

    public function __construct(string $dbPath, string $blobDir, array $policy = [])
    {
        $spec = DbFactory::specFor('resource', $dbPath);
        if (! DbFactory::isDsn($spec)) {
            $dir = dirname($spec);
            if (! is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
        }
        if (! is_dir($blobDir)) {
            mkdir($blobDir, 0755, true);
        }
        $this->blobDir = $blobDir;
        $this->policy = self::normalizePolicy($policy);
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
            CREATE TABLE IF NOT EXISTS mesh_resources (
                id TEXT PRIMARY KEY,
                name TEXT NOT NULL,
                mime TEXT NOT NULL DEFAULT 'application/octet-stream',
                size INTEGER NOT NULL,
                chunk_size INTEGER NOT NULL,
                chunk_count INTEGER NOT NULL,
                sha256 TEXT NOT NULL,
                license TEXT,
                permission_level TEXT NOT NULL DEFAULT 'public',
                expires_at INTEGER,
                status TEXT NOT NULL DEFAULT 'published',
                path TEXT,
                manifest TEXT NOT NULL,
                origin_peer_id TEXT NOT NULL DEFAULT '',
                role TEXT NOT NULL DEFAULT 'origin',
                created_at INTEGER NOT NULL,
                updated_at INTEGER NOT NULL
            );
            CREATE INDEX IF NOT EXISTS idx_mesh_resources_status ON mesh_resources(status, created_at);
            -- Replica-side chunk tracking (W.6.1+): 'have' for chunks
            -- whose blob is present locally, 'pending' otherwise.
            CREATE TABLE IF NOT EXISTS mesh_resource_chunks (
                resource_id TEXT NOT NULL,
                idx INTEGER NOT NULL,
                sha256 TEXT NOT NULL,
                size INTEGER NOT NULL,
                state TEXT NOT NULL DEFAULT 'have',
                PRIMARY KEY (resource_id, idx)
            );
        SQL);
        // W.6.1: role distinguishes locally published ('origin')
        // resources from fetched replicas — CREATE TABLE IF NOT
        // EXISTS won't retrofit existing resources.sqlite.
        $cols = array_column($this->dialect->tableColumns($this->db, 'mesh_resources'), 'name');
        if (! in_array('role', $cols, true)) {
            $this->exec("ALTER TABLE mesh_resources ADD COLUMN role TEXT NOT NULL DEFAULT 'origin'");
        }
    }

    /**
     * Publish a local file as a mesh resource: hash it, store chunks
     * content-addressed, register the manifest. Idempotent on
     * content — republishing identical bytes yields the same id.
     *
     * @param  array{name?: string, mime?: string, license?: ?string, permission?: string, expires_at?: ?int, chunk_size?: int}  $meta
     * @return array<string, mixed> the mesh.resource/1 manifest
     */
    public function publish(string $filePath, array $meta, string $peerId): array
    {
        if (! is_file($filePath)) {
            throw new \InvalidArgumentException("resource file not found: {$filePath}");
        }
        $size = filesize($filePath);
        if ($size === false || $size <= 0) {
            throw new \InvalidArgumentException('resource file is empty');
        }
        if ($size > self::MAX_SIZE) {
            throw new \InvalidArgumentException('resource exceeds '.self::MAX_SIZE.' bytes');
        }

        $chunkSize = (int) ($meta['chunk_size'] ?? self::CHUNK_SIZE);
        $chunkSize = max(1024, min($chunkSize, self::CHUNK_SIZE));
        $wholeHash = hash_file('sha256', $filePath);
        if ($wholeHash === false) {
            throw new \RuntimeException('failed to hash resource file');
        }

        $chunks = [];
        $handle = fopen($filePath, 'rb');
        if ($handle === false) {
            throw new \RuntimeException('failed to open resource file');
        }
        $offset = 0;
        $idx = 0;
        try {
            while (! feof($handle)) {
                $data = fread($handle, $chunkSize);
                if ($data === false || $data === '') {
                    break;
                }
                $hash = hash('sha256', $data);
                $this->putBlob($hash, $data);
                $chunks[] = [
                    'index' => $idx,
                    'offset' => $offset,
                    'length' => strlen($data),
                    'sha256' => $hash,
                ];
                $offset += strlen($data);
                $idx++;
            }
        } finally {
            fclose($handle);
        }
        if ($chunks === []) {
            throw new \InvalidArgumentException('resource file is empty');
        }

        $manifest = [
            'schema' => 'mesh.resource/1',
            'name' => (string) ($meta['name'] ?? basename($filePath)),
            'mime' => (string) ($meta['mime'] ?? (mime_content_type($filePath) ?: 'application/octet-stream')),
            'size' => $size,
            'chunk_size' => $chunkSize,
            'chunk_count' => count($chunks),
            'sha256' => $wholeHash,
            'license' => isset($meta['license']) ? (string) $meta['license'] : null,
            'permission' => (string) ($meta['permission'] ?? 'public'),
            'expires_at' => isset($meta['expires_at']) ? (int) $meta['expires_at'] : null,
            'origin' => ['peer_id' => $peerId],
            'chunks' => $chunks,
            'created_at' => time(),
        ];
        // Content-addressed id: sha256 over the canonical manifest
        // minus volatile fields — created_at would break idempotent
        // republish, and id itself is derived, not content.
        $idBasis = $manifest;
        unset($idBasis['created_at']);
        $id = hash('sha256', CanonicalJson::encode($idBasis));
        $manifest['id'] = $id;

        $now = time();
        $this->prepare(
            'INSERT INTO mesh_resources
             (id, name, mime, size, chunk_size, chunk_count, sha256, license, permission_level, expires_at, status, path, manifest, origin_peer_id, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT(id) DO UPDATE SET updated_at = excluded.updated_at'
        )->execute([
            $id, $manifest['name'], $manifest['mime'], $size, $chunkSize,
            count($chunks), $wholeHash, $manifest['license'], $manifest['permission'],
            $manifest['expires_at'], 'published', $filePath,
            CanonicalJson::encode($manifest), $peerId, $now, $now,
        ]);
        $this->prepare('DELETE FROM mesh_resource_chunks WHERE resource_id = ?')->execute([$id]);
        $stmt = $this->prepare(
            'INSERT INTO mesh_resource_chunks (resource_id, idx, sha256, size, state) VALUES (?, ?, ?, ?, ?)'
        );
        foreach ($chunks as $chunk) {
            $stmt->execute([$id, $chunk['index'], $chunk['sha256'], $chunk['length'], 'have']);
        }

        return $manifest;
    }

    /** Full manifest for a resource, or null when unknown/expired. */
    public function manifest(string $id): ?array
    {
        $resource = $this->getResource($id);
        if ($resource === null || ! $this->isServable($resource)) {
            return null;
        }
        // The stored canonical manifest is authoritative — it was
        // hashed to produce the id, so serving it verbatim keeps
        // content addressing honest.
        $decoded = json_decode((string) $resource['manifest'], true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Fetch one chunk's bytes by resource id + index.
     *
     * @return array{index: int, sha256: string, size: int, data: string}|null
     */
    public function chunk(string $id, int $index): ?array
    {
        $resource = $this->getResource($id);
        if ($resource === null || ! $this->isServable($resource)
            || $index < 0 || $index >= (int) $resource['chunk_count']) {
            return null;
        }
        $stmt = $this->prepare(
            'SELECT sha256, size FROM mesh_resource_chunks WHERE resource_id = ? AND idx = ?'
        );
        $stmt->execute([$id, $index]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }
        $path = $this->blobPath((string) $row['sha256']);
        $data = is_file($path) ? file_get_contents($path) : false;
        if ($data === false) {
            return null;
        }

        return [
            'index' => $index,
            'sha256' => (string) $row['sha256'],
            'size' => (int) $row['size'],
            'data' => $data,
        ];
    }

    /** @return array<int, array<string, mixed>> published resource summaries */
    /** W.9.0 health snapshot: resource counts grouped by status+role. */
    public function statusCounts(): array
    {
        $rows = $this->query(
            'SELECT status, role, COUNT(*) AS n FROM mesh_resources GROUP BY status, role'
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $out = ['by_status' => [], 'by_role' => []];
        foreach ($rows as $row) {
            $out['by_status'][$row['status']] = ($out['by_status'][$row['status']] ?? 0) + (int) $row['n'];
            $out['by_role'][$row['role']] = ($out['by_role'][$row['role']] ?? 0) + (int) $row['n'];
        }

        return $out;
    }

    public function listResources(int $limit = 100): array
    {
        $limit = max(1, min($limit, 500));
        $rows = $this->query(
            'SELECT id, name, mime, size, chunk_count, sha256, license, permission_level, expires_at, status, role, origin_peer_id, created_at
             FROM mesh_resources ORDER BY created_at DESC LIMIT '.$limit
        )->fetchAll() ?: [];

        return array_map(static fn (array $row): array => [
            'id' => $row['id'],
            'name' => $row['name'],
            'mime' => $row['mime'],
            'size' => (int) $row['size'],
            'chunk_count' => (int) $row['chunk_count'],
            'sha256' => $row['sha256'],
            'license' => $row['license'],
            'permission' => $row['permission_level'],
            'expires_at' => $row['expires_at'] === null ? null : (int) $row['expires_at'],
            'status' => $row['status'],
            'role' => $row['role'] ?? 'origin',
            'origin_peer_id' => $row['origin_peer_id'],
            'created_at' => (int) $row['created_at'],
        ], $rows);
    }

    /** @return array<string, mixed>|null */
    public function getResource(string $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM mesh_resources WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    // ---- replica ingest (W.6.1) -------------------------------------------

    /**
     * Register a fetched manifest as a replica. The manifest is
     * self-verified: schema, id recomputation, chunk table
     * consistency, and size bounds are all checked before anything
     * is stored — a peer cannot register content it didn't hash.
     *
     * @param  array<string, mixed>  $manifest
     * @return string the verified resource id
     *
     * @throws \InvalidArgumentException on any inconsistency
     */
    public function ingestManifest(array $manifest): string
    {
        if (($manifest['schema'] ?? null) !== 'mesh.resource/1'
            || ! is_string($manifest['id'] ?? null)
            || ! preg_match('/^[0-9a-f]{64}$/', $manifest['id'])) {
            throw new \InvalidArgumentException('bad_manifest');
        }
        $size = (int) ($manifest['size'] ?? 0);
        $chunkSize = (int) ($manifest['chunk_size'] ?? 0);
        $chunks = $manifest['chunks'] ?? null;
        if ($size <= 0 || $size > self::MAX_SIZE
            || $chunkSize <= 0 || $chunkSize > self::CHUNK_SIZE
            || ! is_array($chunks) || $chunks === []) {
            throw new \InvalidArgumentException('bad_manifest');
        }
        if ((int) ($manifest['chunk_count'] ?? -1) !== count($chunks)) {
            throw new \InvalidArgumentException('chunk_count_mismatch');
        }

        // Recompute the content-addressed id — the manifest must be
        // exactly what its id claims.
        $basis = $manifest;
        unset($basis['id']);
        $expected = hash('sha256', CanonicalJson::encode($basis));
        // created_at is excluded from the id basis at publish time.
        if (! hash_equals($manifest['id'], $expected)) {
            $basisNoCreated = $basis;
            unset($basisNoCreated['created_at']);
            if (! hash_equals($manifest['id'], hash('sha256', CanonicalJson::encode($basisNoCreated)))) {
                throw new \InvalidArgumentException('id_mismatch');
            }
        }

        // Chunk table: sequential indices, declared offsets/lengths
        // consistent, per-chunk sha256 well-formed, sizes sum to
        // the declared resource size.
        $total = 0;
        foreach ($chunks as $i => $chunk) {
            if (! is_array($chunk)
                || (int) ($chunk['index'] ?? -1) !== $i
                || ! is_string($chunk['sha256'] ?? null)
                || ! preg_match('/^[0-9a-f]{64}$/', $chunk['sha256'])
                || (int) ($chunk['length'] ?? -1) <= 0) {
                throw new \InvalidArgumentException('bad_chunk_table');
            }
            $total += (int) $chunk['length'];
        }
        if ($total !== $size) {
            throw new \InvalidArgumentException('size_mismatch');
        }
        if (isset($manifest['expires_at']) && (int) $manifest['expires_at'] > 0
            && (int) $manifest['expires_at'] < time()) {
            throw new \InvalidArgumentException('expired');
        }

        // W.6.3 cache policy: deny/allow globs match license +
        // permission. Applies to replicas only — a node's own
        // publish() is the operator's choice, not peer input.
        if (($reason = $this->policyDenial($manifest)) !== null) {
            throw new \InvalidArgumentException($reason);
        }

        $id = $manifest['id'];
        // Removal is sticky — a removed resource never silently
        // resurrects via re-fetch. 'corrupt' is retryable: re-ingest
        // resets it to partial so completion re-verifies.
        $existing = $this->getResource($id);
        if ($existing !== null) {
            if ($existing['status'] === 'removed') {
                throw new \InvalidArgumentException('removed');
            }
            if ($existing['status'] === 'corrupt') {
                $this->prepare(
                    "UPDATE mesh_resources SET status = 'partial', updated_at = ? WHERE id = ?"
                )->execute([time(), $id]);
            }
        }

        $now = time();
        $originPeer = is_array($manifest['origin'] ?? null) ? (string) ($manifest['origin']['peer_id'] ?? '') : '';
        $this->prepare(
            "INSERT INTO mesh_resources
             (id, name, mime, size, chunk_size, chunk_count, sha256, license, permission_level, expires_at, status, path, manifest, origin_peer_id, role, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, ?, ?, 'replica', ?, ?)
             ON CONFLICT(id) DO NOTHING"
        )->execute([
            $id,
            (string) ($manifest['name'] ?? 'resource'),
            (string) ($manifest['mime'] ?? 'application/octet-stream'),
            $size,
            $chunkSize,
            count($chunks),
            (string) ($manifest['sha256'] ?? ''),
            isset($manifest['license']) ? (string) $manifest['license'] : null,
            (string) ($manifest['permission'] ?? 'public'),
            isset($manifest['expires_at']) ? (int) $manifest['expires_at'] : null,
            'partial',
            CanonicalJson::encode($manifest),
            $originPeer,
            (int) ($manifest['created_at'] ?? $now),
            $now,
        ]);

        // Chunk rows: existing rows keep their state (resume), new
        // ones start pending.
        $stmt = $this->prepare(
            "INSERT OR IGNORE INTO mesh_resource_chunks (resource_id, idx, sha256, size, state)
             VALUES (?, ?, ?, ?, 'pending')"
        );
        foreach ($chunks as $chunk) {
            $stmt->execute([$id, (int) $chunk['index'], $chunk['sha256'], (int) $chunk['length']]);
        }

        // W.6.3: every replica ingest enforces cache caps — partial
        // fetches count toward the budget too.
        $this->evictOverflow();

        return $id;
    }

    /** Replica chunk state: 'have'|'pending'|null (unknown resource/index). */
    public function chunkState(string $id, int $index): ?string
    {
        $stmt = $this->prepare(
            'SELECT state FROM mesh_resource_chunks WHERE resource_id = ? AND idx = ?'
        );
        $stmt->execute([$id, $index]);
        $row = $stmt->fetch();

        return $row === false ? null : (string) $row['state'];
    }

    /**
     * Store one fetched chunk after hash verification. Idempotent —
     * re-ingesting an identical chunk is a no-op. Returns false on
     * hash/size mismatch (corrupt or hostile peer data).
     */
    public function ingestChunk(string $id, int $index, string $data): bool
    {
        $stmt = $this->prepare(
            'SELECT sha256, size, state FROM mesh_resource_chunks WHERE resource_id = ? AND idx = ?'
        );
        $stmt->execute([$id, $index]);
        $row = $stmt->fetch();
        if ($row === false) {
            return false;
        }
        if ($row['state'] === 'have' && hash('sha256', $data) === $row['sha256']) {
            return true; // already stored — idempotent
        }
        if (strlen($data) !== (int) $row['size'] || hash('sha256', $data) !== $row['sha256']) {
            return false;
        }

        $this->putBlob((string) $row['sha256'], $data);
        $this->prepare(
            "UPDATE mesh_resource_chunks SET state = 'have' WHERE resource_id = ? AND idx = ?"
        )->execute([$id, $index]);

        return true;
    }

    /**
     * Completion check: when every chunk is 'have', re-verify the
     * assembled whole-file hash against the manifest before marking
     * the replica complete. Returns the resulting status.
     */
    public function completeIfReady(string $id): string
    {
        $resource = $this->getResource($id);
        if ($resource === null) {
            return 'missing';
        }
        // Terminal/origin states are stable: 'published' is a local
        // origin resource (already whole), 'complete'/'corrupt' are
        // decided, 'expired' is dead.
        if (in_array($resource['status'], ['published', 'complete', 'corrupt', 'expired'], true)) {
            return (string) $resource['status'];
        }
        $pending = (int) $this->query(
            "SELECT COUNT(*) FROM mesh_resource_chunks WHERE resource_id = '".str_replace("'", "''", $id)."' AND state != 'have'"
        )->fetchColumn();
        if ($pending > 0) {
            return 'partial';
        }

        // Whole-file verification: concat verified blobs in index
        // order and hash — the manifest's sha256 must match.
        $ctx = hash_init('sha256');
        $stmt = $this->prepare(
            'SELECT c.sha256 FROM mesh_resource_chunks c WHERE c.resource_id = ? ORDER BY c.idx ASC'
        );
        $stmt->execute([$id]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $sha) {
            $path = $this->blobPath((string) $sha);
            $data = is_file($path) ? file_get_contents($path) : false;
            if ($data === false) {
                return 'partial'; // blob vanished — back to incomplete
            }
            hash_update($ctx, $data);
        }
        $status = hash_final($ctx) === $resource['sha256'] ? 'complete' : 'corrupt';
        $this->prepare(
            'UPDATE mesh_resources SET status = ?, updated_at = ? WHERE id = ?'
        )->execute([$status, time(), $id]);

        return $status;
    }

    /**
     * W.6.2 removal: mark the resource removed and release its chunk
     * references. The origin's source file is untouched — only the
     * registry entry and blob refs are ours to manage. Returns false
     * for unknown ids; already-removed is idempotent-true.
     */
    public function removeResource(string $id): bool
    {
        $resource = $this->getResource($id);
        if ($resource === null) {
            return false;
        }
        if ($resource['status'] !== 'removed') {
            $this->prepare(
                "UPDATE mesh_resources SET status = 'removed', updated_at = ? WHERE id = ?"
            )->execute([time(), $id]);
        }
        // Chunk rows are the refcount source — dropping them releases
        // every blob this resource referenced.
        $this->prepare('DELETE FROM mesh_resource_chunks WHERE resource_id = ?')->execute([$id]);

        return true;
    }

    /**
     * W.6.2 garbage collection: delete blob files no live resource
     * references. Live = status published|partial|complete with a
     * 'have' chunk row — partial replicas keep their blobs (they may
     * still complete), expired/corrupt/removed release them.
     * Orphaned blobs also arise from interrupted publishes, so this
     * doubles as crash recovery.
     */
    public function gcBlobs(): int
    {
        $live = [];
        foreach ($this->query(
            "SELECT DISTINCT c.sha256 FROM mesh_resource_chunks c
             JOIN mesh_resources r ON r.id = c.resource_id
             WHERE c.state = 'have'
               AND r.status IN ('published', 'partial', 'complete')"
        )->fetchAll(PDO::FETCH_COLUMN) ?: [] as $sha) {
            $live[(string) $sha] = true;
        }

        $removed = 0;
        if (! is_dir($this->blobDir)) {
            return 0;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->blobDir, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if (! $file->isFile()) {
                continue;
            }
            $sha = $file->getFilename();
            // Filenames are bare sha256 hex — anything else is not ours.
            if (preg_match('/^[0-9a-f]{64}$/', $sha) !== 1) {
                continue;
            }
            if (! isset($live[$sha])) {
                @unlink($file->getPathname());
                $removed++;
            }
        }

        return $removed;
    }

    /**
     * W.6.3 cache caps: when replica count or declared bytes exceed
     * policy, evict oldest-ingested replicas (rowid order) until
     * under budget. 'partial' replicas evict before 'complete' —
     * incomplete cache is the cheaper loss. Origin-published
     * resources are never evicted: they are the node's own content,
     * not cache. Returns the number evicted.
     */
    public function evictOverflow(): int
    {
        $maxR = $this->policy['max_resources'];
        $maxB = $this->policy['max_bytes'];
        if ($maxR <= 0 && $maxB <= 0) {
            return 0;
        }

        $evicted = 0;
        while (true) {
            $stats = $this->query(
                "SELECT COUNT(*) AS n, COALESCE(SUM(size), 0) AS bytes
                 FROM mesh_resources
                 WHERE role = 'replica' AND status IN ('published', 'partial', 'complete')"
            )->fetch() ?: ['n' => 0, 'bytes' => 0];
            $over = ($maxR > 0 && (int) $stats['n'] > $maxR)
                || ($maxB > 0 && (int) $stats['bytes'] > $maxB);
            if (! $over) {
                break;
            }
            $victim = $this->query(
                "SELECT id FROM mesh_resources
                 WHERE role = 'replica' AND status IN ('published', 'partial', 'complete')
                 ORDER BY CASE WHEN status = 'partial' THEN 0 ELSE 1 END, rowid ASC
                 LIMIT 1"
            )->fetch();
            if ($victim === false) {
                break;
            }
            $this->removeResource((string) $victim['id']);
            $evicted++;
        }
        if ($evicted > 0) {
            $this->gcBlobs();
        }

        return $evicted;
    }

    /** Deadline/expiry sweep for published + replica resources. */
    public function expireStale(?int $now = null): int
    {
        $now ??= time();
        $stmt = $this->prepare(
            "UPDATE mesh_resources SET status = 'expired', updated_at = ?
             WHERE status IN ('published', 'partial', 'complete')
               AND expires_at IS NOT NULL AND expires_at < ?"
        );
        $stmt->execute([$now, $now]);

        return $stmt->rowCount();
    }

    /**
     * Servable = live status and not past expiry. 'partial'
     * replicas serve what they have — onward fetchers verify
     * hashes anyway; 'corrupt'/'removed'/'expired' never serve.
     */
    private function isServable(array $resource): bool
    {
        return in_array($resource['status'], ['published', 'partial', 'complete'], true)
            && ! $this->isExpired($resource);
    }

    /**
     * W.6.3 policy gate: returns a denial reason or null. 'deny'
     * globs win over 'allow'; both match fnmatch patterns against
     * license and permission. An empty allow-list means "any".
     */
    private function policyDenial(array $manifest): ?string
    {
        $fields = [
            isset($manifest['license']) ? (string) $manifest['license'] : '',
            (string) ($manifest['permission'] ?? ''),
        ];
        foreach ($this->policy['deny'] as $pattern) {
            foreach ($fields as $field) {
                if (fnmatch($pattern, $field)) {
                    return 'policy_denied:deny:'.$pattern;
                }
            }
        }
        if ($this->policy['allow'] !== []) {
            foreach ($this->policy['allow'] as $pattern) {
                foreach ($fields as $field) {
                    if (fnmatch($pattern, $field)) {
                        return null;
                    }
                }
            }

            return 'policy_denied:allow';
        }

        return null;
    }

    /** @param array<string, mixed> $policy */
    private static function normalizePolicy(array $policy): array
    {
        $strings = static function (mixed $value): array {
            if (! is_array($value)) {
                return [];
            }
            $out = [];
            foreach ($value as $item) {
                if (is_string($item) && $item !== '') {
                    $out[] = $item;
                }
            }

            return array_values(array_unique($out));
        };
        $int = static function (mixed $value): int {
            if (is_int($value) && $value >= 0) {
                return $value;
            }
            if (is_string($value) && ctype_digit($value)) {
                return (int) $value;
            }

            return 0;
        };

        return [
            'max_resources' => $int($policy['max_resources'] ?? null),
            'max_bytes' => $int($policy['max_bytes'] ?? null),
            'allow' => $strings($policy['allow'] ?? null),
            'deny' => $strings($policy['deny'] ?? null),
        ];
    }

    private function isExpired(array $resource): bool
    {
        return $resource['expires_at'] !== null
            && (int) $resource['expires_at'] > 0
            && (int) $resource['expires_at'] < time();
    }

    private function putBlob(string $sha256, string $data): void
    {
        $path = $this->blobPath($sha256);
        if (! is_file($path)) {
            $dir = dirname($path);
            if (! is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
            file_put_contents($path, $data, LOCK_EX);
        }
    }

    private function blobPath(string $sha256): string
    {
        // Two-level fan-out keeps blob dirs enumerable on big stores.
        return $this->blobDir.'/'.substr($sha256, 0, 2).'/'.substr($sha256, 2, 2).'/'.$sha256;
    }
}
