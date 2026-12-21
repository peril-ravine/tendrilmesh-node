<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Db;

use PDO;

/**
 * Driver-aware SQL translation layer (Workstream Y).
 *
 * Stores keep writing canonical (SQLite-shaped) SQL; the dialect
 * rewrites the known sqlite-isms at prepare/exec/query time so the
 * same code runs on sqlite (default), mysql/mariadb, and pgsql.
 * Design + audit: docs/Specs/DatabasePortability.md.
 *
 * Canonical constructs handled by translate():
 *   - INSERT OR IGNORE INTO …          → INSERT IGNORE / ON CONFLICT DO NOTHING
 *   - ON CONFLICT(cols) DO UPDATE SET…  → ON DUPLICATE KEY UPDATE (mysql)
 *   - ON CONFLICT DO NOTHING            → INSERT IGNORE / ON DUPLICATE KEY UPDATE pk=pk
 *   - datetime('now')                   → driver now-expression
 *   - datetime('now', '<modifier>')     → driver interval arithmetic
 *
 * NOT handled here (call-site changes, tracked in Y.1/Y.2):
 *   - PRAGMA table_info → tableColumns()
 *   - AUTOINCREMENT / data-type DDL → schema builders
 *   - LIKE case-sensitivity → per-site audit
 *   - datetime('now', :param) modifiers → compute cutoff in PHP (Y.2)
 */
final class SqlDialect
{
    private function __construct(
        public readonly string $driver,
    ) {}

    public static function for(PDO $pdo): self
    {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $driver = match ($driver) {
            'sqlite' => 'sqlite',
            'mysql' => 'mysql',
            'pgsql', 'postgres' => 'pgsql',
            default => throw new \RuntimeException("Unsupported PDO driver: {$driver}"),
        };

        return new self($driver);
    }

    /**
     * Execute DDL/DML with driver awareness. Beyond translate(), this
     * covers the two MySQL DDL gaps translate() can't see:
     *   - CREATE [UNIQUE] INDEX IF NOT EXISTS — MySQL has no IF NOT
     *     EXISTS for indexes; existence is checked via
     *     information_schema.STATISTICS instead.
     *   - Indexes/prefixes on TEXT/BLOB columns — MySQL requires an
     *     explicit prefix length; column types are looked up in
     *     information_schema.COLUMNS and rewritten to col(191).
     */
    public function exec(PDO $db, string $sql): int|false
    {
        if ($this->driver !== 'mysql') {
            return $db->exec($this->translate($sql));
        }
        // Stores batch DDL heredocs (CREATE TABLE + CREATE INDEX …,
        // sometimes with -- comments) into one exec — translate and
        // index-handle each statement separately since translate()'s
        // DDL rewrites are anchored to statement start.
        $result = 0;
        foreach ($this->splitStatements($sql) as $stmt) {
            $stmt = trim($this->stripLeadingComments($stmt));
            if ($stmt === '') {
                continue;
            }
            $stmt = $this->translate($stmt);
            // Partial indexes (CREATE INDEX … WHERE cond) don't exist
            // on MySQL — emulate via a STORED generated column that is
            // NULL unless the predicate holds, then index that.
            if (preg_match('/^CREATE\s+(UNIQUE\s+)?INDEX\s+IF\s+NOT\s+EXISTS\s+[`"\']?([A-Za-z_][A-Za-z0-9_]*)[`"\']?\s+ON\s+[`"\']?([A-Za-z_][A-Za-z0-9_]*)[`"\']?\s*\(([^)]*)\)\s+WHERE\s+(.+)$/is', $stmt, $pm)) {
                [, $unique, $idxName, $table, $colList, $cond] = $pm;
                if (! $this->mysqlIndexExists($db, $idxName)) {
                    $this->mysqlEnsurePartialIndex($db, $idxName, $table, $colList, $cond, $unique !== '');
                }

                continue;
            }
            if (preg_match('/^CREATE\s+(?:UNIQUE\s+)?INDEX\s+IF\s+NOT\s+EXISTS\s+[`"\']?([A-Za-z_][A-Za-z0-9_]*)/i', $stmt, $m)) {
                if ($this->mysqlIndexExists($db, $m[1])) {
                    continue;
                }
                $stmt = (string) preg_replace('/\bIF\s+NOT\s+EXISTS\b/i', '', $stmt, 1);
            }
            $stmt = $this->mysqlIndexPrefixes($db, $stmt);
            try {
                $result = $db->exec($stmt);
            } catch (\PDOException $e) {
                throw new \PDOException(
                    $e->getMessage().' [stmt: '.substr((string) preg_replace('/\s+/', ' ', $stmt), 0, 300).']',
                    (int) $e->getCode(),
                    $e
                );
            }
        }

        return $result;
    }

    /** Strip leading `--`, `#`, and `/* *\/` comments from a statement. */
    private function stripLeadingComments(string $sql): string
    {
        $sql = ltrim($sql);
        while (true) {
            $stripped = preg_replace(
                '/\A(?:--[^\n]*(?:\n|\z)|#[^\n]*(?:\n|\z)|\/\*.*?\*\/\s*)/s',
                '',
                $sql,
                1
            );
            if ($stripped === null || $stripped === $sql) {
                return $sql;
            }
            $sql = ltrim($stripped);
        }
    }

    /**
     * Split on ';' outside string literals — canonical DDL batches
     * statements into one exec call.
     *
     * @return array<int, string>
     */
    private function splitStatements(string $sql): array
    {
        $out = [];
        $len = strlen($sql);
        $start = 0;
        $i = 0;
        while ($i < $len) {
            $c = $sql[$i];
            if ($c === "'" || $c === '"' || $c === '`') {
                $j = $i + 1;
                while ($j < $len) {
                    if ($sql[$j] === '\\') {
                        $j += 2;

                        continue;
                    }
                    if ($sql[$j] === $c) {
                        break;
                    }
                    $j++;
                }
                $i = min($j + 1, $len);

                continue;
            }
            if ($c === ';') {
                $out[] = substr($sql, $start, $i - $start);
                $start = $i + 1;
            }
            $i++;
        }
        $out[] = substr($sql, $start);

        return $out;
    }

    /**
     * Rewrite canonical SQL into driver SQL. Applied to every
     * prepare/exec/query — must be idempotent and side-effect free.
     */
    public function translate(string $sql): string
    {
        return match ($this->driver) {
            'sqlite' => $sql,
            'mysql' => $this->translateMysql($sql),
            'pgsql' => $this->translatePgsql($sql),
            default => $sql,
        };
    }

    /**
     * Driver now-expression producing the canonical 'Y-m-d H:i:s' UTC
     * *text* timestamp. ContentStore datetime columns are TEXT holding
     * that format, so comparisons and DEFAULT clauses must yield text —
     * a native timestamp type would break lexicographic ordering on
     * pgsql and type coercion assumptions on mysql.
     */
    public function nowExpr(): string
    {
        return match ($this->driver) {
            'sqlite' => "datetime('now')",
            'mysql' => 'UTC_TIMESTAMP()',
            'pgsql' => "to_char((NOW() AT TIME ZONE 'UTC'), 'YYYY-MM-DD HH:MM:SS')",
            default => 'CURRENT_TIMESTAMP',
        };
    }

    /**
     * now + interval for literal modifiers like '-90 days', '+7 days',
     * '-1 hour'. Returns null for param-bound modifiers — those call
     * sites compute the cutoff in PHP instead via phpCutoff() (Y.2).
     */
    public function nowPlus(string $modifier): ?string
    {
        if (! preg_match('/^([+-])\s*(\d+)\s+([a-zA-Z]+)$/', trim($modifier), $m)) {
            return null;
        }
        [, $sign, $n, $unit] = $m;
        $n = (int) $n * ($sign === '-' ? -1 : 1);

        return match ($this->driver) {
            'sqlite' => "datetime('now', '{$modifier}')",
            'mysql' => sprintf(
                'UTC_TIMESTAMP() %s INTERVAL %d %s',
                $n < 0 ? '-' : '+', abs($n), strtoupper($this->mysqlUnit($unit))
            ),
            'pgsql' => sprintf(
                "to_char(((NOW() AT TIME ZONE 'UTC') %s INTERVAL '%d %s'), 'YYYY-MM-DD HH:MM:SS')",
                $n < 0 ? '-' : '+', abs($n), strtolower($unit)
            ),
            default => null,
        };
    }

    /**
     * PHP-side cutoff for `datetime('now', :param)` call sites —
     * accepts sqlite modifier syntax ('-1 hour', '+7 days', '-90 days')
     * and returns the canonical 'Y-m-d H:i:s' UTC string to bind
     * directly. Returns null for unparseable modifiers so callers can
     * fall back to the raw value (sqlite still understands it).
     */
    public function phpCutoff(string $modifier): ?string
    {
        try {
            $dt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $modified = $dt->modify($modifier);
            if ($modified === false) {
                return null;
            }

            return $modified->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return null;
        }
    }

    /** Integer primary-key identity fragment for CREATE TABLE. */
    public function autoIncrement(): string
    {
        return match ($this->driver) {
            'sqlite' => 'INTEGER PRIMARY KEY AUTOINCREMENT',
            'mysql' => 'BIGINT AUTO_INCREMENT PRIMARY KEY',
            'pgsql' => 'BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY',
            default => 'INTEGER PRIMARY KEY',
        };
    }

    /** Boolean column DDL. */
    public function booleanDdl(): string
    {
        return match ($this->driver) {
            'sqlite', 'mysql' => 'INTEGER',
            'pgsql' => 'BOOLEAN',
            default => 'INTEGER',
        };
    }

    /**
     * Map a canonical column type to the driver type. Canonical set:
     * TEXT, INTEGER, REAL, BLOB (+ INTEGER PRIMARY KEY AUTOINCREMENT
     * handled separately via autoIncrement()).
     */
    public function dataType(string $canonical): string
    {
        return match (strtoupper(trim($canonical))) {
            'TEXT' => 'TEXT',
            'INTEGER' => 'INTEGER',
            'REAL' => $this->driver === 'pgsql' ? 'DOUBLE PRECISION' : 'REAL',
            'BLOB' => $this->driver === 'pgsql' ? 'BYTEA' : 'BLOB',
            default => $canonical,
        };
    }

    public function quoteIdent(string $ident): string
    {
        return match ($this->driver) {
            'sqlite', 'mysql' => '`'.str_replace('`', '``', $ident).'`',
            'pgsql' => '"'.str_replace('"', '""', $ident).'"',
            default => $ident,
        };
    }

    /**
     * Schema-version gate — replaces ContentStore's PRAGMA user_version
     * so ensureSchema() runs once per version on every driver.
     * sqlite uses PRAGMA user_version; server drivers use a
     * schema_meta single-row table created lazily.
     */
    public function schemaVersion(PDO $db): int
    {
        if ($this->driver === 'mysql' || $this->driver === 'pgsql') {
            $this->ensureMetaTable($db);
        }

        return match ($this->driver) {
            'sqlite' => (int) $db->query('PRAGMA user_version')->fetchColumn(),
            'mysql', 'pgsql' => $this->metaVersion($db, 'SELECT version FROM schema_meta WHERE id = 1'),
            default => 0,
        };
    }

    public function setSchemaVersion(PDO $db, int $version): void
    {
        match ($this->driver) {
            'sqlite' => $db->exec('PRAGMA user_version = '.$version),
            'mysql' => $this->setMetaVersion($db, 'INSERT INTO schema_meta (id, version) VALUES (1, ?) ON DUPLICATE KEY UPDATE version = VALUES(version)', $version),
            'pgsql' => $this->setMetaVersion($db, 'INSERT INTO schema_meta (id, version) VALUES (1, ?) ON CONFLICT (id) DO UPDATE SET version = EXCLUDED.version', $version),
            default => null,
        };
    }

    /**
     * Portable column listing for a table — replaces PRAGMA table_info.
     *
     * @return array<int, array{name: string, type: string, notnull: bool, dflt_value: ?string, pk: int}>
     */
    public function tableColumns(PDO $db, string $table): array
    {
        return match ($this->driver) {
            'sqlite' => $this->sqliteColumns($db, $table),
            'mysql' => $this->mysqlColumns($db, $table),
            'pgsql' => $this->pgsqlColumns($db, $table),
            default => [],
        };
    }

    // ---- driver translations -------------------------------------------

    private function translateMysql(string $sql): string
    {
        // INSERT OR REPLACE → INSERT … ON DUPLICATE KEY UPDATE (all cols)
        $sql = $this->rewriteOrReplace($sql);
        // INSERT OR IGNORE → INSERT IGNORE
        $sql = preg_replace('/\bINSERT\s+OR\s+IGNORE\s+INTO\b/i', 'INSERT IGNORE INTO', $sql);
        // ON CONFLICT … DO NOTHING → INSERT IGNORE covers the no-op case.
        $sql = $this->rewriteConflictNothing($sql);
        // ON CONFLICT(cols) DO UPDATE SET … → ON DUPLICATE KEY UPDATE …
        $sql = $this->rewriteConflictUpdate($sql);
        // datetime('now'[, 'modifier']) → MySQL expressions
        $sql = $this->rewriteDateTime($sql);
        // DDL: sqlite identity → mysql auto_increment; REAL → DOUBLE.
        $sql = str_replace('INTEGER PRIMARY KEY AUTOINCREMENT', $this->autoIncrement(), $sql);
        $sql = (string) preg_replace('/\bREAL\b/', 'DOUBLE', $sql);
        // MySQL can't index TEXT/BLOB — keyed columns become
        // length-bounded VARCHAR/VARBINARY.
        if (preg_match('/^\s*CREATE\s+TABLE\b/i', $sql)) {
            $sql = $this->mysqlRewriteCreateTable($sql);
        } elseif (preg_match('/^\s*ALTER\s+TABLE\b/i', $sql)) {
            $sql = $this->mysqlRewriteAlterAdd($sql);
        }
        // Canonical schema has columns named `key`/`grant`/`value` —
        // reserved on MySQL. Quote them wherever they appear as
        // identifiers (string literals and :placeholders untouched).
        $sql = $this->mysqlQuoteReservedColumns($sql);

        return $sql;
    }

    /**
     * Columns named after MySQL reserved words, quoted as `ident`.
     * `key` needs keyword-context guards (PRIMARY KEY, FOREIGN KEY,
     * UNIQUE KEY, ON DUPLICATE KEY UPDATE, KEY index definitions);
     * `grant`/`value` are quoted unconditionally outside strings.
     */
    private const MYSQL_RESERVED_COLUMNS = ['key', 'grant', 'value', 'position', 'schema'];

    private function mysqlQuoteReservedColumns(string $sql): string
    {
        $out = '';
        $len = strlen($sql);
        $i = 0;
        while ($i < $len) {
            $c = $sql[$i];
            // String / quoted-ident passthrough.
            if ($c === "'" || $c === '"' || $c === '`') {
                $j = $i + 1;
                while ($j < $len) {
                    if ($sql[$j] === '\\') {
                        $j += 2;

                        continue;
                    }
                    if ($sql[$j] === $c) {
                        break;
                    }
                    $j++;
                }
                $out .= substr($sql, $i, min($j + 1, $len) - $i);
                $i = min($j + 1, $len);

                continue;
            }
            if (preg_match('/\G[A-Za-z_][A-Za-z0-9_]*/', $sql, $m, 0, $i) === 1) {
                $word = $m[0];
                $lower = strtolower($word);
                $end = $i + strlen($word);
                if (in_array($lower, self::MYSQL_RESERVED_COLUMNS, true)
                    && ! $this->isPlaceholderPrefix($sql, $i)
                    && ! $this->isKeyKeywordContext($sql, $i, $end, $lower)) {
                    $out .= '`'.$word.'`';
                    $i = $end;

                    continue;
                }
                $out .= $word;
                $i = $end;

                continue;
            }
            $out .= $c;
            $i++;
        }

        return $out;
    }

    /** `:key` / `::key` bind placeholders must not be quoted. */
    private function isPlaceholderPrefix(string $sql, int $pos): bool
    {
        return $pos > 0 && $sql[$pos - 1] === ':';
    }

    /**
     * `key` is a SQL keyword in PRIMARY/FOREIGN/UNIQUE KEY, ON DUPLICATE
     * KEY UPDATE, and `KEY name (…)` index definitions — leave those
     * bare. Everything else named `key` is the column → quote it.
     */
    private function isKeyKeywordContext(string $sql, int $start, int $end, string $lower): bool
    {
        if ($lower !== 'key') {
            return false;
        }
        // Previous significant word.
        $before = substr($sql, 0, $start);
        if (preg_match('/([A-Za-z_]+)\s*$/', $before, $m)
            && in_array(strtolower($m[1]), ['primary', 'foreign', 'unique', 'duplicate'], true)) {
            return true;
        }
        // `KEY index_name (` — index definition, not a column ref.
        // A following SQL type (VARCHAR(191), TEXT, …) means this is a
        // column def like `key VARCHAR(191) PRIMARY KEY`.
        $after = substr($sql, $end);
        if (preg_match('/^\s*\(/', $after)) {
            return true; // `KEY (cols)` bare index def
        }
        if (preg_match('/^\s*[`"\']?([A-Za-z_]+)[`"\']?\s*\(/', $after, $tm)
            && ! in_array(strtoupper($tm[1]), self::MYSQL_COLUMN_TYPES, true)) {
            return true;
        }

        return false;
    }

    /** Canonical + generated column types — never index names. */
    private const MYSQL_COLUMN_TYPES = [
        'TEXT', 'BLOB', 'INTEGER', 'INT', 'BIGINT', 'SMALLINT', 'TINYINT',
        'REAL', 'DOUBLE', 'FLOAT', 'DECIMAL', 'NUMERIC', 'BOOLEAN',
        'VARCHAR', 'CHAR', 'VARBINARY', 'BINARY', 'DATE', 'DATETIME',
        'TIMESTAMP', 'TIME', 'JSON', 'ENUM', 'SET',
    ];

    private function translatePgsql(string $sql): string
    {
        // INSERT OR IGNORE → INSERT … ON CONFLICT DO NOTHING (append)
        if (preg_match('/^\s*INSERT\s+OR\s+IGNORE\s+INTO\b/i', $sql)) {
            $sql = preg_replace('/^\s*INSERT\s+OR\s+IGNORE\s+INTO\b/i', 'INSERT INTO', $sql);
            $sql = $this->appendConflictNothing($sql);
        }
        // ON CONFLICT … DO NOTHING already valid in pgsql — no-op.
        // ON CONFLICT(cols) DO UPDATE SET … already valid — no-op.
        // datetime('now'[, 'modifier']) → NOW() expressions
        $sql = $this->rewriteDateTime($sql);
        // DDL: sqlite identity → pgsql identity; BLOB → BYTEA, REAL →
        // DOUBLE PRECISION (sqlite REAL is 8-byte; pgsql REAL is float4).
        $sql = str_replace('INTEGER PRIMARY KEY AUTOINCREMENT', $this->autoIncrement(), $sql);
        $sql = (string) preg_replace('/\bBLOB\b/', 'BYTEA', $sql);
        $sql = (string) preg_replace('/\bREAL\b/', 'DOUBLE PRECISION', $sql);
        // LIKE is case-insensitive on sqlite (ASCII) and mysql (ci
        // collations); pgsql LIKE is case-sensitive — ILIKE restores
        // the canonical semantics. All LIKE sites use bound params.
        $sql = (string) preg_replace('/(?<![A-Za-z0-9_])LIKE(?![A-Za-z0-9_])/i', 'ILIKE', $sql);

        return $sql;
    }

    /**
     * `INSERT OR REPLACE INTO t (cols) VALUES …` → mysql upsert that
     * updates every listed column on duplicate key. Only the VALUES
     * form is rewritten; SELECT-form OR REPLACE is left untouched.
     */
    private function rewriteOrReplace(string $sql): string
    {
        if (! preg_match('/\bINSERT\s+OR\s+REPLACE\s+INTO\s+(`?[^\s(]+`?)\s*\(([^)]*)\)/i', $sql, $m)) {
            return $sql;
        }
        $cols = array_map(
            static fn (string $c): string => trim($c, " \t\n\r`\"'"),
            explode(',', $m[2])
        );
        $cols = array_values(array_filter($cols, static fn (string $c): bool => $c !== ''));
        if ($cols === []) {
            return $sql;
        }
        // Strip OR REPLACE from the head; the upsert clause appends at
        // the end so VALUES (…) placeholders stay in place.
        $sql = (string) preg_replace('/\bINSERT\s+OR\s+REPLACE\s+INTO\b/i', 'INSERT INTO', $sql, 1);
        $updates = implode(', ', array_map(
            static fn (string $c): string => '`'.str_replace('`', '``', $c).'` = VALUES(`'.str_replace('`', '``', $c).'`)',
            $cols
        ));
        $sql = rtrim($sql);
        $semi = str_ends_with($sql, ';') ? ';' : '';
        if ($semi !== '') {
            $sql = substr($sql, 0, -1);
        }

        return rtrim($sql).' ON DUPLICATE KEY UPDATE '.$updates.$semi;
    }

    /**
     * Rewrite `ON CONFLICT (cols) DO UPDATE SET assignments` tails into
     * MySQL `ON DUPLICATE KEY UPDATE assignments`, mapping
     * `col = excluded.col` → `col = VALUES(col)`. Literal/param
     * assignments pass through unchanged.
     */
    private function rewriteConflictUpdate(string $sql): string
    {
        if (! preg_match('/\bON\s+CONFLICT\s*\([^)]*\)\s+DO\s+UPDATE\s+SET\s*/i', $sql)) {
            return $sql;
        }

        return (string) preg_replace_callback(
            '/\bON\s+CONFLICT\s*\([^)]*\)\s+DO\s+UPDATE\s+SET\s*(.+?)(?=;\s*$|$)/is',
            function (array $m): string {
                $assignments = $m[1];
                // excluded.col → VALUES(col); keep other RHS as-is.
                $assignments = (string) preg_replace(
                    '/\bexcluded\.([a-zA-Z_][a-zA-Z0-9_]*)/i',
                    'VALUES($1)',
                    $assignments
                );
                // Strip a trailing WHERE clause — MySQL ODKU has none;
                // sqlite upserts with WHERE are rare and get audited in Y.2.
                $assignments = (string) preg_replace('/\s+WHERE\s+.+$/is', '', $assignments);

                return 'ON DUPLICATE KEY UPDATE '.$assignments;
            },
            $sql
        );
    }

    /**
     * `ON CONFLICT … DO NOTHING` → driver no-op form. For mysql the
     * only safe generic rewrite is INSERT IGNORE on the statement
     * head plus stripping the conflict clause.
     */
    private function rewriteConflictNothing(string $sql): string
    {
        if (! preg_match('/\bON\s+CONFLICT\b[^;]*?\bDO\s+NOTHING\b/i', $sql)) {
            return $sql;
        }
        // INSERT IGNORE already implies do-nothing on any conflict.
        $sql = rtrim((string) preg_replace('/\bON\s+CONFLICT\b[^;]*?\bDO\s+NOTHING\b\s*;?\s*$/i', '', $sql));
        if (stripos(ltrim($sql), 'INSERT ') === 0 && stripos($sql, 'INSERT IGNORE') === false) {
            $sql = (string) preg_replace('/^\s*INSERT\s+/i', 'INSERT IGNORE ', $sql, 1);
        }

        return $sql;
    }

    /** Append `ON CONFLICT DO NOTHING` for pgsql INSERT OR IGNORE. */
    private function appendConflictNothing(string $sql): string
    {
        if (preg_match('/\bON\s+CONFLICT\b/i', $sql)) {
            return $sql;
        }
        $sql = rtrim($sql);
        if (str_ends_with($sql, ';')) {
            $sql = substr($sql, 0, -1);
        }

        return $sql.' ON CONFLICT DO NOTHING';
    }

    /**
     * Rewrite datetime('now') and literal-modifier forms. Param-bound
     * modifiers (`datetime('now', :x)`) are left untouched — Y.2
     * converts those call sites to PHP-computed cutoffs.
     */
    private function rewriteDateTime(string $sql): string
    {
        return (string) preg_replace_callback(
            "/datetime\('now'\s*(?:,\s*'([^']*)')?\s*\)/i",
            function (array $m): string {
                $modifier = $m[1] ?? null;
                if ($modifier === null) {
                    return $this->nowExpr();
                }
                $expr = $this->nowPlus($modifier);

                // Unparseable literal modifier: fall back to bare now()
                // would be WRONG (changes semantics) — leave the sqlite
                // form so it fails loudly on non-sqlite drivers in dev.
                return $expr ?? "datetime('now', '{$modifier}')";
            },
            $sql
        );
    }

    /**
     * CREATE TABLE: TEXT/BLOB columns that participate in PRIMARY KEY,
     * UNIQUE, KEY/INDEX, or FOREIGN KEY constraints are rewritten to
     * VARCHAR(191)/VARBINARY(191) — MySQL refuses unbounded types in
     * keys. Unkeyed TEXT/BLOB columns pass through unchanged.
     */
    private function mysqlRewriteCreateTable(string $sql): string
    {
        $open = strpos($sql, '(');
        if ($open === false) {
            return $sql;
        }
        $depth = 0;
        $close = null;
        $len = strlen($sql);
        for ($i = $open; $i < $len; $i++) {
            if ($sql[$i] === '(') {
                $depth++;
            } elseif ($sql[$i] === ')' && --$depth === 0) {
                $close = $i;
                break;
            }
        }
        if ($close === null) {
            return $sql;
        }

        $defs = $this->splitDefs(substr($sql, $open + 1, $close - $open - 1));
        $keyed = [];
        foreach ($defs as $def) {
            // Table constraints. KEY/INDEX only count when followed by
            // an optional name then '(' — a column literally named
            // `key` (e.g. `key TEXT PRIMARY KEY`) is a column def.
            $isConstraint = (bool) preg_match(
                '/^\s*(?:PRIMARY\s+KEY|UNIQUE|FOREIGN\s+KEY|CONSTRAINT)\b/i',
                $def
            ) || (bool) preg_match(
                '/^\s*(?:KEY|INDEX)\s*(?:[`"\']?[A-Za-z_][A-Za-z0-9_]*[`"\']?\s*)?\(/i',
                $def
            );
            if ($isConstraint) {
                if (preg_match('/\(([^)]*)\)/', $def, $m)) {
                    foreach (explode(',', $m[1]) as $col) {
                        $col = trim((string) preg_replace('/\s+(ASC|DESC)\b.*$/i', '', trim($col, " \t\n\r`\"'")));
                        if ($col !== '') {
                            $keyed[$col] = true;
                        }
                    }
                }
            } elseif (preg_match('/^\s*`?([A-Za-z_][A-Za-z0-9_]*)`?\s+/s', $def, $m)
                && preg_match('/\b(PRIMARY\s+KEY|UNIQUE|REFERENCES)\b/i', $def)) {
                $keyed[$m[1]] = true;
            }
        }

        foreach ($defs as $i => $def) {
            // FK columns must match the referenced BIGINT identity type.
            if (preg_match('/\bINTEGER\b/i', $def) && preg_match('/\bREFERENCES\b/i', $def)) {
                $defs[$i] = (string) preg_replace('/\bINTEGER\b/i', 'BIGINT', $def, 1);
                $def = $defs[$i];
            }
            if (preg_match('/^\s*`?([A-Za-z_][A-Za-z0-9_]*)`?\s+(TEXT|BLOB)\b/i', $def, $m)) {
                if (isset($keyed[$m[1]])) {
                    $defs[$i] = (string) preg_replace(
                        '/\b'.strtoupper($m[2]).'\b/',
                        $m[2] === 'TEXT' ? 'VARCHAR(191)' : 'VARBINARY(191)',
                        $def,
                        1
                    );
                } else {
                    // Unkeyed TEXT→MEDIUMTEXT / BLOB→MEDIUMBLOB: sqlite
                    // TEXT is unbounded; canonical node data (JSON
                    // payloads, post bodies) legitimately exceeds the
                    // 64KB base types. Off-page storage makes the wider
                    // cap effectively free.
                    $defs[$i] = $this->mysqlTextColumnDefault(
                        (string) preg_replace(
                            '/\b'.strtoupper($m[2]).'\b/',
                            $m[2] === 'TEXT' ? 'MEDIUMTEXT' : 'MEDIUMBLOB',
                            $def,
                            1
                        )
                    );
                }
            }
        }

        return substr($sql, 0, $open + 1).implode(',', $defs).substr($sql, $close);
    }

    /**
     * MySQL forbids literal DEFAULTs on TEXT/BLOB columns — wrap them
     * as expression defaults: DEFAULT 'x' → DEFAULT ('x'). Already
     * parenthesized/expression defaults are left alone.
     */
    private function mysqlTextColumnDefault(string $def): string
    {
        if (! preg_match('/\b(?:TEXT|BLOB|MEDIUMTEXT|MEDIUMBLOB|LONGTEXT|LONGBLOB|TINYTEXT|TINYBLOB)\b/i', $def)) {
            return $def;
        }

        return (string) preg_replace(
            "/\bDEFAULT\s+('(?:[^'\\\\]|\\\\.)*'|\"(?:[^\"\\\\]|\\\\.)*\"|-?\d+(?:\.\d+)?|NULL)(?![\w(])/i",
            'DEFAULT ($1)',
            $def
        );
    }

    /**
     * ALTER TABLE … ADD COLUMN: same keyed-TEXT rule for inline
     * PRIMARY KEY/UNIQUE/REFERENCES constraints.
     */
    private function mysqlRewriteAlterAdd(string $sql): string
    {
        return (string) preg_replace_callback(
            '/\bADD\s+(?:COLUMN\s+)?(`?[A-Za-z_][A-Za-z0-9_]*`?)\s+(TEXT|BLOB)\b([^,;]*)/i',
            function (array $m): string {
                $keyed = (bool) preg_match('/\b(PRIMARY\s+KEY|UNIQUE|REFERENCES)\b/i', $m[3]);
                $type = $keyed
                    ? (strtoupper($m[2]) === 'TEXT' ? 'VARCHAR(191)' : 'VARBINARY(191)')
                    : (strtoupper($m[2]) === 'TEXT' ? 'MEDIUMTEXT' : 'MEDIUMBLOB');
                $def = 'ADD COLUMN '.$m[1].' '.$type.$m[3];

                return $keyed ? $def : $this->mysqlTextColumnDefault($def);
            },
            $sql
        );
    }

    /**
     * Split a CREATE TABLE body on top-level commas (paren depth 0,
     * single-quote aware for DEFAULT 'a,b' literals).
     *
     * @return array<int, string>
     */
    private function splitDefs(string $body): array
    {
        $defs = [];
        $depth = 0;
        $inStr = false;
        $start = 0;
        $len = strlen($body);
        for ($i = 0; $i < $len; $i++) {
            $c = $body[$i];
            if ($inStr) {
                if ($c === "'" && ($i === 0 || $body[$i - 1] !== '\\')) {
                    $inStr = false;
                }
            } elseif ($c === "'") {
                $inStr = true;
            } elseif ($c === '(') {
                $depth++;
            } elseif ($c === ')') {
                $depth--;
            } elseif ($c === ',' && $depth === 0) {
                $defs[] = substr($body, $start, $i - $start);
                $start = $i + 1;
            }
        }
        $defs[] = substr($body, $start);

        return $defs;
    }

    /**
     * Emulate `CREATE [UNIQUE] INDEX name ON t (cols) WHERE cond` on
     * MySQL: a STORED generated column holding a delimiter-joined key
     * when cond holds (NULL otherwise — unique indexes ignore NULLs),
     * then a plain index on that column.
     */
    private function mysqlEnsurePartialIndex(PDO $db, string $idxName, string $table, string $colList, string $cond, bool $unique): void
    {
        $genCol = $idxName.'_gen';
        $cols = array_map(
            static fn (string $c): string => trim($c, " \t\n\r`\"'"),
            explode(',', $colList)
        );
        $hasCol = array_column($this->tableColumns($db, $table), 'name');
        if (! in_array($genCol, $hasCol, true)) {
            $quoted = implode(', ', array_map(
                fn (string $c): string => '`'.str_replace('`', '``', $c).'`',
                $cols
            ));
            $concat = 'LEFT(CONCAT_WS(CHAR(31), '.$quoted.'), 512)';
            $db->exec(sprintf(
                'ALTER TABLE `%s` ADD COLUMN `%s` VARCHAR(512) GENERATED ALWAYS AS (CASE WHEN (%s) THEN %s END) STORED',
                str_replace('`', '``', $table),
                str_replace('`', '``', $genCol),
                $this->mysqlQuoteReservedColumns($cond),
                $concat
            ));
        }
        $db->exec(sprintf(
            'CREATE %sINDEX `%s` ON `%s` (`%s`)',
            $unique ? 'UNIQUE ' : '',
            str_replace('`', '``', $idxName),
            str_replace('`', '``', $table),
            str_replace('`', '``', $genCol)
        ));
    }

    /** Backtick-quote an identifier unconditionally (mysql). */
    private function mysqlQuoteIdent(string $ident): string
    {
        return '`'.str_replace('`', '``', $ident).'`';
    }

    private function mysqlIndexExists(PDO $db, string $name): bool
    {
        $stmt = $db->prepare(
            'SELECT COUNT(*) FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND INDEX_NAME = ?'
        );
        $stmt->execute([$name]);

        return (int) $stmt->fetchColumn() > 0;
    }

    /**
     * For CREATE INDEX on mysql: TEXT/BLOB-family columns need an
     * explicit prefix length. Column types are read from
     * information_schema and bare column refs rewritten to col(191).
     */
    private function mysqlIndexPrefixes(PDO $db, string $sql): string
    {
        if (! preg_match('/^\s*CREATE\s+(?:UNIQUE\s+)?INDEX\s+[`"\']?[A-Za-z_][A-Za-z0-9_]*[`"\']?\s+ON\s+[`"\']?([A-Za-z_][A-Za-z0-9_]*)[`"\']?\s*\(([^)]*)\)/i', $sql, $m)) {
            return $sql;
        }
        [, $table, $colList] = $m;
        $types = [];
        $stmt = $db->prepare(
            'SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
        );
        $stmt->execute([$table]);
        foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) ?: [] as $col => $type) {
            $types[strtolower((string) $col)] = strtolower((string) $type);
        }
        if ($types === []) {
            return $sql;
        }

        $cols = array_map('trim', explode(',', $colList));
        $changed = false;
        foreach ($cols as $i => $col) {
            $bare = trim($col, " `\"'");
            if (str_contains($bare, '(')) {
                continue; // already prefixed or an expression
            }
            $type = $types[strtolower($bare)] ?? null;
            if ($type !== null && in_array($type, ['text', 'tinytext', 'mediumtext', 'longtext', 'blob', 'tinyblob', 'mediumblob', 'longblob'], true)) {
                $cols[$i] = $this->mysqlQuoteIdent($bare).'(191)';
                $changed = true;
            } elseif (in_array(strtolower($bare), self::MYSQL_RESERVED_COLUMNS, true)) {
                $cols[$i] = $this->mysqlQuoteIdent($bare);
                $changed = true;
            }
        }
        if (! $changed) {
            return $sql;
        }

        return (string) preg_replace(
            '/(ON\s+[`"\']?'.preg_quote($table, '/').'[`"\']?\s*\()[^)]*(\))/i',
            '$1'.implode(', ', $cols).'$2',
            $sql,
            1
        );
    }

    private function mysqlUnit(string $unit): string
    {
        return match (strtolower($unit)) {
            'second', 'seconds' => 'SECOND',
            'minute', 'minutes' => 'MINUTE',
            'hour', 'hours' => 'HOUR',
            'day', 'days' => 'DAY',
            'week', 'weeks' => 'WEEK',
            'month', 'months' => 'MONTH',
            'year', 'years' => 'YEAR',
            default => 'DAY',
        };
    }

    private function ensureMetaTable(PDO $db): void
    {
        $db->exec(match ($this->driver) {
            'mysql' => 'CREATE TABLE IF NOT EXISTS schema_meta (id TINYINT PRIMARY KEY, version INT NOT NULL)',
            'pgsql' => 'CREATE TABLE IF NOT EXISTS schema_meta (id SMALLINT PRIMARY KEY, version INTEGER NOT NULL)',
            default => '',
        });
    }

    private function metaVersion(PDO $db, string $sql): int
    {
        $stmt = $db->query($sql);
        $v = $stmt === false ? false : $stmt->fetchColumn();

        return $v === false ? 0 : (int) $v;
    }

    private function setMetaVersion(PDO $db, string $sql, int $version): void
    {
        $this->ensureMetaTable($db);
        $stmt = $db->prepare($sql);
        $stmt->execute([$version]);
    }

    /** @return array<int, array{name: string, type: string, notnull: bool, dflt_value: ?string, pk: int}> */
    private function sqliteColumns(PDO $db, string $table): array
    {
        $stmt = $db->query("PRAGMA table_info(`{$table}`)");
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $out[] = [
                'name' => (string) $row['name'],
                'type' => (string) ($row['type'] ?? ''),
                'notnull' => (int) ($row['notnull'] ?? 0) === 1,
                'dflt_value' => $row['dflt_value'] ?? null,
                'pk' => (int) ($row['pk'] ?? 0),
            ];
        }

        return $out;
    }

    /** @return array<int, array{name: string, type: string, notnull: bool, dflt_value: ?string, pk: int}> */
    private function mysqlColumns(PDO $db, string $table): array
    {
        $stmt = $db->prepare(
            'SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLUMN_KEY
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
        );
        $stmt->execute([$table]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $out[] = [
                'name' => (string) $row['COLUMN_NAME'],
                'type' => (string) $row['COLUMN_TYPE'],
                'notnull' => strtoupper((string) $row['IS_NULLABLE']) === 'NO',
                'dflt_value' => $row['COLUMN_DEFAULT'],
                'pk' => strtoupper((string) $row['COLUMN_KEY']) === 'PRI' ? 1 : 0,
            ];
        }

        return $out;
    }

    /** @return array<int, array{name: string, type: string, notnull: bool, dflt_value: ?string, pk: int}> */
    private function pgsqlColumns(PDO $db, string $table): array
    {
        $stmt = $db->prepare(
            'SELECT a.attname AS name, format_type(a.atttypid, a.atttypmod) AS type,
                    a.attnotnull AS notnull, pg_get_expr(d.adbin, d.adrelid) AS dflt_value,
                    (SELECT array_position(i.indkey, a.attnum) IS NOT NULL
                     FROM pg_index i WHERE i.indrelid = a.attrelid AND i.indisprimary) AS pk
             FROM pg_attribute a
             LEFT JOIN pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum
             WHERE a.attrelid = ?::regclass AND a.attnum > 0 AND NOT a.attisdropped
             ORDER BY a.attnum'
        );
        $stmt->execute([$table]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $out[] = [
                'name' => (string) $row['name'],
                'type' => (string) $row['type'],
                'notnull' => in_array($row['notnull'], [true, 't', '1', 1], true),
                'dflt_value' => $row['dflt_value'],
                'pk' => in_array($row['pk'], [true, 't', 1], true) ? 1 : 0,
            ];
        }

        return $out;
    }
}
