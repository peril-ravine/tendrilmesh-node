<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Gossip\GossipClient;
use TendrilMesh\Node\Gossip\GossipStore;
use TendrilMesh\Node\Tests\Support\KernelFactory;

it('marks peers stale by age and clears the flag on contact', function () {
    [$kernel, $store] = KernelFactory::make('staleflag');

    $store->upsertPeer('peer-fresh', 'http://fresh.test:3000', 10.0);
    $store->upsertPeer('peer-old', 'http://old.test:3000', 10.0);

    // Fresh peers are untouched by a realistic threshold.
    expect($store->markStalePeers(172800))->toBe(0);

    // Negative window marks everything (cutoff in the future) — stands
    // in for "no contact evidence within the window".
    expect($store->markStalePeers(-1))->toBe(2);

    $stale = collect($store->peers())->keyBy('peer_id');
    expect((int) $stale['peer-fresh']['stale'])->toBe(1)
        ->and((int) $stale['peer-old']['stale'])->toBe(1);

    // Contact clears the flag — upsertPeer's ON CONFLICT resets stale.
    $store->upsertPeer('peer-fresh', 'http://fresh.test:3000', 10.0);
    $stale = collect($store->peers())->keyBy('peer_id');
    expect((int) $stale['peer-fresh']['stale'])->toBe(0)
        ->and((int) $stale['peer-old']['stale'])->toBe(1);
});

it('heartbeat skips stale peers for gossip fan-out but keeps them routable', function () {
    // Two mock responses: control (bootstrapped trust) + fresh peer.
    // The stale peer must NOT receive a fan-out post.
    $mock = new MockHandler([
        new Response(200, [], '{"accepted":true}'),
        new Response(200, [], '{"accepted":true}'),
    ]);
    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'stale-node',
        signingKey: 'shared-signing-key',
        address: 'http://stale-node.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: sys_get_temp_dir().'/tendrilmesh-stale-k-'.getmypid(),
        meshEnabled: true,
    );
    $gossip = new GossipClient(
        $config,
        new Client(['handler' => $mock]),
        new Logger('test', [new NullHandler])
    );

    [$kernel, $store] = KernelFactory::make(
        'stalekick',
        gossip: $gossip,
    );

    $store->upsertPeer('peer-fresh', 'http://fresh.test:3000', 10.0);
    $store->upsertPeer('peer-stale', 'http://stale-peer.test:3000', 10.0);
    // Mark both stale, then revive only the fresh one — mirrors a peer
    // that was heard from recently vs one silent past the threshold.
    $store->markStalePeers(-1);
    $store->upsertPeer('peer-fresh', 'http://fresh.test:3000', 10.0);

    $kernel->tickGossip();

    // Exactly two fan-out posts consumed (control + fresh). If the
    // stale peer were targeted the mock would underflow and announce
    // would report a failed delivery instead.
    expect($mock->count())->toBe(0);

    // The stale peer remains in the directory and mailbox-routable —
    // staleness gates gossip targets only, never store-and-forward.
    $peer = collect($store->peers())->firstWhere('peer_id', 'peer-stale');
    expect($peer)->not->toBeNull()
        ->and((int) $peer['stale'])->toBe(1)
        ->and($peer['address'])->toBe('http://stale-peer.test:3000');
});

it('learns per-target delivery health from queue outcomes', function () {
    $storage = sys_get_temp_dir().'/tendrilmesh-health-'.getmypid().'-'.bin2hex(random_bytes(4));
    $store = new GossipStore($storage.'/gossip.sqlite');

    $message = [
        'v' => 1, 'type' => 'peer_discovery', 'message_id' => 'm-'.bin2hex(random_bytes(4)),
        'from_peer_id' => 'p1', 'ts' => time(), 'ttl' => 3600, 'hop_count' => 0,
        'payload' => [], 'signature' => 'x',
    ];

    // One success, two dead-letters against the same target.
    $store->enqueue(array_merge($message, ['message_id' => 'm-ok-'.bin2hex(random_bytes(3))]), ['http://t.test:3000'], 1);
    $due = $store->dueForDelivery();
    $store->markDelivered($due[0]['id']);

    foreach (['a', 'b'] as $suffix) {
        $store->enqueue(array_merge($message, ['message_id' => 'm-dl-'.$suffix.bin2hex(random_bytes(3))]), ['http://t.test:3000'], 1);
        $due = $store->dueForDelivery();
        $store->markFailed(end($due)['id'], 'connection refused', 3600, time());
    }

    $health = $store->targetHealth();
    expect($health['http://t.test:3000']['delivered'])->toBe(1)
        ->and($health['http://t.test:3000']['dead_letters'])->toBe(2)
        // Failures landed after the success — streak is live.
        ->and($health['http://t.test:3000']['consecutive_failures'])->toBe(2)
        ->and($health['http://t.test:3000']['last_success_at'])->not->toBeNull();

    // A subsequent success resets the streak — flaky-but-alive peers
    // are never indicted by stale-evidence marking.
    $store->enqueue(array_merge($message, ['message_id' => 'm-ok2-'.bin2hex(random_bytes(3))]), ['http://t.test:3000'], 1);
    $due = $store->dueForDelivery();
    $store->markDelivered(end($due)['id']);
    expect($store->targetHealth()['http://t.test:3000']['consecutive_failures'])->toBe(0);
});

it('marks a peer stale on sustained delivery failure, skipping it for fan-out', function () {
    $storage = sys_get_temp_dir().'/tendrilmesh-evk-'.getmypid();
    $gossipStore = new GossipStore($storage.'/gossip.sqlite');
    $gossipConfig = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'evk-node',
        signingKey: 'shared-signing-key',
        address: 'http://evk-node.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: $storage,
        meshEnabled: true,
    );
    // One mock response: control only — the doomed peer must be stale
    // by the time fan-out builds its target list.
    $mock = new MockHandler([new Response(200, [], '{"accepted":true}')]);
    $gossip = new GossipClient(
        $gossipConfig,
        new Client(['handler' => $mock]),
        new Logger('test', [new NullHandler]),
        $gossipStore
    );

    [$kernel, $store] = KernelFactory::make('evkick', gossip: $gossip);
    $store->upsertPeer('doomed-peer', 'http://doomed.test:3000', 10.0);

    // Three dead-lettered deliveries → consecutive_failures=3,
    // dead_letters=3, no success ever.
    foreach (['x', 'y', 'z'] as $suffix) {
        $gossipStore->enqueue([
            'v' => 1, 'type' => 'peer_discovery', 'message_id' => 'ev-'.$suffix.bin2hex(random_bytes(3)),
            'from_peer_id' => 'evk-node', 'ts' => time(), 'ttl' => 3600,
            'hop_count' => 0, 'payload' => [], 'signature' => 'x',
        ], ['http://doomed.test:3000'], 1);
        $due = $gossipStore->dueForDelivery();
        $gossipStore->markFailed(end($due)['id'], 'connection refused', 3600, time());
    }

    $kernel->tickGossip();

    $peer = collect($store->peers())->firstWhere('peer_id', 'doomed-peer');
    expect((int) $peer['stale'])->toBe(1);
    // Fan-out went to control only — mock fully consumed.
    expect($mock->count())->toBe(0);
});
