<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use TendrilMesh\Core\Identity\PeerAttestation;
use TendrilMesh\Core\Identity\PeerSigningKey;
use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Identity\NodeIdentity;
use TendrilMesh\Node\Identity\PeerIdentityRegistry;
use TendrilMesh\Node\Reporting\ControlClient;
use TendrilMesh\Node\Tests\Support\KernelFactory;

function identityStorage(): string
{
    return sys_get_temp_dir().'/tendrilmesh-identity-'.getmypid().'-'.bin2hex(random_bytes(4));
}

it('provisions an identity once and reloads the same keys', function () {
    $storage = identityStorage();

    $first = NodeIdentity::loadOrCreate($storage, 'node-a', 'http://a.test');
    $second = NodeIdentity::loadOrCreate($storage, 'node-a', 'http://a.test');

    expect($first->peerId())->toBe($second->peerId())
        ->and($first->peerId())->toStartWith('pk:ed25519:')
        ->and($first->boxKey()->keyId())->toStartWith('x25519:');
});

it('stores secret key material with 0600 permissions outside web root', function () {
    $storage = identityStorage();
    NodeIdentity::loadOrCreate($storage, 'node-a', 'http://a.test');

    $file = $storage.'/identity/peer-identity.json';
    expect(is_file($file))->toBeTrue()
        ->and(fileperms($file) & 0777)->toBe(0600)
        ->and(decoct(fileperms($file) & 0777));
});

it('regenerates when the key file is corrupt', function () {
    $storage = identityStorage();
    mkdir($storage.'/identity', 0700, true);
    file_put_contents($storage.'/identity/peer-identity.json', '{"v":1,"signing_secret":"garbage"}');

    $identity = NodeIdentity::loadOrCreate($storage, 'node-a', 'http://a.test');
    $reloaded = NodeIdentity::loadOrCreate($storage, 'node-a', 'http://a.test');

    // Corrupt file was replaced by a working identity that persists.
    expect($identity->peerId())->toStartWith('pk:ed25519:')
        ->and($reloaded->peerId())->toBe($identity->peerId());
});

it('public document exposes key ids and claims but no secret material', function () {
    $identity = NodeIdentity::loadOrCreate(identityStorage(), 'node-a', 'http://a.test');
    $doc = $identity->publicDocument();

    expect($doc['peer_id'])->toBe($identity->peerId())
        ->and($doc['signing'])->toBe($identity->peerId())
        ->and($doc['encryption'])->toStartWith('x25519:')
        ->and($doc['node_id'])->toBe('node-a')
        ->and($doc['endpoint'])->toBe('http://a.test')
        ->and(json_encode($doc))->not->toContain('secret');
});

it('self-issued attestation verifies and binds peer to node and endpoint', function () {
    $identity = NodeIdentity::loadOrCreate(identityStorage(), 'node-a', 'http://a.test');
    $attestation = $identity->attestation(['tm.gossip/1', 'tm.mailbox/1']);

    $result = PeerAttestation::verify($attestation);

    expect($result['valid'])->toBeTrue()
        ->and($result['claims']['peer_id'])->toBe($identity->peerId())
        ->and($result['claims']['node_id'])->toBe('node-a')
        ->and($result['claims']['caps'])->toBe(['tm.gossip/1', 'tm.mailbox/1']);
});

it('signs verifiably with the peer key and rejects tampering', function () {
    $identity = NodeIdentity::loadOrCreate(identityStorage(), 'node-a', 'http://a.test');
    $bytes = 'mesh-envelope-bytes';
    $signature = PeerSigningKey::base64UrlDecode($identity->sign($bytes));

    $publicKey = PeerSigningKey::publicKeyFromKeyId($identity->peerId());
    expect(PeerSigningKey::verify($bytes, $signature, $publicKey))->toBeTrue()
        ->and(PeerSigningKey::verify($bytes.'tampered', $signature, $publicKey))->toBeFalse();
});

it('rotates to a new peer id and accepts the old key inside its grace window', function () {
    $storage = identityStorage();
    $before = NodeIdentity::loadOrCreate($storage, 'node-a', 'http://a.test');
    $oldPeerId = $before->peerId();

    $rotated = $before->rotate(graceSeconds: 3600);

    expect($rotated->peerId())->not->toBe($oldPeerId)
        ->and($rotated->acceptedSigningKeyIds())->toContain($oldPeerId)
        ->and($rotated->previousKeyId())->toBe($oldPeerId);

    // Persists across reload — v2 file round-trips rotation state.
    $reloaded = NodeIdentity::loadOrCreate($storage, 'node-a', 'http://a.test');
    expect($reloaded->peerId())->toBe($rotated->peerId())
        ->and($reloaded->previousKeyId())->toBe($oldPeerId);
});

it('zero-grace rotation revokes the old key immediately', function () {
    $storage = identityStorage();
    $before = NodeIdentity::loadOrCreate($storage, 'node-a', 'http://a.test');
    $oldPeerId = $before->peerId();

    $rotated = $before->rotate(graceSeconds: 0);

    expect($rotated->previousKeyId())->toBeNull()
        ->and($rotated->acceptedSigningKeyIds())->toBe([$rotated->peerId()])
        ->and($rotated->acceptedSigningKeyIds())->not->toContain($oldPeerId);
});

it('advertises the previous key in the public document and attestation', function () {
    $storage = identityStorage();
    $before = NodeIdentity::loadOrCreate($storage, 'node-a', 'http://a.test');
    $rotated = $before->rotate(graceSeconds: 3600);

    $doc = $rotated->publicDocument();
    expect($doc['signing_prev']['key_id'] ?? null)->toBe($before->peerId())
        ->and($doc['signing_prev']['grace_until'] ?? 0)->toBeGreaterThan(time());

    $attestation = $rotated->attestation();
    $result = PeerAttestation::verify($attestation);
    expect($result['valid'])->toBeTrue()
        ->and($result['claims']['prev_signing']['key_id'] ?? null)->toBe($before->peerId());
});

it('serves the identity document and attestation at /api/p2p/identity', function () {
    [$kernel, , , , $identity] = KernelFactory::make('p2pident');

    $response = $kernel->handle('GET', '/api/p2p/identity', '', 'p2pident.test');
    $body = json_decode($response->body, true);

    expect($response->status)->toBe(200)
        ->and($body['identity']['peer_id'])->toBe($identity->peerId())
        ->and($body['attestation']['peer_id'])->toBe($identity->peerId());
});

it('rotate endpoint requires admin authentication', function () {
    [$kernel] = KernelFactory::make('rotunauth');

    $response = $kernel->handle('POST', '/api/p2p/identity/rotate', '{}', 'rotunauth.test');

    expect($response->status)->toBe(401);
});

it('admin rotate endpoint swaps the live identity and advertises the grace key', function () {
    [$kernel, , , , $identity] = KernelFactory::make('rotadmin');
    $oldPeerId = $identity->peerId();

    // First registered user is the site admin.
    $register = $kernel->handle('POST', '/api/auth/register',
        json_encode(['name' => 'Root', 'email' => 'root@rotadmin.test', 'password' => 'password123']),
        'rotadmin.test');
    $adminToken = 'Bearer '.json_decode($register->body, true)['token'];

    $response = $kernel->handle('POST', '/api/p2p/identity/rotate',
        json_encode(['grace_seconds' => 3600]), 'rotadmin.test', [], null, $adminToken);
    $body = json_decode($response->body, true);

    expect($response->status)->toBe(200)
        ->and($body['rotated'])->toBeTrue()
        ->and($body['peer_id'])->not->toBe($oldPeerId);

    // The public document now advertises the new key + previous-key grace.
    $doc = $kernel->handle('GET', '/api/p2p/identity', '', 'rotadmin.test');
    $identityBody = json_decode($doc->body, true);
    expect($identityBody['identity']['peer_id'])->toBe($body['peer_id'])
        ->and($identityBody['identity']['signing_prev']['key_id'] ?? null)->toBe($oldPeerId);
});

it('zero-grace rotate via endpoint revokes the previous key immediately', function () {
    [$kernel, , , , $identity] = KernelFactory::make('rotzero');
    $oldPeerId = $identity->peerId();

    $register = $kernel->handle('POST', '/api/auth/register',
        json_encode(['name' => 'Root', 'email' => 'root@rotzero.test', 'password' => 'password123']),
        'rotzero.test');
    $adminToken = 'Bearer '.json_decode($register->body, true)['token'];

    $response = $kernel->handle('POST', '/api/p2p/identity/rotate',
        json_encode(['grace_seconds' => 0]), 'rotzero.test', [], null, $adminToken);
    $body = json_decode($response->body, true);

    expect($response->status)->toBe(200)
        ->and($body['peer_id'])->not->toBe($oldPeerId);

    $doc = json_decode($kernel->handle('GET', '/api/p2p/identity', '', 'rotzero.test')->body, true);
    expect($doc['identity']['signing_prev'] ?? null)->toBeNull();
});

it('control hello advertises the mesh peer_id', function () {
    $storage = identityStorage();
    $identity = NodeIdentity::loadOrCreate($storage, 'node-hello', 'http://hello.test');
    $registry = new PeerIdentityRegistry($identity);

    $history = [];
    $mock = new MockHandler([
        new Response(200, [], json_encode(['peers' => [], 'node' => ['id' => 'n1']])),
    ]);
    $stack = HandlerStack::create($mock);
    $stack->push(Middleware::history($history));
    $http = new Client(['handler' => $stack]);

    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'ctrl-pubkey',
        displayName: 'hello-node',
        signingKey: 'shared-signing-key',
        address: 'http://hello.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: $storage,
        defaultSite: 'hello.test',
    );
    $control = new ControlClient($config, $http, new Logger('test', [new NullHandler]), $registry);

    $result = $control->hello('reputation-token');

    expect($result['ok'])->toBeTrue();
    $sent = json_decode((string) $history[0]['request']->getBody(), true);
    expect($sent['peer_id'])->toBe($identity->peerId());
});
