<?php

declare(strict_types=1);

/**
 * Guard against the failure mode where ensureSchema() gains or changes
 * DDL but SCHEMA_VERSION is not bumped — existing node databases then
 * skip the migration and queries against the new tables 500.
 *
 * When this test fails: bump SCHEMA_VERSION in ContentStore.php,
 * migrate affected databases, then update SCHEMA_HASH below.
 */
const SCHEMA_HASH = '6c90dfedbd45c84215efa7b49e8423a54d302e25';

function ensureSchemaSource(): string
{
    // In this package repo the source sits at ../../src; node-instance repos
    // consume the package through Composer, so fall back to the vendored copy.
    $path = __DIR__.'/../../src/Content/ContentStore.php';
    if (! is_file($path)) {
        $path = __DIR__.'/../../vendor/bramblebushlabs/tendrilmesh-node/src/Content/ContentStore.php';
    }
    $src = file_get_contents($path);
    expect($src)->not->toBeFalse();

    $start = strpos($src, 'private function ensureSchema');
    expect($start)->not->toBeFalse('ensureSchema() not found in ContentStore.php');

    // Method ends at the next sibling method signature (4-space indent).
    $rest = substr($src, $start);
    if (preg_match('/\n    (?:private|public|protected) function /', $rest, $m, PREG_OFFSET_CAPTURE, 1)) {
        $rest = substr($rest, 0, $m[0][1]);
    }

    return $rest;
}

test('ensureSchema DDL is covered by the current SCHEMA_VERSION', function () {
    $hash = sha1(ensureSchemaSource());

    expect($hash)->toBe(SCHEMA_HASH,
        'ensureSchema() changed. Bump SCHEMA_VERSION in ContentStore.php, '.
        'run the migration on existing node databases, then set '.
        'SCHEMA_HASH in tests/Node/SchemaVersionTest.php to "'.$hash.'"');
});
