<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Db;

use PDO;

/**
 * PDO/DSN factory for the node's persistence stores (Workstream Y).
 *
 * Spec strings resolve as:
 *   - 'sqlite:/abs/path.sqlite' or 'sqlite::memory:' → sqlite
 *   - 'mysql:host=…;dbname=…' / 'mariadb:…'        → mysql dialect
 *   - 'pgsql:host=…;dbname=…' / 'postgres:…'      → pgsql dialect
 *   - a bare filesystem path (no scheme)          → sqlite: prefix
 *     (legacy behavior — every existing call site keeps working)
 *
 * Store selection: TENDRILMESH_DB_DSN_<STORE> wins over the shared
 * TENDRILMESH_DB_DSN, which wins over the store's legacy file path.
 * See docs/Specs/DatabasePortability.md §2/D1.
 */
final class DbFactory
{
    public const STORES = ['content', 'gossip', 'resource', 'replication', 'workload'];

    /**
     * Resolve the effective spec for a store: per-store DSN env →
     * shared DSN env → caller-supplied legacy path/DSN.
     */
    public static function specFor(string $store, string $legacyPathOrDsn): string
    {
        $env = static function (string $key): ?string {
            $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);

            return is_string($value) && $value !== '' ? $value : null;
        };

        return $env('TENDRILMESH_DB_DSN_'.strtoupper($store))
            ?? $env('TENDRILMESH_DB_DSN')
            ?? $legacyPathOrDsn;
    }

    /**
     * Open a PDO for the spec and return it with its dialect.
     *
     * @param  array<int, mixed>  $attributes  extra PDO::ATTR_* options
     * @return array{0: PDO, 1: SqlDialect}
     */
    public static function connection(string $spec, array $attributes = []): array
    {
        $pdo = self::pdo($spec, $attributes);

        return [$pdo, SqlDialect::for($pdo)];
    }

    /**
     * @param  array<int, mixed>  $attributes
     */
    public static function pdo(string $spec, array $attributes = []): PDO
    {
        $dsn = self::dsn($spec);

        // Credentials never appear in the DSN spec or repo — they come
        // from env only (DatabasePortability.md D1). Server drivers need
        // them; sqlite ignores the arguments entirely.
        $env = static function (string $key): ?string {
            $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);

            return is_string($value) && $value !== '' ? $value : null;
        };

        // Pragma tuning (WAL, busy_timeout, user_version gating) stays
        // with each store until Y.1 moves it behind the dialect — the
        // factory only guarantees a connected, exception-throwing PDO.
        return new PDO($dsn, $env('TENDRILMESH_DB_USERNAME'), $env('TENDRILMESH_DB_PASSWORD'), $attributes + [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
    }

    /** Is this spec a DSN (server driver) rather than a file path? */
    public static function isDsn(string $spec): bool
    {
        return (bool) preg_match('/^(sqlite|mysql|mariadb|pgsql|postgres)(:|$)/i', $spec);
    }

    /** Normalize a spec into a PDO DSN string. */
    public static function dsn(string $spec): string
    {
        if (preg_match('/^(sqlite|mysql|mariadb|pgsql|postgres)(:|$)/i', $spec)) {
            // Already a DSN — canonicalize driver prefix aliases.
            return (string) preg_replace_callback(
                '/^(mariadb|postgres)(?=:)/i',
                static fn (array $m): string => strtolower($m[1]) === 'mariadb' ? 'mysql' : 'pgsql',
                $spec,
                1
            );
        }
        // Bare path → sqlite (legacy file-path contract).
        if (str_contains($spec, '://')) {
            throw new \RuntimeException("Unrecognized DB spec scheme: {$spec}");
        }

        return 'sqlite:'.$spec;
    }
}
