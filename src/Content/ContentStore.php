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
                user_id INTEGER,
                kind TEXT NOT NULL DEFAULT 'service',
                expires_at TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                last_used_at TEXT
            )
        SQL);
        $this->db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                email TEXT NOT NULL UNIQUE,
                password_hash TEXT NOT NULL,
                role TEXT NOT NULL DEFAULT 'user',
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);

        // Migrate older api_tokens tables that predate user accounts
        $columns = array_column(
            $this->db->query('PRAGMA table_info(api_tokens)')->fetchAll(PDO::FETCH_ASSOC),
            'name'
        );
        foreach (['user_id' => 'INTEGER', 'kind' => "TEXT NOT NULL DEFAULT 'service'", 'expires_at' => 'TEXT'] as $col => $type) {
            if (! in_array($col, $columns, true)) {
                $this->db->exec("ALTER TABLE api_tokens ADD COLUMN {$col} {$type}");
            }
        }

        $userColumns = array_column(
            $this->db->query('PRAGMA table_info(users)')->fetchAll(PDO::FETCH_ASSOC),
            'name'
        );
        if (! in_array('avatar_path', $userColumns, true)) {
            $this->db->exec("ALTER TABLE users ADD COLUMN avatar_path TEXT");
        }

        $this->db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS user_assets (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                name TEXT NOT NULL,
                path TEXT NOT NULL,
                asset_type TEXT NOT NULL DEFAULT 'file',
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->db->exec('CREATE INDEX IF NOT EXISTS idx_user_assets_user ON user_assets (user_id)');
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
     * only its SHA-256 hash is stored. Service tokens never expire.
     */
    public function createToken(string $name): string
    {
        $token = 'tr_'.bin2hex(random_bytes(24));
        $this->db->prepare(
            "INSERT INTO api_tokens (name, token_hash, kind) VALUES (:name, :hash, 'service')"
        )->execute(['name' => $name, 'hash' => hash('sha256', $token)]);

        return $token;
    }

    /**
     * Validate a raw bearer token (access or service kind, unexpired).
     * Returns actor info on success, null otherwise.
     *
     * @return array{name: string, user_id: int|null, role: string, kind: string}|null
     */
    public function validateToken(string $token): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT t.id, t.name, t.kind, t.user_id, u.role
             FROM api_tokens t LEFT JOIN users u ON u.id = t.user_id
             WHERE t.token_hash = :hash
               AND t.kind IN ('access', 'service')
               AND (t.expires_at IS NULL OR t.expires_at > datetime('now'))"
        );
        $stmt->execute(['hash' => hash('sha256', $token)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row === false) {
            return null;
        }

        $this->db->prepare('UPDATE api_tokens SET last_used_at = datetime(\'now\') WHERE id = :id')
            ->execute(['id' => $row['id']]);

        return [
            'name' => (string) $row['name'],
            'user_id' => $row['user_id'] === null ? null : (int) $row['user_id'],
            'role' => (string) ($row['role'] ?? 'service'),
            'kind' => (string) $row['kind'],
        ];
    }

    /**
     * Issue a user-bound token of the given kind with a TTL in seconds.
     */
    public function issueTokenForUser(int $userId, string $name, string $kind, int $ttlSeconds): string
    {
        $token = 'tr_'.bin2hex(random_bytes(24));
        $this->db->prepare(
            "INSERT INTO api_tokens (name, token_hash, user_id, kind, expires_at)
             VALUES (:name, :hash, :user_id, :kind, datetime('now', :ttl))"
        )->execute([
            'name' => $name,
            'hash' => hash('sha256', $token),
            'user_id' => $userId,
            'kind' => $kind,
            'ttl' => "+{$ttlSeconds} seconds",
        ]);

        return $token;
    }

    /**
     * Exchange a valid refresh token for a new access+refresh pair.
     * The used refresh token is revoked (rotation).
     *
     * @return array{access: string, refresh: string}|null
     */
    public function exchangeRefreshToken(string $token): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT id, user_id FROM api_tokens
             WHERE token_hash = :hash AND kind = 'refresh'
               AND (expires_at IS NULL OR expires_at > datetime('now'))"
        );
        $stmt->execute(['hash' => hash('sha256', $token)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row === false || $row['user_id'] === null) {
            return null;
        }

        $userId = (int) $row['user_id'];
        $this->db->prepare('DELETE FROM api_tokens WHERE id = :id')->execute(['id' => $row['id']]);

        return [
            'access' => $this->issueTokenForUser($userId, 'access-token', 'access', 86400),
            'refresh' => $this->issueTokenForUser($userId, 'refresh-token', 'refresh', 2592000),
        ];
    }

    /**
     * Revoke the token matching a raw bearer string (logout).
     */
    public function revokeToken(string $token): void
    {
        $this->db->prepare('DELETE FROM api_tokens WHERE token_hash = :hash')
            ->execute(['hash' => hash('sha256', $token)]);
    }

    /**
     * Revoke every token belonging to a user (login rotation, logout-all).
     */
    public function revokeUserTokens(int $userId): void
    {
        $this->db->prepare('DELETE FROM api_tokens WHERE user_id = :user_id')
            ->execute(['user_id' => $userId]);
    }

    public function userCount(): int
    {
        return (int) $this->db->query('SELECT COUNT(*) FROM users')->fetchColumn();
    }

    /**
     * Create a user. The first registered user becomes admin; everyone
     * else starts as a regular user.
     */
    public function createUser(string $name, string $email, string $passwordHash, ?string $role = null): int
    {
        $role ??= $this->userCount() === 0 ? 'admin' : 'user';
        $this->db->prepare(
            'INSERT INTO users (name, email, password_hash, role) VALUES (:name, :email, :hash, :role)'
        )->execute(['name' => $name, 'email' => $email, 'hash' => $passwordHash, 'role' => $role]);

        return (int) $this->db->lastInsertId();
    }

    /** @return array<string, mixed>|null */
    public function findUser(int $id): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT id, name, email, role, avatar_path, created_at, updated_at FROM users WHERE id = :id'
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @return array<string, mixed>|null */
    public function findUserByEmail(string $email): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT id, name, email, role, created_at, updated_at FROM users WHERE email = :email'
        );
        $stmt->execute(['email' => $email]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /**
     * Login lookup including the password hash (internal use only).
     *
     * @return array<string, mixed>|null
     */
    public function credentialsForEmail(string $email): ?array
    {
        $stmt = $this->db->prepare('SELECT id, password_hash FROM users WHERE email = :email');
        $stmt->execute(['email' => $email]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /**
     * @param  array<string, mixed>  $updates
     */
    public function updateUser(int $id, array $updates): void
    {
        $allowed = ['name', 'email', 'password_hash'];
        $sets = [];
        $params = ['id' => $id];
        foreach ($allowed as $col) {
            if (array_key_exists($col, $updates)) {
                $sets[] = "{$col} = :{$col}";
                $params[$col] = $updates[$col];
            }
        }
        if ($sets === []) {
            return;
        }
        $sets[] = "updated_at = datetime('now')";
        $this->db->prepare('UPDATE users SET '.implode(', ', $sets).' WHERE id = :id')
            ->execute($params);
    }

    /**
     * Paginated user list for the admin API. Returns a Laravel-paginator-
     * shaped array: {data: [...], total, per_page, current_page}.
     *
     * @return array{data: array<int, array<string, mixed>>, total: int, per_page: int, current_page: int}
     */
    public function usersPage(?string $search, ?string $role, int $perPage, int $page): array
    {
        $where = [];
        $params = [];
        if ($search !== null && $search !== '') {
            $where[] = '(name LIKE :search OR email LIKE :search)';
            $params['search'] = '%'.$search.'%';
        }
        if ($role !== null && $role !== '') {
            $where[] = 'role = :role';
            $params['role'] = $role;
        }
        $whereSql = $where === [] ? '' : 'WHERE '.implode(' AND ', $where);

        $countStmt = $this->db->prepare("SELECT COUNT(*) FROM users {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $perPage = max(1, min(100, $perPage));
        $page = max(1, $page);
        $offset = ($page - 1) * $perPage;

        $stmt = $this->db->prepare(
            "SELECT id, name, email, role, avatar_path, created_at, updated_at
             FROM users {$whereSql} ORDER BY id ASC LIMIT :limit OFFSET :offset"
        );
        foreach ($params as $k => $v) {
            $stmt->bindValue(':'.$k, $v);
        }
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $data = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $row['avatar_url'] = $row['avatar_path'];
            unset($row['avatar_path']);
            $data[] = $row;
        }

        return [
            'data' => $data,
            'total' => $total,
            'per_page' => $perPage,
            'current_page' => $page,
        ];
    }

    public function setUserRole(int $id, string $role): void
    {
        $this->db->prepare("UPDATE users SET role = :role, updated_at = datetime('now') WHERE id = :id")
            ->execute(['role' => $role, 'id' => $id]);
    }

    public function deleteUser(int $id): bool
    {
        $this->db->prepare('DELETE FROM user_assets WHERE user_id = :id')->execute(['id' => $id]);
        $this->db->prepare('DELETE FROM api_tokens WHERE user_id = :id')->execute(['id' => $id]);
        $stmt = $this->db->prepare('DELETE FROM users WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return $stmt->rowCount() > 0;
    }

    /** @return array<string, mixed>|null */
    public function findUserByEmailFull(string $email): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT id, name, email, role, avatar_path, created_at, updated_at FROM users WHERE email = :email'
        );
        $stmt->execute(['email' => $email]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function setAvatarPath(int $userId, ?string $path): void
    {
        $this->db->prepare("UPDATE users SET avatar_path = :path, updated_at = datetime('now') WHERE id = :id")
            ->execute(['path' => $path, 'id' => $userId]);
    }

    /**
     * Record an uploaded user asset.
     *
     * @return int new asset id
     */
    public function addUserAsset(int $userId, string $name, string $path, string $assetType = 'file'): int
    {
        $this->db->prepare(
            'INSERT INTO user_assets (user_id, name, path, asset_type) VALUES (:uid, :name, :path, :type)'
        )->execute(['uid' => $userId, 'name' => $name, 'path' => $path, 'type' => $assetType]);

        return (int) $this->db->lastInsertId();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function userAssets(int $userId, ?string $assetType = null): array
    {
        $sql = 'SELECT id, name, path, asset_type, created_at FROM user_assets WHERE user_id = :uid';
        $params = ['uid' => $userId];
        if ($assetType !== null && $assetType !== '') {
            $sql .= ' AND asset_type = :type';
            $params['type'] = $assetType;
        }
        $sql .= ' ORDER BY id DESC';

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        $assets = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $assets[] = [
                'id' => (int) $row['id'],
                'name' => $row['name'],
                'url' => '/wasm/'.$row['path'],
                'asset_type' => $row['asset_type'],
                'created_at' => $row['created_at'],
            ];
        }

        return $assets;
    }

    /** @return array<string, mixed>|null */
    public function findUserAsset(int $assetId, int $userId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT id, name, path, asset_type FROM user_assets WHERE id = :id AND user_id = :uid'
        );
        $stmt->execute(['id' => $assetId, 'uid' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function deleteUserAsset(int $assetId, int $userId): bool
    {
        $stmt = $this->db->prepare(
            'DELETE FROM user_assets WHERE id = :id AND user_id = :uid'
        );
        $stmt->execute(['id' => $assetId, 'uid' => $userId]);

        return $stmt->rowCount() > 0;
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
