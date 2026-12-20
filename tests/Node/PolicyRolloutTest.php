<?php

declare(strict_types=1);

use TendrilMesh\Core\Gossip\GossipMessage;
use TendrilMesh\Core\Gossip\GossipValidator;
use TendrilMesh\Node\Identity\NodeIdentity;
use TendrilMesh\Node\Tests\Support\KernelFactory;

/** mesh.policy/1 publish claim envelope. */
function govPolicyClaim(NodeIdentity $signer, string $name, int $version, array $value, ?int $effectiveAt = null, ?array $delegation = null): array
{
    $gov = [
        'schema' => 'mesh.governance/1',
        'action' => 'publish_policy',
        'policy' => $name,
        'version' => $version,
        'value' => $value,
        'effective_at' => $effectiveAt,
        'issuer' => $signer->peerId(),
    ];
    if ($delegation !== null) {
        $gov['delegation'] = $delegation;
    }
    $message = GossipMessage::create(
        GossipMessage::TYPE_CONFIG_UPDATE,
        'gov-issuer',
        ['governance' => $gov],
        time(),
        GossipMessage::generateId(GossipMessage::TYPE_CONFIG_UPDATE, 'gov-issuer', time(), bin2hex(random_bytes(8))),
        ''
    );
    $message['ttl'] = 2592000;
    $message['peer_sig'] = GossipValidator::signPeer($signer->signingKey(), $message);
    $message['signature'] = (new GossipValidator(GOV_HMAC_KEY))->sign($message);

    return $message;
}

it('applyPolicy enforces version monotonicity and archives history', function () {
    $store = govStore('polstore');

    expect($store->applyPolicy('mesh.test', 1, '{"a":1}', null, 'pk:auth', 'authority'))->toBe('applied')
        ->and($store->policyValue('mesh.test'))->toBe(['a' => 1]);

    // Higher version replaces + archives.
    expect($store->applyPolicy('mesh.test', 2, '{"a":2}', null, 'pk:auth', 'authority'))->toBe('applied')
        ->and($store->policyValue('mesh.test'))->toBe(['a' => 2]);
    expect($store->policyHistory('mesh.test'))->toHaveCount(1)
        ->and($store->policyHistory('mesh.test')[0]['version'])->toBe(1);

    // Stale, conflict, duplicate.
    expect($store->applyPolicy('mesh.test', 1, '{"a":9}', null, 'pk:auth', 'authority'))->toBe('stale');
    expect($store->applyPolicy('mesh.test', 2, '{"a":3}', null, 'pk:auth', 'authority'))->toBe('conflict');
    expect($store->applyPolicy('mesh.test', 2, '{"a":2}', null, 'pk:auth', 'authority'))->toBe('duplicate');
    expect($store->policyValue('mesh.test'))->toBe(['a' => 2]); // untouched
});

it('staged rollout: future effective_at stays pending until swept', function () {
    $store = govStore('polstage');
    $future = time() + 3600;

    expect($store->applyPolicy('mesh.staged', 1, '{"rollout":true}', null, 'pk:auth', 'authority', $future))->toBe('pending')
        ->and($store->policyValue('mesh.staged'))->toBeNull();   // not active yet

    $policies = collect($store->policies())->firstWhere('name', 'mesh.staged');
    expect($policies['status'])->toBe('pending');

    expect($store->activateDuePolicies($future + 1))->toBe(1)
        ->and($store->policyValue('mesh.staged'))->toBe(['rollout' => true]);
});

it('operator set/rollback restores previous version as new version', function () {
    $store = govStore('polrollback');
    $store->setLocalPolicy('mesh.local', '{"v":1}');
    $store->setLocalPolicy('mesh.local', '{"v":2}');
    expect($store->policyValue('mesh.local'))->toBe(['v' => 2]);

    expect($store->rollbackPolicy('mesh.local'))->toBeTrue()
        ->and($store->policyValue('mesh.local'))->toBe(['v' => 1])
        ->and((int) collect($store->policies())->firstWhere('name', 'mesh.local')['version'])->toBe(3);

    // History of an unknown policy → false.
    expect($store->rollbackPolicy('mesh.never'))->toBeFalse();
});

it('honors authority policy claims, relays them, and surfaces conflicts', function () {
    $authority = govIdentity('pol-auth');
    $tag = 'polrecv';
    $store = govStore($tag);
    $client = govClient($tag, $store, [$authority->peerId()]);

    $claim = govPolicyClaim($authority, 'mesh.quota', 3, ['max' => 10]);
    $result = $client->receiveGovernance($claim, ['http://relay.test']);
    expect($result['applied'])->toBeTrue()
        ->and($result['detail'])->toBe('authority')
        ->and($store->policyValue('mesh.quota'))->toBe(['max' => 10]);

    // Same version, different value → conflict surfaced, not applied.
    $conflict = govPolicyClaim($authority, 'mesh.quota', 3, ['max' => 99]);
    $r2 = $client->receiveGovernance($conflict);
    expect($r2['applied'])->toBeFalse()
        ->and($r2['detail'])->toBe('conflict')
        ->and($store->policyValue('mesh.quota'))->toBe(['max' => 10]);

    // Stale version → stale.
    $stale = govPolicyClaim($authority, 'mesh.quota', 2, ['max' => 5]);
    $r3 = $client->receiveGovernance($stale);
    expect($r3['applied'])->toBeFalse()->and($r3['detail'])->toBe('stale');

    // Newer version applies.
    $v4 = govPolicyClaim($authority, 'mesh.quota', 4, ['max' => 20]);
    $r4 = $client->receiveGovernance($v4);
    expect($r4['applied'])->toBeTrue()->and($store->policyValue('mesh.quota'))->toBe(['max' => 20]);
});

it('ignores policy claims from non-authorities and honors delegated ones', function () {
    $authority = govIdentity('pol-auth2');
    $delegate = govIdentity('pol-delegate');
    $tag = 'polunauth';
    $store = govStore($tag);
    $client = govClient($tag, $store, [$authority->peerId()]);

    // Non-authority, no delegation → unauthorized.
    $rando = govIdentity('pol-rando');
    $bad = govPolicyClaim($rando, 'mesh.evil', 1, ['x' => 1]);
    $r1 = $client->receiveGovernance($bad);
    expect($r1['applied'])->toBeFalse()->and($r1['detail'])->toBe('unauthorized')
        ->and($store->policyValue('mesh.evil'))->toBeNull();

    // Same key WITH a valid delegation covering publish_policy → honored.
    $delegation = govDelegation($authority, $delegate->peerId(), ['publish_policy']);
    $good = govPolicyClaim($delegate, 'mesh.good', 1, ['ok' => true], null, $delegation);
    $r2 = $client->receiveGovernance($good);
    expect($r2['applied'])->toBeTrue()
        ->and($r2['detail'])->toBe('delegated')
        ->and($store->policyValue('mesh.good'))->toBe(['ok' => true]);

    // Delegation that doesn't cover publish_policy → unauthorized.
    $narrow = govDelegation($authority, $delegate->peerId(), ['sanction_peer']);
    $no = govPolicyClaim($delegate, 'mesh.no', 1, ['x' => 1], null, $narrow);
    $r3 = $client->receiveGovernance($no);
    expect($r3['applied'])->toBeFalse()->and($store->policyValue('mesh.no'))->toBeNull();
});

it('admin policy routes enforce auth and drive local + wire paths', function () {
    [$kernel] = KernelFactory::make('polkern', null, [], [], null, null, [
        'governanceAuthorities' => [],
    ]);

    expect($kernel->handle('GET', '/api/p2p/governance/policies', '', 'pol.test')->status)->toBe(401);
    expect($kernel->handle('POST', '/api/p2p/governance/policy-set', '{"name":"x","value":{}}', 'pol.test')->status)->toBe(401);

    $register = $kernel->handle('POST', '/api/auth/register',
        json_encode(['name' => 'Root', 'email' => 'root@pol.test', 'password' => 'password123']),
        'pol.test');
    $token = 'Bearer '.json_decode($register->body, true)['token'];

    // Local set → listed with value decoded.
    $set = $kernel->handle('POST', '/api/p2p/governance/policy-set',
        json_encode(['name' => 'mesh.local', 'value' => ['flag' => true]]), 'pol.test', [], null, $token);
    expect($set->status)->toBe(200);

    $list = json_decode($kernel->handle('GET', '/api/p2p/governance/policies', '', 'pol.test', [], null, $token)->body, true);
    $row = collect($list['policies'])->firstWhere('name', 'mesh.local');
    expect($row['version'])->toBe(1)
        ->and($row['source'])->toBe('operator')
        ->and($row['value'])->toBe(['flag' => true]);

    // Rollback with no history → 404; set twice then rollback works.
    expect($kernel->handle('POST', '/api/p2p/governance/policy-rollback',
        json_encode(['name' => 'mesh.local']), 'pol.test', [], null, $token)->status)->toBe(404);
    $kernel->handle('POST', '/api/p2p/governance/policy-set',
        json_encode(['name' => 'mesh.local', 'value' => ['flag' => false]]), 'pol.test', [], null, $token);
    $rb = $kernel->handle('POST', '/api/p2p/governance/policy-rollback',
        json_encode(['name' => 'mesh.local']), 'pol.test', [], null, $token);
    expect(json_decode($rb->body, true)['rolled_back'])->toBeTrue();

    // History endpoint.
    $hist = json_decode($kernel->handle('GET', '/api/p2p/governance/policies/mesh.local/history', '', 'pol.test', [], null, $token)->body, true);
    expect($hist['history'])->not->toBeEmpty();

    // claim-policy requires name+value.
    expect($kernel->handle('POST', '/api/p2p/governance/claim-policy', '{}', 'pol.test', [], null, $token)->status)->toBe(422);
});
