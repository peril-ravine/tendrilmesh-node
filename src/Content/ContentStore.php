<?php

declare(strict_types=1);

namespace Trellis\Node\Content;

use PDO;
use stdClass;

/**
 * SQLite-backed content store for the node.
 *
 * A node is provisioned by JSON site definitions, but real sites need
 * content that changes after launch — blog posts, events, tracks,
 * products, gallery pieces. This store keeps them in a local SQLite
 * database (storage/content.sqlite by default), grouped into named
 * collections that site-definition sections reference via
 * config.contentSource.
 *
 * Deliberately framework-free: plain PDO, one table, JSON payloads.
 */
final class ContentStore
{
    private PDO $db;

    public function __construct(string $dbPath)
    {
        $dir = dirname($dbPath);
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $this->db = new PDO('sqlite:'.$dbPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $this->db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS content_items (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                collection TEXT NOT NULL,
                slug TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'published',
                position INTEGER NOT NULL DEFAULT 0,
                data TEXT NOT NULL,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now')),
                UNIQUE (collection, slug)
            )
        SQL);
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_content_collection ON content_items (collection, status, position)');
        $this->db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS api_tokens (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                token_hash TEXT NOT NULL UNIQUE,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                last_used_at TEXT
            )
        SQL);
    }

    /**
     * Published items in a collection, ordered for display.
     *
     * @return array<int, stdClass>
     */
    public function published(string $collection): array
    {
        $stmt = $this->db->prepare(
            "SELECT data FROM content_items
             WHERE collection = :collection AND status = 'published'
             ORDER BY position ASC, id ASC"
        );
        $stmt->execute(['collection' => $collection]);

        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $json) {
            $decoded = json_decode((string) $json);
            if ($decoded instanceof stdClass) {
                $items[] = $decoded;
            }
        }

        return $items;
    }

    /**
     * All items in a collection regardless of status (admin views later).
     *
     * @return array<int, stdClass>
     */
    public function all(string $collection): array
    {
        $stmt = $this->db->prepare(
            'SELECT data FROM content_items WHERE collection = :collection ORDER BY position ASC, id ASC'
        );
        $stmt->execute(['collection' => $collection]);

        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $json) {
            $decoded = json_decode((string) $json);
            if ($decoded instanceof stdClass) {
                $items[] = $decoded;
            }
        }

        return $items;
    }

    /**
     * Insert or update one item. The slug defaults to a slugified title.
     * Returns the resolved slug.
     *
     * @param  array<string, mixed>  $item
     */
    public function upsert(string $collection, array $item, ?string $slug = null): string
    {
        $slug = $slug ?? $this->slugFor($item);
        $status = (string) ($item['status'] ?? 'published');
        $position = (int) ($item['position'] ?? 0);

        $item['slug'] = $slug;

        $this->db->prepare(
            'INSERT INTO content_items (collection, slug, status, position, data)
             VALUES (:collection, :slug, :status, :position, :data)
             ON CONFLICT (collection, slug) DO UPDATE SET
                status = excluded.status,
                position = excluded.position,
                data = excluded.data,
                updated_at = datetime(\'now\')'
        )->execute([
            'collection' => $collection,
            'slug' => $slug,
            'status' => $status,
            'position' => $position,
            'data' => json_encode($item, JSON_THROW_ON_ERROR),
        ]);

        return $slug;
    }

    /**
     * Import a seed file: {"collection": "...", "items": [...]} or a bare
     * list of items when a collection is passed explicitly.
     *
     * @return int number of items imported
     */
    public function importFile(string $path, ?string $collection = null): int
    {
        $payload = json_decode((string) file_get_contents($path));
        if (! $payload instanceof stdClass) {
            throw new \RuntimeException("Invalid content file: {$path}");
        }

        $collection ??= $payload->collection ?? null;
        if (! is_string($collection) || $collection === '') {
            throw new \RuntimeException("Content file has no collection: {$path}");
        }

        $items = $payload->items ?? $payload->posts ?? null;
        // Allow {"collection": "x", "blog": [...]} style payloads too
        if (! is_array($items)) {
            foreach (get_object_vars($payload) as $key => $value) {
                if ($key !== 'collection' && is_array($value)) {
                    $items = $value;
                    break;
                }
            }
        }
        if (! is_array($items)) {
            throw new \RuntimeException("Content file has no items: {$path}");
        }

        $count = 0;
        foreach ($items as $item) {
            if (is_array($item)) {
                $this->upsert($collection, $item);
                $count++;
            } elseif ($item instanceof stdClass) {
                $this->upsert($collection, get_object_vars($item));
                $count++;
            }
        }

        return $count;
    }

    /**
     * Find one item by collection + slug (any status).
     */
    public function find(string $collection, string $slug): ?stdClass
    {
        $stmt = $this->db->prepare(
            'SELECT data FROM content_items WHERE collection = :collection AND slug = :slug'
        );
        $stmt->execute(['collection' => $collection, 'slug' => $slug]);
        $json = $stmt->fetchColumn();

        if ($json === false) {
            return null;
        }

        $decoded = json_decode((string) $json);

        return $decoded instanceof stdClass ? $decoded : null;
    }

    /**
     * Delete one item by collection + slug.
     */
    public function delete(string $collection, string $slug): bool
    {
        $stmt = $this->db->prepare(
            'DELETE FROM content_items WHERE collection = :collection AND slug = :slug'
        );
        $stmt->execute(['collection' => $collection, 'slug' => $slug]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Issue a new API token. Returns the raw token — it is shown once and
     * only its SHA-256 hash is stored.
     */
    public function createToken(string $name): string
    {
        $token = 'tr_'.bin2hex(random_bytes(24));
        $this->db->prepare('INSERT INTO api_tokens (name, token_hash) VALUES (:name, :hash)')
            ->execute(['name' => $name, 'hash' => hash('sha256', $token)]);

        return $token;
    }

    /**
     * Validate a raw bearer token against issued tokens. Returns the token
     * name on success, null otherwise. Updates last_used_at.
     */
    public function validateToken(string $token): ?string
    {
        $stmt = $this->db->prepare('SELECT id, name FROM api_tokens WHERE token_hash = :hash');
        $stmt->execute(['hash' => hash('sha256', $token)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row === false) {
            return null;
        }

        $this->db->prepare('UPDATE api_tokens SET last_used_at = datetime(\'now\') WHERE id = :id')
            ->execute(['id' => $row['id']]);

        return (string) $row['name'];
    }

    /** @param array<string, mixed> $item */
    private function slugFor(array $item): string
    {
        $raw = $item['slug'] ?? $item['title'] ?? $item['name'] ?? '';
        $slug = strtolower(trim((string) $raw));
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
        $slug = trim($slug, '-');

        return $slug !== '' ? $slug : 'item-'.substr(md5(json_encode($item)), 0, 8);
    }
}
