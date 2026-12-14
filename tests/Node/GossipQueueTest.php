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
use TendrilMesh\Node\Gossip\GossipStore;

function queueTestConfig(): NodeConfig
{
    return new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'queue-node',
        signingKey: 'shared-signing-key',
        address: 'http://queue.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: sys_get_temp_dir().'/tendrilmesh-gossipq-'.getmypid().'-'.bin2hex(random_bytes(4)),
    );
}

function queueTestStore(): GossipStore
{
    return new GossipStore(queueTestConfig()->storagePath.'/gossip.sqlite');
}

function queueTestClient(GossipStore $store, ?MockHandler $mock = null): GossipClient
{
    $http = $mock === null ? new Client : new Client(['handler' => $mock]);

    return new GossipClient(queueTestConfig(), $http, new Logger('test', [new NullHandler]), $store);
}

function signedGossipMessage(string $id): array
{
    $message = GossipMessage::create(
        GossipMessage::TYPE_PEER_DISCOVERY,
        'remote-peer',
        ['location' => 'http://remote.test'],
        time(),
        $id,
        ''
    );
    $message['signature'] = (new GossipValidator('shared-signing-key'))->sign($message);

    return $message;
}

it('dedup persists across client restarts via the store', function () {
    $store = queueTestStore();
    $message = signedGossipMessage('dedup-'.bin2hex(random_bytes(4)));

    $first = queueTestClient($store)->receive($message);
    expect($first['accepted'])->toBeTrue();

    // Simulate restart: a brand-new client over the same store must
    // still recognise the message id — replay protection is durable.
    $second = queueTestClient($store)->receive($message);
    expect($second['accepted'])->toBeFalse()
        ->and($second['reason'])->toContain('Duplicate');
});

it('announce enqueues per-target rows and delivers accepted responses', function () {
    $store = queueTestStore();
    $mock = new MockHandler([
        new Response(200, [], json_encode(['accepted' => true])),
        new Response(200, [], json_encode(['accepted' => true])),
    ]);
    $client = queueTestClient($store, $mock);

    $delivered = $client->announce(
        ['http://a.test', 'http://b.test'],
        ['peer-a', 'peer-b'],
        ''
    );

    expect($delivered)->toBe(2)
        ->and($store->stats()['delivered'])->toBe(2)
        ->and($mock->count())->toBe(0);
});

it('enqueue is idempotent per message+target', function () {
    $store = queueTestStore();
    $message = signedGossipMessage('idem-'.bin2hex(random_bytes(4)));

    expect($store->enqueue($message, ['http://a.test']))->toBe(1)
        ->and($store->enqueue($message, ['http://a.test']))->toBe(0);
});

it('failed delivery backs off then dead-letters when attempts are exhausted', function () {
    $store = queueTestStore();
    $message = signedGossipMessage('retry-'.bin2hex(random_bytes(4)));
    $store->enqueue($message, ['http://dead.test'], maxAttempts: 1);

    $client = queueTestClient($store, new MockHandler([new Response(500)]));
    $client->drainOutbound();

    $stats = $store->stats();
    expect($stats['dead_letter'])->toBe(1)
        ->and($stats['queued'])->toBe(0);
});

it('expired messages dead-letter on first failure regardless of attempts', function () {
    $store = queueTestStore();
    // ttl=60 but timestamp far in the past → already expired.
    $message = signedGossipMessage('expired-'.bin2hex(random_bytes(4)));
    $message['timestamp'] = time() - 4000;
    $message['ttl'] = 60;
    $message['signature'] = (new GossipValidator('shared-signing-key'))->sign($message);
    $store->enqueue($message, ['http://dead.test'], maxAttempts: 8);

    $client = queueTestClient($store, new MockHandler([new Response(500)]));
    $client->drainOutbound();

    expect($store->stats()['dead_letter'])->toBe(1);
});

it('rejected responses retry with backoff instead of delivering', function () {
    $store = queueTestStore();
    $message = signedGossipMessage('reject-'.bin2hex(random_bytes(4)));
    $store->enqueue($message, ['http://a.test'], maxAttempts: 5);

    $client = queueTestClient($store, new MockHandler([new Response(200, [], json_encode(['accepted' => false, 'reason' => 'duplicate']))]));
    $client->drainOutbound();

    // Not delivered, not dead — queued for a later attempt.
    $stats = $store->stats();
    expect($stats['delivered'])->toBe(0)
        ->and($stats['dead_letter'])->toBe(0)
        ->and($stats['queued'])->toBe(1);
});

it('invalid inbound messages are quarantined, duplicates are not', function () {
    $store = queueTestStore();
    $client = queueTestClient($store);

    // Garbage → quarantine.
    $bad = $client->receive(['type' => 'peer_discovery']);
    expect($bad['accepted'])->toBeFalse()
        ->and($store->quarantineCount())->toBe(1);

    // Valid then replayed → duplicate rejection must NOT quarantine.
    $message = signedGossipMessage('replay-'.bin2hex(random_bytes(4)));
    $client->receive($message);
    $client->receive($message);
    expect($store->quarantineCount())->toBe(1);
});

it('queue stats expose health for operators', function () {
    $store = queueTestStore();
    $store->enqueue(signedGossipMessage('s1'), ['http://a.test', 'http://b.test']);
    $store->enqueue(signedGossipMessage('s2'), ['http://c.test']);

    $stats = $store->stats();
    expect($stats['queued'])->toBe(3)
        ->and($stats['due'])->toBe(3)
        ->and($stats['oldest_queued_at'])->toBeInt();
});
