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
