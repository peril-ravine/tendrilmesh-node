<?php

declare(strict_types=1);

use TendrilMesh\Node\Db\DbFactory;
use TendrilMesh\Node\Db\SqlDialect;

/**
 * Y.0 dialect layer: canonical (SQLite-shaped) SQL translates to each
 * supported driver; sqlite translation is identity so the existing
 * suite is the regression gate.
 */
it('factory resolves specs: bare path, sqlite DSN, driver aliases', function () {
    expect(DbFactory::dsn('/tmp/x.sqlite'))->toBe('sqlite:/tmp/x.sqlite')
        ->and(DbFactory::dsn('sqlite::memory:'))->toBe('sqlite::memory:')
        ->and(DbFactory::dsn('mysql:host=db;dbname=app'))->toBe('mysql:host=db;dbname=app')
        ->and(DbFactory::dsn('mariadb:host=db;dbname=app'))->toBe('mysql:host=db;dbname=app')
        ->and(DbFactory::dsn('postgres:host=db;dbname=app'))->toBe('pgsql:host=db;dbname=app');
});

it('factory opens sqlite connections from path and memory DSN', function () {
    [$pdo, $dialect] = DbFactory::connection('sqlite::memory:');
    expect($dialect->driver)->toBe('sqlite')
        ->and($pdo->query('SELECT 1')->fetchColumn())->toBe(1);
});

it('specFor prefers per-store DSN, then shared DSN, then legacy path', function () {
    clearDsnEnv();
    putenv('TENDRILMESH_DB_DSN=pgsql:host=shared;dbname=app');
    $_ENV['TENDRILMESH_DB_DSN'] = $_SERVER['TENDRILMESH_DB_DSN'] = 'pgsql:host=shared;dbname=app';
    putenv('TENDRILMESH_DB_DSN_GOSSIP=mysql:host=g;dbname=g');
    $_ENV['TENDRILMESH_DB_DSN_GOSSIP'] = $_SERVER['TENDRILMESH_DB_DSN_GOSSIP'] = 'mysql:host=g;dbname=g';
    try {
        expect(DbFactory::specFor('gossip', '/legacy/g.sqlite'))->toBe('mysql:host=g;dbname=g')
            ->and(DbFactory::specFor('content', '/legacy/c.sqlite'))->toBe('pgsql:host=shared;dbname=app');
        clearDsnEnv();
        expect(DbFactory::specFor('content', '/legacy/c.sqlite'))->toBe('/legacy/c.sqlite');
    } finally {
        clearDsnEnv();
    }
});

function clearDsnEnv(): void
{
    foreach (['TENDRILMESH_DB_DSN', 'TENDRILMESH_DB_DSN_GOSSIP'] as $key) {
        putenv($key);
        unset($_ENV[$key], $_SERVER[$key]);
    }
}

it('sqlite translation is identity', function () {
    $d = sqliteDialect();
    expect($d->translate("SELECT datetime('now')"))->toBe("SELECT datetime('now')")
        ->and($d->translate('INSERT OR IGNORE INTO t (a) VALUES (1)'))
        ->toBe('INSERT OR IGNORE INTO t (a) VALUES (1)');
});

it('mysql translation rewrites sqlite-isms', function () {
    $d = mysqlDialect();

    expect($d->translate("INSERT OR IGNORE INTO peers (peer_id) VALUES ('x')"))
        ->toBe("INSERT IGNORE INTO peers (peer_id) VALUES ('x')");

    // `key`/`value` are MySQL reserved words — quoted as identifiers.
    expect($d->translate(
        'INSERT INTO kv (key, value) VALUES (:k, :v) ON CONFLICT(key) DO UPDATE SET value = excluded.value'
    ))->toBe(
        'INSERT INTO kv (`key`, `value`) VALUES (:k, :v) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)'
    );

    // Mixed literal + excluded assignments.
    expect($d->translate(
        'INSERT INTO t (a, b) VALUES (1, 2) ON CONFLICT(a) DO UPDATE SET b = excluded.b, c = :c'
    ))->toBe(
        'INSERT INTO t (a, b) VALUES (1, 2) ON DUPLICATE KEY UPDATE b = VALUES(b), c = :c'
    );

    // DO NOTHING → INSERT IGNORE with clause stripped.
    expect($d->translate(
        'INSERT INTO conv (a, b) VALUES (1, 2) ON CONFLICT(conversation_id, user_id) DO NOTHING'
    ))->toBe('INSERT IGNORE INTO conv (a, b) VALUES (1, 2)');

    expect($d->translate("SELECT * FROM t WHERE ts < datetime('now')"))
        ->toBe('SELECT * FROM t WHERE ts < UTC_TIMESTAMP()');

    expect($d->translate("SELECT datetime('now', '-90 days')"))
        ->toBe('SELECT UTC_TIMESTAMP() - INTERVAL 90 DAY');
});

it('mysql translation handles OR REPLACE, keyed TEXT, and reserved columns', function () {
    $d = mysqlDialect();

    expect($d->translate('INSERT OR REPLACE INTO t (`id`, `key`) VALUES (?, ?)'))
        ->toBe('INSERT INTO t (`id`, `key`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `id` = VALUES(`id`), `key` = VALUES(`key`)');

    // Keyed TEXT → bounded VARCHAR; unkeyed TEXT → MEDIUMTEXT with
    // expression-wrapped literal default.
    expect($d->translate(
        "CREATE TABLE t (\n  id INTEGER PRIMARY KEY AUTOINCREMENT,\n  slug TEXT NOT NULL UNIQUE,\n  payload TEXT NOT NULL DEFAULT '{}',\n  blob BLOB\n)"
    ))->toBe(
        "CREATE TABLE t (\n  id BIGINT AUTO_INCREMENT PRIMARY KEY,\n  slug VARCHAR(191) NOT NULL UNIQUE,\n  payload MEDIUMTEXT NOT NULL DEFAULT ('{}'),\n  blob MEDIUMBLOB\n)"
    );

    // Reserved columns quote; :placeholders and keywords stay bare.
    expect($d->translate('SELECT * FROM t WHERE key = :key ORDER BY position'))
        ->toBe('SELECT * FROM t WHERE `key` = :key ORDER BY `position`');
    expect($d->translate('INSERT INTO kv (key, v) VALUES (:k, :v) ON CONFLICT(key) DO UPDATE SET v = excluded.v'))
        ->toBe('INSERT INTO kv (`key`, v) VALUES (:k, :v) ON DUPLICATE KEY UPDATE v = VALUES(v)');
});

it('pgsql translation rewrites sqlite-isms', function () {
    $d = pgsqlDialect();

    expect($d->translate('INSERT OR IGNORE INTO t (a) VALUES (1)'))
        ->toBe('INSERT INTO t (a) VALUES (1) ON CONFLICT DO NOTHING');

    // Upsert + DO NOTHING pass through unchanged (already valid pgsql).
    $upsert = 'INSERT INTO kv (key, value) VALUES (:k, :v) ON CONFLICT(key) DO UPDATE SET value = excluded.value';
    expect($d->translate($upsert))->toBe($upsert);
    $nothing = 'INSERT INTO conv (a) VALUES (1) ON CONFLICT(a) DO NOTHING';
    expect($d->translate($nothing))->toBe($nothing);

    expect($d->translate("SELECT datetime('now', '-30 days')"))
        ->toBe("SELECT to_char(((NOW() AT TIME ZONE 'UTC') - INTERVAL '30 days'), 'YYYY-MM-DD HH:MM:SS')");

    // LIKE → ILIKE for case-insensitive parity with sqlite/mysql.
    expect($d->translate("SELECT * FROM t WHERE name LIKE :q AND path NOT LIKE '/api/%'"))
        ->toBe("SELECT * FROM t WHERE name ILIKE :q AND path NOT ILIKE '/api/%'");
});

it('nowPlus parses literal modifiers, rejects params', function () {
    $d = pgsqlDialect();
    expect($d->nowPlus('-90 days'))->toBe("to_char(((NOW() AT TIME ZONE 'UTC') - INTERVAL '90 days'), 'YYYY-MM-DD HH:MM:SS')")
        ->and($d->nowPlus('+7 days'))->toBe("to_char(((NOW() AT TIME ZONE 'UTC') + INTERVAL '7 days'), 'YYYY-MM-DD HH:MM:SS')")
        ->and($d->nowPlus(':param'))->toBeNull()
        ->and($d->nowPlus('garbage'))->toBeNull();
});

it('nowExpr yields canonical UTC text per driver', function () {
    expect(sqliteDialect()->nowExpr())->toBe("datetime('now')")
        ->and(mysqlDialect()->nowExpr())->toBe('UTC_TIMESTAMP()')
        ->and(pgsqlDialect()->nowExpr())->toBe("to_char((NOW() AT TIME ZONE 'UTC'), 'YYYY-MM-DD HH:MM:SS')");
});

it('phpCutoff converts sqlite modifiers to canonical UTC strings', function () {
    $d = sqliteDialect();

    expect($d->phpCutoff('-1 hour'))->toMatch('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/')
        ->and($d->phpCutoff('+7 days'))->not->toBeNull()
        ->and($d->phpCutoff('-90 days'))->not->toBeNull()
        ->and($d->phpCutoff(':param'))->toBeNull()
        ->and($d->phpCutoff('garbage'))->toBeNull();

    // Cutoff is ~N units in the past.
    $hourAgo = strtotime($d->phpCutoff('-1 hour'));
    expect(abs(time() - $hourAgo - 3600))->toBeLessThan(5);
});

it('DDL fragments differ per driver', function () {
    expect(sqliteDialect()->autoIncrement())->toBe('INTEGER PRIMARY KEY AUTOINCREMENT')
        ->and(mysqlDialect()->autoIncrement())->toBe('BIGINT AUTO_INCREMENT PRIMARY KEY')
        ->and(pgsqlDialect()->autoIncrement())->toContain('GENERATED BY DEFAULT AS IDENTITY')
        ->and(pgsqlDialect()->booleanDdl())->toBe('BOOLEAN')
        ->and(pgsqlDialect()->dataType('BLOB'))->toBe('BYTEA');
});

it('tableColumns works on sqlite via PRAGMA', function () {
    [$pdo, $d] = DbFactory::connection('sqlite::memory:');
    $pdo->exec('CREATE TABLE widget (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, score REAL, data BLOB)');
    $cols = $d->tableColumns($pdo, 'widget');
    expect($cols)->toHaveCount(4)
        ->and($cols[0]['name'])->toBe('id')
        ->and($cols[1]['notnull'])->toBeTrue()
        ->and($cols[3]['pk'])->toBe(0);
});

// ---- helpers: dialects for drivers we can't connect to locally ----

function mysqlDialect(): SqlDialect
{
    return dialectWithDriver('mysql');
}

function pgsqlDialect(): SqlDialect
{
    return dialectWithDriver('pgsql');
}

function sqliteDialect(): SqlDialect
{
    return dialectWithDriver('sqlite');
}

function dialectWithDriver(string $driver): SqlDialect
{
    // SqlDialect's driver is readonly — construct through reflection
    // for drivers with no local PDO. This is test scaffolding only.
    $ref = new ReflectionClass(SqlDialect::class);
    $dialect = $ref->newInstanceWithoutConstructor();
    $prop = $ref->getProperty('driver');
    $prop->setValue($dialect, $driver);

    return $dialect;
}
