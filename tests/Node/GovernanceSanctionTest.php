<?php

declare(strict_types=1);

use TendrilMesh\Core\Gossip\GossipMessage;
use TendrilMesh\Core\Gossip\GossipValidator;
use TendrilMesh\Node\Identity\NodeIdentity;
use TendrilMesh\Node\Tests\Support\KernelFactory;

/**
 * Build a sanction_peer governance claim envelope — same carrier and
 * signing posture as govClaimMessage (revoke_key).
 */
function govSanctionClaim(NodeIdentity $signer, string $peer, string $reason = ''): array
{
    $message = GossipMessage::create(
        GossipMessage::TYPE_CONFIG_UPDATE,
        'gov-issuer',
        ['governance' => [
            'schema' => 'mesh.governance/1',
            'action' => 'sanction_peer',
            'peer' => $peer,
            'reason' => $reason,
            'issuer' => $signer->peerId(),
        ]],
        time(),
        GossipMessage::generateId(GossipMessage::TYPE_CONFIG_UPDATE, 'gov-issuer', time(), bin2hex(random_bytes(8))),
        ''
    );
    $message['ttl'] = 2592000;
    $message['peer_sig'] = GossipValidator::signPeer($signer->signingKey(), $message);
    $message['signature'] = (new GossipValidator(GOV_HMAC_KEY))->sign($message);

    return $message;
}

/** Dual-signed gossip message with a caller-chosen from_peer_id label. */
function govLabeledGossip(NodeIdentity $identity, string $id, string $fromPeerId): array
{
    $message = GossipMessage::create(
        GossipMessage::TYPE_PEER_DISCOVERY,
        $fromPeerId,
        ['location' => 'http://remote.test'],
        time(),
        $id,
        ''
    );
    $message['peer_sig'] = GossipValidator::signPeer($identity->signingKey(), $message);
    $message['signature'] = (new GossipValidator(GOV_HMAC_KEY))->sign($message);

    return $message;
}

it('sanction store records, queries, lifts, and binds labels to keys', function () {
    $store = govStore('sancstore');
    $store->recordPeerKey('pk:ed25519:key1', 'pub-1', 'bad-label', 'box-1');
    $store->recordPeerKey('pk:ed25519:key2', 'pub-2', 'good-label', 'box-2');

    expect($store->isPeerSanctioned('bad-label'))->toBeFalse()
        ->and($store->isKeyLabelSanctioned('pk:ed25519:key1'))->toBeFalse()
        ->and($store->boxKeyForPeer('bad-label'))->toBe('box-1');

    $store->sanctionPeer('bad-label', 'abuse', 'operator');

    expect($store->isPeerSanctioned('bad-label'))->toBeTrue()
        ->and($store->isKeyLabelSanctioned('pk:ed25519:key1'))->toBeTrue()   // key bound to label
        ->and($store->isKeyLabelSanctioned('pk:ed25519:key2'))->toBeFalse()  // other labels unaffected
        ->and($store->peerKey('pk:ed25519:key1'))->toBeNull()               // dead evidence
        ->and($store->boxKeyForPeer('bad-label'))->toBeNull();              // no sealed mail to it

    $rows = $store->sanctions();
    expect($rows)->toHaveCount(1)
        ->and($rows[0]['source'])->toBe('operator')
        ->and($rows[0]['reason'])->toBe('abuse');

    // Source precedence mirrors revocations.
    $store->sanctionPeer('other', null, 'authority', 'pk:auth');
    $store->sanctionPeer('other', null, 'operator');
    expect(collect($store->sanctions())->firstWhere('peer', 'other')['source'])->toBe('operator');

    expect($store->unsanctionPeer('bad-label'))->toBeTrue()
        ->and($store->isPeerSanctioned('bad-label'))->toBeFalse()
        ->and($store->isKeyLabelSanctioned('pk:ed25519:key1'))->toBeFalse()
        ->and($store->unsanctionPeer('bad-label'))->toBeFalse();
});

it('rejects envelopes claiming a sanctioned peer label', function () {
    $tag = 'sanclabel';
    $store = govStore($tag);
    $bad = govIdentity('badpeer');
    $client = govClient($tag, $store);

    // Sanction the control-plane label this peer uses.
    $client->sanctionPeerLocal('badpeer', 'test');

    $msg = govLabeledGossip($bad, 'sanc-'.bin2hex(random_bytes(4)), 'badpeer');
    $result = $client->receive($msg);

    expect($result['accepted'])->toBeFalse()
        ->and($result['reason'])->toBe('Sanctioned peer')
        ->and($result['peer_signature'])->toBe('sanctioned');
});

it('blocks a key recorded under a sanctioned label even when it relabels', function () {
    $tag = 'sancevade';
    $store = govStore($tag);
    $bad = govIdentity('evader');
    $client = govClient($tag, $store);

    // First contact: key seen under label 'known-bad'.
    $first = govLabeledGossip($bad, 'evade-1-'.bin2hex(random_bytes(4)), 'known-bad');
    expect($client->receive($first)['accepted'])->toBeTrue();

    // Sanction the label, then the same key claims a fresh label.
    $client->sanctionPeerLocal('known-bad', 'repeat offender');
    $second = govLabeledGossip($bad, 'evade-2-'.bin2hex(random_bytes(4)), 'fresh-label');
    $result = $client->receive($second);

    expect($result['accepted'])->toBeFalse()
        ->and($result['reason'])->toBe('Sanctioned peer');

    // And its key evidence is dead — peerKey reads unknown.
    expect($client->peerKey($bad->peerId()))->toBeNull();
});

it('honors authority sanction claims and relays them; ignores unauthorized', function () {
    $authority = govIdentity('sauth');
    $tag = 'sanauth';
    $store = govStore($tag);
    $client = govClient($tag, $store, [$authority->peerId()]);

    $claim = govSanctionClaim($authority, 'bad-actor', 'mesh abuse');
    $result = $client->receiveGovernance($claim, ['http://relay-a.test', 'http://relay-b.test']);

    expect($result['accepted'])->toBeTrue()
        ->and($result['applied'])->toBeTrue()
        ->and($result['detail'])->toBe('authority');
    expect($store->isPeerSanctioned('bad-actor'))->toBeTrue();

    $db = new PDO('sqlite:'.govStorage($tag).'/gossip.sqlite');
    $count = (int) $db->query(
        "SELECT COUNT(*) FROM gossip_outbound WHERE payload LIKE '%".$claim['message_id']."%'"
    )->fetchColumn();
    expect($count)->toBe(2);
});

it('ignores sanction claims from non-authority keys and never relays them', function () {
    $tag = 'sanauth2';
    $store = govStore($tag);
    $attacker = govIdentity('sattacker');
    $client = govClient($tag, $store); // no authorities configured

    $claim = govSanctionClaim($attacker, 'victim-label', 'hostile');
    $result = $client->receiveGovernance($claim, ['http://relay-peer.test']);

    expect($result['accepted'])->toBeTrue()
        ->and($result['applied'])->toBeFalse()
        ->and($result['detail'])->toBe('unauthorized');
    expect($store->isPeerSanctioned('victim-label'))->toBeFalse();

    $rows = (new PDO('sqlite:'.govStorage($tag).'/gossip.sqlite'))
        ->query("SELECT COUNT(*) FROM gossip_outbound WHERE payload LIKE '%".$claim['message_id']."%'")
        ->fetchColumn();
    expect((int) $rows)->toBe(0);
});

it('admin sanction routes enforce auth and drive the store', function () {
    [$kernel] = KernelFactory::make('sankern', null, [], [], null, null, [
        'governanceAuthorities' => [],
    ]);
    $register = $kernel->handle('POST', '/api/auth/register',
        json_encode(['name' => 'Root', 'email' => 'root@san.test', 'password' => 'password123']),
        'san.test');
    $token = 'Bearer '.json_decode($register->body, true)['token'];

    expect($kernel->handle('GET', '/api/p2p/governance/sanctions', '', 'san.test')->status)->toBe(401);
    expect($kernel->handle('POST', '/api/p2p/governance/sanction', '{"peer":"x"}', 'san.test')->status)->toBe(401);

    $san = $kernel->handle('POST', '/api/p2p/governance/sanction',
        json_encode(['peer' => 'bad-actor', 'reason' => 'test']), 'san.test', [], null, $token);
    expect($san->status)->toBe(200);

    $list = json_decode($kernel->handle('GET', '/api/p2p/governance/sanctions', '', 'san.test', [], null, $token)->body, true);
    expect(collect($list['sanctions'])->firstWhere('peer', 'bad-actor')['source'])->toBe('operator');

    $un = $kernel->handle('POST', '/api/p2p/governance/unsanction',
        json_encode(['peer' => 'bad-actor']), 'san.test', [], null, $token);
    expect(json_decode($un->body, true)['unsanctioned'])->toBeTrue();

    // Missing peer → 422.
    expect($kernel->handle('POST', '/api/p2p/governance/sanction', '{}', 'san.test', [], null, $token)->status)->toBe(422);
});
