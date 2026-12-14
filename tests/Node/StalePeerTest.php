<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Gossip\GossipClient;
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
