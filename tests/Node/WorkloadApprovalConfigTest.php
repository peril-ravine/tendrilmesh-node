<?php

declare(strict_types=1);

use TendrilMesh\Node\Config\NodeConfig;

function wlApEnv(string $key, ?string $value): void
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

function wlApBaseEnv(string $storagePath): void
{
    wlApEnv('TENDRILMESH_SIGNING_KEY', 'test-signing-key');
    wlApEnv('TENDRILMESH_STORAGE_PATH', $storagePath);
    wlApEnv('TENDRILMESH_NODE_PUBLIC_KEY', 'test-pubkey');
    wlApEnv('TENDRILMESH_WORKLOAD_APPROVAL', null);
}

afterEach(function () {
    foreach (['TENDRILMESH_SIGNING_KEY', 'TENDRILMESH_STORAGE_PATH', 'TENDRILMESH_NODE_PUBLIC_KEY', 'TENDRILMESH_WORKLOAD_APPROVAL'] as $key) {
        wlApEnv($key, null);
    }
});

it('resolves workload approval policies from TENDRILMESH_WORKLOAD_APPROVAL JSON', function () {
    $storage = sys_get_temp_dir().'/tendrilmesh-wlap-env-'.getmypid();
    wlApBaseEnv($storage);
    wlApEnv('TENDRILMESH_WORKLOAD_APPROVAL', '{"mesh.ping":"auto","*":"manual","bogus":"yolo"}');

    $config = NodeConfig::fromEnv();

    // Invalid policy values are dropped.
    expect($config->workloadApproval)->toBe(['mesh.ping' => 'auto', '*' => 'manual']);
});

it('resolves workload approval from site definitions when env is unset', function () {
    $storage = sys_get_temp_dir().'/tendrilmesh-wlap-site-'.getmypid();
    wlApBaseEnv($storage);
    $siteDir = $storage.'/site-definitions';
    mkdir($siteDir, 0755, true);
    file_put_contents($siteDir.'/one.test.json', json_encode(['workload_approval' => ['mesh.ping' => 'auto']]));
    file_put_contents($siteDir.'/two.test.json', json_encode(['workload_approval' => ['mesh.ping' => 'deny', 'village.presence' => 'auto']]));

    $config = NodeConfig::fromEnv();

    // Later site definitions win on key conflicts.
    expect($config->workloadApproval)->toBe(['mesh.ping' => 'deny', 'village.presence' => 'auto']);
});

it('env wins over site definitions entirely', function () {
    $storage = sys_get_temp_dir().'/tendrilmesh-wlap-wins-'.getmypid();
    wlApBaseEnv($storage);
    $siteDir = $storage.'/site-definitions';
    mkdir($siteDir, 0755, true);
    file_put_contents($siteDir.'/one.test.json', json_encode(['workload_approval' => ['mesh.ping' => 'auto']]));
    wlApEnv('TENDRILMESH_WORKLOAD_APPROVAL', '{"*":"deny"}');

    $config = NodeConfig::fromEnv();

    expect($config->workloadApproval)->toBe(['*' => 'deny']);
});
