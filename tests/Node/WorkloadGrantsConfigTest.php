<?php

declare(strict_types=1);

use TendrilMesh\Node\Config\NodeConfig;

function wgEnv(string $key, ?string $value): void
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

function wgBaseEnv(string $storagePath): void
{
    wgEnv('TENDRILMESH_SIGNING_KEY', 'test-signing-key');
    wgEnv('TENDRILMESH_STORAGE_PATH', $storagePath);
    wgEnv('TENDRILMESH_NODE_PUBLIC_KEY', 'test-pubkey');
    wgEnv('TENDRILMESH_WORKLOAD_GRANTS', null);
}

afterEach(function () {
    foreach (['TENDRILMESH_SIGNING_KEY', 'TENDRILMESH_STORAGE_PATH', 'TENDRILMESH_NODE_PUBLIC_KEY', 'TENDRILMESH_WORKLOAD_GRANTS'] as $key) {
        wgEnv($key, null);
    }
});

it('resolves workload grants from TENDRILMESH_WORKLOAD_GRANTS JSON', function () {
    $storage = sys_get_temp_dir().'/tendrilmesh-wg-env-'.getmypid();
    wgBaseEnv($storage);
    wgEnv('TENDRILMESH_WORKLOAD_GRANTS', '{"mesh.ping":"require","*":"optional","bogus":"deny","other":"junk"}');

    $config = NodeConfig::fromEnv();

    // Only require/optional values survive; unknown values drop.
    expect($config->workloadGrants)->toBe(['mesh.ping' => 'require', '*' => 'optional']);
});

it('resolves workload grants from site definitions when env is unset', function () {
    $storage = sys_get_temp_dir().'/tendrilmesh-wg-site-'.getmypid();
    wgBaseEnv($storage);
    $siteDir = $storage.'/site-definitions';
    mkdir($siteDir, 0755, true);
    file_put_contents($siteDir.'/one.test.json', json_encode(['workload_grants' => ['mesh.ping' => 'require']]));
    file_put_contents($siteDir.'/two.test.json', json_encode(['workload_grants' => ['*' => 'optional', 'mesh.ping' => 'optional']]));

    $config = NodeConfig::fromEnv();

    // Later site definitions win on key conflicts.
    expect($config->workloadGrants)->toBe(['mesh.ping' => 'optional', '*' => 'optional']);
});

it('env wins over site definitions entirely', function () {
    $storage = sys_get_temp_dir().'/tendrilmesh-wg-wins-'.getmypid();
    wgBaseEnv($storage);
    $siteDir = $storage.'/site-definitions';
    mkdir($siteDir, 0755, true);
    file_put_contents($siteDir.'/one.test.json', json_encode(['workload_grants' => ['mesh.ping' => 'require']]));
    wgEnv('TENDRILMESH_WORKLOAD_GRANTS', '{"village.presence":"require"}');

    $config = NodeConfig::fromEnv();

    expect($config->workloadGrants)->toBe(['village.presence' => 'require']);
});
