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
