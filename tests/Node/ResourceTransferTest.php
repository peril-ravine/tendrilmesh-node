<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Gossip\GossipClient;
use TendrilMesh\Node\Gossip\GossipStore;
use TendrilMesh\Node\Resource\ResourceFetcher;
use TendrilMesh\Node\Resource\ResourceStore;
use TendrilMesh\Node\Tests\Support\KernelFactory;

function resStorage(string $tag): string
{
    return sys_get_temp_dir().'/tendrilmesh-res-'.$tag.'-'.getmypid().'-'.bin2hex(random_bytes(4));
}

function resConfig(string $tag, string $storage): NodeConfig
{
    return new NodeConfig(
        controlUrl: 'http://control.test', publicKey: 'pk-'.$tag, displayName: $tag,
        signingKey: 'shared-signing-key', address: 'http://'.$tag.'.test:3000', port: 3000,
        region: 'us', storagePath: $storage, meshEnabled: true,
    );
}

function resResourceFile(string $dir, string $name, string $content): string
{
    @mkdir($dir, 0755, true);
    $path = $dir.'/'.$name;
    file_put_contents($path, $content);

    return $path;
}

it('publish builds a verified manifest with content-addressed chunks', function () {
    $dir = resStorage('pub');
    $store = new ResourceStore($dir.'/resources.sqlite', $dir.'/blobs');
    $content = str_repeat('abcdefgh', 40000); // ~320KB → 2 chunks at 256KiB
    $file = resResourceFile($dir, 'payload.bin', $content);

    $manifest = $store->publish($file, [
        'name' => 'payload.bin', 'license' => 'CC0', 'permission' => 'public',
    ], 'pk:origin');

    expect($manifest['schema'])->toBe('mesh.resource/1')
        ->and($manifest['id'])->toMatch('/^[0-9a-f]{64}$/')
        ->and($manifest['sha256'])->toBe(hash('sha256', $content))
        ->and($manifest['size'])->toBe(strlen($content))
        ->and($manifest['chunk_count'])->toBe(2)
        ->and($manifest['license'])->toBe('CC0')
        ->and($manifest['origin']['peer_id'])->toBe('pk:origin')
        ->and($manifest['expires_at'])->toBeNull();

    // Chunks verify against the file slices.
    $fh = fopen($file, 'rb');
    foreach ($manifest['chunks'] as $chunk) {
        fseek($fh, $chunk['offset']);
        $slice = fread($fh, $chunk['length']);
        expect(hash('sha256', $slice))->toBe($chunk['sha256']);
        $served = $store->chunk($manifest['id'], $chunk['index']);
        expect($served['data'])->toBe($slice);
    }
    fclose($fh);

    // Idempotent: republish identical bytes + meta → same id.
    $again = $store->publish($file, [
        'name' => 'payload.bin', 'license' => 'CC0', 'permission' => 'public',
    ], 'pk:origin');
    expect($again['id'])->toBe($manifest['id'])
        ->and($store->listResources())->toHaveCount(1);

    // Manifest served verbatim from the store.
    expect($store->manifest($manifest['id'])['sha256'])->toBe($manifest['sha256']);
});

it('chunk blobs deduplicate across resources', function () {
    $dir = resStorage('dedup');
    $store = new ResourceStore($dir.'/resources.sqlite', $dir.'/blobs');
    // >chunk_size shared prefix so chunk 0 is byte-identical.
    $shared = str_repeat('same-bytes', 27000); // 270000 bytes > 256KiB chunk
    $a = resResourceFile($dir, 'a.bin', $shared.str_repeat('A', 100));
    $b = resResourceFile($dir, 'b.bin', $shared.str_repeat('B', 100));

    $ma = $store->publish($a, [], 'pk:o');
    $mb = $store->publish($b, [], 'pk:o');
    expect($ma['id'])->not->toBe($mb['id']);
    expect($ma['chunks'][0]['sha256'])->toBe($mb['chunks'][0]['sha256']);

    // One blob on disk for the shared chunk + one per distinct tail.
    $blobs = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir.'/blobs'));
    $files = [];
    foreach ($blobs as $f) {
        if ($f->isFile()) {
            $files[] = $f->getFilename();
        }
    }
    expect($files)->toHaveCount(3); // shared chunk + tail-A + tail-B
});

it('resource transfer round-trips manifest + verified chunks end to end', function () {
    // Publisher kernel with a real resource.
    [$kernelB, , , , , , $resourcesB] = KernelFactory::make('respub');
    $dirB = resStorage('respub-file');
    $content = random_bytes(300000); // crosses the 256KiB chunk boundary
    $fileB = resResourceFile($dirB, 'blob.dat', $content);
    $manifest = $resourcesB->publish($fileB, ['name' => 'blob.dat', 'license' => 'MIT'], 'pk:pub');

    // Fetcher gossip client whose HTTP "peer" is kernelB's handler.
    $storageA = resStorage('resfetch');
    $responder = function ($request) use ($kernelB) {
        $resp = $kernelB->handle('POST', '/api/p2p/resource', (string) $request->getBody(), 'respub.test');

        return Create::promiseFor(
            new GuzzleResponse($resp->status, ['Content-Type' => 'application/json'], $resp->body)
        );
    };
    $clientA = new GossipClient(
        resConfig('resfetch', $storageA), new Client(['handler' => HandlerStack::create($responder)]),
        new Logger('t', [new NullHandler]), new GossipStore($storageA.'/gossip.sqlite')
    );

    $probe = $clientA->requestResourceManifest('http://respub.test:3000', $manifest['id']);
    expect($probe['ok'])->toBeTrue()
        ->and($probe['manifest']['id'])->toBe($manifest['id'])
        ->and($probe['manifest']['sha256'])->toBe($manifest['sha256']);

    // Pull every chunk and verify — same contract as resource:fetch.
    $parts = [];
    foreach ($manifest['chunks'] as $want) {
        $res = $clientA->requestResourceChunk('http://respub.test:3000', $manifest['id'], $want['index']);
        expect($res['ok'])->toBeTrue();
        $data = base64_decode($res['chunk']['data'], true);
        expect(hash('sha256', $data))->toBe($want['sha256'])
            ->and(strlen($data))->toBe($want['length']);
        $parts[] = $data;
    }
    $assembled = implode('', $parts);
    expect(strlen($assembled))->toBe($manifest['size'])
        ->and(hash('sha256', $assembled))->toBe($manifest['sha256'])
        ->and($assembled)->toBe($content);
});

it('resource endpoint rejects bad envelopes and unknown resources', function () {
    [$kernel] = KernelFactory::make('resauth');

    // Garbage body → 400.
    expect($kernel->handle('POST', '/api/p2p/resource', 'not json', 'resauth.test')->status)->toBe(400);

    // Validly-shaped but unsigned/forged envelope → rejected.
    $forged = [
        'type' => 'resource_request', 'message_id' => 'x', 'from_peer_id' => 'pk:evil',
        'timestamp' => time(), 'ttl' => 3600,
        'payload' => ['resource' => ['schema' => 'resource.manifest_request/1', 'resource_id' => str_repeat('a', 64)]],
        'signature' => 'bogus',
    ];
    $rx = json_decode($kernel->handle('POST', '/api/p2p/resource', json_encode($forged), 'resauth.test')->body, true);
    expect($rx['accepted'])->toBeFalse();

    // Admin list requires auth.
    expect($kernel->handle('GET', '/api/p2p/resources', '', 'resauth.test')->status)->toBe(401);
});

it('admin resources endpoint lists published resources', function () {
    [$kernel, , , , , , $resources] = KernelFactory::make('reslist');
    $file = resResourceFile(resStorage('reslist-file'), 'doc.txt', 'hello mesh');
    $manifest = $resources->publish($file, ['name' => 'doc.txt'], 'pk:self');

    // Register an admin user for the token.
    $register = $kernel->handle('POST', '/api/auth/register',
        json_encode(['name' => 'Root', 'email' => 'root@reslist.test', 'password' => 'password123']),
        'reslist.test');
    $token = 'Bearer '.json_decode($register->body, true)['token'];

    $list = json_decode($kernel->handle('GET', '/api/p2p/resources', '', 'reslist.test', [], null, $token)->body, true);
    expect($list['resources'])->toHaveCount(1)
        ->and($list['resources'][0]['id'])->toBe($manifest['id'])
        ->and($list['resources'][0]['name'])->toBe('doc.txt');

    $detail = json_decode($kernel->handle('GET', '/api/p2p/resources/'.$manifest['id'], '', 'reslist.test', [], null, $token)->body, true);
    expect($detail['manifest']['chunks'])->toHaveCount(1);
});

it('replica ingest verifies manifests, chunks, and completion', function () {
    $dirA = resStorage('ingA');
    $dirB = resStorage('ingB');
    $storeA = new ResourceStore($dirA.'/resources.sqlite', $dirA.'/blobs');
    $storeB = new ResourceStore($dirB.'/resources.sqlite', $dirB.'/blobs');

    $content = random_bytes(300000);
    $file = resResourceFile($dirA, 'data.bin', $content);
    $manifest = $storeA->publish($file, ['name' => 'data.bin'], 'pk:origin');

    // Tampered manifest → rejected before storage.
    $tampered = $manifest;
    $tampered['sha256'] = str_repeat('0', 64);
    expect(fn () => $storeB->ingestManifest($tampered))->toThrow(InvalidArgumentException::class);
    $badId = $manifest;
    $badId['id'] = str_repeat('f', 64);
    expect(fn () => $storeB->ingestManifest($badId))->toThrow(InvalidArgumentException::class);

    // Honest manifest → replica registered, chunks pending.
    $id = $storeB->ingestManifest($manifest);
    expect($id)->toBe($manifest['id'])
        ->and($storeB->chunkState($id, 0))->toBe('pending')
        ->and($storeB->getResource($id)['status'])->toBe('partial')
        ->and($storeB->getResource($id)['role'])->toBe('replica');

    // Re-ingest is idempotent; partial stays partial.
    expect($storeB->ingestManifest($manifest))->toBe($id)
        ->and($storeB->completeIfReady($id))->toBe('partial');

    // Corrupt chunk data rejected; verified data accepted.
    $first = $manifest['chunks'][0];
    expect($storeB->ingestChunk($id, 0, 'forged'))->toBeFalse();
    // Serve the real chunk bytes from storeA.
    $real = $storeA->chunk($id, 0);
    expect($storeB->ingestChunk($id, 0, $real['data']))->toBeTrue()
        ->and($storeB->chunkState($id, 0))->toBe('have');

    // Remaining chunks → completion re-verifies whole-file hash.
    foreach (array_slice($manifest['chunks'], 1) as $want) {
        $chunk = $storeA->chunk($id, $want['index']);
        expect($storeB->ingestChunk($id, $want['index'], $chunk['data']))->toBeTrue();
    }
    expect($storeB->completeIfReady($id))->toBe('complete')
        ->and($storeB->getResource($id)['status'])->toBe('complete');

    // Replica serves onward — manifest + chunks readable locally.
    expect($storeB->manifest($id)['sha256'])->toBe($manifest['sha256'])
        ->and($storeB->chunk($id, 1)['sha256'])->toBe($manifest['chunks'][1]['sha256']);
});

it('replica pull lands verified chunks via ResourceFetcher and re-run resumes', function () {
    // Publisher kernel.
    [$kernelB, , , , , , $resourcesB] = KernelFactory::make('pullpub');
    $dirB = resStorage('pullpub-file');
    $content = random_bytes(280000);
    $fileB = resResourceFile($dirB, 'sync.bin', $content);
    $manifest = $resourcesB->publish($fileB, ['name' => 'sync.bin'], 'pk:pub');

    // Fetcher side: gossip client whose HTTP peer is kernelB.
    $storageA = resStorage('pullfetch');
    $responder = function ($request) use ($kernelB) {
        $resp = $kernelB->handle('POST', '/api/p2p/resource', (string) $request->getBody(), 'pullpub.test');

        return Create::promiseFor(
            new GuzzleResponse($resp->status, ['Content-Type' => 'application/json'], $resp->body)
        );
    };
    $configA = resConfig('pullfetch', $storageA);
    $storeA = new ResourceStore($storageA.'/resources.sqlite', $storageA.'/blobs');
    $clientA = new GossipClient(
        $configA, new Client(['handler' => HandlerStack::create($responder)]),
        new Logger('t', [new NullHandler]), new GossipStore($storageA.'/gossip.sqlite')
    );
    $fetcher = new ResourceFetcher($clientA, $storeA);

    $result = $fetcher->fetch('http://pullpub.test:3000', $manifest['id']);
    expect($result['ok'])->toBeTrue()
        ->and($result['status'])->toBe('complete')
        ->and($result['chunks_fetched'])->toBe(2);

    // Replica is complete, role=replica, and servable.
    $row = $storeA->getResource($manifest['id']);
    expect($row['status'])->toBe('complete')
        ->and($row['role'])->toBe('replica')
        ->and($row['origin_peer_id'])->toBe('pk:pub');

    // Re-run resumes: zero chunks re-fetched.
    $again = $fetcher->fetch('http://pullpub.test:3000', $manifest['id']);
    expect($again['ok'])->toBeTrue()
        ->and($again['chunks_fetched'])->toBe(0);
});

it('admin resources/pull endpoint enforces auth and pulls replicas', function () {
    // Publisher kernel with a resource.
    [$kernelB, , , , , , $resourcesB] = KernelFactory::make('pullapiB');
    $dirB = resStorage('pullapiB-file');
    $fileB = resResourceFile($dirB, 'api.bin', random_bytes(1500));
    $manifest = $resourcesB->publish($fileB, [], 'pk:pub');

    // Puller kernel whose gossip client is wired to kernelB.
    $storageA = resStorage('pullapiA');
    $responder = function ($request) use ($kernelB) {
        $resp = $kernelB->handle('POST', '/api/p2p/resource', (string) $request->getBody(), 'pullapiB.test');

        return Create::promiseFor(
            new GuzzleResponse($resp->status, ['Content-Type' => 'application/json'], $resp->body)
        );
    };
    $configA = resConfig('pullapiA', $storageA);
    $gossipA = new GossipClient(
        $configA, new Client(['handler' => HandlerStack::create($responder)]),
        new Logger('t', [new NullHandler]), new GossipStore($storageA.'/gossip.sqlite')
    );
    [$kernelA, , , , , , $resourcesA] = KernelFactory::make('pullapiA', null, [], [], null, $gossipA);

    // Unauthenticated → 401.
    expect($kernelA->handle('POST', '/api/p2p/resources/pull',
        json_encode(['peer' => 'http://pullapiB.test:3000', 'id' => $manifest['id']]),
        'pullapiA.test')->status)->toBe(401);

    $register = $kernelA->handle('POST', '/api/auth/register',
        json_encode(['name' => 'Root', 'email' => 'root@pullapiA.test', 'password' => 'password123']),
        'pullapiA.test');
    $token = 'Bearer '.json_decode($register->body, true)['token'];

    $pull = json_decode($kernelA->handle('POST', '/api/p2p/resources/pull',
        json_encode(['peer' => 'http://pullapiB.test:3000', 'id' => $manifest['id']]),
        'pullapiA.test', [], null, $token)->body, true);
    expect($pull['ok'])->toBeTrue()
        ->and($pull['status'])->toBe('complete');
    expect($resourcesA->getResource($manifest['id'])['role'])->toBe('replica');
});

it('resource removal releases refs and gcBlobs collects orphans', function () {
    $dir = resStorage('gc');
    $store = new ResourceStore($dir.'/resources.sqlite', $dir.'/blobs');

    // Two resources sharing a chunk prefix; third fully distinct.
    $shared = str_repeat('shared-', 30000); // 210000 bytes
    $a = resResourceFile($dir, 'a.bin', $shared.str_repeat('A', 70000));
    $b = resResourceFile($dir, 'b.bin', $shared.str_repeat('B', 70000));
    $c = resResourceFile($dir, 'c.bin', random_bytes(1000));
    $ma = $store->publish($a, [], 'pk:o');
    $mb = $store->publish($b, [], 'pk:o');
    $mc = $store->publish($c, [], 'pk:o');

    $blobCount = function () use ($dir) {
        $n = 0;
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir.'/blobs', FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->isFile()) {
                $n++;
            }
        }

        return $n;
    };
    $before = $blobCount();
    expect($before)->toBeGreaterThan(3);

    // Plant an orphan blob (simulates interrupted publish/crash).
    $orphanDir = $dir.'/blobs/'.str_repeat('a', 2).'/'.str_repeat('b', 2);
    @mkdir($orphanDir, 0755, true);
    $orphan = str_repeat('a', 2).str_repeat('b', 2).str_repeat('c', 60);
    file_put_contents($orphanDir.'/'.$orphan, 'junk');
    expect($blobCount())->toBe($before + 1);

    // Remove resource A: its unique tail blob is collected, the
    // shared chunk survives (B still references it), orphan goes too.
    expect($store->removeResource($ma['id']))->toBeTrue()
        ->and($store->removeResource('nope'))->toBeFalse();
    expect($store->manifest($ma['id']))->toBeNull()   // unservable
        ->and($store->chunk($ma['id'], 0))->toBeNull();

    $gc = $store->gcBlobs();
    expect($gc)->toBeGreaterThanOrEqual(2); // orphan + A's unique tail

    // B and C still serve; their blobs survived.
    expect($store->manifest($mb['id'])['sha256'])->toBe($mb['sha256'])
        ->and($store->manifest($mc['id'])['sha256'])->toBe($mc['sha256'])
        ->and($store->chunk($mb['id'], 0)['data'])->not->toBeEmpty();

    // Idempotent re-remove; second GC is clean.
    expect($store->removeResource($ma['id']))->toBeTrue()
        ->and($store->gcBlobs())->toBe(0);
});

it('admin DELETE resources/{id} removes and reports gc count', function () {
    [$kernel, , , , , , $resources] = KernelFactory::make('resdel');
    $file = resResourceFile(resStorage('resdel-file'), 'gone.txt', 'bye');
    $manifest = $resources->publish($file, [], 'pk:self');

    $register = $kernel->handle('POST', '/api/auth/register',
        json_encode(['name' => 'Root', 'email' => 'root@resdel.test', 'password' => 'password123']),
        'resdel.test');
    $token = 'Bearer '.json_decode($register->body, true)['token'];

    // Unauthenticated → 401; unknown id → 404.
    expect($kernel->handle('DELETE', '/api/p2p/resources/'.$manifest['id'], '', 'resdel.test')->status)->toBe(401);
    $missing = $kernel->handle('DELETE', '/api/p2p/resources/'.str_repeat('0', 64), '', 'resdel.test', [], null, $token);
    expect($missing->status)->toBe(404);

    $del = json_decode($kernel->handle('DELETE', '/api/p2p/resources/'.$manifest['id'], '', 'resdel.test', [], null, $token)->body, true);
    expect($del['removed'])->toBeTrue()
        ->and($del['gc_blobs'])->toBeGreaterThanOrEqual(1);
    expect($resources->getResource($manifest['id'])['status'])->toBe('removed');
});

it('resource cache policy gates replica ingest by license and permission', function () {
    $dir = resStorage('rcpol');
    $origin = new ResourceStore($dir.'/origin.sqlite', $dir.'/origin-blobs');
    $replica = new ResourceStore($dir.'/replica.sqlite', $dir.'/replica-blobs', [
        'deny' => ['proprietary', 'internal-*'],
        'allow' => ['cc-*', 'public'],
    ]);

    $fileA = resResourceFile($dir, 'a.bin', 'alpha');
    $ma = $origin->publish($fileA, ['license' => 'proprietary'], 'pk:o');
    $fileB = resResourceFile($dir, 'b.bin', 'beta');
    $mb = $origin->publish($fileB, ['license' => 'cc-by', 'permission' => 'internal-ops'], 'pk:o');
    $fileC = resResourceFile($dir, 'c.bin', 'gamma');
    $mc = $origin->publish($fileC, ['license' => 'MIT', 'permission' => 'public'], 'pk:o');

    // Deny list hits license 'proprietary' and permission 'internal-*'.
    expect(fn () => $replica->ingestManifest($ma))->toThrow(InvalidArgumentException::class, 'policy_denied:deny:proprietary');
    expect(fn () => $replica->ingestManifest($mb))->toThrow(InvalidArgumentException::class, 'policy_denied:deny:internal-*');

    // Allow list requires a license/permission match — 'MIT' license
    // matches nothing in allow (cc-*/public), permission 'public' does.
    expect($replica->ingestManifest($mc))->toBe($mc['id']);
});

it('resource cache max_resources evicts oldest replicas, never origins', function () {
    $dir = resStorage('rcmax');
    $origin = new ResourceStore($dir.'/origin.sqlite', $dir.'/origin-blobs');
    $replica = new ResourceStore($dir.'/replica.sqlite', $dir.'/replica-blobs', [
        'max_resources' => 2,
    ]);

    $manifests = [];
    foreach (['one', 'two', 'three'] as $i => $name) {
        $file = resResourceFile($dir, $name.'.bin', str_repeat($name, 100));
        $manifests[] = $origin->publish($file, [], 'pk:o');
    }

    // Ingest order = eviction order (oldest replica first).
    $replica->ingestManifest($manifests[0]);
    $replica->ingestManifest($manifests[1]);
    $replica->ingestManifest($manifests[2]); // trips the cap → evicts #0

    expect($replica->getResource($manifests[0]['id'])['status'])->toBe('removed')
        ->and($replica->getResource($manifests[1]['id'])['status'])->toBe('partial')
        ->and($replica->getResource($manifests[2]['id'])['status'])->toBe('partial');

    // An origin-published resource on the replica node is not cache —
    // it survives eviction even over cap.
    $own = resResourceFile($dir, 'own.bin', 'mine');
    $ownManifest = $replica->publish($own, [], 'pk:self');
    expect($replica->getResource($ownManifest['id'])['status'])->toBe('published');
});

it('resource cache max_bytes evicts by declared size until under budget', function () {
    $dir = resStorage('rcbytes');
    $origin = new ResourceStore($dir.'/origin.sqlite', $dir.'/origin-blobs');
    $replica = new ResourceStore($dir.'/replica.sqlite', $dir.'/replica-blobs', [
        'max_bytes' => 2500, // fits two 1000-byte resources, not three
    ]);

    $manifests = [];
    foreach (['x', 'y', 'z'] as $name) {
        $file = resResourceFile($dir, $name.'.bin', str_repeat('a', 1000));
        $manifests[] = $origin->publish($file, [], 'pk:o');
    }
    expect($manifests[0]['size'])->toBe(1000);

    foreach ($manifests as $m) {
        $replica->ingestManifest($m);
    }

    // 3000 declared bytes > 2500 cap → oldest evicted, 2000 remains.
    expect($replica->getResource($manifests[0]['id'])['status'])->toBe('removed')
        ->and($replica->getResource($manifests[1]['id'])['status'])->toBe('partial')
        ->and($replica->getResource($manifests[2]['id'])['status'])->toBe('partial');
});

it('resource cache eviction prefers partial replicas over complete', function () {
    $dir = resStorage('rcprio');
    $origin = new ResourceStore($dir.'/origin.sqlite', $dir.'/origin-blobs');
    $replica = new ResourceStore($dir.'/replica.sqlite', $dir.'/replica-blobs', [
        'max_resources' => 1,
    ]);

    // Complete replica: single-chunk file fully ingested + verified.
    $fileA = resResourceFile($dir, 'a.bin', str_repeat('a', 500));
    $ma = $origin->publish($fileA, [], 'pk:o');
    $idA = $replica->ingestManifest($ma);
    $replica->ingestChunk($idA, 0, file_get_contents($fileA));
    expect($replica->completeIfReady($idA))->toBe('complete');

    // Partial replica: manifest only, no chunks yet.
    $fileB = resResourceFile($dir, 'b.bin', str_repeat('b', 500));
    $mb = $origin->publish($fileB, [], 'pk:o');
    $replica->ingestManifest($mb); // trips cap=1

    // The complete replica is the expensive loss — partial evicts first.
    expect($replica->getResource($idA)['status'])->toBe('complete')
        ->and($replica->getResource($mb['id'])['status'])->toBe('removed');
});
