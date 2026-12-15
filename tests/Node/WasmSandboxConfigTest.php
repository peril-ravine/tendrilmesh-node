<?php

declare(strict_types=1);

use TendrilMesh\Node\Config\NodeConfig;

function wasmCfgEnv(string $key, ?string $value): void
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

function wasmCfgBaseEnv(string $storagePath): void
{
    wasmCfgEnv('TENDRILMESH_SIGNING_KEY', 'test-signing-key');
    wasmCfgEnv('TENDRILMESH_STORAGE_PATH', $storagePath);
    wasmCfgEnv('TENDRILMESH_NODE_PUBLIC_KEY', 'test-pubkey');
    wasmCfgEnv('TENDRILMESH_WORKLOAD_SANDBOX', null);
}

afterEach(function () {
    foreach (['TENDRILMESH_SIGNING_KEY', 'TENDRILMESH_STORAGE_PATH', 'TENDRILMESH_NODE_PUBLIC_KEY', 'TENDRILMESH_WORKLOAD_SANDBOX'] as $key) {
        wasmCfgEnv($key, null);
    }
});

it('resolves workload sandbox config from TENDRILMESH_WORKLOAD_SANDBOX JSON', function () {
    $storage = sys_get_temp_dir().'/tendrilmesh-wasmsbx-env-'.getmypid();
    wasmCfgBaseEnv($storage);
    wasmCfgEnv('TENDRILMESH_WORKLOAD_SANDBOX', json_encode([
        'runtime' => ['wasmtime', 'run', '{module}'],
        'modules' => ['sandbox.echo' => '/mods/echo.wasm', 'bad' => 42],
        'timeout_seconds' => 10,
        'max_output_bytes' => 99999999, // over cap → dropped
    ]));

    $config = NodeConfig::fromEnv();

    expect($config->workloadSandbox['runtime'])->toBe(['wasmtime', 'run', '{module}'])
        ->and($config->workloadSandbox['modules'])->toBe(['sandbox.echo' => '/mods/echo.wasm'])
        ->and($config->workloadSandbox['timeout_seconds'])->toBe(10)
        ->and($config->workloadSandbox)->not->toHaveKey('max_output_bytes');
});

it('merges workload sandbox across site definitions, modules per capability', function () {
    $storage = sys_get_temp_dir().'/tendrilmesh-wasmsbx-site-'.getmypid();
    wasmCfgBaseEnv($storage);
    $siteDir = $storage.'/site-definitions';
    mkdir($siteDir, 0755, true);
    file_put_contents($siteDir.'/one.test.json', json_encode([
        'workload_sandbox' => [
            'runtime' => ['wasmtime', 'run', '{module}'],
            'modules' => ['a.cap' => '/a.wasm', 'shared.cap' => '/old.wasm'],
        ],
    ]));
    file_put_contents($siteDir.'/two.test.json', json_encode([
        'workload_sandbox' => [
            'modules' => ['b.cap' => '/b.wasm', 'shared.cap' => '/new.wasm'],
            'timeout_seconds' => 3,
        ],
    ]));

    $config = NodeConfig::fromEnv();

    expect($config->workloadSandbox['runtime'])->toBe(['wasmtime', 'run', '{module}'])
        ->and($config->workloadSandbox['modules'])->toHaveCount(3)
        ->and($config->workloadSandbox['modules']['a.cap'])->toBe('/a.wasm')
        ->and($config->workloadSandbox['modules']['b.cap'])->toBe('/b.wasm')
        ->and($config->workloadSandbox['modules']['shared.cap'])->toBe('/new.wasm') // later def wins per capability
        ->and($config->workloadSandbox['timeout_seconds'])->toBe(3);
});
