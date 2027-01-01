<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use TendrilMesh\Core\Gossip\GossipMessage;
use TendrilMesh\Core\Gossip\GossipValidator;
use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Gossip\GossipClient;
use TendrilMesh\Node\Gossip\GossipStore;
use TendrilMesh\Node\Identity\NodeIdentity;
use TendrilMesh\Node\Identity\PeerIdentityRegistry;
use TendrilMesh\Node\Tests\Support\KernelFactory;
use TendrilMesh\Node\Workload\WorkloadStore;

function wlStorage(string $tag): string
{
    return sys_get_temp_dir().'/tendrilmesh-wl-'.$tag.'-'.getmypid().'-'.bin2hex(random_bytes(4));
}

function wlConfig(string $tag, string $storage, array $caps = []): NodeConfig
{
    return new NodeConfig(
        controlUrl: 'http://control.test', publicKey: 'pk-'.$tag, displayName: $tag,
        signingKey: 'shared-signing-key', address: 'http://'.$tag.'.test:3000', port: 3000,
        region: 'us-east', storagePath: $storage, meshEnabled: true,
        meshCapabilities: $caps,
    );
}

function wlAdminToken($kernel, string $tag): string
{
    $register = $kernel->handle('POST', '/api/auth/register',
        json_encode(['name' => 'Root', 'email' => "root@{$tag}.test", 'password' => 'password123']),
        $tag.'.test');

    return 'Bearer '.json_decode($register->body, true)['token'];
}

it('offer lifecycle: record, dedupe, decide, expire', function () {
    $store = new WorkloadStore(wlStorage('store').'/workloads.sqlite');

    $offer = [
        'id' => 'msg-1', 'capability' => 'village.presence', 'from_peer_id' => 'pk:remote',
        'schema' => 'workload.offer/1', 'deadline' => time() + 600, 'lease_seconds' => 60,
        'payload' => ['task' => 'ping'],
    ];
    expect($store->recordOffer($offer))->toBe('recorded')
        ->and($store->recordOffer($offer))->toBe('duplicate');

    expect($store->listOffers('offered'))->toHaveCount(1)
        ->and($store->getOffer('msg-1')['payload']['task'])->toBe('ping');

    // Illegal transitions rejected: offered → completed is not allowed.
    expect($store->decide('msg-1', WorkloadStore::STATUS_COMPLETED))->toBeFalse()
        ->and($store->decide('msg-1', WorkloadStore::STATUS_ACCEPTED, 'op@x'))->toBeTrue()
        ->and($store->decide('msg-1', WorkloadStore::STATUS_COMPLETED))->toBeTrue()
        ->and($store->decide('msg-1', WorkloadStore::STATUS_REJECTED))->toBeFalse(); // terminal

    // Expiry sweep only touches live statuses past deadline.
    $store->recordOffer([
        'id' => 'msg-2', 'capability' => 'x.y', 'from_peer_id' => 'pk:r',
        'schema' => 'workload.offer/1', 'deadline' => time() - 10,
    ]);
    expect($store->expireStale())->toBe(1)
        ->and($store->getOffer('msg-2')['status'])->toBe(WorkloadStore::STATUS_EXPIRED);
});

it('workload transport round-trips a signed offer end to end', function () {
    $storageA = wlStorage('ta');
    $storageB = wlStorage('tb');
    $configA = wlConfig('a', $storageA);
    $configB = wlConfig('b', $storageB);

    $clientA = new GossipClient($configA, new Client, new Logger('t', [new NullHandler]), new GossipStore($storageA.'/gossip.sqlite'));
    $clientB = new GossipClient($configB, new Client, new Logger('t', [new NullHandler]), new GossipStore($storageB.'/gossip.sqlite'));

    // Capture what A puts on the wire.
    $history = [];
    $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{"accepted":true}')]));
    $stack->push(Middleware::history($history));
    $clientA2 = new GossipClient($configA, new Client(['handler' => $stack]), new Logger('t', [new NullHandler]), new GossipStore($storageA.'/gossip2.sqlite'));

    $delivered = $clientA2->sendWorkload([
        'capability' => 'village.presence',
        'deadline' => time() + 600,
        'lease_seconds' => 30,
        'payload' => ['task' => 'join'],
    ], ['http://b.test:3000']);
    expect($delivered)->toBe(1);

    $wire = json_decode((string) $history[0]['request']->getBody(), true);
    expect($wire['type'])->toBe(GossipMessage::TYPE_WORKLOAD)
        ->and($wire['ttl'])->toBe(GossipMessage::WORKLOAD_TTL)
        ->and($wire['payload']['workload']['schema'])->toBe('workload.offer/1');

    // Receiver: transport verifies, offer parses, store records it.
    $rx = $clientB->receiveWorkload($wire);
    expect($rx['accepted'])->toBeTrue()
        ->and($rx['offer']['capability'])->toBe('village.presence')
        ->and($rx['offer']['payload']['task'])->toBe('join');

    $workloads = new WorkloadStore($storageB.'/workloads.sqlite');
    expect($workloads->recordOffer($rx['offer']))->toBe('recorded')
        ->and($workloads->listOffers('offered'))->toHaveCount(1);

    // Redelivery dedupes at envelope layer.
    $rx2 = $clientB->receiveWorkload($wire);
    expect($rx2['accepted'])->toBeFalse();
});

it('rejects expired deadlines and malformed offers', function () {
    $storage = wlStorage('bad');
    $config = wlConfig('bad', $storage);
    $client = new GossipClient($config, new Client, new Logger('t', [new NullHandler]), new GossipStore($storage.'/gossip.sqlite'));

    // Craft via sendWorkload then tamper the deadline inside payload —
    // signature won't match, so instead test receiveWorkload directly
    // with a structurally valid but expired offer built by hand.
    $timestamp = time();
    $message = GossipMessage::create(
        GossipMessage::TYPE_WORKLOAD, 'pk-bad',
        ['workload' => ['schema' => 'workload.offer/1', 'capability' => 'x.y', 'deadline' => time() - 5, 'payload' => []]],
        $timestamp,
        GossipMessage::generateId(GossipMessage::TYPE_WORKLOAD, 'pk-bad', $timestamp, bin2hex(random_bytes(8))),
        ''
    );
    $message['signature'] = (new GossipValidator('shared-signing-key'))->sign($message);

    $rx = $client->receiveWorkload($message);
    expect($rx['accepted'])->toBeFalse()
        ->and($rx['reason'])->toBe('Invalid workload offer');
});

it('admin workload endpoints require auth and round-trip submit/decide', function () {
    [$kernel] = KernelFactory::make('wlapi', null, [], [], null, null, ['meshCapabilities' => ['village.presence']]);

    expect($kernel->handle('GET', '/api/p2p/workloads', '', 'wlapi.test')->status)->toBe(401)
        ->and($kernel->handle('POST', '/api/p2p/workloads/submit', '{}', 'wlapi.test')->status)->toBe(401);

    $token = wlAdminToken($kernel, 'wlapi');

    // Submit with explicit targets → durable outbound (mock not wired
    // here; delivery count 0 is fine — the enqueue+drain contract is
    // covered by the transport test).
    $sub = json_decode($kernel->handle('POST', '/api/p2p/workloads/submit',
        json_encode(['capability' => 'village.presence', 'targets' => ['http://peer.test:3000'], 'payload' => ['t' => 1]]),
        'wlapi.test', [], null, $token)->body, true);
    expect($sub)->toHaveKey('delivered');

    // Seed an offer through a valid signed envelope:
    $storageX = wlStorage('wlx');
    $history = [];
    $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{"accepted":true}')]));
    $stack->push(Middleware::history($history));
    $clientX2 = new GossipClient(
        wlConfig('x', $storageX), new Client(['handler' => $stack]), new Logger('t', [new NullHandler]),
        new GossipStore($storageX.'/gossip2.sqlite')
    );
    $clientX2->sendWorkload(['capability' => 'village.presence', 'deadline' => time() + 600], ['http://wlapi.test:3000']);
    $wire = json_decode((string) $history[0]['request']->getBody(), true);

    $rx = json_decode($kernel->handle('POST', '/api/p2p/workload', json_encode($wire), 'wlapi.test')->body, true);
    expect($rx['accepted'])->toBeTrue()->and($rx['stored'])->toBe('recorded');

    $list = json_decode($kernel->handle('GET', '/api/p2p/workloads', '', 'wlapi.test', ['status' => 'offered'], null, $token)->body, true);
    expect($list['offers'])->toHaveCount(1)
        ->and($list['offers'][0]['capability'])->toBe('village.presence')
        ->and($list['counts']['offered'])->toBe(1);

    $offerId = $list['offers'][0]['id'];
    $dec = json_decode($kernel->handle('POST', '/api/p2p/workloads/decide',
        json_encode(['id' => $offerId, 'decision' => 'accept']),
        'wlapi.test', [], null, $token)->body, true);
    expect($dec['decided'])->toBeTrue();

    // Terminal-state guard: can't reject an accepted-then-completed offer.
    $kernel->handle('POST', '/api/p2p/workloads/decide',
        json_encode(['id' => $offerId, 'decision' => 'complete']), 'wlapi.test', [], null, $token);
    $dec2 = json_decode($kernel->handle('POST', '/api/p2p/workloads/decide',
        json_encode(['id' => $offerId, 'decision' => 'reject']),
        'wlapi.test', [], null, $token)->body, true);
    expect($dec2['decided'])->toBeFalse();
});

it('capability discovery resolves submit targets from advertised caps', function () {
    [$kernel, $store] = KernelFactory::make('wldisc');
    $token = wlAdminToken($kernel, 'wldisc');

    // A fresh peer advertised 'village.presence' via attested caps.
    $store->upsertPeer('pk:capable', 'http://capable.test:3000', 50.0, ['tm.gossip/1', 'village.presence']);
    // A stale peer with the same cap must NOT be a target.
    $store->upsertPeer('pk:stale', 'http://stale.test:3000', 50.0, ['village.presence']);
    $store->markPeerStaleByAddress('http://stale.test:3000');

    // Submit without targets → resolves via peersByCapability.
    // Delivery fails (unreachable test host) but targets count proves
    // discovery excluded the stale peer.
    $sub = json_decode($kernel->handle('POST', '/api/p2p/workloads/submit',
        json_encode(['capability' => 'village.presence', 'payload' => []]),
        'wldisc.test', [], null, $token)->body, true);

    expect($sub['targets'])->toBe(1);
});

it('accepting a mesh.ping offer executes the handler and stores the result', function () {
    [$kernel] = KernelFactory::make('wlexec');
    $token = wlAdminToken($kernel, 'wlexec');

    // Seed a mesh.ping offer via a signed envelope.
    $storageX = wlStorage('wlex');
    $history = [];
    $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{"accepted":true}')]));
    $stack->push(Middleware::history($history));
    $clientX = new GossipClient(
        wlConfig('x', $storageX), new Client(['handler' => $stack]), new Logger('t', [new NullHandler]),
        new GossipStore($storageX.'/gossip.sqlite')
    );
    $clientX->sendWorkload([
        'capability' => 'mesh.ping', 'deadline' => time() + 600,
        'payload' => ['echo' => 'hello'],
    ], ['http://wlexec.test:3000']);
    $wire = json_decode((string) $history[0]['request']->getBody(), true);
    $kernel->handle('POST', '/api/p2p/workload', json_encode($wire), 'wlexec.test');

    $list = json_decode($kernel->handle('GET', '/api/p2p/workloads', '', 'wlexec.test', ['status' => 'offered'], null, $token)->body, true);
    $offerId = $list['offers'][0]['id'];

    $dec = json_decode($kernel->handle('POST', '/api/p2p/workloads/decide',
        json_encode(['id' => $offerId, 'decision' => 'accept']),
        'wlexec.test', [], null, $token)->body, true);

    expect($dec['decided'])->toBeTrue()
        ->and($dec['execution']['ran'])->toBeTrue()
        ->and($dec['execution']['result']['pong'])->toBeTrue()
        ->and($dec['execution']['result']['echo'])->toBe('hello');

    // Offer is completed with the result stored.
    $after = json_decode($kernel->handle('GET', '/api/p2p/workloads', '', 'wlexec.test', ['status' => 'completed'], null, $token)->body, true);
    expect($after['offers'])->toHaveCount(1)
        ->and($after['offers'][0]['result']['pong'])->toBeTrue();
});

it('accepting a capability with no handler stays accepted', function () {
    [$kernel] = KernelFactory::make('wlnohandler');
    $token = wlAdminToken($kernel, 'wlnohandler');

    $storageX = wlStorage('wlnh');
    $history = [];
    $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{"accepted":true}')]));
    $stack->push(Middleware::history($history));
    $clientX = new GossipClient(
        wlConfig('x', $storageX), new Client(['handler' => $stack]), new Logger('t', [new NullHandler]),
        new GossipStore($storageX.'/gossip.sqlite')
    );
    $clientX->sendWorkload(['capability' => 'unimplemented.thing', 'deadline' => time() + 600], ['http://wlnohandler.test:3000']);
    $wire = json_decode((string) $history[0]['request']->getBody(), true);
    $kernel->handle('POST', '/api/p2p/workload', json_encode($wire), 'wlnohandler.test');

    $list = json_decode($kernel->handle('GET', '/api/p2p/workloads', '', 'wlnohandler.test', [], null, $token)->body, true);
    $dec = json_decode($kernel->handle('POST', '/api/p2p/workloads/decide',
        json_encode(['id' => $list['offers'][0]['id'], 'decision' => 'accept']),
        'wlnohandler.test', [], null, $token)->body, true);

    expect($dec['execution']['ran'])->toBeFalse()
        ->and($dec['execution']['reason'])->toBe('no_handler');

    // Still accepted — not silently completed or dropped.
    $after = json_decode($kernel->handle('GET', '/api/p2p/workloads', '', 'wlnohandler.test', ['status' => 'accepted'], null, $token)->body, true);
    expect($after['offers'])->toHaveCount(1);
});

it('sent-offer tracking resolves when a workload.result arrives', function () {
    $store = new WorkloadStore(wlStorage('sent').'/workloads.sqlite');
    $store->recordSent('ref-1', 'mesh.ping', ['http://b.test:3000'], 'offer-1', ['deadline' => time() + 600, 'payload' => []]);

    expect($store->sentAwaiting())->toHaveCount(1)
        ->and($store->resolveSent(['ref' => 'ref-1', 'offer_id' => 'offer-1', 'status' => 'completed', 'result' => ['pong' => true]]))->toBeTrue()
        ->and($store->sentAwaiting())->toHaveCount(0);

    // Unknown ref / already-resolved → false, never double-resolve.
    expect($store->resolveSent(['ref' => 'nope', 'status' => 'completed', 'result' => []]))->toBeFalse()
        ->and($store->resolveSent(['ref' => 'ref-1', 'status' => 'completed', 'result' => []]))->toBeFalse();

    // offer_id fallback correlation.
    $store->recordSent('ref-2', 'mesh.ping', ['http://b.test:3000'], 'offer-2', ['deadline' => time() + 600]);
    expect($store->resolveSent(['offer_id' => 'offer-2', 'status' => 'completed', 'result' => ['pong' => true]], verified: true))->toBeTrue();

    // W.5.3: verification outcome persists — true/false/null distinct.
    $store->recordSent('ref-2b', 'mesh.ping', ['http://b.test:3000'], 'offer-2b', ['deadline' => time() + 600]);
    $store->resolveSent(['ref' => 'ref-2b', 'status' => 'completed', 'result' => []], verified: false);
    $sent = collect($store->listSent())->keyBy('ref');
    expect($sent['ref-2']['verified'])->toBeTrue()
        ->and($sent['ref-2b']['verified'])->toBeFalse();

    // Expiry: awaiting_result past deadline+grace → expired.
    $store->recordSent('ref-3', 'mesh.ping', ['http://b.test:3000'], null, ['deadline' => time() - 700]);
    expect($store->expireSentStale())->toBe(1)
        ->and(collect($store->listSent('expired'))->pluck('ref')->all())->toContain('ref-3');
});

it('workload.result round-trips: executor pushes, submitter resolves', function () {
    // Executor kernel B — gossip client captures outbound on a mock.
    $storageB = wlStorage('resb');
    $configB = wlConfig('resb', $storageB);
    $historyB = [];
    // Heartbeat announces fan out to every known peer (pk-x + the
    // bootstrap 'control' peer) before the result push — queue
    // enough generic acceptances.
    $stackB = HandlerStack::create(new MockHandler(array_fill(0, 8, new Response(200, [], '{"accepted":true,"resolved":true}'))));
    $stackB->push(Middleware::history($historyB));
    // Real identity so results carry peer_sig + the W.5.3 executor
    // signature block — the submitter can then verify them.
    $identityB = NodeIdentity::loadOrCreate($storageB, 'resb', 'http://resb.test:3000');
    $gossipB = new GossipClient(
        $configB, new Client(['handler' => $stackB]), new Logger('t', [new NullHandler]),
        new GossipStore($storageB.'/gossip.sqlite'), new PeerIdentityRegistry($identityB)
    );
    [$kernelB, $storeB] = KernelFactory::make('resb', null, [], [], null, $gossipB);

    // Submitter kernel A — real gossip client; submit records the sent offer.
    [$kernelA] = KernelFactory::make('resa');
    $tokenA = wlAdminToken($kernelA, 'resa');
    $sub = json_decode($kernelA->handle('POST', '/api/p2p/workloads/submit',
        json_encode(['capability' => 'mesh.ping', 'targets' => ['http://resb.test:3000'], 'payload' => ['echo' => 'ping']]),
        'resa.test', [], null, $tokenA)->body, true);
    $ref = $sub['ref'];
    expect($ref)->not->toBeEmpty();

    // Craft the offer envelope the executor receives — ref echoes A's.
    $storageX = wlStorage('resx');
    $historyX = [];
    $stackX = HandlerStack::create(new MockHandler([new Response(200, [], '{"accepted":true}')]));
    $stackX->push(Middleware::history($historyX));
    $clientX = new GossipClient(
        wlConfig('x', $storageX), new Client(['handler' => $stackX]), new Logger('t', [new NullHandler]),
        new GossipStore($storageX.'/gossip.sqlite')
    );
    $clientX->sendWorkload([
        'capability' => 'mesh.ping', 'deadline' => time() + 600, 'ref' => $ref,
        'payload' => ['echo' => 'ping'],
    ], ['http://resb.test:3000']);
    $offerWire = json_decode((string) $historyX[0]['request']->getBody(), true);
    expect($offerWire['payload']['workload']['ref'])->toBe($ref);

    // B's peer directory maps the submitter's peer_id → address so the
    // result push has somewhere to go (mock captures it regardless).
    $storeB->upsertPeer('pk-x', 'http://resa.test:3000', 50.0, ['mesh.ping']);

    $rx = json_decode($kernelB->handle('POST', '/api/p2p/workload', json_encode($offerWire), 'resb.test')->body, true);
    expect($rx['accepted'])->toBeTrue()->and($rx['stored'])->toBe('recorded');

    // B accepts → mesh.ping executes → result pushed (captured by mock).
    $tokenB = wlAdminToken($kernelB, 'resb');
    $listB = json_decode($kernelB->handle('GET', '/api/p2p/workloads', '', 'resb.test', ['status' => 'offered'], null, $tokenB)->body, true);
    $dec = json_decode($kernelB->handle('POST', '/api/p2p/workloads/decide',
        json_encode(['id' => $listB['offers'][0]['id'], 'decision' => 'accept']),
        'resb.test', [], null, $tokenB)->body, true);
    expect($dec['execution']['result']['pong'])->toBeTrue();

    // The result envelope on the wire → feed to A's receiver.
    // (history also holds the heartbeat announce — scan for ours.)
    $resultWire = null;
    foreach ($historyB as $entry) {
        $body = json_decode((string) $entry['request']->getBody(), true);
        if (($body['payload']['workload']['schema'] ?? null) === 'workload.result/1') {
            $resultWire = $body;
            break;
        }
    }
    expect($resultWire)->not->toBeNull()
        ->and($resultWire['payload']['workload']['ref'])->toBe($ref)
        ->and($resultWire['payload']['workload']['result']['pong'])->toBeTrue()
        ->and($resultWire['payload']['workload']['executor']['peer_id'])->toBe($identityB->peerId());

    $rxA = json_decode($kernelA->handle('POST', '/api/p2p/workload', json_encode($resultWire), 'resa.test')->body, true);
    expect($rxA['accepted'])->toBeTrue()->and($rxA['resolved'])->toBeTrue()
        ->and($rxA['verified'])->toBeTrue();

    // A's sent-offer view shows the resolved, verified result.
    $sentA = json_decode($kernelA->handle('GET', '/api/p2p/workloads/sent', '', 'resa.test', ['status' => 'resolved'], null, $tokenA)->body, true);
    expect($sentA['sent'])->toHaveCount(1)
        ->and($sentA['sent'][0]['ref'])->toBe($ref)
        ->and($sentA['sent'][0]['verified'])->toBeTrue()
        ->and($sentA['sent'][0]['result']['result']['pong'])->toBeTrue();
});

it('workload limits: offer volume quota and accept concurrency caps', function () {
    $store = new WorkloadStore(wlStorage('limits').'/workloads.sqlite', [
        'per_peer_offers_24h' => 2,
        'per_peer_concurrent' => 1,
        'global_concurrent' => 3,
    ]);

    $mk = fn (string $id) => [
        'id' => $id, 'capability' => 'x.y', 'from_peer_id' => 'pk:limited',
        'schema' => 'workload.offer/1', 'deadline' => time() + 600,
    ];

    // Volume bound: third offer inside 24h refused before insert.
    expect($store->recordOffer($mk('o1')))->toBe('recorded')
        ->and($store->recordOffer($mk('o2')))->toBe('recorded')
        ->and($store->recordOffer($mk('o3')))->toBe('quota_exceeded')
        ->and($store->listOffers())->toHaveCount(2);

    // Concurrency: first accept consumes the peer's only slot.
    expect($store->acceptLimitReason('pk:limited'))->toBeNull();
    $store->decide('o1', WorkloadStore::STATUS_ACCEPTED);
    expect($store->acceptLimitReason('pk:limited'))->toBe('per_peer_concurrent_limit')
        ->and($store->acceptLimitReason('pk:other'))->toBeNull();

    // Global cap counts across peers.
    $store2 = new WorkloadStore(wlStorage('glimits').'/workloads.sqlite', [
        'per_peer_concurrent' => 10, 'global_concurrent' => 1, 'per_peer_offers_24h' => 100,
    ]);
    foreach (['g1', 'g2'] as $i => $id) {
        $store2->recordOffer([
            'id' => $id, 'capability' => 'x.y', 'from_peer_id' => 'pk:p'.($i + 1),
            'schema' => 'workload.offer/1', 'deadline' => time() + 600,
        ]);
    }
    $store2->decide('g1', WorkloadStore::STATUS_ACCEPTED);
    expect($store2->acceptLimitReason('pk:p2'))->toBe('global_concurrent_limit');
});

it('decide accept enforces per-peer concurrency limit over the admin API', function () {
    [$kernel] = KernelFactory::make('wllimit', null, [], [], null, null, [
        'workloadLimits' => ['per_peer_concurrent' => 1, 'global_concurrent' => 10, 'per_peer_offers_24h' => 100],
    ]);
    $token = wlAdminToken($kernel, 'wllimit');

    // Two offers from the same peer, capability with no handler so
    // accepted offers hold their capacity slot.
    $storageX = wlStorage('wllx');
    $history = [];
    $stack = HandlerStack::create(new MockHandler([
        new Response(200, [], '{"accepted":true}'),
        new Response(200, [], '{"accepted":true}'),
    ]));
    $stack->push(Middleware::history($history));
    $clientX = new GossipClient(
        wlConfig('x', $storageX), new Client(['handler' => $stack]), new Logger('t', [new NullHandler]),
        new GossipStore($storageX.'/gossip.sqlite')
    );
    foreach (['first', 'second'] as $echo) {
        $clientX->sendWorkload([
            'capability' => 'unimplemented.thing', 'deadline' => time() + 600,
            'payload' => ['echo' => $echo],
        ], ['http://wllimit.test:3000']);
    }
    $wires = array_map(fn ($h) => json_decode((string) $h['request']->getBody(), true), $history);
    foreach ($wires as $wire) {
        $kernel->handle('POST', '/api/p2p/workload', json_encode($wire), 'wllimit.test');
    }

    $list = json_decode($kernel->handle('GET', '/api/p2p/workloads', '', 'wllimit.test', ['status' => 'offered'], null, $token)->body, true);
    expect($list['offers'])->toHaveCount(2);
    [$first, $second] = [$list['offers'][0]['id'], $list['offers'][1]['id']];

    $dec1 = json_decode($kernel->handle('POST', '/api/p2p/workloads/decide',
        json_encode(['id' => $first, 'decision' => 'accept']),
        'wllimit.test', [], null, $token)->body, true);
    expect($dec1['decided'])->toBeTrue();

    // Second accept from the same peer exceeds the cap.
    $res2 = $kernel->handle('POST', '/api/p2p/workloads/decide',
        json_encode(['id' => $second, 'decision' => 'accept']),
        'wllimit.test', [], null, $token);
    expect($res2->status)->toBe(429);
    $dec2 = json_decode($res2->body, true);
    expect($dec2['decided'])->toBeFalse()
        ->and($dec2['reason'])->toBe('per_peer_concurrent_limit');

    // Reject/cancel remain available — they don't consume capacity.
    $rej = json_decode($kernel->handle('POST', '/api/p2p/workloads/decide',
        json_encode(['id' => $second, 'decision' => 'reject']),
        'wllimit.test', [], null, $token)->body, true);
    expect($rej['decided'])->toBeTrue();
});

it('workload leases: accept arms, heartbeat renews bounded by deadline, lapse fences', function () {
    $store = new WorkloadStore(wlStorage('lease').'/workloads.sqlite');
    $now = time();

    $mk = fn (string $id, int $lease, int $deadline) => [
        'id' => $id, 'capability' => 'x.y', 'from_peer_id' => 'pk:lessee',
        'schema' => 'workload.offer/1', 'deadline' => $deadline, 'lease_seconds' => $lease,
    ];

    // lease_seconds=0 → 300s default; explicit 60 honoured.
    $store->recordOffer($mk('l1', 0, $now + 600));
    $store->recordOffer($mk('l2', 60, $now + 600));
    // Deadline caps the lease: 1000s request, 100s deadline.
    $store->recordOffer($mk('l3', 1000, $now + 100));
    foreach (['l1', 'l2', 'l3'] as $id) {
        $store->decide($id, WorkloadStore::STATUS_ACCEPTED);
    }

    $l1 = $store->getOffer('l1');
    $l2 = $store->getOffer('l2');
    $l3 = $store->getOffer('l3');
    expect($l1['lease_expires_at'])->toBeGreaterThan($now + 250)
        ->toBeLessThanOrEqual($now + 310)
        ->and($l2['lease_expires_at'])->toBeLessThanOrEqual($now + 70)
        ->and($l3['lease_expires_at'])->toBe($now + 100); // deadline-bound

    // Heartbeat renews from now — l2's expiry moves forward.
    $before = $l2['lease_expires_at'];
    expect($store->heartbeatOffer('l2'))->toBeTrue();
    $l2b = $store->getOffer('l2');
    expect($l2b['lease_expires_at'])->toBeGreaterThanOrEqual($before);

    // Heartbeat refused on non-accepted work.
    $store->recordOffer($mk('l4', 60, $now + 600));
    expect($store->heartbeatOffer('l4'))->toBeFalse()
        ->and($store->heartbeatOffer('nope'))->toBeFalse();

    // Fencing: 1s lease lapses, deadline still valid → expired,
    // completion refused, heartbeat cannot revive.
    $store->recordOffer($mk('l5', 1, $now + 600));
    $store->decide('l5', WorkloadStore::STATUS_ACCEPTED);
    sleep(2);
    expect($store->expireStale())->toBe(1)
        ->and($store->getOffer('l5')['status'])->toBe(WorkloadStore::STATUS_EXPIRED)
        ->and($store->completeOffer('l5', ['late' => true]))->toBeFalse()
        ->and($store->heartbeatOffer('l5'))->toBeFalse();
});

it('heartbeat endpoint renews accepted offers and rejects fenced work', function () {
    [$kernel] = KernelFactory::make('wllease');
    $token = wlAdminToken($kernel, 'wllease');

    // Seed an offer with no handler so accept holds the lease.
    $storageX = wlStorage('wlleasex');
    $history = [];
    $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{"accepted":true}')]));
    $stack->push(Middleware::history($history));
    $clientX = new GossipClient(
        wlConfig('x', $storageX), new Client(['handler' => $stack]), new Logger('t', [new NullHandler]),
        new GossipStore($storageX.'/gossip.sqlite')
    );
    $clientX->sendWorkload([
        'capability' => 'unimplemented.thing', 'deadline' => time() + 600,
        'lease_seconds' => 120, 'payload' => [],
    ], ['http://wllease.test:3000']);
    $wire = json_decode((string) $history[0]['request']->getBody(), true);
    $kernel->handle('POST', '/api/p2p/workload', json_encode($wire), 'wllease.test');

    $list = json_decode($kernel->handle('GET', '/api/p2p/workloads', '', 'wllease.test', ['status' => 'offered'], null, $token)->body, true);
    $offerId = $list['offers'][0]['id'];

    // Heartbeat before accept → 409 (nothing to renew).
    $early = $kernel->handle('POST', '/api/p2p/workloads/heartbeat',
        json_encode(['id' => $offerId]), 'wllease.test', [], null, $token);
    expect($early->status)->toBe(409);

    $kernel->handle('POST', '/api/p2p/workloads/decide',
        json_encode(['id' => $offerId, 'decision' => 'accept']), 'wllease.test', [], null, $token);

    $hb = json_decode($kernel->handle('POST', '/api/p2p/workloads/heartbeat',
        json_encode(['id' => $offerId]), 'wllease.test', [], null, $token)->body, true);
    expect($hb['heartbeated'])->toBeTrue()
        ->and($hb['lease_expires_at'])->toBeGreaterThan(time());

    // Unknown id → 409; unauthenticated → 401.
    $miss = $kernel->handle('POST', '/api/p2p/workloads/heartbeat',
        json_encode(['id' => 'nope']), 'wllease.test', [], null, $token);
    expect($miss->status)->toBe(409);
    expect($kernel->handle('POST', '/api/p2p/workloads/heartbeat',
        json_encode(['id' => $offerId]), 'wllease.test')->status)->toBe(401);
});

it('approval policy auto accepts and executes mesh.ping on receipt', function () {
    [$kernel] = KernelFactory::make('wlautop', null, [], [], null, null, [
        'workloadApproval' => ['mesh.ping' => 'auto'],
    ]);

    $storageX = wlStorage('wlapx');
    $history = [];
    $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{"accepted":true}')]));
    $stack->push(Middleware::history($history));
    $clientX = new GossipClient(
        wlConfig('x', $storageX), new Client(['handler' => $stack]), new Logger('t', [new NullHandler]),
        new GossipStore($storageX.'/gossip.sqlite')
    );
    $clientX->sendWorkload([
        'capability' => 'mesh.ping', 'deadline' => time() + 600,
        'payload' => ['echo' => 'auto'],
    ], ['http://wlautop.test:3000']);
    $wire = json_decode((string) $history[0]['request']->getBody(), true);

    $rx = json_decode($kernel->handle('POST', '/api/p2p/workload', json_encode($wire), 'wlautop.test')->body, true);
    expect($rx['accepted'])->toBeTrue()
        ->and($rx['policy'])->toBe('auto')
        ->and($rx['decided'])->toBeTrue()
        ->and($rx['execution']['ran'])->toBeTrue()
        ->and($rx['execution']['result']['pong'])->toBeTrue()
        ->and($rx['execution']['result']['echo'])->toBe('auto');

    // Completed without any operator decide call.
    $token = wlAdminToken($kernel, 'wlautop');
    $done = json_decode($kernel->handle('GET', '/api/p2p/workloads', '', 'wlautop.test', ['status' => 'completed'], null, $token)->body, true);
    expect($done['offers'])->toHaveCount(1);
});

it('approval policy deny rejects on receipt; manual default waits for operator', function () {
    [$kernel] = KernelFactory::make('wlapdeny', null, [], [], null, null, [
        'workloadApproval' => ['denied.cap' => 'deny', '*' => 'manual'],
    ]);
    $token = wlAdminToken($kernel, 'wlapdeny');

    $storageX = wlStorage('wlapdx');
    $history = [];
    $stack = HandlerStack::create(new MockHandler([
        new Response(200, [], '{"accepted":true}'),
        new Response(200, [], '{"accepted":true}'),
    ]));
    $stack->push(Middleware::history($history));
    $clientX = new GossipClient(
        wlConfig('x', $storageX), new Client(['handler' => $stack]), new Logger('t', [new NullHandler]),
        new GossipStore($storageX.'/gossip.sqlite')
    );
    foreach (['denied.cap', 'manual.cap'] as $cap) {
        $clientX->sendWorkload(['capability' => $cap, 'deadline' => time() + 600], ['http://wlapdeny.test:3000']);
    }
    $wires = array_map(fn ($h) => json_decode((string) $h['request']->getBody(), true), $history);

    $rxDeny = json_decode($kernel->handle('POST', '/api/p2p/workload', json_encode($wires[0]), 'wlapdeny.test')->body, true);
    expect($rxDeny['policy'])->toBe('deny')
        ->and($rxDeny['decided'])->toBeTrue();

    $rxManual = json_decode($kernel->handle('POST', '/api/p2p/workload', json_encode($wires[1]), 'wlapdeny.test')->body, true);
    expect($rxManual['accepted'])->toBeTrue()
        ->and($rxManual['stored'])->toBe('recorded')
        ->and($rxManual['policy'] ?? 'manual')->toBe('manual');

    // Deny stored a rejected offer for audit; manual still offered.
    $rej = json_decode($kernel->handle('GET', '/api/p2p/workloads', '', 'wlapdeny.test', ['status' => 'rejected'], null, $token)->body, true);
    $off = json_decode($kernel->handle('GET', '/api/p2p/workloads', '', 'wlapdeny.test', ['status' => 'offered'], null, $token)->body, true);
    expect($rej['offers'])->toHaveCount(1)
        ->and($rej['offers'][0]['capability'])->toBe('denied.cap')
        ->and($rej['offers'][0]['decided_by'])->toBe('policy:deny')
        ->and($off['offers'])->toHaveCount(1)
        ->and($off['offers'][0]['capability'])->toBe('manual.cap');
});

it('at_most_once delivery dead-letters on first failure; at_least_once retries', function () {
    // at_most_once: one failed attempt exhausts the row immediately.
    $storageA = wlStorage('amo');
    $history = [];
    $stack = HandlerStack::create(new MockHandler([new Response(500)]));
    $stack->push(Middleware::history($history));
    $clientA = new GossipClient(
        wlConfig('amo', $storageA), new Client(['handler' => $stack]), new Logger('t', [new NullHandler]),
        new GossipStore($storageA.'/gossip.sqlite')
    );
    $clientA->sendWorkload([
        'capability' => 'x.y', 'deadline' => time() + 600, 'delivery' => 'at_most_once',
    ], ['http://fail.test:3000']);

    $wire = json_decode((string) $history[0]['request']->getBody(), true);
    expect($wire['payload']['workload']['delivery'])->toBe('at_most_once');

    $db = new PDO('sqlite:'.$storageA.'/gossip.sqlite');
    $row = $db->query('SELECT state, attempts, max_attempts FROM workload_outbound')->fetch(PDO::FETCH_ASSOC);
    expect($row['state'])->toBe('dead-letter')
        ->and((int) $row['attempts'])->toBe(1)
        ->and((int) $row['max_attempts'])->toBe(1);

    // at_least_once (default): failure backs off, retry delivers.
    $storageB = wlStorage('alo');
    $stackB = HandlerStack::create(new MockHandler([
        new Response(500),
        new Response(200, [], '{"accepted":true}'),
    ]));
    $clientB = new GossipClient(
        wlConfig('alo', $storageB), new Client(['handler' => $stackB]), new Logger('t', [new NullHandler]),
        new GossipStore($storageB.'/gossip.sqlite')
    );
    $clientB->sendWorkload(['capability' => 'x.y', 'deadline' => time() + 600], ['http://ok.test:3000']);

    $dbB = new PDO('sqlite:'.$storageB.'/gossip.sqlite');
    $rowB = $dbB->query('SELECT state, attempts, max_attempts FROM workload_outbound')->fetch(PDO::FETCH_ASSOC);
    expect($rowB['state'])->toBe('queued')
        ->and((int) $rowB['attempts'])->toBe(1)
        ->and((int) $rowB['max_attempts'])->toBe(8);

    // Rewind backoff and drain — the retry succeeds.
    $dbB->exec('UPDATE workload_outbound SET next_attempt_at = '.time());
    expect($clientB->drainWorkload())->toBe(1);
    $rowB2 = $dbB->query('SELECT state FROM workload_outbound')->fetch(PDO::FETCH_ASSOC);
    expect($rowB2['state'])->toBe('delivered');
});

it('submit accepts delivery semantics and records it on the sent offer', function () {
    [$kernel] = KernelFactory::make('wldeliv');
    $token = wlAdminToken($kernel, 'wldeliv');

    $sub = json_decode($kernel->handle('POST', '/api/p2p/workloads/submit',
        json_encode([
            'capability' => 'x.y',
            'targets' => ['http://unreachable.test:3000'],
            'delivery' => 'at_most_once',
            'payload' => [],
        ]),
        'wldeliv.test', [], null, $token)->body, true);
    expect($sub['delivered'])->toBe(0) // unreachable target fails once → dead-letter
        ->and($sub['ref'])->not->toBeEmpty();

    $sent = json_decode($kernel->handle('GET', '/api/p2p/workloads/sent', '', 'wldeliv.test', [], null, $token)->body, true);
    expect($sent['sent'][0]['payload']['delivery'])->toBe('at_most_once');
});
