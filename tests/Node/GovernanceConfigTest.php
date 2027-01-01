<?php

declare(strict_types=1);

use TendrilMesh\Node\Config\NodeConfig;

function govCfgEnv(string $key, ?string $value): void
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

function govCfgBaseEnv(string $storagePath): void
{
    govCfgEnv('TENDRILMESH_SIGNING_KEY', 'test-signing-key');
    govCfgEnv('TENDRILMESH_STORAGE_PATH', $storagePath);
    govCfgEnv('TENDRILMESH_NODE_PUBLIC_KEY', 'test-pubkey');
    govCfgEnv('TENDRILMESH_GOVERNANCE_AUTHORITIES', null);
}

afterEach(function () {
    foreach (['TENDRILMESH_SIGNING_KEY', 'TENDRILMESH_STORAGE_PATH', 'TENDRILMESH_NODE_PUBLIC_KEY', 'TENDRILMESH_GOVERNANCE_AUTHORITIES'] as $key) {
        govCfgEnv($key, null);
    }
});

it('resolves governance authorities from TENDRILMESH_GOVERNANCE_AUTHORITIES', function () {
    $storage = sys_get_temp_dir().'/tendrilmesh-govcfg-env-'.getmypid();
    govCfgBaseEnv($storage);
    govCfgEnv('TENDRILMESH_GOVERNANCE_AUTHORITIES', 'pk:ed25519:aaa, pk:ed25519:bbb ,,pk:ed25519:aaa');

    $config = NodeConfig::fromEnv();

    // Trimmed, empties dropped, deduplicated.
    expect($config->governanceAuthorities)->toBe(['pk:ed25519:aaa', 'pk:ed25519:bbb']);
});

it('resolves governance authorities from site definitions when env is unset', function () {
    $storage = sys_get_temp_dir().'/tendrilmesh-govcfg-site-'.getmypid();
    govCfgBaseEnv($storage);
    $siteDir = $storage.'/site-definitions';
    mkdir($siteDir, 0755, true);
    file_put_contents($siteDir.'/one.test.json', json_encode(['governance_authorities' => ['pk:ed25519:aaa']]));
    file_put_contents($siteDir.'/two.test.json', json_encode(['governance_authorities' => ['pk:ed25519:bbb', 'pk:ed25519:aaa']]));

    $config = NodeConfig::fromEnv();

    expect($config->governanceAuthorities)->toBe(['pk:ed25519:aaa', 'pk:ed25519:bbb']);
});

it('env wins over site definitions entirely', function () {
    $storage = sys_get_temp_dir().'/tendrilmesh-govcfg-wins-'.getmypid();
    govCfgBaseEnv($storage);
    $siteDir = $storage.'/site-definitions';
    mkdir($siteDir, 0755, true);
    file_put_contents($siteDir.'/one.test.json', json_encode(['governance_authorities' => ['pk:ed25519:site']]));
    govCfgEnv('TENDRILMESH_GOVERNANCE_AUTHORITIES', 'pk:ed25519:env');

    $config = NodeConfig::fromEnv();

    expect($config->governanceAuthorities)->toBe(['pk:ed25519:env']);
});
