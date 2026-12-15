<?php

declare(strict_types=1);

use TendrilMesh\Node\Config\NodeConfig;

function wlLimEnv(string $key, ?string $value): void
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

function wlLimBaseEnv(string $storagePath): void
{
    wlLimEnv('TENDRILMESH_SIGNING_KEY', 'test-signing-key');
    wlLimEnv('TENDRILMESH_STORAGE_PATH', $storagePath);
    wlLimEnv('TENDRILMESH_NODE_PUBLIC_KEY', 'test-pubkey');
    wlLimEnv('TENDRILMESH_WORKLOAD_LIMITS', null);
}

afterEach(function () {
    foreach (['TENDRILMESH_SIGNING_KEY', 'TENDRILMESH_STORAGE_PATH', 'TENDRILMESH_NODE_PUBLIC_KEY', 'TENDRILMESH_WORKLOAD_LIMITS'] as $key) {
        wlLimEnv($key, null);
    }
});

it('resolves workload limits from TENDRILMESH_WORKLOAD_LIMITS JSON', function () {
    $storage = sys_get_temp_dir().'/tendrilmesh-wllim-env-'.getmypid();
    wlLimBaseEnv($storage);
    wlLimEnv('TENDRILMESH_WORKLOAD_LIMITS', '{"per_peer_concurrent":2,"global_concurrent":"8","bogus":9,"per_peer_offers_24h":-1}');

    $config = NodeConfig::fromEnv();

    // Unknown keys and negative values are dropped; numeric strings coerce.
    expect($config->workloadLimits)->toBe([
        'per_peer_concurrent' => 2,
        'global_concurrent' => 8,
    ]);
});

it('resolves workload limits from site definitions when env is unset', function () {
    $storage = sys_get_temp_dir().'/tendrilmesh-wllim-site-'.getmypid();
    wlLimBaseEnv($storage);
    $siteDir = $storage.'/site-definitions';
    mkdir($siteDir, 0755, true);
    file_put_contents($siteDir.'/one.test.json', json_encode(['workload_limits' => ['per_peer_concurrent' => 3]]));
    file_put_contents($siteDir.'/two.test.json', json_encode(['workload_limits' => ['global_concurrent' => 9, 'per_peer_concurrent' => 5]]));

    $config = NodeConfig::fromEnv();

    // Later site definitions win on key conflicts.
    expect($config->workloadLimits)->toBe(['per_peer_concurrent' => 5, 'global_concurrent' => 9]);
});

it('env wins over site definitions entirely', function () {
    $storage = sys_get_temp_dir().'/tendrilmesh-wllim-wins-'.getmypid();
    wlLimBaseEnv($storage);
    $siteDir = $storage.'/site-definitions';
    mkdir($siteDir, 0755, true);
    file_put_contents($siteDir.'/one.test.json', json_encode(['workload_limits' => ['per_peer_concurrent' => 3]]));
    wlLimEnv('TENDRILMESH_WORKLOAD_LIMITS', '{"per_peer_offers_24h":10}');

    $config = NodeConfig::fromEnv();

    expect($config->workloadLimits)->toBe(['per_peer_offers_24h' => 10]);
});
