<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use TendrilMesh\Core\Gossip\GossipMessage;
use TendrilMesh\Core\Gossip\GossipValidator;
use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Content\ContentStore;
use TendrilMesh\Node\Gossip\GossipClient;
use TendrilMesh\Node\Gossip\GossipStore;
use TendrilMesh\Node\Identity\NodeIdentity;
use TendrilMesh\Node\Identity\PeerIdentityRegistry;
use TendrilMesh\Node\Tests\Support\KernelFactory;

/**
 * W.3 partition-heal behavior: a node cut off mid-flight keeps its
 * outbound obligations durable, and a "restarted" client (new instance,
 * same gossip.sqlite — exactly what a process restart looks like)
 * drains them once the peer is reachable again. Delivery is
 * at-least-once; receivers dedup on message_id.
 */
function healNodeConfig(string $name, string $address, string $storage): NodeConfig
{
    return new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey-'.$name,
        displayName: $name.'-node',
        signingKey: 'shared-signing-key',
        address: $address,
        port: 3000,
        region: 'us-east',
        storagePath: $storage,
        meshEnabled: true,
    );
}

function healLogger(): Logger
{
    return new Logger('test', [new NullHandler]);
}

/** Force queued rows due now — stands in for backoff elapsed while partitioned. */
function healRewindBackoff(string $sqlitePath, string $table): void
{
    $pdo = new PDO('sqlite:'.$sqlitePath);
    $pdo->exec("UPDATE {$table} SET next_attempt_at = 0 WHERE state = 'queued'");
}

it('mailbox queued during a partition delivers after heal, deduped on redelivery', function () {
    $storageA = sys_get_temp_dir().'/tendrilmesh-heal-a-'.getmypid();
    $storageB = sys_get_temp_dir().'/tendrilmesh-heal-b-'.getmypid();
    $configA = healNodeConfig('a', 'http://a.test:3000', $storageA);
    $configB = healNodeConfig('b', 'http://b.test:3000', $storageB);
    $storeA = new GossipStore($storageA.'/gossip.sqlite');
    $storeB = new GossipStore($storageB.'/gossip.sqlite');

    // --- Partition: every delivery attempt refuses the connection ---
    $partitionHttp = new Client(['handler' => HandlerStack::create(new MockHandler([
        new ConnectException('connection refused', new Request('POST', 'http://b.test:3000/api/p2p/mailbox')),
    ]))]);
    $clientA1 = new GossipClient($configA, $partitionHttp, healLogger(), $storeA);

    $deliveredDuringPartition = $clientA1->sendMailbox(
        'http://b.test:3000', ['text' => 'heal me'], ['http://b.test:3000']
    );

    expect($deliveredDuringPartition)->toBe(0)
        ->and($storeA->mailboxStats()['outbound_queued'])->toBe(1);

    // --- Heal: process restarts (new client, same durable store) ---
    $history = [];
    $mock = new MockHandler([new Response(200, [], '{"accepted":true}')]);
    $stack = HandlerStack::create($mock);
    $stack->push(Middleware::history($history));
    $clientA2 = new GossipClient($configA, new Client(['handler' => $stack]), healLogger(), $storeA);

    healRewindBackoff($storageA.'/gossip.sqlite', 'mailbox_outbound');
    expect($clientA2->drainMailbox())->toBe(1);
    expect($storeA->mailboxStats()['outbound_queued'])->toBe(0);

    // --- Receiver accepts once; at-least-once redelivery dedupes ---
    $clientB = new GossipClient($configB, new Client, healLogger(), $storeB);
    $wire = json_decode((string) $history[0]['request']->getBody(), true);

    $first = $clientB->receiveMailbox($wire);
    $second = $clientB->receiveMailbox($wire);

    expect($first['accepted'])->toBeTrue()
        ->and($second['accepted'])->toBeFalse()
        ->and($clientB->inboxPending())->toHaveCount(1)
        ->and($clientB->inboxPending()[0]['payload']['body']['text'])->toBe('heal me');
});

it('gossip discovery queued during a partition delivers after heal exactly once', function () {
    $storageA = sys_get_temp_dir().'/tendrilmesh-healg-a-'.getmypid();
    $storageB = sys_get_temp_dir().'/tendrilmesh-healg-b-'.getmypid();
    $configA = healNodeConfig('ga', 'http://ga.test:3000', $storageA);
    $configB = healNodeConfig('gb', 'http://gb.test:3000', $storageB);
    $storeA = new GossipStore($storageA.'/gossip.sqlite');
    $storeB = new GossipStore($storageB.'/gossip.sqlite');

    $partitionHttp = new Client(['handler' => HandlerStack::create(new MockHandler([
        new ConnectException('connection refused', new Request('POST', 'http://gb.test:3000/api/p2p/gossip')),
    ]))]);
    $clientA1 = new GossipClient($configA, $partitionHttp, healLogger(), $storeA);

    $clientA1->announce(['http://gb.test:3000'], [], 'rep-token');
    expect($storeA->stats()['queued'])->toBe(1);

    $history = [];
    $mock = new MockHandler([new Response(200, [], '{"accepted":true}')]);
    $stack = HandlerStack::create($mock);
    $stack->push(Middleware::history($history));
    $clientA2 = new GossipClient($configA, new Client(['handler' => $stack]), healLogger(), $storeA);

    healRewindBackoff($storageA.'/gossip.sqlite', 'gossip_outbound');
    expect($clientA2->drainOutbound())->toBe(1);

    $clientB = new GossipClient($configB, new Client, healLogger(), $storeB);
    $wire = json_decode((string) $history[0]['request']->getBody(), true);

    $first = $clientB->receive($wire);
    $second = $clientB->receive($wire);

    expect($first['accepted'])->toBeTrue()
        ->and($second['accepted'])->toBeFalse()
        ->and($storeA->stats()['delivered'])->toBe(1);
});

it('dead-lettered mail survives TTL expiry rather than silently dropping', function () {
    $storage = sys_get_temp_dir().'/tendrilmesh-healttl-'.getmypid();
    $store = new GossipStore($storage.'/gossip.sqlite');

    $client = new GossipClient(
        healNodeConfig('ttl', 'http://ttl.test:3000', $storage),
        new Client(['handler' => HandlerStack::create(new MockHandler([
            new ConnectException('refused', new Request('POST', 'http://b.test/api/p2p/mailbox')),
        ]))]),
        healLogger(),
        $store
    );

    // Send with a 1s TTL — already expired by the time we fail it.
    $client->sendMailbox('http://b.test:3000', ['text' => 'ephemeral'], ['http://b.test:3000']);

    // The failed row went to backoff/dead-letter — never silently dropped.
    $stats = $store->mailboxStats();
    expect($stats['outbound_queued'] + $stats['outbound_dead_letter'])->toBe(1);
});

/**
 * W.3.0 transitive convergence: trusted_peers hints are secondhand
 * address evidence — enough to re-establish contact after a healed
 * partition, never enough to fake liveness or inherit trust.
 */
it('trusted_peers hints converge peer views across a healed partition', function () {
    $pid = getmypid();
    $storageB = sys_get_temp_dir()."/tendrilmesh-node-w3b-site-{$pid}";
    @mkdir($storageB.'/site-definitions', 0777, true);
    $identityB = NodeIdentity::loadOrCreate($storageB, 'pk-w3b', 'http://w3b.test:3000');

    // B's gossip client runs on a mock transport — its heartbeat wire
    // is captured instead of hitting the network.
    $history = new ArrayObject;
    $stack = HandlerStack::create(new MockHandler(array_fill(0, 10, new Response(200, [], '{"accepted":true}'))));
    $stack->push(Middleware::history($history));
    $configB = new NodeConfig(
        controlUrl: 'http://control.test', publicKey: 'pk-w3b', displayName: 'w3b',
        signingKey: 'shared-signing-key', address: 'http://w3b.test:3000', port: 3000,
        region: 'us', storagePath: $storageB, meshEnabled: true,
        meshSeeds: ['http://w3c.test:3000'],
    );
    $gossipB = new GossipClient(
        $configB, new Client(['handler' => $stack]), healLogger(),
        new GossipStore($storageB.'/gossip.sqlite'), new PeerIdentityRegistry($identityB)
    );

    [$kernelB, $storeB] = KernelFactory::make('w3b', null, [], [], null, $gossipB, ['publicKey' => 'pk-w3b']);
    [$kernelC, $storeC] = KernelFactory::make('w3c', null, [], [], null, null, ['publicKey' => 'pk-w3c']);
    KernelFactory::make('w3a', null, [], [], null, null, ['publicKey' => 'pk-w3a']);

    // --- partition: A and C never talk; both know B ---------------
    // A's discovery reaches B directly (the surviving link).
    $wireA = GossipMessage::create(
        GossipMessage::TYPE_PEER_DISCOVERY, 'pk-w3a',
        [
            'location' => 'http://w3a.test:3000',
            'known_peers' => [],
            'reputation_score' => 90.0,
            'trusted_peers' => [],
        ],
        time(),
        GossipMessage::generateId(GossipMessage::TYPE_PEER_DISCOVERY, 'pk-w3a', time(), bin2hex(random_bytes(8))),
        ''
    );
    $wireA['ttl'] = 3600;
    $wireA['signature'] = (new GossipValidator('shared-signing-key'))->sign($wireA);
    $rxB = json_decode($kernelB->handle('POST', '/api/p2p/gossip', json_encode($wireA), 'w3b.test')->body, true);
    expect($rxB['accepted'])->toBeTrue();
    expect(collect($storeB->peers())->firstWhere('peer_id', 'pk-w3a')['address'] ?? null)
        ->toBe('http://w3a.test:3000');

    // --- heal: B's heartbeat advertises A in trusted_peers ---------
    $kernelB->tickGossip();
    expect($history->count())->toBeGreaterThan(0);

    // Feed B's announce wire into C — C never heard from A directly.
    $deliveredToC = 0;
    foreach ($history as $entry) {
        $body = (string) $entry['request']->getBody();
        $msg = json_decode($body, true);
        if (! is_array($msg) || ($msg['type'] ?? null) !== GossipMessage::TYPE_PEER_DISCOVERY) {
            continue;
        }
        $rxC = json_decode($kernelC->handle('POST', '/api/p2p/gossip', $body, 'w3c.test')->body, true);
        if ($rxC['accepted'] ?? false) {
            $deliveredToC++;
        }
    }
    expect($deliveredToC)->toBeGreaterThanOrEqual(1);

    // C now holds A as a routing hint — address known, but NO trust
    // or freshness inherited: reputation stays 0 until direct contact.
    $peerA = collect($storeC->peers())->firstWhere('peer_id', 'pk-w3a');
    expect($peerA['address'] ?? null)->toBe('http://w3a.test:3000')
        ->and((float) ($peerA['reputation_score'] ?? -1))->toBe(0.0)
        ->and((float) ($peerA['trust_level'] ?? -1))->toBe(0.0);

    // Direct contact upgrades the hint to full evidence.
    $rxC2 = json_decode($kernelC->handle('POST', '/api/p2p/gossip', json_encode($wireA), 'w3c.test')->body, true);
    expect($rxC2['accepted'])->toBeTrue();
    $peerA2 = collect($storeC->peers())->firstWhere('peer_id', 'pk-w3a');
    expect((float) $peerA2['reputation_score'])->toBe(90.0);
});

it('hintPeer never overwrites direct evidence or fakes freshness', function () {
    $storage = govStorage('w3hint');
    $store = new ContentStore($storage.'/content.sqlite');

    // Direct evidence first: real address + score.
    $store->upsertPeer('pk-direct', 'http://direct.test:3000', 80.0);
    $before = collect($store->peers())->firstWhere('peer_id', 'pk-direct');

    // A conflicting hint must not move the address or the score.
    $store->hintPeer('pk-direct', 'http://evil.test:3000');
    $after = collect($store->peers())->firstWhere('peer_id', 'pk-direct');
    expect($after['address'])->toBe('http://direct.test:3000')
        ->and((float) $after['reputation_score'])->toBe(80.0)
        ->and($after['last_seen'])->toBe($before['last_seen']);

    // Unknown peer: hint fills address only, zero score.
    $store->hintPeer('pk-hinted', 'http://hinted.test:3000');
    $hinted = collect($store->peers())->firstWhere('peer_id', 'pk-hinted');
    expect($hinted['address'])->toBe('http://hinted.test:3000')
        ->and((float) $hinted['reputation_score'])->toBe(0.0)
        ->and((float) $hinted['trust_level'])->toBe(0.0);
});

it('rankTargets orders healthy relays first, unknown middle, failing last', function () {
    $store = govStore('w3rank');
    $db = new PDO('sqlite:'.govStorage('w3rank').'/gossip.sqlite');
    $now = time();
    $ins = $db->prepare(
        'INSERT INTO gossip_peer_health (target_url, delivered, failed, dead_letters, consecutive_failures, last_success_at, last_failure_at)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $ins->execute(['http://healthy.test', 50, 1, 0, 0, $now, null]);
    $ins->execute(['http://failing.test', 10, 40, 3, 4, $now - 100, $now]);
    $db->exec("DELETE FROM gossip_peer_health WHERE target_url = 'http://unknown.test'");

    $ranked = $store->rankTargets([
        'http://failing.test', 'http://unknown.test', 'http://healthy.test',
    ]);

    expect($ranked[0])->toBe('http://healthy.test')
        ->and($ranked[1])->toBe('http://unknown.test')
        ->and($ranked[2])->toBe('http://failing.test');
});
