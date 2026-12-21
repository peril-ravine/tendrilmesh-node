# Database Portability — Design (Workstream Y)

**Status:** Y.0–Y.2 implemented on `dev` (SqlDialect + DbFactory,
all five stores routed, sqlite regression green — 645 tests). Server
drivers (mysql/pgsql) are implemented but **not yet live-verified** —
no `pdo_mysql`/`pdo_pgsql` on the dev host; correctness rests on the
translation table + dialect unit tests until a docker/CI run. Y.3
deployment docs below.

Supersedes the SQLite-only assumption recorded in Roadmap §Y.

## 1. Audit — what is actually SQLite-bound

Five stores own all persistence; there is no Eloquent/DB-facade layer
(Laravel is only the HTTP/kernel shell). Inventory (line counts are
current `dev`):

| Store | Lines | Query sites | Dominant sqlite-isms |
|---|---|---|---|
| `Content/ContentStore.php` | ~13.8k | ~700 (637 `prepare` + 69 `query`) | `datetime('now')` ×~300, `AUTOINCREMENT` ×122, `lastInsertId` ×75, `ON CONFLICT … DO UPDATE` ×29, `PRAGMA` ×26, `INSERT OR IGNORE` ×5, `LIKE` ×19, transactions ×13 |
| `Gossip/GossipStore.php` | ~1.4k | ~74 | `INSERT OR IGNORE` ×3, `ON CONFLICT` ×7, `PRAGMA` ×2, `AUTOINCREMENT` ×8 |
| `Resource/ResourceStore.php` | ~0.8k | ~23 | `INSERT OR IGNORE` ×1, `ON CONFLICT` ×2, `PRAGMA` ×2, `rowid` ordering ×1 |
| `Replication/ReplicationStore.php` | ~0.5k | ~12 | `ON CONFLICT` ×2, `PRAGMA` ×1 |
| `Workload/WorkloadStore.php` | ~0.6k | ~27 | `INSERT OR IGNORE` ×2, `PRAGMA` ×3 |

**Total: ~840 query sites, ~145 DDL blocks.**

### Construct census (what must be translated)

| Construct | Count | Portability |
|---|---|---|
| `datetime('now')` (+ modifiers `'-90 days'` etc.) | ~330 | **Not portable.** → dialect `now()`/`nowExpr()` |
| `INTEGER PRIMARY KEY AUTOINCREMENT` | ~130 | DDL-only; → per-driver identity syntax |
| `PRAGMA table_info(...)` | ~34 | → `information_schema`/`SHOW COLUMNS` |
| `ON CONFLICT(col) DO UPDATE SET` | ~40 | Portable to pgsql; MySQL needs `ON DUPLICATE KEY UPDATE` rewrite |
| `INSERT OR IGNORE` | ~11 | → `ON CONFLICT DO NOTHING` / `INSERT IGNORE` |
| `lastInsertId()` | ~75 | PDO-portable already — keep |
| `LIKE` | ~19 | Case-sensitivity differs per driver/collation — audit per-site |
| `rowid` | 1 | Replace with `id` column ordering |
| `RETURNING`, `json_extract`, `strftime`, `COLLATE`, `CAST` | 0 | — |
| Standard SQL (`SELECT/INSERT/UPDATE/DELETE`, joins, aggregates, `IN`, `CASE`, `EXISTS`, `UNION`, `ORDER BY`, `LIMIT/OFFSET`, transactions) | bulk | Portable as-is |

`VACUUM INTO` (backup) and `sqlite3` CLI assumptions stay
SQLite-only by design — backup is a per-driver operation (§5).

## 2. Decisions

### D1 — DSN contract: `TENDRILMESH_DB_DSN` + per-store overrides

- `TENDRILMESH_DB_DSN` — one PDO DSN shared by **all five stores**.
  Verified: zero table-name collisions across stores, so no prefixes
  are needed (`content_*`, `gossip_*`, `mailbox_*`, `resources_*`,
  `replication_*`, `workload_*` namespaces are already disjoint).
- Per-store overrides: `TENDRILMESH_DB_DSN_CONTENT`,
  `TENDRILMESH_DB_DSN_GOSSIP`, `TENDRILMESH_DB_DSN_RESOURCE`,
  `TENDRILMESH_DB_DSN_REPLICATION`, `TENDRILMESH_DB_DSN_WORKLOAD`
  for split deployments.
- **Legacy fallback preserved:** when no DSN env is set, each store
  keeps its current behavior — `sqlite:` file at the existing path
  (`TENDRILMESH_CONTENT_DB` / `<storage>/gossip.sqlite` etc.).
  Zero-config SQLite remains the default; nothing existing breaks.
- Accepted DSN forms: `sqlite:/abs/path.sqlite`,
  `sqlite::memory:`, `mysql:host=…;port=…;dbname=…`,
  `pgsql:host=…;port=…;dbname=…`. Credentials come from
  `TENDRILMESH_DB_USERNAME` / `TENDRILMESH_DB_PASSWORD` env vars —
  never in the DSN, never in repo, never logged. (Added during Y.2:
  `DbFactory::pdo()` previously passed null credentials, so server
  drivers could not authenticate at all.)

### D2 — `SqlDialect` translates, stores keep canonical SQL

Rather than rewrite 840 sites by hand, stores keep writing the
*canonical* (SQLite-shaped) SQL they already contain, and a thin
`SqlDialect::translate(string $sql): string` rewrites the known
sqlite-isms at `prepare()`/`exec()`/`query()` time. The dialect is
selected once from `PDO::getAttribute(PDO::ATTR_DRIVER_NAME)`.

This bounds the per-site work to: (a) mechanical `$this->db->prepare`
→ `$this->q($sql)` wrapper adoption, (b) DDL generation moves behind
the dialect, (c) `PRAGMA`/`datetime('now', modifier)` edge cases get
dialect helpers. Queries with genuinely driver-divergent semantics
(`LIKE` case sensitivity) are audited individually.

### D3 — Backend targets: sqlite (default), mysql/mariadb, pgsql

PDO drivers: `sqlite`, `mysql`, `pgsql`. MariaDB rides the `mysql`
dialect. Drivers absent from the host are a config error, not a
silent fallback.

## 3. `SqlDialect` API (`src/Db/`)

```php
interface SqlDialect {
    public function driver(): string;                    // 'sqlite'|'mysql'|'pgsql'
    public function translate(string $sql): string;      // canonical → driver SQL
    public function quoteIdent(string $ident): string;
    public function nowExpr(): string;                   // CURRENT_TIMESTAMP-equivalent
    public function nowPlus(string $modifier): string;   // e.g. '-90 days', '+7 days'
    public function insertOrIgnore(string $sql): string; // or translate() covers it
    public function upsertSql(...): string;              // ON CONFLICT variants
    public function tableColumns(PDO $db, string $table): array; // replaces PRAGMA
    public function autoIncrement(): string;             // identity DDL fragment
    public function booleanDdl(): string;
    public function dataType(string $canonical): string; // TEXT/INTEGER/REAL/BLOB map
}
```

`DbFactory::connection(string $spec): array{0: PDO, 1: SqlDialect}`
resolves DSN-or-path → PDO + dialect; throws on unknown scheme or
missing driver. Stores call it in their constructor — signature stays
`string $pathOrDsn` so **all existing call sites are unchanged**.

## 4. Canonical-SQL → driver translation table

| Canonical (what stores write) | sqlite | mysql | pgsql |
|---|---|---|---|
| `datetime('now')` | `datetime('now')` | `UTC_TIMESTAMP()` | `to_char((NOW() AT TIME ZONE 'UTC'),'YYYY-MM-DD HH:MM:SS')` |
| `datetime('now', '-N units')` literal | same | `UTC_TIMESTAMP() - INTERVAL N UNIT` | `to_char(((NOW() AT TIME ZONE 'UTC') - INTERVAL 'N units'),'YYYY-MM-DD HH:MM:SS')` |
| `datetime('now', :param)` | **removed in Y.2** — all sites bind `SqlDialect::phpCutoff()` UTC strings | — | — |
| `x LIKE :p` | `LIKE` (ASCII-ci) | `LIKE` (ci collation) | `ILIKE` (parity) |
| `INSERT OR IGNORE INTO t …` | same | `INSERT IGNORE INTO t …` | `INSERT INTO t … ON CONFLICT DO NOTHING` |
| `… ON CONFLICT(cols) DO UPDATE SET …` | same | `… ON DUPLICATE KEY UPDATE col=VALUES(col)…` | same |
| `… ON CONFLICT … DO NOTHING` | same | `INSERT IGNORE` + clause stripped | same |
| `INTEGER PRIMARY KEY AUTOINCREMENT` | same | `BIGINT AUTO_INCREMENT PRIMARY KEY` | `BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY` |
| `PRAGMA table_info(t)` | `PRAGMA table_info(t)` | `information_schema.COLUMNS` | `information_schema.columns` + `pg_index` |
| `PRAGMA user_version` | `PRAGMA user_version` | `schema_meta` table | `schema_meta` table |
| `REAL` / `BLOB` DDL | as-is | `DOUBLE` / `BLOB` | `DOUBLE PRECISION` / `BYTEA` |
| `rowid` ordering | `rowid` | n/a — single site uses `id` | n/a |
| `lastInsertId()` | PDO | PDO | PDO |

**Time semantics (Y.2):** datetime columns are `TEXT` holding canonical
`'Y-m-d H:i:s'` UTC. Every driver expression — including pgsql's
`to_char` form — yields that *text* shape so comparisons stay
lexicographic and `DEFAULT` clauses store the same format. Param-bound
modifiers are computed in PHP (`phpCutoff()` → `DateTimeImmutable`
UTC) so no driver interval syntax appears in bound values.

## 5. Out of scope (stays file/SQLite by design)

- `storage/identity/` key files, WASM assets, site-definitions,
  templates — filesystem artifacts, not DB.
- `VACUUM INTO` backup — becomes per-driver (§Y.3 runbook).
- Replicated-state content blobs already live in `resources/blobs/`
  files; only manifests/metadata are DB rows.

## 6. Verification plan

- **sqlite regression:** full Pest suite must pass unchanged —
  translation is identity for sqlite. ✅ 654 tests green.
- **mysql: ✅ VERIFIED live (Y.2, MySQL 9.x).** All five stores boot
  schema + serve on `TENDRILMESH_DB_DSN=mysql:…`. The dialect needed
  real-server fixes beyond the translation table:
  - batched heredoc DDL is split per-statement (`;` outside strings)
    and each statement translated independently — `--` comments
    stripped first
  - `CREATE [UNIQUE] INDEX IF NOT EXISTS` → `information_schema.
    STATISTICS` existence check (MySQL lacks index IF NOT EXISTS)
  - indexes on TEXT/BLOB columns get `(191)` prefix lengths looked up
    from `information_schema.COLUMNS`
  - keyed TEXT/BLOB → `VARCHAR(191)`/`VARBINARY(191)` (4-col utf8mb4
    unique constraints fit InnoDB's 3072-byte limit); unkeyed →
    `MEDIUMTEXT`/`MEDIUMBLOB` (canonical TEXT exceeds 64KB in practice)
  - TEXT/BLOB literal `DEFAULT 'x'` → `DEFAULT ('x')` expression form
  - partial indexes (`… WHERE cond`) → `STORED` generated column
    (`NULL` unless predicate holds — unique indexes ignore NULLs) +
    plain unique index; used by `idx_claims_resource`
  - reserved-word columns (`key`, `grant`, `value`, `position`,
    `schema`) backtick-quoted with keyword-context guards
    (`:placeholders`, `PRIMARY KEY`, `ON DUPLICATE KEY UPDATE` untouched)
  - `INSERT OR REPLACE` → `ON DUPLICATE KEY UPDATE` all-columns
  - FK `INTEGER` columns → `BIGINT` to match auto-increment parents
- **pgsql:** still unverified — needs a live pgsql instance (same
  residual as before; translation table + unit tests only).
- **exit criteria** (Roadmap §Y): node boots on MySQL ✅ (sqlite ✅
  zero-config; pgsql pending live verification).
