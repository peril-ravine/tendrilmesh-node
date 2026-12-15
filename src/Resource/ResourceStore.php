<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Resource;

use PDO;
use TendrilMesh\Core\Identity\CanonicalJson;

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

    private string $blobDir;

    public function __construct(string $dbPath, string $blobDir)
    {
        $dir = dirname($dbPath);
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        if (! is_dir($blobDir)) {
            mkdir($blobDir, 0755, true);
        }
        $this->blobDir = $blobDir;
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
        $this->db->prepare(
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
        $this->db->prepare('DELETE FROM mesh_resource_chunks WHERE resource_id = ?')->execute([$id]);
        $stmt = $this->db->prepare(
            'INSERT INTO mesh_resource_chunks (resource_id, idx, sha256, size, state) VALUES (?, ?, ?, ?, ?)'
        );
        foreach ($chunks as $chunk) {
            $stmt->execute([$id, $chunk['index'], $chunk['sha256'], $chunk['length'], 'have']);
        }

        return $manifest;
    }

    /** Full manifest for a resource, or null when unknown. */
    public function manifest(string $id): ?array
    {
        $resource = $this->getResource($id);
        if ($resource === null) {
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
        if ($resource === null || $index < 0 || $index >= (int) $resource['chunk_count']) {
            return null;
        }
        $stmt = $this->db->prepare(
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
    public function listResources(int $limit = 100): array
    {
        $limit = max(1, min($limit, 500));
        $rows = $this->db->query(
            'SELECT id, name, mime, size, chunk_count, sha256, license, permission_level, expires_at, status, origin_peer_id, created_at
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
            'origin_peer_id' => $row['origin_peer_id'],
            'created_at' => (int) $row['created_at'],
        ], $rows);
    }

    /** @return array<string, mixed>|null */
    public function getResource(string $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM mesh_resources WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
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
