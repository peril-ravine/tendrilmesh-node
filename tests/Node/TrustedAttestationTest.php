<?php

declare(strict_types=1);

use TendrilMesh\Core\Gossip\GossipMessage;
use TendrilMesh\Core\Gossip\GossipValidator;
use TendrilMesh\Core\Identity\PeerAttestation;
use TendrilMesh\Core\Identity\PeerSigningKey;
use TendrilMesh\Node\Tests\Support\KernelFactory;

/**
 * W.1.1/W.1.2: trusted-issuer attestations — third-party PeerAttestation
 * documents verified self-contained on the wire, recorded only when the
 * issuer is configured trusted; recovery_of claims record key succession.
 */
function attIssuer(): PeerSigningKey
{
    return PeerSigningKey::generate();
}

function attDoc(PeerSigningKey $issuer, string $peerId, ?string $recoveryOf = null): array
{
    $claims = [
        'peer_id' => $peerId,
        'node_id' => 'node-'.$peerId,
        'endpoint' => 'http://peer.test:3000',
        'caps' => ['tm.gossip/1'],
        'issuer' => ['kind' => 'attester', 'key_id' => $issuer->keyId()],
    ];
    if ($recoveryOf !== null) {
        $claims['extra'] = ['recovery_of' => $recoveryOf];
    }

    return PeerAttestation::issue($issuer, $claims);
}

function gossipWire(array $payload, string $from = 'wire-peer'): array
{
    $message = GossipMessage::create(
        GossipMessage::TYPE_PEER_DISCOVERY, $from, $payload, time(),
        GossipMessage::generateId(GossipMessage::TYPE_PEER_DISCOVERY, $from, time(), bin2hex(random_bytes(8))),
        ''
    );
    $message['ttl'] = 3600;
    $message['signature'] = (new GossipValidator('shared-signing-key'))->sign($message);

    return $message;
}

it('records a trusted-issuer attestation and its recovery succession', function () {
    $issuer = attIssuer();
    [$kernel, , , , $identity, $gossip] = KernelFactory::make('atttrust', null, [], [], null, null, [
        'trustedAttesters' => [$issuer->keyId()],
    ]);
    $newPeerId = $identity->peerId();
    $oldPeerId = 'pk:ed25519:'.PeerSigningKey::base64UrlEncode(random_bytes(32));
    $att = attDoc($issuer, $newPeerId, $oldPeerId);

    $wire = gossipWire([
        'location' => 'http://atttrust.test:3000',
        'known_peers' => [],
        'reputation_score' => 10.0,
        'trusted_peers' => [],
        'issuer_attestation' => $att,
    ]);
    $rx = json_decode($kernel->handle('POST', '/api/p2p/gossip', json_encode($wire), 'atttrust.test')->body, true);
    expect($rx['accepted'])->toBeTrue();

    $atts = $gossip->attestations();
    expect($atts)->toHaveCount(1)
        ->and($atts[0]['peer_id'])->toBe($newPeerId)
        ->and($atts[0]['issuer_key_id'])->toBe($issuer->keyId())
        ->and($atts[0]['issuer_kind'])->toBe('attester');

    // Recovery succession: old → new recorded; successor resolves.
    expect($gossip->successorFor($oldPeerId))->toBe($newPeerId)
        ->and($gossip->hasRecovery($oldPeerId, $newPeerId))->toBeTrue()
        ->and($gossip->recoveries())->toHaveCount(1);
});

it('ignores attestations from issuers not in trusted_attesters', function () {
    $issuer = attIssuer();
    [$kernel, , , , $identity, $gossip] = KernelFactory::make('attuntrusted', null, [], [], null, null, [
        'trustedAttesters' => [],
    ]);

    $wire = gossipWire([
        'location' => 'http://attuntrusted.test:3000',
        'known_peers' => [],
        'reputation_score' => 10.0,
        'trusted_peers' => [],
        'issuer_attestation' => attDoc($issuer, $identity->peerId()),
    ]);
    $kernel->handle('POST', '/api/p2p/gossip', json_encode($wire), 'attuntrusted.test');

    expect($gossip->attestations())->toBeEmpty()
        ->and($gossip->recoveries())->toBeEmpty();
});

it('rejects forged attestations — signature must verify', function () {
    $issuer = attIssuer();
    [$kernel, , , , $identity, $gossip] = KernelFactory::make('attforge', null, [], [], null, null, [
        'trustedAttesters' => [$issuer->keyId()],
    ]);

    $att = attDoc($issuer, $identity->peerId());
    $att['endpoint'] = 'http://evil.test:9999'; // tamper after signing

    $wire = gossipWire([
        'location' => 'http://attforge.test:3000',
        'known_peers' => [],
        'issuer_attestation' => $att,
    ]);
    $kernel->handle('POST', '/api/p2p/gossip', json_encode($wire), 'attforge.test');

    expect($gossip->attestations())->toBeEmpty();
});

it('mail addressed to a recovered predecessor reaches the successor', function () {
    $issuer = attIssuer();
    [$kernel, , , , $identity, $gossip] = KernelFactory::make('attsucc', null, [], [], null, null, [
        'trustedAttesters' => [$issuer->keyId()],
    ]);
    $newPeerId = $identity->peerId();
    $oldPeerId = 'pk:ed25519:'.PeerSigningKey::base64UrlEncode(random_bytes(32));

    // Deliver the succession attestation over the wire.
    $wire = gossipWire([
        'location' => 'http://attsucc.test:3000',
        'known_peers' => [],
        'issuer_attestation' => attDoc($issuer, $newPeerId, $oldPeerId),
    ]);
    $kernel->handle('POST', '/api/p2p/gossip', json_encode($wire), 'attsucc.test');

    // Mail to the RETIRED id is accepted — acceptsRecipient honors the
    // recorded recovery (old → this node's current peer_id).
    $message = mailboxMessage($oldPeerId, 'mb-recover-1');
    $rx = $gossip->receiveMailbox($message);
    expect($rx['accepted'])->toBeTrue()
        ->and($rx['reason'])->toBeNull();
    expect($gossip->inboxPending())->toHaveCount(1);
});

it('attestations admin route enforces auth and lists evidence', function () {
    $issuer = attIssuer();
    [$kernel, , , , $identity] = KernelFactory::make('attadmin', null, [], [], null, null, [
        'trustedAttesters' => [$issuer->keyId()],
    ]);

    expect($kernel->handle('GET', '/api/p2p/identity/attestations', '', 'attadmin.test')->status)->toBe(401);

    $register = $kernel->handle('POST', '/api/auth/register',
        json_encode(['name' => 'Root', 'email' => 'root@attadmin.test', 'password' => 'password123']),
        'attadmin.test');
    $token = 'Bearer '.json_decode($register->body, true)['token'];

    $res = $kernel->handle('GET', '/api/p2p/identity/attestations', '', 'attadmin.test', [], null, $token);
    expect($res->status)->toBe(200);
    $body = json_decode($res->body, true);
    expect($body['trusted_attesters'])->toBe([$issuer->keyId()])
        ->and($body['attestations'])->toBeArray()
        ->and($body['recoveries'])->toBeArray();
});

it('recordAttestation never regresses to an older iat', function () {
    $store = govStore('attstore');
    $now = time();
    $base = [
        'peer_id' => 'pk:ed25519:subj', 'node_id' => 'n', 'endpoint' => 'http://x.test',
        'caps' => [], 'iat' => $now, 'exp' => $now + 3600,
        'issuer' => ['kind' => 'attester', 'key_id' => 'pk:ed25519:iss'],
    ];
    $store->recordAttestation($base);
    $store->recordAttestation($base + ['iat' => $now - 100, 'endpoint' => 'http://old.test']);
    $atts = $store->attestations();
    expect($atts)->toHaveCount(1)
        ->and($atts[0]['claims']['endpoint'])->toBe('http://x.test');
});
