<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use TendrilMesh\Core\Gossip\GossipValidator;
use TendrilMesh\Core\Identity\CanonicalJson;
use TendrilMesh\Core\Identity\PeerSigningKey;
use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Gossip\GossipClient;
use TendrilMesh\Node\Gossip\GossipStore;
use TendrilMesh\Node\Identity\NodeIdentity;
use TendrilMesh\Node\Tests\Support\KernelFactory;
use TendrilMesh\Node\Workload\WorkloadStore;

const GRANT_HMAC = 'shared-signing-key';

function grantStorage(string $tag): string
{
    return sys_get_temp_dir().'/tendrilmesh-grant-'.$tag.'-'.getmypid();
}

function grantConfig(string $tag): NodeConfig
{
    return new NodeConfig(
        controlUrl: 'http://control.test', publicKey: 'pk-'.$tag, displayName: $tag,
        signingKey: GRANT_HMAC, address: 'http://'.$tag.'.test:3000', port: 3000,
        region: 'us', storagePath: grantStorage($tag), meshEnabled: true,
    );
}

function grantIdentity(string $tag): NodeIdentity
{
    $config = grantConfig($tag);

    return NodeIdentity::loadOrCreate($config->storagePath, $tag, 'http://'.$tag.'.test:3000');
}

/** Capture the wire message a sender puts out (single target). */
function grantWire(array $work, string $tag = 'wire'): array
{
    $config = grantConfig($tag);
    $identity = grantIdentity($tag);
    $history = [];
    $mock = new MockHandler(array_fill(0, 8, new Response(200, [], '{"accepted":true}')));
    $stack = HandlerStack::create($mock);
    $stack->push(Middleware::history($history));
    $client = new GossipClient(
        $config,
        new Client(['handler' => $stack]),
        new Logger('t', [new NullHandler]),
        new GossipStore($config->storagePath.'/gossip2.sqlite'),
        $identity
    );
    $client->sendWorkload($work, ['http://executor.test:3000']);

    return [json_decode((string) $history[0]['request']->getBody(), true), $identity];
}

it('sendWorkload embeds a signed mesh.capgrant/1 bound to the capability', function () {
    [$wire, $identity] = grantWire([
        'capability' => 'mesh.ping',
        'deadline' => time() + 600,
        'grant' => ['scope' => ['action' => 'ping'], 'expires_at' => time() + 300],
    ]);

    $offer = $wire['payload']['workload'];
    $grant = $offer['grant'];
    expect($grant)->not->toBeNull()
        ->and($grant['issuer'])->toBe($identity->peerId())
        ->and($grant['claims']['schema'])->toBe('mesh.capgrant/1')
        ->and($grant['claims']['capability'])->toBe('mesh.ping')
        ->and($grant['claims']['scope']['action'])->toBe('ping');

    // Grant signature verifies over the canonical claims.
    $sig = PeerSigningKey::base64UrlDecode($grant['sig']);
    expect($sig)->not->toBeNull()
        ->and(PeerSigningKey::verify(
            CanonicalJson::encode($grant['claims']), $sig, $identity->signingKey()->publicKey()
        ))->toBeTrue();
});

it('receiveWorkload parses grant + peer_key_id; store persists verification tri-state', function () {
    [$wire] = grantWire([
        'capability' => 'mesh.ping',
        'deadline' => time() + 600,
        'grant' => ['expires_at' => time() + 300],
    ], 'parse');

    $config = grantConfig('parse-rx');
    $store = new GossipStore($config->storagePath.'/gossip.sqlite');
    $client = new GossipClient($config, new Client, new Logger('t', [new NullHandler]), $store);

    $rx = $client->receiveWorkload($wire);
    expect($rx['accepted'])->toBeTrue()
        ->and($rx['offer']['grant']['issuer'])->not->toBeEmpty()
        ->and($rx['offer']['peer_key_id'])->toBe($rx['offer']['grant']['issuer']);

    $workloads = new WorkloadStore($config->storagePath.'/workloads.sqlite');
    expect($workloads->recordOffer($rx['offer']))->toBe('recorded');
    $workloads->setGrantVerification($rx['offer']['id'], true);
    $workloads->setGrantVerification($rx['offer']['id'], null); // stays offered → overwrites

    $offer = $workloads->getOffer($rx['offer']['id']);
    expect($offer['grant']['claims']['schema'])->toBe('mesh.capgrant/1')
        ->and($offer['grant_verified'])->toBeNull();
});

it('require-policy refuses offers with missing, invalid, or unbound grants', function () {
    [$kernel] = KernelFactory::make('wlgrant', null, [], [], null, null, [
        'workloadGrants' => ['mesh.ping' => 'require'],
        'workloadApproval' => ['mesh.ping' => 'auto'],
    ]);

    // 1. No grant at all → grant_missing, offer rejected for audit.
    [$wireNoGrant] = grantWire(['capability' => 'mesh.ping', 'deadline' => time() + 600], 'nogrant');
    $rx = json_decode($kernel->handle('POST', '/api/p2p/workload', json_encode($wireNoGrant), 'wlgrant.test')->body, true);
    expect($rx['accepted'])->toBeFalse()
        ->and($rx['reason'])->toBe('grant_missing');

    // 2. Valid grant → recorded + verified, auto policy executes.
    [$wireGrant, $identity] = grantWire([
        'capability' => 'mesh.ping',
        'deadline' => time() + 600,
        'grant' => ['scope' => ['action' => 'ping'], 'expires_at' => time() + 300],
    ], 'goodgrant');
    $rx2 = json_decode($kernel->handle('POST', '/api/p2p/workload', json_encode($wireGrant), 'wlgrant.test')->body, true);
    expect($rx2['accepted'])->toBeTrue()
        ->and($rx2['stored'])->toBe('recorded');

    // 3. Tampered grant: corrupt the signature — envelope stays valid
    // (grant sig is inside the signed payload), grant fails verify.
    [$wireBad, $idBad] = grantWire([
        'capability' => 'mesh.ping',
        'deadline' => time() + 600,
        'grant' => ['expires_at' => time() + 300],
    ], 'badgrant');
    $wireBad['payload']['workload']['grant']['sig'] = PeerSigningKey::base64UrlEncode('forged');
    // Re-sign envelope so transport accepts the tampered payload.
    $wireBad['peer_sig'] = GossipValidator::signPeer($idBad->signingKey(), $wireBad);
    $wireBad['signature'] = (new GossipValidator(GRANT_HMAC))->sign($wireBad);
    $rx3 = json_decode($kernel->handle('POST', '/api/p2p/workload', json_encode($wireBad), 'wlgrant.test')->body, true);
    expect($rx3['accepted'])->toBeFalse()
        ->and($rx3['reason'])->toBe('grant_invalid');

    // 4. Grant issued by a different key than the envelope signer →
    // issuer binding fails → grant_invalid.
    [$wireForeign, $idForeign] = grantWire([
        'capability' => 'mesh.ping',
        'deadline' => time() + 600,
        'grant' => ['expires_at' => time() + 300],
    ], 'foreigngrant');
    $foreignIdentity = grantIdentity('foreign');
    // Re-point issuer at the foreign key but keep the original sig —
    // issuer != peer_sig.key_id fails before signature even matters.
    $wireForeign['payload']['workload']['grant']['issuer'] = $foreignIdentity->peerId();
    $wireForeign['peer_sig'] = GossipValidator::signPeer($idForeign->signingKey(), $wireForeign);
    $wireForeign['signature'] = (new GossipValidator(GRANT_HMAC))->sign($wireForeign);
    $rx4 = json_decode($kernel->handle('POST', '/api/p2p/workload', json_encode($wireForeign), 'wlgrant.test')->body, true);
    expect($rx4['accepted'])->toBeFalse()
        ->and($rx4['reason'])->toBe('grant_invalid');
});

it('optional-policy records grant verification without refusing', function () {
    [$kernel] = KernelFactory::make('wlopt', null, [], [], null, null, [
        'workloadGrants' => ['*' => 'optional'],
        'workloadApproval' => ['*' => 'manual'],
    ]);

    // No grant → still accepted under optional policy.
    [$wire] = grantWire(['capability' => 'mesh.ping', 'deadline' => time() + 600], 'optwire');
    $rx = json_decode($kernel->handle('POST', '/api/p2p/workload', json_encode($wire), 'wlopt.test')->body, true);
    expect($rx['accepted'])->toBeTrue()->and($rx['stored'])->toBe('recorded');
});
