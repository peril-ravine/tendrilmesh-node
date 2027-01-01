<?php

declare(strict_types=1);

use TendrilMesh\Node\Assets\AssetServer;
use TendrilMesh\Node\Config\NodeConfig;

function testConfig(): NodeConfig
{
    return new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'test-node',
        signingKey: 'shared-signing-key',
        address: 'http://node.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: sys_get_temp_dir().'/tendrilmesh-node-test-'.getmypid(),
    );
}

test('content-addressed path rejects non-sha256 input', function () {
    $server = new AssetServer(testConfig());
    expect($server->contentAddressedPath('not-a-hash'))->toBeNull()
        ->and($server->contentAddressedPath('../etc/passwd'))->toBeNull();
});

test('content-addressed path returns a stored asset', function () {
    $dir = sys_get_temp_dir().'/tendrilmesh-node-test-'.getmypid().'/assets';
    is_dir($dir) or mkdir($dir, 0755, true);
    $content = 'hello world';
    $hash = hash('sha256', $content);
    file_put_contents("{$dir}/{$hash}", $content);

    $server = new AssetServer(testConfig());
    expect($server->contentAddressedPath($hash))->toBe("{$dir}/{$hash}");

    unlink("{$dir}/{$hash}");
});

test('checksum verification detects tampering', function () {
    $dir = sys_get_temp_dir().'/tendrilmesh-node-test-'.getmypid().'/assets';
    is_dir($dir) or mkdir($dir, 0755, true);
    $path = "{$dir}/sample.bin";
    file_put_contents($path, 'original');

    $server = new AssetServer(testConfig());
    expect($server->verifyChecksum($path, hash('sha256', 'original')))->toBeTrue()
        ->and($server->verifyChecksum($path, hash('sha256', 'tampered')))->toBeFalse();

    unlink($path);
});

test('localPath falls back to the bundle shipped in the package', function () {
    // testConfig's storagePath is an empty temp dir — no storage/wasm —
    // so resolution must reach tendrilmesh-node/public/wasm.
    $server = new AssetServer(testConfig());
    $path = $server->localPath('frontend/tendrilmesh.css');

    expect($path)->not->toBeNull()
        ->and($path)->toContain('public/wasm/frontend/tendrilmesh.css')
        ->and($server->localPath('frontend/does-not-exist.wasm'))->toBeNull()
        ->and($server->localPath('../etc/passwd'))->toBeNull();
});

test('mime type resolution', function () {
    $server = new AssetServer(testConfig());
    expect($server->mimeFor('/a/main.wasm'))->toBe('application/wasm')
        ->and($server->mimeFor('/a/app.mjs'))->toBe('application/javascript')
        ->and($server->mimeFor('/a/x.unknown'))->toBe('application/octet-stream');
});

test('config requires a signing key', function () {
    // No TENDRILMESH_SIGNING_KEY in env
    putenv('TENDRILMESH_SIGNING_KEY');
    unset($_ENV['TENDRILMESH_SIGNING_KEY'], $_SERVER['TENDRILMESH_SIGNING_KEY']);

    expect(fn () => NodeConfig::fromEnv())->toThrow(RuntimeException::class);
});
