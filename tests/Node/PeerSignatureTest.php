<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use TendrilMesh\Core\Gossip\GossipMessage;
use TendrilMesh\Core\Gossip\GossipValidator;
use TendrilMesh\Core\Identity\PeerSigningKey;
use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Gossip\GossipClient;
use TendrilMesh\Node\Gossip\GossipStore;
use TendrilMesh\Node\Identity\NodeIdentity;

const PEER_SIG_HMAC_KEY = 'shared-signing-key';

function peerSigConfig(): NodeConfig
{
    return new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'sig-node',
        signingKey: PEER_SIG_HMAC_KEY,
        address: 'http://sig.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: sys_get_temp_dir().'/tendrilmesh-peersig-'.getmypid().'-'.bin2hex(random_bytes(4)),
    );
}

function peerSigStore(): GossipStore
{
    return new GossipStore(peerSigConfig()->storagePath.'/gossip.sqlite');
}

function peerSigClient(GossipStore $store): GossipClient
{
    return new GossipClient(peerSigConfig(), new Client, new Logger('test', [new NullHandler]), $store);
}

function peerSigIdentity(): NodeIdentity
{
    return NodeIdentity::loadOrCreate(peerSigConfig()->storagePath, 'sig-node', 'http://sig.test:3000');
}

/**
 * Build a dual-signed gossip message exactly as GossipClient::announce
 * does: peer_sig first, then the shared HMAC covers the whole envelope.
 */
function dualSignedMessage(NodeIdentity $identity, string $id): array
{
    $message = GossipMessage::create(
        GossipMessage::TYPE_PEER_DISCOVERY,
        'remote-peer',
        ['location' => 'http://remote.test'],
        time(),
        $id,
        ''
    );
    $message['peer_sig'] = GossipValidator::signPeer($identity->signingKey(), $message);
    $message['signature'] = (new GossipValidator(PEER_SIG_HMAC_KEY))->sign($message);

    return $message;
}

it('accepts a dual-signed message and records the peer key as evidence', function () {
    $store = peerSigStore();
    $identity = peerSigIdentity();
    $message = dualSignedMessage($identity, 'ds-'.bin2hex(random_bytes(4)));

    $result = peerSigClient($store)->receive($message);

    expect($result['accepted'])->toBeTrue()
        ->and($result['peer_signature'])->toBe('verified');

    $recorded = $store->peerKey($identity->peerId());
    expect($recorded)->not->toBeNull()
        ->and($recorded['from_peer'])->toBe('remote-peer');
});

it('rejects a tampered peer_sig and quarantines it', function () {
    $store = peerSigStore();
    $identity = peerSigIdentity();
    $message = dualSignedMessage($identity, 'bad-'.bin2hex(random_bytes(4)));
    // Tamper with payload AFTER signing — peer_sig no longer covers it.
    $message['payload']['location'] = 'http://evil.test';
    // Re-sign HMAC so only the peer_sig check can catch it.
    $message['signature'] = (new GossipValidator(PEER_SIG_HMAC_KEY))->sign($message);

    $result = peerSigClient($store)->receive($message);

    expect($result['accepted'])->toBeFalse()
        ->and($result['peer_signature'])->toBe('invalid')
        ->and($store->quarantineCount())->toBe(1);
});

it('still accepts legacy HMAC-only messages during the transition', function () {
    $store = peerSigStore();
    $message = GossipMessage::create(
        GossipMessage::TYPE_PEER_DISCOVERY,
        'legacy-peer',
        ['location' => 'http://legacy.test'],
        time(),
        'legacy-'.bin2hex(random_bytes(4)),
        ''
    );
    $message['signature'] = (new GossipValidator(PEER_SIG_HMAC_KEY))->sign($message);

    $result = peerSigClient($store)->receive($message);

    expect($result['accepted'])->toBeTrue()
        ->and($result['peer_signature'])->toBe('absent');
});

it('rejects when advertised identity key disagrees with the signing key', function () {
    $store = peerSigStore();
    $identity = peerSigIdentity();
    $other = NodeIdentity::loadOrCreate(peerSigConfig()->storagePath.'/other', 'other', 'http://other.test');

    // Identity claim must be inside the signed payload — build the
    // message with it, then dual-sign.
    $message = GossipMessage::create(
        GossipMessage::TYPE_PEER_DISCOVERY,
        'remote-peer',
        ['location' => 'http://remote.test', 'identity' => ['signing' => $other->peerId()]],
        time(),
        'mismatch-'.bin2hex(random_bytes(4)),
        ''
    );
    $message['peer_sig'] = GossipValidator::signPeer($identity->signingKey(), $message);
    $message['signature'] = (new GossipValidator(PEER_SIG_HMAC_KEY))->sign($message);

    $result = peerSigClient($store)->receive($message);

    expect($result['accepted'])->toBeFalse()
        ->and($result['reason'])->toBe('Identity key mismatch');
});

it('keeps the origin peer_sig valid across relay hop increments', function () {
    $identity = peerSigIdentity();
    $message = dualSignedMessage($identity, 'relay-'.bin2hex(random_bytes(4)));

    // Simulate a relay: hop_count++ then re-sign the shared HMAC only.
    $relayed = $message;
    $relayed['hop_count'] = 1;
    $relayed['signature'] = (new GossipValidator(PEER_SIG_HMAC_KEY))->sign($relayed);

    // Origin signature still verifies — peer_sig excludes hop_count.
    expect(GossipValidator::verifyPeer($relayed))->toBeTrue();
});

it('accepts a message signed by a rotated-out key inside its grace window', function () {
    $store = peerSigStore();
    $rotated = peerSigIdentity();
    // Simulate the sender having rotated: keep the old key object for signing.
    $oldKey = PeerSigningKey::generate();
    $graceUntil = time() + 3600;

    $message = GossipMessage::create(
        GossipMessage::TYPE_PEER_DISCOVERY,
        'rotated-peer',
        [
            'location' => 'http://rotated.test',
            'identity' => [
                'signing' => $rotated->peerId(),
                'signing_prev' => ['key_id' => $oldKey->keyId(), 'grace_until' => $graceUntil],
            ],
        ],
        time(),
        'rot-'.bin2hex(random_bytes(4)),
        ''
    );
    $message['peer_sig'] = GossipValidator::signPeer($oldKey, $message);
    $message['signature'] = (new GossipValidator(PEER_SIG_HMAC_KEY))->sign($message);

    $result = peerSigClient($store)->receive($message);
    expect($result['accepted'])->toBeTrue()
        ->and($result['peer_signature'])->toBe('verified');
});

it('rejects a rotated-out key signature after grace expiry', function () {
    $store = peerSigStore();
    $identity = peerSigIdentity();
    $oldKey = PeerSigningKey::generate();

    $message = GossipMessage::create(
        GossipMessage::TYPE_PEER_DISCOVERY,
        'expired-peer',
        [
            'location' => 'http://expired.test',
            'identity' => [
                'signing' => $identity->peerId(),
                'signing_prev' => ['key_id' => $oldKey->keyId(), 'grace_until' => time() - 10],
            ],
        ],
        time(),
        'exp-'.bin2hex(random_bytes(4)),
        ''
    );
    $message['peer_sig'] = GossipValidator::signPeer($oldKey, $message);
    $message['signature'] = (new GossipValidator(PEER_SIG_HMAC_KEY))->sign($message);

    $result = peerSigClient($store)->receive($message);
    expect($result['accepted'])->toBeFalse()
        ->and($result['reason'])->toBe('Previous signing key grace expired');
});

it('dual-signed announce carries peer_sig end to end', function () {
    // One config for store + client + query — helpers each mint a fresh
    // random storagePath, so this test wires its own.
    $config = peerSigConfig();
    $store = new GossipStore($config->storagePath.'/gossip.sqlite');
    $identity = NodeIdentity::loadOrCreate($config->storagePath, 'sig-node', $config->address);
    $client = new GossipClient($config, new Client, new Logger('test', [new NullHandler]), $store, $identity);

    // Unreachable peer — the queued payload must still carry peer_sig.
    $client->announce(['http://unreachable.test:1'], [], '');

    $rows = (new PDO('sqlite:'.$config->storagePath.'/gossip.sqlite'))
        ->query('SELECT payload FROM gossip_outbound LIMIT 1')->fetchAll(PDO::FETCH_COLUMN);
    $payload = json_decode($rows[0], true);

    expect($payload['peer_sig']['key_id'] ?? null)->toBe($identity->peerId())
        ->and($payload['payload']['identity']['peer_id'] ?? null)->toBe($identity->peerId());
});

it('rejects unsigned-peer envelopes when requirePeerSig is enabled', function () {
    $store = peerSigStore();
    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'sig-node',
        signingKey: PEER_SIG_HMAC_KEY,
        address: 'http://sig.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: peerSigConfig()->storagePath,
        requirePeerSig: true,
    );
    $client = new GossipClient($config, new Client, new Logger('test', [new NullHandler]), $store);

    // Legacy HMAC-only message — valid HMAC, no peer_sig.
    $legacy = GossipMessage::create(
        GossipMessage::TYPE_PEER_DISCOVERY,
        'legacy-peer',
        ['location' => 'http://legacy.test'],
        time(),
        'rps-'.bin2hex(random_bytes(4)),
        ''
    );
    $legacy['signature'] = (new GossipValidator(PEER_SIG_HMAC_KEY))->sign($legacy);

    $result = $client->receive($legacy);

    expect($result['accepted'])->toBeFalse()
        ->and($result['reason'])->toBe('Missing peer signature')
        ->and($result['peer_signature'])->toBe('absent')
        // Not quarantined — unsigned transition traffic is expected noise.
        ->and($store->quarantineCount())->toBe(0);
});

it('accepts dual-signed envelopes when requirePeerSig is enabled', function () {
    $store = peerSigStore();
    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'sig-node',
        signingKey: PEER_SIG_HMAC_KEY,
        address: 'http://sig.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: peerSigConfig()->storagePath,
        requirePeerSig: true,
    );
    $client = new GossipClient($config, new Client, new Logger('test', [new NullHandler]), $store);
    $identity = peerSigIdentity();

    $message = dualSignedMessage($identity, 'rps-ok-'.bin2hex(random_bytes(4)));

    $result = $client->receive($message);

    expect($result['accepted'])->toBeTrue()
        ->and($result['peer_signature'])->toBe('verified');
});
