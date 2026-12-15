<?php

declare(strict_types=1);

use TendrilMesh\Node\Config\NodeConfig;

function rcEnv(string $key, ?string $value): void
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

function rcBaseEnv(string $storagePath): void
{
    rcEnv('TENDRILMESH_SIGNING_KEY', 'test-signing-key');
    rcEnv('TENDRILMESH_STORAGE_PATH', $storagePath);
    rcEnv('TENDRILMESH_NODE_PUBLIC_KEY', 'test-pubkey');
    rcEnv('TENDRILMESH_RESOURCE_CACHE', null);
}

afterEach(function () {
    foreach (['TENDRILMESH_SIGNING_KEY', 'TENDRILMESH_STORAGE_PATH', 'TENDRILMESH_NODE_PUBLIC_KEY', 'TENDRILMESH_RESOURCE_CACHE'] as $key) {
        rcEnv($key, null);
    }
});

it('resolves resource cache policy from TENDRILMESH_RESOURCE_CACHE JSON', function () {
    $storage = sys_get_temp_dir().'/tendrilmesh-rcc-env-'.getmypid();
    rcBaseEnv($storage);
    rcEnv('TENDRILMESH_RESOURCE_CACHE', '{"max_resources":"25","max_bytes":-5,"allow":["cc-*",42],"deny":["proprietary"],"bogus":1}');

    $config = NodeConfig::fromEnv();

    // Negative ints and non-strings drop; numeric strings coerce.
    expect($config->resourceCache)->toBe([
        'max_resources' => 25,
        'allow' => ['cc-*'],
        'deny' => ['proprietary'],
    ]);
});

it('resolves resource cache policy from site definitions when env is unset', function () {
    $storage = sys_get_temp_dir().'/tendrilmesh-rcc-site-'.getmypid();
    rcBaseEnv($storage);
    $siteDir = $storage.'/site-definitions';
    mkdir($siteDir, 0755, true);
    file_put_contents($siteDir.'/one.test.json', json_encode(['resource_cache' => ['max_resources' => 3, 'deny' => ['internal-*']]]));
    file_put_contents($siteDir.'/two.test.json', json_encode(['resource_cache' => ['max_bytes' => 1048576, 'deny' => ['secret-*'], 'allow' => ['public']]]));

    $config = NodeConfig::fromEnv();

    // Scalar caps later-win; allow/deny glob lists union across defs.
    expect($config->resourceCache)->toBe([
        'max_resources' => 3,
        'deny' => ['internal-*', 'secret-*'],
        'max_bytes' => 1048576,
        'allow' => ['public'],
    ]);
});

it('env wins over site definitions entirely', function () {
    $storage = sys_get_temp_dir().'/tendrilmesh-rcc-wins-'.getmypid();
    rcBaseEnv($storage);
    $siteDir = $storage.'/site-definitions';
    mkdir($siteDir, 0755, true);
    file_put_contents($siteDir.'/one.test.json', json_encode(['resource_cache' => ['max_resources' => 3]]));
    rcEnv('TENDRILMESH_RESOURCE_CACHE', '{"max_bytes":2048}');

    $config = NodeConfig::fromEnv();

    expect($config->resourceCache)->toBe(['max_bytes' => 2048]);
});
