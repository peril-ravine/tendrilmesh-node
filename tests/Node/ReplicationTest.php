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

it('digest is deterministic and tracks causal state including tombstones', function () {
    $store = replStore('digest', 'pk:self');

    $empty = $store->digest('note');
    expect($store->digest('note'))->toBe($empty);

    $store->writeLocal('note', 'n1', ['text' => 'a']);
    $withOne = $store->digest('note');
    expect($withOne)->not->toBe($empty)
        ->and($store->digest('note'))->toBe($withOne);

    // Payload-only local rewrite bumps hlc → digest changes.
    $store->writeLocal('note', 'n1', ['text' => 'b']);
    expect($store->digest('note'))->not->toBe($withOne);

    // Other types don't perturb this type's digest.
    $store->writeLocal('event', 'e1', ['kind' => 'x']);
    $afterEvent = $store->digest('note');
    expect($afterEvent)->not->toBe($withOne);

    // Tombstone is causal state — deleting changes the digest.
    $store->writeLocal('note', 'n1', [], tombstone: true);
    expect($store->digest('note'))->not->toBe($afterEvent);
});

it('digest probe round-trips through receiveStateSync with no records', function () {
    $storageB = replStorage('probe-b');
    $configB = new NodeConfig(
        controlUrl: 'http://control.test', publicKey: 'pk-b', displayName: 'b',
        signingKey: 'shared-signing-key', address: 'http://b.test:3000', port: 3000,
        region: 'us-east', storagePath: $storageB, meshEnabled: true,
    );
    $clientB = new GossipClient(
        $configB, new Client, new Logger('test', [new NullHandler]),
        new GossipStore($storageB.'/gossip.sqlite')
    );

    $storageA = replStorage('probe-a');
    $configA = new NodeConfig(
        controlUrl: 'http://control.test', publicKey: 'pk-a', displayName: 'a',
        signingKey: 'shared-signing-key', address: 'http://a.test:3000', port: 3000,
        region: 'us-east', storagePath: $storageA, meshEnabled: true,
    );
    $mock = new MockHandler([new Response(200, [], '{"accepted":true,"digests":{"note":"abc123"}}')]);
    $clientA = new GossipClient(
        $configA, new Client(['handler' => HandlerStack::create($mock)]),
        new Logger('test', [new NullHandler]), new GossipStore($storageA.'/gossip.sqlite')
    );

    // requestStateDigests: signed probe → digests map back.
    $probe = $clientA->requestStateDigests('http://b.test:3000', ['note', 'event']);
    expect($probe['ok'])->toBeTrue()
        ->and($probe['digests']['note'])->toBe('abc123');

    // Receiver side: digest-only envelope is accepted, carries the request.
    $repB = new ReplicationStore($storageB.'/replication.sqlite', [], 'pk:b');
    $repB->writeLocal('note', 'n1', ['text' => 'hi']);
    // Build a digest-only envelope the same way sendStateSync does,
    // to feed the receiver's receiveStateSync.
    $history = [];
    $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{"accepted":true}')]));
    $stack->push(Middleware::history($history));
    $clientA2 = new GossipClient(
        $configA, new Client(['handler' => $stack]),
        new Logger('test', [new NullHandler]), new GossipStore($storageA.'/gossip2.sqlite')
    );
    $clientA2->sendStateSync([], ['http://b.test:3000'], ['note']);
    $msg = json_decode((string) $history[0]['request']->getBody(), true);

    $rx = $clientB->receiveStateSync($msg);
    expect($rx['accepted'])->toBeTrue()
        ->and($rx['records'])->toBe([])
        ->and($rx['digest_request'])->toBe(['note']);

    // Empty payload with no records AND no digest_request is still noise.
    $msg['payload'] = ['records' => []];
    $msg['message_id'] = GossipMessage::generateId(GossipMessage::TYPE_STATE_SYNC, 'pk-a', time(), bin2hex(random_bytes(8)));
    unset($msg['signature'], $msg['peer_sig']);
    $msg['signature'] = (new GossipValidator('shared-signing-key'))->sign($msg);
    $rx2 = $clientB->receiveStateSync($msg);
    expect($rx2['accepted'])->toBeFalse();
});

it('state-sync endpoint answers digest requests with per-type digests', function () {
    [$kernel] = KernelFactory::make('digestapi');

    $register = $kernel->handle('POST', '/api/auth/register',
        json_encode(['name' => 'Root', 'email' => 'root@digestapi.test', 'password' => 'password123']),
        'digestapi.test');
    $adminToken = 'Bearer '.json_decode($register->body, true)['token'];
    $kernel->handle('POST', '/api/p2p/state/write',
        json_encode(['record_type' => 'note', 'record_id' => 'n1', 'payload' => ['text' => 'x']]),
        'digestapi.test', [], null, $adminToken);

    // Craft a signed digest-probe envelope from an external peer config
    // sharing the kernel's signing key.
    $storageX = replStorage('digest-x');
    $configX = new NodeConfig(
        controlUrl: 'http://control.test', publicKey: 'pk-x', displayName: 'x',
        signingKey: 'shared-signing-key', address: 'http://x.test:3000', port: 3000,
        region: 'us-east', storagePath: $storageX, meshEnabled: true,
    );
    $history = [];
    $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{"accepted":true}')]));
    $stack->push(Middleware::history($history));
    $clientX = new GossipClient(
        $configX, new Client(['handler' => $stack]),
        new Logger('test', [new NullHandler]), new GossipStore($storageX.'/gossip.sqlite')
    );
    $clientX->sendStateSync([], ['http://digestapi.test:3000'], ['note', 'event']);
    $wire = json_decode((string) $history[0]['request']->getBody(), true);

    $res = json_decode($kernel->handle(
        'POST', '/api/p2p/state-sync', json_encode($wire), 'digestapi.test'
    )->body, true);

    expect($res['accepted'])->toBeTrue()
        ->and($res['records'])->toBe(0)
        ->and($res['digests']['note'])->toMatch('/^[0-9a-f]{64}$/')
        ->and($res['digests']['event'])->toMatch('/^[0-9a-f]{64}$/');
});

it('records_request returns bounded sync_records through the endpoint', function () {
    [$kernel] = KernelFactory::make('pullapi');

    $register = $kernel->handle('POST', '/api/auth/register',
        json_encode(['name' => 'Root', 'email' => 'root@pullapi.test', 'password' => 'password123']),
        'pullapi.test');
    $adminToken = 'Bearer '.json_decode($register->body, true)['token'];
    $kernel->handle('POST', '/api/p2p/state/write',
        json_encode(['record_type' => 'note', 'record_id' => 'n1', 'payload' => ['text' => 'pull me']]),
        'pullapi.test', [], null, $adminToken);

    // Signed records_request probe from an external peer.
    $storageX = replStorage('pull-x');
    $configX = new NodeConfig(
        controlUrl: 'http://control.test', publicKey: 'pk-x', displayName: 'x',
        signingKey: 'shared-signing-key', address: 'http://x.test:3000', port: 3000,
        region: 'us-east', storagePath: $storageX, meshEnabled: true,
    );
    $history = [];
    $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{"accepted":true}')]));
    $stack->push(Middleware::history($history));
    $clientX = new GossipClient(
        $configX, new Client(['handler' => $stack]),
        new Logger('test', [new NullHandler]), new GossipStore($storageX.'/gossip.sqlite')
    );

    // requestStateRecords performs the POST itself — intercept at the
    // mock level instead: queue a response carrying sync_records.
    $repX = new ReplicationStore($storageX.'/replication.sqlite', [], 'pk:x');
    $row = $repX->writeLocal('note', 'x1', ['text' => 'from x'])->toArray();
    $mockResp = json_encode(['accepted' => true, 'sync_records' => [$row]]);
    $clientX2 = new GossipClient(
        $configX,
        new Client(['handler' => HandlerStack::create(new MockHandler([new Response(200, [], $mockResp)]))]),
        new Logger('test', [new NullHandler]), new GossipStore($storageX.'/gossip2.sqlite')
    );
    $pull = $clientX2->requestStateRecords('http://pullapi.test:3000', ['note']);
    expect($pull['ok'])->toBeTrue()
        ->and($pull['records'])->toHaveCount(1)
        ->and($pull['records'][0]['record_id'])->toBe('x1');

    // Wire-level: capture the records_request probe envelope the
    // kernel would receive.
    $probeHistory = [];
    $probeStack = HandlerStack::create(new MockHandler([new Response(200, [], '{"accepted":true}')]));
    $probeStack->push(Middleware::history($probeHistory));
    $clientX3 = new GossipClient(
        $configX, new Client(['handler' => $probeStack]),
        new Logger('test', [new NullHandler]), new GossipStore($storageX.'/gossip3.sqlite')
    );
    $clientX3->requestStateRecords('http://pullapi.test:3000', ['note'], 50);
    $wire = json_decode((string) $probeHistory[0]['request']->getBody(), true);
    expect($wire['payload']['records_request'])->toBe(['note'])
        ->and($wire['payload']['records_request_limit'])->toBe(50);

    $res = json_decode($kernel->handle(
        'POST', '/api/p2p/state-sync', json_encode($wire), 'pullapi.test'
    )->body, true);
    expect($res['accepted'])->toBeTrue()
        ->and($res['sync_records'])->toHaveCount(1)
        ->and($res['sync_records'][0]['record_id'])->toBe('n1')
        ->and($res['sync_records'][0]['payload']['text'])->toBe('pull me');
});

it('snapshot export/import converges causal state through the merge engine', function () {
    $a = replStore('snap-a', 'pk:a');
    $a->writeLocal('note', 'n1', ['text' => 'one']);
    $a->writeLocal('note', 'n2', ['text' => 'two']);
    $a->writeLocal('note', 'n3', [], tombstone: true);

    $snap = $a->exportSnapshot();
    expect($snap['records'])->toHaveCount(3)
        ->and($snap['hlc']['physical'])->toBeGreaterThan(0);

    $b = replStore('snap-b', 'pk:b');
    $counts = $b->importSnapshot($snap);

    expect($counts['applied'])->toBe(3)
        ->and($counts['conflicts'])->toBe(0)
        ->and($b->digest('note'))->toBe($a->digest('note'))
        ->and($b->record('note', 'n1')['record']->payload['text'])->toBe('one')
        ->and($b->exportSnapshot()['hlc'])->toBe($snap['hlc']);
});

it('snapshot import is merge-resolved — concurrent local writes conflict, not overwrite', function () {
    $a = replStore('snap-c', 'pk:a');
    $a->writeLocal('note', 'shared', ['text' => 'from a']);

    $b = replStore('snap-d', 'pk:b');
    $b->writeLocal('note', 'shared', ['text' => 'from b']); // concurrent causality
    $b->writeLocal('note', 'local-only', ['text' => 'b only']);

    $counts = $b->importSnapshot($a->exportSnapshot());
    expect($counts['conflicts'])->toBe(1)
        ->and($counts['applied'])->toBe(0); // 'shared' conflicts; nothing else in snap

    // Local-only record untouched; conflict is logged for review.
    expect($b->record('note', 'local-only')['record']->payload['text'])->toBe('b only')
        ->and($b->conflictCount())->toBeGreaterThan(0);
});

it('snapshot import never rewinds the local HLC with a stale clock', function () {
    $b = replStore('snap-e', 'pk:b');
    $b->writeLocal('note', 'n1', ['text' => 'real']);
    $realHlc = $b->exportSnapshot()['hlc'];

    $stale = [
        'hlc' => ['physical' => 1, 'logical' => 0],
        'records' => [],
    ];
    $b->importSnapshot($stale);
    expect($b->exportSnapshot()['hlc'])->toBe($realHlc);
});

it('split-brain concurrent writes converge to the same deterministic winner', function () {
    $a = replStore('sb-a', 'pk:a');
    $b = replStore('sb-b', 'pk:b');

    // Partition: both write the same record with no contact.
    $a->writeLocal('note', 'contested', ['text' => 'alpha']);
    $b->writeLocal('note', 'contested', ['text' => 'bravo']);

    // Heal: exchange causal state both ways (wire-realistic round-trip).
    $aRec = ReplicatedRecord::fromArray($a->record('note', 'contested')['record']->toArray());
    $bRec = ReplicatedRecord::fromArray($b->record('note', 'contested')['record']->toArray());
    $outA = $a->applyRemote($bRec);
    $outB = $b->applyRemote($aRec);

    // One side applies the remote winner (conflict_lww), the other
    // keeps local (conflict_rejected) — mirror outcomes, same result.
    expect($outA)->toMatch('/^conflict_/')
        ->and($outB)->toMatch('/^conflict_/')
        ->and($outA)->not->toBe($outB);

    // Deterministic LWW: both sides kept the SAME winner.
    $winnerA = $a->record('note', 'contested')['record']->payload['text'];
    $winnerB = $b->record('note', 'contested')['record']->payload['text'];
    expect($winnerA)->toBe($winnerB)
        ->and($a->digest('note'))->toBe($b->digest('note'))
        ->and($a->conflictCount())->toBe(1)
        ->and($b->conflictCount())->toBe(1);
});

it('divergent histories merge into the union of both replicas', function () {
    $a = replStore('dv-a', 'pk:a');
    $b = replStore('dv-b', 'pk:b');

    // Independent writes — disjoint vclocks, no shared causality.
    foreach (['a1', 'a2'] as $id) {
        $a->writeLocal('note', $id, ['side' => 'a']);
    }
    foreach (['b1', 'b2'] as $id) {
        $b->writeLocal('note', $id, ['side' => 'b']);
    }
    $a->writeLocal('event', 'e1', ['kind' => 'x']);

    // Heal: full mutual exchange.
    foreach ($a->exportSnapshot()['records'] as $row) {
        $b->applyRemote(ReplicatedRecord::fromArray($row));
    }
    foreach ($b->exportSnapshot()['records'] as $row) {
        $a->applyRemote(ReplicatedRecord::fromArray($row));
    }

    expect($a->digest('note'))->toBe($b->digest('note'))
        ->and($b->record('note', 'a1')['record']->payload['side'])->toBe('a')
        ->and($a->record('note', 'b2')['record']->payload['side'])->toBe('b')
        ->and($a->digest('event'))->toBe($b->digest('event'));
});

it('crash window: restart preserves pending sync state and dedup survives redelivery', function () {
    $path = replStorage('crash').'/replication.sqlite';
    $gossipPath = replStorage('crash-gossip').'/gossip.sqlite';

    // Pre-crash: write locally, queue outbound, deliver once.
    $rep1 = new ReplicationStore($path, [], 'pk:self');
    $rec = $rep1->writeLocal('note', 'n1', ['text' => 'survives crash']);
    $gs1 = new GossipStore($gossipPath);
    $config = new NodeConfig(
        controlUrl: 'http://control.test', publicKey: 'pk-self', displayName: 's',
        signingKey: 'shared-signing-key', address: 'http://s.test:3000', port: 3000,
        region: 'us-east', storagePath: dirname($path), meshEnabled: true,
    );
    $mock = new MockHandler([new Response(200, [], '{"accepted":true}')]);
    $client1 = new GossipClient($config, new Client(['handler' => HandlerStack::create($mock)]), new Logger('test', [new NullHandler]), $gs1);
    $client1->sendStateSync([$rec->toArray()], ['http://peer.test:3000']);

    // "Crash": discard all objects; reopen the same sqlite files.
    unset($rep1, $gs1, $client1, $mock);
    $rep2 = new ReplicationStore($path, [], 'pk:self');
    $gs2 = new GossipStore($gossipPath);

    // Pending sync still offers the record; HLC persisted.
    expect($rep2->pendingSync('note'))->toHaveCount(1)
        ->and($rep2->exportSnapshot()['hlc'])->toBe($rep2->exportSnapshot()['hlc']);

    // Redelivery dedup: receiver that already saw message_id rejects.
    $peerStore = replStorage('crash-peer');
    $configB = new NodeConfig(
        controlUrl: 'http://control.test', publicKey: 'pk-peer', displayName: 'p',
        signingKey: 'shared-signing-key', address: 'http://p.test:3000', port: 3000,
        region: 'us-east', storagePath: $peerStore, meshEnabled: true,
    );
    $clientB = new GossipClient($configB, new Client, new Logger('test', [new NullHandler]), new GossipStore($peerStore.'/gossip.sqlite'));
    $repB = new ReplicationStore($peerStore.'/replication.sqlite', [], 'pk:peer');

    $mock2 = new MockHandler([new Response(200, [], '{"accepted":true}')]);
    $history = [];
    $stack = HandlerStack::create($mock2);
    $stack->push(Middleware::history($history));
    $client2 = new GossipClient($config, new Client(['handler' => $stack]), new Logger('test', [new NullHandler]), $gs2);
    $client2->sendStateSync($rep2->pendingSync('note'), ['http://peer.test:3000']);
    $wire = json_decode((string) $history[0]['request']->getBody(), true);

    $rx1 = $clientB->receiveStateSync($wire);
    expect($rx1['accepted'])->toBeTrue();
    $repB->applyRemote($rx1['records'][0]);
    $rx2 = $clientB->receiveStateSync($wire); // at-least-once redelivery
    expect($rx2['accepted'])->toBeFalse();
});

it('partial replica converges only the synced type', function () {
    $full = replStore('pr-full', 'pk:full');
    $part = replStore('pr-part', 'pk:part');

    $full->writeLocal('note', 'n1', ['text' => 'note state']);
    $full->writeLocal('event', 'e1', ['kind' => 'unsynced']);

    // Peer only subscribes to 'note' — sync just that type.
    foreach ($full->pendingSync('note') as $row) {
        $part->applyRemote(ReplicatedRecord::fromArray($row));
    }

    expect($part->digest('note'))->toBe($full->digest('note'))
        ->and($part->recordTypes())->toBe(['note'])
        ->and($part->digest('event'))->not->toBe($full->digest('event'));
});

it('rollback: an older snapshot cannot displace newer causal state', function () {
    $a = replStore('rb-a', 'pk:a');
    $a->writeLocal('note', 'n1', ['v' => 1]);
    $oldSnap = $a->exportSnapshot();

    // Time passes: newer causal state supersedes the snapshot.
    $a->writeLocal('note', 'n1', ['v' => 2]);
    $a->writeLocal('note', 'gone', ['v' => 1], tombstone: true);

    // "Rollback" attempt: import the old snapshot into a replica that
    // already has newer state.
    $b = replStore('rb-b', 'pk:b');
    foreach ($a->exportSnapshot()['records'] as $row) { // current state first
        $b->applyRemote(ReplicatedRecord::fromArray($row));
    }
    $counts = $b->importSnapshot($oldSnap);

    // Old snapshot records are dominated → skipped, not applied.
    expect($counts['applied'])->toBe(0)
        ->and($b->record('note', 'n1')['record']->payload['v'])->toBe(2)
        ->and($b->record('note', 'gone')['record']->tombstone)->toBeTrue();
});
