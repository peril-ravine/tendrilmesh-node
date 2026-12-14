<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Gossip\GossipClient;
use TendrilMesh\Node\Reporting\ControlClient;
use TendrilMesh\Node\Tests\Support\KernelFactory;

/**
 * Mesh participation + remote-admin opt-in flags (NodeConfig).
 *
 * meshEnabled defaults on; TENDRILMESH_MESH=false or a site-def
 * `"mesh": false` opts out. remoteAdmin defaults off;
 * TENDRILMESH_REMOTE_ADMIN or a site-def `"remote_admin": true` opts in.
 */
function meshSetEnv(string $key, ?string $value): void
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

function meshFromEnv(string $storagePath, array $extra = []): NodeConfig
{
    meshSetEnv('TENDRILMESH_SIGNING_KEY', 'test-signing-key');
    meshSetEnv('TENDRILMESH_STORAGE_PATH', $storagePath);
    meshSetEnv('TENDRILMESH_MESH', $extra['TENDRILMESH_MESH'] ?? null);
    meshSetEnv('TENDRILMESH_REMOTE_ADMIN', $extra['TENDRILMESH_REMOTE_ADMIN'] ?? null);
    meshSetEnv('TENDRILMESH_REQUIRE_PEER_SIG', $extra['TENDRILMESH_REQUIRE_PEER_SIG'] ?? null);
    meshSetEnv('TENDRILMESH_NODE_PUBLIC_KEY', 'test-pubkey');

    return NodeConfig::fromEnv();
}

function meshStorageWithSiteDef(string $tag, array $flags): string
{
    $dir = sys_get_temp_dir()."/tendrilmesh-mesh-{$tag}-".getmypid();
    $siteDir = "{$dir}/site-definitions";
    is_dir($siteDir) or mkdir($siteDir, 0755, true);
    file_put_contents("{$siteDir}/{$tag}.test.json", json_encode($flags));

    return $dir;
}

afterEach(function () {
    meshSetEnv('TENDRILMESH_SIGNING_KEY', null);
    meshSetEnv('TENDRILMESH_STORAGE_PATH', null);
    meshSetEnv('TENDRILMESH_MESH', null);
    meshSetEnv('TENDRILMESH_REMOTE_ADMIN', null);
    meshSetEnv('TENDRILMESH_REQUIRE_PEER_SIG', null);
    meshSetEnv('TENDRILMESH_NODE_PUBLIC_KEY', null);
});

test('mesh is enabled and remote admin off by default', function () {
    $config = meshFromEnv(sys_get_temp_dir().'/tendrilmesh-mesh-empty-'.getmypid());

    expect($config->meshEnabled)->toBeTrue()
        ->and($config->remoteAdmin)->toBeFalse();
});

test('TENDRILMESH_MESH=false disables mesh participation', function (string $value) {
    $config = meshFromEnv(sys_get_temp_dir().'/tendrilmesh-mesh-env-'.getmypid(), ['TENDRILMESH_MESH' => $value]);

    expect($config->meshEnabled)->toBeFalse();
})->with(['false', '0', 'off', 'no']);

test('site-def "mesh": false opts the node out of the mesh', function () {
    $storage = meshStorageWithSiteDef('meshoff', ['mesh' => false]);
    $config = meshFromEnv($storage);

    expect($config->meshEnabled)->toBeFalse();
});

test('TENDRILMESH_MESH env overrides the site-def opt-out', function () {
    $storage = meshStorageWithSiteDef('meshenv', ['mesh' => false]);
    $config = meshFromEnv($storage, ['TENDRILMESH_MESH' => 'true']);

    expect($config->meshEnabled)->toBeTrue();
});

test('TENDRILMESH_REMOTE_ADMIN opts the node into control remote admin', function () {
    $config = meshFromEnv(sys_get_temp_dir().'/tendrilmesh-mesh-ra-'.getmypid(), ['TENDRILMESH_REMOTE_ADMIN' => 'true']);

    expect($config->remoteAdmin)->toBeTrue();
});

test('site-def "remote_admin": true still opts in without the env var', function () {
    $storage = meshStorageWithSiteDef('meshra', ['remote_admin' => true]);
    $config = meshFromEnv($storage);

    expect($config->remoteAdmin)->toBeTrue()
        ->and($config->meshEnabled)->toBeTrue();
});

test('gossip announce and receive are inert when mesh is disabled', function () {
    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'mesh-off-node',
        signingKey: 'shared-signing-key',
        address: 'http://mesh-off.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: sys_get_temp_dir(),
        meshEnabled: false,
    );
    $gossip = new GossipClient($config, new Client, new Logger('test', [new NullHandler]));

    expect($gossip->announce(['http://peer.test'], ['peer-1'], 'token'))->toBe(0)
        ->and($gossip->receive(['message_id' => 'x']))->toBe(['accepted' => false, 'reason' => 'mesh_disabled']);
});

test('control client refuses mesh calls when mesh is disabled', function () {
    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'mesh-off-node',
        signingKey: 'shared-signing-key',
        address: 'http://mesh-off.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: sys_get_temp_dir(),
        meshEnabled: false,
    );
    $control = new ControlClient($config, new Client, new Logger('test', [new NullHandler]));

    expect($control->fetchPeers())->toBe([])
        ->and($control->markSeen())->toBeFalse()
        ->and($control->hello('token')['ok'])->toBeFalse();
});

test('p2p join is rejected when mesh is disabled', function () {
    [$kernel] = KernelFactory::make('meshoffjoin', meshEnabled: false);

    $r = $kernel->handle('POST', '/api/p2p/join', '{"reputation_token":"x"}', 'meshoffjoin.test');

    expect($r->status)->toBe(403);
});

test('mesh-enabled node still reaches the auth check on p2p join', function () {
    [$kernel] = KernelFactory::make('meshonjoin');

    $r = $kernel->handle('POST', '/api/p2p/join', '{"reputation_token":"x"}', 'meshonjoin.test');

    expect($r->status)->toBe(401);
});

test('heartbeat does not bootstrap control trust when mesh is disabled', function () {
    [$kernelOff, $storeOff] = KernelFactory::make('meshhoffbeat', meshEnabled: false);
    $kernelOff->handle('GET', '/api/site-config', '', 'meshhoffbeat.test');
    expect(collect($storeOff->peers())->firstWhere('peer_id', 'control'))->toBeNull();

    [$kernelOn, $storeOn] = KernelFactory::make('meshonbeat');
    $kernelOn->handle('GET', '/api/site-config', '', 'meshonbeat.test');
    expect(collect($storeOn->peers())->firstWhere('peer_id', 'control'))->not->toBeNull();
});

test('requirePeerSig defaults off and resolves from env and site-defs', function () {
    $plain = meshFromEnv(sys_get_temp_dir().'/tendrilmesh-rps-'.getmypid().'-a');
    expect($plain->requirePeerSig)->toBeFalse();

    $env = meshFromEnv(sys_get_temp_dir().'/tendrilmesh-rps-'.getmypid().'-b', [
        'TENDRILMESH_REQUIRE_PEER_SIG' => 'true',
    ]);
    expect($env->requirePeerSig)->toBeTrue();

    $site = meshFromEnv(meshStorageWithSiteDef('rpsite', ['require_peer_sig' => true]));
    expect($site->requirePeerSig)->toBeTrue();
});
