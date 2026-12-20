<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use TendrilMesh\Core\Identity\CanonicalJson;
use TendrilMesh\Core\Identity\PeerSigningKey;
use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Gossip\GossipClient;
use TendrilMesh\Node\Gossip\GossipStore;
use TendrilMesh\Node\Http\Kernel;
use TendrilMesh\Node\Identity\NodeIdentity;
use TendrilMesh\Node\Tests\Support\KernelFactory;

function permStorage(string $tag): string
{
    return sys_get_temp_dir().'/tendrilmesh-perm-'.$tag.'-'.getmypid().'-'.bin2hex(random_bytes(4));
}

function permConfig(string $tag, string $storage): NodeConfig
{
    return new NodeConfig(
        controlUrl: 'http://control.test', publicKey: 'pk-'.$tag, displayName: $tag,
        signingKey: 'shared-signing-key', address: 'http://'.$tag.'.test:3000', port: 3000,
        region: 'us', storagePath: $storage, meshEnabled: true,
    );
}

/**
 * Publisher kernel + requester gossip client wired through the
 * kernel's real /api/p2p/resource handler — same e2e pattern as
 * ResourceTransferTest.
 *
 * @return array{0: Kernel, 1: GossipClient, 2: string, 3: NodeIdentity, 4: NodeIdentity}
 */
function permPair(string $tag, string $permission = 'private'): array
{
    [$kernelB, , , , $identityB, $gossipB, $resourcesB] = KernelFactory::make($tag.'pub');
    $dirB = permStorage($tag.'-file');
    @mkdir($dirB, 0755, true);
    $fileB = $dirB.'/secret.txt';
    file_put_contents($fileB, 'top secret mesh content');
    // Origin must be the publisher's real peer key id — grants are
    // verified against manifest.origin.peer_id.
    $manifest = $resourcesB->publish($fileB, [
        'name' => 'secret.txt', 'permission' => $permission,
    ], $identityB->peerId());

    $storageA = permStorage($tag.'-req');
    $identityA = NodeIdentity::loadOrCreate($storageA, $tag.'req', 'http://'.$tag.'req.test:3000');
    $responder = function ($request) use ($kernelB) {
        $resp = $kernelB->handle('POST', '/api/p2p/resource', (string) $request->getBody(), 'perm.test');

        return Create::promiseFor(
            new GuzzleResponse($resp->status, ['Content-Type' => 'application/json'], $resp->body)
        );
    };
    $clientA = new GossipClient(
        permConfig($tag.'req', $storageA), new Client(['handler' => HandlerStack::create($responder)]),
        new Logger('t', [new NullHandler]), new GossipStore($storageA.'/gossip.sqlite'), $identityA
    );

    return [$kernelB, $clientA, $manifest['id'], $identityB, $identityA];
}

it('denies non-public resources without a grant and serves public ones', function () {
    [, $clientA, $privateId] = permPair('deny', 'private');

    $manifestProbe = $clientA->requestResourceManifest('http://perm.test:3000', $privateId);
    expect($manifestProbe['ok'])->toBeFalse()
        ->and($manifestProbe['error'])->toBe('rejected:permission_denied');

    $chunkProbe = $clientA->requestResourceChunk('http://perm.test:3000', $privateId, 0);
    expect($chunkProbe['ok'])->toBeFalse()
        ->and($chunkProbe['error'])->toBe('rejected:permission_denied');

    // Public resources are unaffected.
    [, $clientC, $publicId] = permPair('open', 'public');
    $open = $clientC->requestResourceManifest('http://perm.test:3000', $publicId);
    expect($open['ok'])->toBeTrue()->and($open['manifest']['id'])->toBe($publicId);
});

it('serves a private resource to a valid origin-issued grant', function () {
    [$kernelB, $clientA, $id, $identityB] = permPair('grant');
    $register = $kernelB->handle('POST', '/api/auth/register',
        json_encode(['name' => 'Root', 'email' => 'root@perm.test', 'password' => 'password123']),
        'perm.test');
    $token = 'Bearer '.json_decode($register->body, true)['token'];

    $issued = json_decode($kernelB->handle('POST', '/api/p2p/resources/grant',
        json_encode(['resource_id' => $id]), 'perm.test', [], null, $token)->body, true);
    $grant = $issued['grant'] ?? null;
    expect($grant)->not->toBeNull()
        ->and($grant['issuer'])->toBe($identityB->peerId())
        ->and($grant['claims']['capability'])->toBe('resource.read')
        ->and($grant['claims']['scope']['resource_id'])->toBe($id);

    $probe = $clientA->requestResourceManifest('http://perm.test:3000', $id, $grant);
    expect($probe['ok'])->toBeTrue()->and($probe['manifest']['id'])->toBe($id);

    $chunk = $clientA->requestResourceChunk('http://perm.test:3000', $id, 0, $grant);
    expect($chunk['ok'])->toBeTrue()
        ->and(base64_decode($chunk['chunk']['data'], true))->toBe('top secret mesh content');
});

it('rejects grants with wrong scope, issuer, expiry, or bad signature', function () {
    [$kernelB, $clientA, $id, $identityB] = permPair('badgrant');
    $register = $kernelB->handle('POST', '/api/auth/register',
        json_encode(['name' => 'Root', 'email' => 'root@bad.test', 'password' => 'password123']),
        'perm.test');
    $token = 'Bearer '.json_decode($register->body, true)['token'];

    $issue = function (array $overrides = []) use ($kernelB, $id, $token) {
        $body = json_decode($kernelB->handle('POST', '/api/p2p/resources/grant',
            json_encode(['resource_id' => $id] + $overrides), 'perm.test', [], null, $token)->body, true);

        return $body['grant'] ?? null;
    };

    // Baseline: a good grant works.
    $good = $issue();
    expect($clientA->requestResourceManifest('http://perm.test:3000', $id, $good)['ok'])->toBeTrue();

    // Wrong resource scope.
    $wrongScope = $good;
    $wrongScope['claims']['scope']['resource_id'] = str_repeat('0', 64);
    $wrongScope['sig'] = PeerSigningKey::base64UrlEncode(
        $identityB->signingKey()->sign(CanonicalJson::encode($wrongScope['claims']))
    );
    expect($clientA->requestResourceManifest('http://perm.test:3000', $id, $wrongScope)['ok'])->toBeFalse();

    // Expired.
    $expired = $good;
    $expired['claims']['expires_at'] = time() - 10;
    $expired['sig'] = PeerSigningKey::base64UrlEncode(
        $identityB->signingKey()->sign(CanonicalJson::encode($expired['claims']))
    );
    expect($clientA->requestResourceManifest('http://perm.test:3000', $id, $expired)['ok'])->toBeFalse();

    // Forged signature (claims untouched, sig garbage).
    $forged = $good;
    $forged['sig'] = PeerSigningKey::base64UrlEncode(str_repeat("\x01", 64));
    expect($clientA->requestResourceManifest('http://perm.test:3000', $id, $forged)['ok'])->toBeFalse();

    // Issuer not the origin — sign identical claims with a foreign key.
    $foreign = NodeIdentity::loadOrCreate(permStorage('foreign-id'), 'foreign', 'http://foreign.test:3000');
    $foreignClaims = $good['claims'];
    $foreignGrant = [
        'claims' => $foreignClaims,
        'issuer' => $foreign->peerId(),
        'sig' => PeerSigningKey::base64UrlEncode(
            $foreign->signingKey()->sign(CanonicalJson::encode($foreignClaims))
        ),
    ];
    expect($clientA->requestResourceManifest('http://perm.test:3000', $id, $foreignGrant)['ok'])->toBeFalse();
});

it('enforces peer-bound grants against the requester signing key', function () {
    [$kernelB, $clientA, $id, , $identityA] = permPair('peerbind');
    $register = $kernelB->handle('POST', '/api/auth/register',
        json_encode(['name' => 'Root', 'email' => 'root@pb.test', 'password' => 'password123']),
        'perm.test');
    $token = 'Bearer '.json_decode($register->body, true)['token'];

    // Grant bound to a peer that isn't the requester → denied.
    $other = NodeIdentity::loadOrCreate(permStorage('other-id'), 'other', 'http://other.test:3000');
    $bound = json_decode($kernelB->handle('POST', '/api/p2p/resources/grant',
        json_encode(['resource_id' => $id, 'peer' => $other->peerId()]), 'perm.test', [], null, $token)->body, true);
    expect($clientA->requestResourceManifest('http://perm.test:3000', $id, $bound['grant'] ?? null)['ok'])->toBeFalse();

    // Grant bound to THIS requester's signing key → served.
    $mine = json_decode($kernelB->handle('POST', '/api/p2p/resources/grant',
        json_encode(['resource_id' => $id, 'peer' => $identityA->peerId()]), 'perm.test', [], null, $token)->body, true);
    expect($clientA->requestResourceManifest('http://perm.test:3000', $id, $mine['grant'] ?? null)['ok'])->toBeTrue();
});

it('admin grant route enforces auth and origin-only issuance', function () {
    [$kernelB, , $id, $identityB] = permPair('route');

    // Unauthenticated → 401.
    expect($kernelB->handle('POST', '/api/p2p/resources/grant',
        json_encode(['resource_id' => $id]), 'perm.test')->status)->toBe(401);

    $register = $kernelB->handle('POST', '/api/auth/register',
        json_encode(['name' => 'Root', 'email' => 'root@rt.test', 'password' => 'password123']),
        'perm.test');
    $token = 'Bearer '.json_decode($register->body, true)['token'];

    // Missing resource_id → 422; unknown → 404.
    expect($kernelB->handle('POST', '/api/p2p/resources/grant', '{}', 'perm.test', [], null, $token)->status)->toBe(422);
    expect($kernelB->handle('POST', '/api/p2p/resources/grant',
        json_encode(['resource_id' => str_repeat('a', 64)]), 'perm.test', [], null, $token)->status)->toBe(404);

    // Origin issues fine.
    $ok = $kernelB->handle('POST', '/api/p2p/resources/grant',
        json_encode(['resource_id' => $id]), 'perm.test', [], null, $token);
    expect($ok->status)->toBe(200)
        ->and(json_decode($ok->body, true)['grant']['issuer'])->toBe($identityB->peerId());
});
