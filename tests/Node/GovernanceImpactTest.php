<?php

declare(strict_types=1);

use TendrilMesh\Node\Tests\Support\KernelFactory;

it('peerImpact aggregates everything observed about a peer', function () {
    $tag = 'impact';
    $store = govStore($tag);

    // Empty peer → empty report.
    $empty = $store->peerImpact('ghost');
    expect($empty['keys'])->toBe([])
        ->and($empty['revocations'])->toBe([])
        ->and($empty['sanctions'])->toBe([])
        ->and($empty['mailbox'])->toBe([])
        ->and($empty['gossip_seen'])->toBe(0)
        ->and($empty['governance_claims'])->toBe([]);

    // Populate evidence under label 'bad-actor' with two keys.
    $store->recordPeerKey('pk:ed25519:k1', 'pub-1', 'bad-actor', 'box-1');
    $store->recordPeerKey('pk:ed25519:k2', 'pub-2', 'bad-actor', 'box-2');
    $store->recordPeerKey('pk:ed25519:k3', 'pub-3', 'good-actor', 'box-3');
    $store->markSeen('msg-1', 'bad-actor');
    $store->markSeen('msg-2', 'bad-actor');
    $store->markSeen('msg-3', 'good-actor');
    $store->sanctionPeer('bad-actor', 'abuse', 'operator');
    $store->revokeKey('pk:ed25519:k2', 'bad-actor', 'stolen', 'operator');
    $store->logGovernanceClaim('pk:ed25519:k1', 'sanction_peer');

    // A mailbox row from the label (direct insert — no public
    // ingest path for bare inbox rows in tests).
    $db = new PDO('sqlite:'.govStorage($tag).'/gossip.sqlite');
    $db->prepare(
        "INSERT INTO mailbox_inbox (message_id, from_peer_id, to_field, payload, received_at, state)
         VALUES ('mbx-1', 'bad-actor', 'us', '{}', ?, 'new')"
    )->execute([time()]);

    $impact = $store->peerImpact('bad-actor');

    expect($impact['peer'])->toBe('bad-actor')
        ->and($impact['keys'])->toHaveCount(2)                       // k1+k2, not k3
        ->and($impact['gossip_seen'])->toBe(2)
        ->and($impact['mailbox'])->toBe(['new' => 1])
        ->and($impact['sanctions'])->toHaveCount(1)
        ->and($impact['sanctions'][0]['peer'])->toBe('bad-actor');

    // Revocation matches via bound key id AND peer_id label.
    expect($impact['revocations'])->toHaveCount(1)
        ->and($impact['revocations'][0]['key_id'])->toBe('pk:ed25519:k2');

    // Governance claims issued by a bound key surface too.
    expect($impact['governance_claims'])->toHaveCount(1)
        ->and($impact['governance_claims'][0]['action'])->toBe('sanction_peer');

    // A different label sees none of it.
    $other = $store->peerImpact('good-actor');
    expect($other['keys'])->toHaveCount(1)
        ->and($other['sanctions'])->toBe([])
        ->and($other['gossip_seen'])->toBe(1);

    // Querying by key id resolves the same evidence.
    $byKey = $store->peerImpact('pk:ed25519:k1');
    expect($byKey['keys'])->toHaveCount(1)
        ->and($byKey['governance_claims'])->toHaveCount(1);
});

it('admin impact route enforces auth and returns the report', function () {
    [$kernel] = KernelFactory::make('impactkern', null, [], [], null, null, [
        'governanceAuthorities' => [],
    ]);

    expect($kernel->handle('GET', '/api/p2p/governance/impact', '', 'impact.test', ['peer' => 'x'])->status)->toBe(401);

    $register = $kernel->handle('POST', '/api/auth/register',
        json_encode(['name' => 'Root', 'email' => 'root@impact.test', 'password' => 'password123']),
        'impact.test');
    $token = 'Bearer '.json_decode($register->body, true)['token'];

    // Missing peer param → 422.
    expect($kernel->handle('GET', '/api/p2p/governance/impact', '', 'impact.test', [], null, $token)->status)->toBe(422);

    $res = $kernel->handle('GET', '/api/p2p/governance/impact', '', 'impact.test', ['peer' => 'unknown-peer'], null, $token);
    expect($res->status)->toBe(200);
    $impact = json_decode($res->body, true)['impact'];
    expect($impact['peer'])->toBe('unknown-peer')
        ->and($impact['keys'])->toBe([])
        ->and($impact)->toHaveKey('workload_offers');
});
