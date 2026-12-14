<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use TendrilMesh\Core\Gossip\GossipMessage;
use TendrilMesh\Core\Gossip\GossipValidator;
use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Gossip\GossipClient;
use TendrilMesh\Node\Tests\Support\KernelFactory;

function meshSeedEnv(string $key, ?string $value): void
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

function meshSeedBaseEnv(string $storagePath): void
{
    meshSeedEnv('TENDRILMESH_SIGNING_KEY', 'test-signing-key');
    meshSeedEnv('TENDRILMESH_STORAGE_PATH', $storagePath);
    meshSeedEnv('TENDRILMESH_NODE_PUBLIC_KEY', 'test-pubkey');
    meshSeedEnv('TENDRILMESH_MESH_SEEDS', null);
}

it('resolves mesh seeds from TENDRILMESH_MESH_SEEDS', function () {
    $storage = sys_get_temp_dir().'/tendrilmesh-seeds-env-'.getmypid();
    meshSeedBaseEnv($storage);
    meshSeedEnv('TENDRILMESH_MESH_SEEDS', 'http://a.test:3000/, http://b.test:3000');

    $config = NodeConfig::fromEnv();

    expect($config->meshSeeds)->toBe(['http://a.test:3000', 'http://b.test:3000']);
});

it('resolves mesh seeds from site definitions when env is unset', function () {
    $storage = sys_get_temp_dir().'/tendrilmesh-seeds-site-'.getmypid();
    meshSeedBaseEnv($storage);
    $siteDir = $storage.'/site-definitions';
    mkdir($siteDir, 0755, true);
    file_put_contents($siteDir.'/one.test.json', json_encode(['mesh_seeds' => ['http://seed1.test:3000']]));
    file_put_contents($siteDir.'/two.test.json', json_encode(['mesh_seeds' => ['http://seed2.test:3000', 'http://seed1.test:3000']]));

    $config = NodeConfig::fromEnv();

    expect($config->meshSeeds)->toBe(['http://seed1.test:3000', 'http://seed2.test:3000']);
});

it('heartbeat announces to seeds even with zero known peers', function () {
    $seed = 'http://seed-node.test:3000';
    // Kernel's controlUrl bootstraps a 'control' peer, so expect two
    // fan-out posts: control + seed.
    $mock = new MockHandler([
        new Response(200, [], '{"accepted":true}'),
        new Response(200, [], '{"accepted":true}'),
    ]);
    $gossipConfig = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'seed-node',
        signingKey: 'shared-signing-key',
        address: 'http://seed-node.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: sys_get_temp_dir().'/tendrilmesh-seeds-kernel-'.getmypid(),
        meshEnabled: true,
    );
    $gossip = new GossipClient(
        $gossipConfig,
        new Client(['handler' => $mock]),
        new Logger('test', [new NullHandler])
    );

    [$kernel] = KernelFactory::make(
        'seedkick',
        gossip: $gossip,
        configOverrides: ['meshSeeds' => [$seed]]
    );
    $kernel->tickGossip();

    // Both queued mock responses consumed → announce fanned out to
    // control (bootstrapped peer) AND the configured seed.
    expect($mock->count())->toBe(0);
});

it('persists peer capabilities from gossip attestations', function () {
    [$kernel, $store] = KernelFactory::make('seedcaps');

    $message = GossipMessage::create(
        GossipMessage::TYPE_PEER_DISCOVERY,
        'cap-peer',
        [
            'location' => 'http://cap.test:3000',
            'reputation_score' => 42.0,
            'attestation' => ['caps' => ['tm.gossip/1', 'tm.mailbox/1']],
        ],
        time(),
        'caps-'.bin2hex(random_bytes(4)),
        ''
    );
    $message['signature'] = (new GossipValidator('shared-signing-key'))->sign($message);

    $response = $kernel->handle('POST', '/api/p2p/gossip', json_encode($message), 'seedcaps.test');
    expect($response->status)->toBe(200);

    $peer = collect($store->peers())->firstWhere('peer_id', 'cap-peer');
    expect($peer)->not->toBeNull()
        ->and(json_decode((string) $peer['caps'], true))->toBe(['tm.gossip/1', 'tm.mailbox/1']);
});
