<?php

declare(strict_types=1);

use TendrilMesh\Node\Config\NodeConfig;

function replPolicyEnv(string $key, ?string $value): void
{
    if ($value === null) {
        putenv($key);
        unset($_ENV[$key], $_SERVER[$key]);

        return;
    }
    putenv("{$key}={$value}");
    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;
}

function replPolicyBaseEnv(string $storagePath): void
{
    replPolicyEnv('TENDRILMESH_SIGNING_KEY', 'test-signing-key');
    replPolicyEnv('TENDRILMESH_STORAGE_PATH', $storagePath);
    replPolicyEnv('TENDRILMESH_NODE_PUBLIC_KEY', 'test-pubkey');
    replPolicyEnv('TENDRILMESH_REPLICATION_POLICIES', null);
}

afterEach(function () {
    foreach (['TENDRILMESH_SIGNING_KEY', 'TENDRILMESH_STORAGE_PATH', 'TENDRILMESH_NODE_PUBLIC_KEY', 'TENDRILMESH_REPLICATION_POLICIES'] as $key) {
        replPolicyEnv($key, null);
    }
});

it('resolves replication policies from TENDRILMESH_REPLICATION_POLICIES JSON', function () {
    $storage = sys_get_temp_dir().'/tendrilmesh-replpol-env-'.getmypid();
    replPolicyBaseEnv($storage);
    replPolicyEnv('TENDRILMESH_REPLICATION_POLICIES', '{"note":"reject","event":"lww","bogus":"sideways"}');

    $config = NodeConfig::fromEnv();

    // Invalid policy values are dropped, valid ones kept.
    expect($config->replicationPolicies)->toBe(['note' => 'reject', 'event' => 'lww']);
});

it('resolves replication policies from site definitions when env is unset', function () {
    $storage = sys_get_temp_dir().'/tendrilmesh-replpol-site-'.getmypid();
    replPolicyBaseEnv($storage);
    $siteDir = $storage.'/site-definitions';
    mkdir($siteDir, 0755, true);
    file_put_contents($siteDir.'/one.test.json', json_encode(['replication_policies' => ['note' => 'reject']]));
    file_put_contents($siteDir.'/two.test.json', json_encode(['replication_policies' => ['event' => 'reject', 'note' => 'lww']]));

    $config = NodeConfig::fromEnv();

    // Later site definitions win on key conflicts.
    expect($config->replicationPolicies)->toBe(['note' => 'lww', 'event' => 'reject']);
});

it('env wins over site definitions entirely', function () {
    $storage = sys_get_temp_dir().'/tendrilmesh-replpol-wins-'.getmypid();
    replPolicyBaseEnv($storage);
    $siteDir = $storage.'/site-definitions';
    mkdir($siteDir, 0755, true);
    file_put_contents($siteDir.'/one.test.json', json_encode(['replication_policies' => ['note' => 'reject']]));
    replPolicyEnv('TENDRILMESH_REPLICATION_POLICIES', '{"event":"reject"}');

    $config = NodeConfig::fromEnv();

    expect($config->replicationPolicies)->toBe(['event' => 'reject']);
});
