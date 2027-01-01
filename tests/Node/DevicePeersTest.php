<?php

declare(strict_types=1);

use TendrilMesh\Core\Gossip\GossipMessage;
use TendrilMesh\Core\Gossip\GossipValidator;
use TendrilMesh\Core\Identity\CanonicalJson;
use TendrilMesh\Core\Identity\PeerSigningKey;
use TendrilMesh\Node\Tests\Support\KernelFactory;

/**
 * Xylem device peers (Workstream S): peer_sig-only envelopes and
 * pull-based sponsored mailboxes, gated on NodeConfig::devicePeers.
 */

/** Auth doc shape the Xylem client posts: {v, peer_id, ts} + peer_sig over CanonicalJson. */
function deviceAuthDoc(PeerSigningKey $key, array $extra = []): array
{
    $doc = ['v' => 1, 'peer_id' => $key->keyId(), 'ts' => time()] + $extra;
    $sig = $key->sign(CanonicalJson::encode($doc));
    $doc['peer_sig'] = [
        'alg' => 'ed25519',
        'key_id' => $key->keyId(),
        'sig' => PeerSigningKey::base64UrlEncode($sig),
    ];

    return $doc;
}

/** peer_sig-only mailbox envelope — no shared HMAC `signature`. */
function deviceMailboxMessage(PeerSigningKey $key, string $to, string $id, array $body = ['text' => 'hi']): array
{
    $message = [
        'type' => GossipMessage::TYPE_MAILBOX,
        'message_id' => $id,
        'timestamp' => time(),
        'from_peer_id' => $key->keyId(),
        'hop_count' => 0,
        'ttl' => GossipMessage::MAILBOX_TTL,
        'reputation_token' => '',
        'payload' => ['to' => $to, 'body' => $body],
    ];
    $message['peer_sig'] = GossipValidator::signPeer($key, $message);

    return $message;
}

it('rejects device attach when the node has not opted in', function () {
    [$kernel] = KernelFactory::make('devoff');
    $key = PeerSigningKey::generate();

    $response = $kernel->handle(
        'POST', '/api/p2p/device/attach',
        json_encode(deviceAuthDoc($key)), 'devoff.test'
    );
    $body = json_decode($response->body, true);

    expect($response->status)->toBe(403)
        ->and($body['ok'])->toBeFalse()
        ->and($body['reason'])->toBe('device_peers_disabled');
});

it('attaches a device peer and sponsors its pull mailbox', function () {
    [$kernel, , , , , $gossip] = KernelFactory::make('devon', configOverrides: ['devicePeers' => true]);
    $key = PeerSigningKey::generate();

    $attach = $kernel->handle(
        'POST', '/api/p2p/device/attach',
        json_encode(deviceAuthDoc($key)), 'devon.test'
    );
    $attachBody = json_decode($attach->body, true);
    expect($attachBody['ok'])->toBeTrue()
        ->and($attachBody['peer_id'])->toBe($key->keyId());

    $pull = $kernel->handle(
        'POST', '/api/p2p/mailbox/inbox/pull',
        json_encode(deviceAuthDoc($key, ['consume' => true])), 'devon.test'
    );
    $pullBody = json_decode($pull->body, true);
    expect($pullBody['ok'])->toBeTrue()
        ->and($pullBody['messages'])->toBeArray()
        ->and($gossip->mailboxStats()['inbox_new'])->toBe(0);
});

it('rejects device attach with a bad signature or mismatched peer_id', function () {
    [$kernel] = KernelFactory::make('devbad', configOverrides: ['devicePeers' => true]);
    $key = PeerSigningKey::generate();
    $other = PeerSigningKey::generate();

    // Tampered signature.
    $doc = deviceAuthDoc($key);
    $doc['peer_sig']['sig'] = PeerSigningKey::base64UrlEncode(str_repeat("\x00", 64));
    $bad = $kernel->handle('POST', '/api/p2p/device/attach', json_encode($doc), 'devbad.test');
    expect(json_decode($bad->body, true)['reason'])->toBe('invalid_signature');

    // peer_id claims a different key than the signer.
    $mismatch = deviceAuthDoc($key, ['peer_id' => $other->keyId()]);
    // Re-sign honestly over the mismatched doc so only the binding rule fires.
    $signed = ['v' => 1, 'peer_id' => $other->keyId(), 'ts' => time()];
    $sig = $key->sign(CanonicalJson::encode($signed));
    $signed['peer_sig'] = [
        'alg' => 'ed25519',
        'key_id' => $key->keyId(),
        'sig' => PeerSigningKey::base64UrlEncode($sig),
    ];
    $resp = $kernel->handle('POST', '/api/p2p/device/attach', json_encode($signed), 'devbad.test');
    expect(json_decode($resp->body, true)['reason'])->toBe('peer_id_mismatch');
});

it('accepts a peer_sig-only mailbox envelope from a device peer', function () {
    [$kernel, $store, , , , $gossip] = KernelFactory::make('devmail', configOverrides: ['devicePeers' => true]);
    $key = PeerSigningKey::generate();
    $kernel->handle('POST', '/api/p2p/device/attach', json_encode(deviceAuthDoc($key)), 'devmail.test');

    // 'test-pubkey' is the node's configured publicKey — a local recipient.
    $response = $kernel->handle(
        'POST', '/api/p2p/mailbox',
        json_encode(deviceMailboxMessage($key, 'test-pubkey', 'dm-'.bin2hex(random_bytes(4)))),
        'devmail.test'
    );
    $body = json_decode($response->body, true);

    expect($body['accepted'])->toBeTrue()
        ->and($body['peer_signature'])->toBe('verified');

    $pending = $gossip->inboxPending();
    expect($pending)->toHaveCount(1)
        ->and($pending[0]['from_peer_id'])->toBe($key->keyId());
    expect($store->statsSummary()['messages_received_last_hour'])->toBe(1);
});

it('rejects peer_sig-only envelopes when device peers are disabled', function () {
    [$kernel] = KernelFactory::make('devmailoff');
    $key = PeerSigningKey::generate();

    $response = $kernel->handle(
        'POST', '/api/p2p/mailbox',
        json_encode(deviceMailboxMessage($key, 'test-pubkey', 'dm-off-1')),
        'devmailoff.test'
    );
    $body = json_decode($response->body, true);

    expect($body['accepted'])->toBeFalse()
        ->and($body['reason'])->toBe('Missing or invalid message signature.');
});

it('rejects non-mailbox traffic from device peers', function () {
    [$kernel] = KernelFactory::make('devdisc', configOverrides: ['devicePeers' => true]);
    $key = PeerSigningKey::generate();

    $message = [
        'type' => GossipMessage::TYPE_PEER_DISCOVERY,
        'message_id' => 'dd-'.bin2hex(random_bytes(4)),
        'timestamp' => time(),
        'from_peer_id' => $key->keyId(),
        'hop_count' => 0,
        'ttl' => GossipMessage::TTL,
        'reputation_token' => '',
        'payload' => ['known_peers' => [], 'known_peer_ids' => []],
    ];
    $message['peer_sig'] = GossipValidator::signPeer($key, $message);

    $response = $kernel->handle('POST', '/api/p2p/gossip', json_encode($message), 'devdisc.test');
    $body = json_decode($response->body, true);

    expect($body['accepted'])->toBeFalse()
        ->and($body['reason'])->toBe('Device peers may only originate mailbox messages');
});

it('stores mail addressed to a sponsored device and serves it on pull', function () {
    [$kernel, , , , , $gossip] = KernelFactory::make('devpull', configOverrides: ['devicePeers' => true]);
    $device = PeerSigningKey::generate();
    $sender = PeerSigningKey::generate();

    $kernel->handle('POST', '/api/p2p/device/attach', json_encode(deviceAuthDoc($device)), 'devpull.test');

    // Device-to-device mail: sender is another device peer, recipient
    // is the sponsored device id — the node is only custodian.
    $response = $kernel->handle(
        'POST', '/api/p2p/mailbox',
        json_encode(deviceMailboxMessage($sender, $device->keyId(), 'dm-pull-1', ['text' => 'for the device'])),
        'devpull.test'
    );
    expect(json_decode($response->body, true)['accepted'])->toBeTrue();

    // Unsponsored pull is refused.
    $stranger = PeerSigningKey::generate();
    $denied = $kernel->handle(
        'POST', '/api/p2p/mailbox/inbox/pull',
        json_encode(deviceAuthDoc($stranger, ['consume' => true])), 'devpull.test'
    );
    expect(json_decode($denied->body, true)['reason'])->toBe('not_sponsored');

    // Sponsored pull returns the envelope; consume marks it gone.
    $pull = $kernel->handle(
        'POST', '/api/p2p/mailbox/inbox/pull',
        json_encode(deviceAuthDoc($device, ['consume' => true])), 'devpull.test'
    );
    $pullBody = json_decode($pull->body, true);
    expect($pullBody['ok'])->toBeTrue()
        ->and($pullBody['consumed'])->toBe(1)
        ->and($pullBody['messages'])->toHaveCount(1)
        ->and($pullBody['messages'][0]['payload']['to'])->toBe($device->keyId())
        ->and($pullBody['messages'][0]['payload']['body']['text'])->toBe('for the device');

    $again = $kernel->handle(
        'POST', '/api/p2p/mailbox/inbox/pull',
        json_encode(deviceAuthDoc($device, ['consume' => true])), 'devpull.test'
    );
    expect(json_decode($again->body, true)['messages'])->toHaveCount(0);
});
