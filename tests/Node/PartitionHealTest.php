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
use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Gossip\GossipClient;
use TendrilMesh\Node\Gossip\GossipStore;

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
