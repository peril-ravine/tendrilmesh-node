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
use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Gossip\GossipClient;
use TendrilMesh\Node\Gossip\GossipStore;
use TendrilMesh\Node\Replication\Causality;
use TendrilMesh\Node\Replication\ReplicatedRecord;
use TendrilMesh\Node\Replication\ReplicationStore;
use TendrilMesh\Node\Tests\Support\KernelFactory;

function replStorage(string $tag): string
{
    return sys_get_temp_dir().'/tendrilmesh-repl-'.$tag.'-'.getmypid().'-'.bin2hex(random_bytes(4));
}

function replStore(string $tag, string $peer, array $policies = []): ReplicationStore
{
    return new ReplicationStore(replStorage($tag).'/replication.sqlite', $policies, $peer);
}

/** Craft a remote record with explicit causality (simulates a peer's write). */
function remoteRecord(string $type, string $id, string $hlc, array $vclock, array $payload, bool $tombstone = false): ReplicatedRecord
{
    return new ReplicatedRecord(
        recordType: $type,
        recordId: $id,
        causality: Causality::fromArray(['hlc' => $hlc, 'vclock' => $vclock]),
        payload: $payload,
        tombstone: $tombstone,
        origin: 'remote-peer',
        updatedBy: 'remote-peer',
    );
}

it('stamps local writes with causality and persists the HLC across restarts', function () {
    $path = replStorage('hlc').'/replication.sqlite';
    $store = new ReplicationStore($path, [], 'node-a');

    $record = $store->writeLocal('note', 'n1', ['text' => 'hello']);
    expect($record->causality->toArray()['vclock'])->toBe(['node-a' => 1]);

    // "Restart": new instance on the same file — clock must not go back.
    $restarted = new ReplicationStore($path, [], 'node-a');
    $second = $restarted->writeLocal('note', 'n1', ['text' => 'world']);
    expect($second->causality->compare($record->causality))->toBe('dominates');
});

it('applies dominating remote records and ignores stale ones', function () {
    $store = replStore('dom', 'node-a');
    $local = $store->writeLocal('doc', 'd1', ['v' => 1]);

    $remoteNewer = remoteRecord('doc', 'd1', '9999999999999.0', ['node-a' => 2, 'node-b' => 1], ['v' => 2]);
    expect($store->applyRemote($remoteNewer))->toBe('applied')
        ->and($store->record('doc', 'd1')['record']->payload['v'])->toBe(2);

    // Replay the older local stamp — must not regress the record.
    $stale = remoteRecord('doc', 'd1', '1.0', ['node-a' => 1], ['v' => 0]);
    expect($store->applyRemote($stale))->toBe('ignored_stale')
        ->and($store->record('doc', 'd1')['record']->payload['v'])->toBe(2);
});

it('dedupes identical remote records', function () {
    $store = replStore('dup', 'node-a');
    $remote = remoteRecord('k', 'v', '5000.0', ['node-b' => 3], ['x' => 1]);

    expect($store->applyRemote($remote))->toBe('applied')
        ->and($store->applyRemote($remote))->toBe('duplicate');
});

it('resolves concurrent writes deterministically under LWW and logs the conflict', function () {
    $store = replStore('lww', 'node-a');
    $local = $store->writeLocal('counter', 'c1', ['n' => 'local']);

    // Concurrent: remote's vclock doesn't dominate ours ({node-a:1} vs {node-b:1}).
    $remote = remoteRecord('counter', 'c1', '9999999999999.7', ['node-b' => 1], ['n' => 'remote']);
    $outcome = $store->applyRemote($remote);

    expect($outcome)->toBe('conflict_lww');
    // Winner is deterministic by HLC — remote stamp is far ahead.
    expect($store->record('counter', 'c1')['record']->payload['n'])->toBe('remote')
        ->and($store->conflictCount())->toBe(1)
        ->and($store->conflicts()[0]['resolution'])->toContain('concurrent');
});

it('reject policy keeps local and surfaces the conflict', function () {
    $store = replStore('rej', 'node-a', ['counter' => ReplicationStore::POLICY_REJECT]);
    $store->writeLocal('counter', 'c1', ['n' => 'local']);

    $remote = remoteRecord('counter', 'c1', '9999999999999.7', ['node-b' => 1], ['n' => 'remote']);
    expect($store->applyRemote($remote))->toBe('conflict_rejected')
        ->and($store->record('counter', 'c1')['record']->payload['n'])->toBe('local')
        ->and($store->conflictCount())->toBe(1);
});

it('surfaces divergent same-version writes as conflicts', function () {
    $store = replStore('div', 'node-a');
    $remote = remoteRecord('cfg', 'x', '100.0', ['node-b' => 1], ['a' => 1]);
    $store->applyRemote($remote);

    // Same causality, different payload — impossible unless two writers
    // collided; must surface, never silently merge.
    $divergent = remoteRecord('cfg', 'x', '100.0', ['node-b' => 1], ['a' => 2]);
    expect($store->applyRemote($divergent))->toBe('conflict_rejected')
        ->and($store->conflictCount())->toBe(1);
});

it('propagates tombstones and ignores expired records', function () {
    $store = replStore('tomb', 'node-a');
    $store->writeLocal('page', 'p1', ['body' => 'content']);

    $tomb = remoteRecord('page', 'p1', '9999999999999.0', ['node-a' => 5, 'node-b' => 1], [], tombstone: true);
    expect($store->applyRemote($tomb))->toBe('applied')
        ->and($store->record('page', 'p1')['record']->tombstone)->toBeTrue();

    $expired = remoteRecord('page', 'p2', '9999999999999.0', ['node-b' => 1], ['x' => 1]);
    $expired = new ReplicatedRecord(
        recordType: 'page', recordId: 'p2', causality: $expired->causality,
        payload: ['x' => 1], expiresAt: time() - 10, origin: 'remote-peer'
    );
    expect($store->applyRemote($expired))->toBe('expired')
        ->and($store->record('page', 'p2'))->toBeNull();
});

it('state-sync transport round-trips records end to end', function () {
    $storageA = replStorage('e2e-a');
    $storageB = replStorage('e2e-b');
    $configA = new NodeConfig(
        controlUrl: 'http://control.test', publicKey: 'pk-a', displayName: 'a',
        signingKey: 'shared-signing-key', address: 'http://a.test:3000', port: 3000,
        region: 'us-east', storagePath: $storageA, meshEnabled: true,
    );
    $configB = new NodeConfig(
        controlUrl: 'http://control.test', publicKey: 'pk-b', displayName: 'b',
        signingKey: 'shared-signing-key', address: 'http://b.test:3000', port: 3000,
        region: 'us-east', storagePath: $storageB, meshEnabled: true,
    );
    $storeA = new GossipStore($storageA.'/gossip.sqlite');
    $storeB = new GossipStore($storageB.'/gossip.sqlite');
    $repA = new ReplicationStore($storageA.'/replication.sqlite', [], 'pk:a');
    $repB = new ReplicationStore($storageB.'/replication.sqlite', [], 'pk:b');

    $record = $repA->writeLocal('note', 'n1', ['text' => 'sync me']);

    // Deliver the batch: capture what A puts on the wire.
    $history = [];
    $mock = new MockHandler([new Response(200, [], '{"accepted":true}')]);
    $stack = HandlerStack::create($mock);
    $stack->push(Middleware::history($history));
    $clientA = new GossipClient($configA, new Client(['handler' => $stack]), new Logger('test', [new NullHandler]), $storeA);
    $clientB = new GossipClient($configB, new Client, new Logger('test', [new NullHandler]), $storeB);

    expect($clientA->sendStateSync([$record->toArray()], ['http://b.test:3000']))->toBe(1);

    $wire = json_decode((string) $history[0]['request']->getBody(), true);
    expect($wire['type'])->toBe(GossipMessage::TYPE_STATE_SYNC)
        ->and($wire['ttl'])->toBe(GossipMessage::STATE_SYNC_TTL);

    // Receiver: transport verifies, merge engine applies.
    $rx = $clientB->receiveStateSync($wire);
    expect($rx['accepted'])->toBeTrue()
        ->and($rx['records'])->toHaveCount(1);
    expect($repB->applyRemote($rx['records'][0]))->toBe('applied')
        ->and($repB->record('note', 'n1')['record']->payload['text'])->toBe('sync me');

    // Redelivery dedupes at the envelope layer.
    $rx2 = $clientB->receiveStateSync($wire);
    expect($rx2['accepted'])->toBeFalse();
});

it('admin state endpoints require auth and round-trip write/records/conflicts', function () {
    [$kernel] = KernelFactory::make('replapi');

    expect($kernel->handle('POST', '/api/p2p/state/write', '{}', 'replapi.test')->status)->toBe(401)
        ->and($kernel->handle('GET', '/api/p2p/state/conflicts', '', 'replapi.test')->status)->toBe(401);

    $register = $kernel->handle('POST', '/api/auth/register',
        json_encode(['name' => 'Root', 'email' => 'root@replapi.test', 'password' => 'password123']),
        'replapi.test');
    $adminToken = 'Bearer '.json_decode($register->body, true)['token'];

    $write = $kernel->handle('POST', '/api/p2p/state/write',
        json_encode(['record_type' => 'note', 'record_id' => 'n1', 'payload' => ['text' => 'via api']]),
        'replapi.test', [], null, $adminToken);
    expect($write->status)->toBe(201);

    $records = json_decode($kernel->handle(
        'GET', '/api/p2p/state/records', '', 'replapi.test', ['type' => 'note'], null, $adminToken
    )->body, true);
    expect($records['records'])->toHaveCount(1)
        ->and($records['records'][0]['payload']['text'])->toBe('via api');

    $conflicts = json_decode($kernel->handle(
        'GET', '/api/p2p/state/conflicts', '', 'replapi.test', [], null, $adminToken
    )->body, true);
    expect($conflicts['total'])->toBe(0);
});
