<?php

declare(strict_types=1);

it('rate-limits honored governance claims per issuer', function () {
    $tag = 'govrate';
    $store = govStore($tag);

    expect($store->governanceRateOk('pk:issuer'))->toBeTrue();

    // Fill the issuer's hourly budget directly.
    $db = new PDO('sqlite:'.govStorage($tag).'/gossip.sqlite');
    $stmt = $db->prepare('INSERT INTO gossip_governance_claims (issuer, action, claimed_at) VALUES (?, ?, ?)');
    for ($i = 0; $i < 120; $i++) {
        $stmt->execute(['pk:issuer', 'revoke_key', time()]);
    }

    expect($store->governanceRateOk('pk:issuer'))->toBeFalse()
        ->and($store->governanceRateOk('pk:other'))->toBeTrue();   // per-issuer

    // Stale rows don't count — outside the window the budget resets.
    $db->exec('UPDATE gossip_governance_claims SET claimed_at = '.(time() - 7200).' WHERE issuer = \'pk:issuer\'');
    expect($store->governanceRateOk('pk:issuer'))->toBeTrue();

    // logGovernanceClaim records + prunes dead rows.
    $store->logGovernanceClaim('pk:new', 'sanction_peer');
    $count = (int) $db->query("SELECT COUNT(*) FROM gossip_governance_claims WHERE issuer = 'pk:new'")->fetchColumn();
    expect($count)->toBe(1);
});

it('over-budget issuers are accepted-but-ignored and never relayed', function () {
    $authority = govIdentity('rateauth');
    $tag = 'rateauthrecv';
    $store = govStore($tag);
    $client = govClient($tag, $store, [$authority->peerId()]);
    $victimKey = govIdentity('ratevictim')->peerId();

    // Exhaust the authority's claim budget.
    $db = new PDO('sqlite:'.govStorage($tag).'/gossip.sqlite');
    $stmt = $db->prepare('INSERT INTO gossip_governance_claims (issuer, action, claimed_at) VALUES (?, ?, ?)');
    for ($i = 0; $i < 120; $i++) {
        $stmt->execute([$authority->peerId(), 'revoke_key', time()]);
    }

    $claim = govClaimMessage($authority, $victimKey, 'flood');
    $result = $client->receiveGovernance($claim, ['http://relay-a.test', 'http://relay-b.test']);

    // Envelope accepted, claim ignored for rate — and crucially the
    // target was NOT revoked and nothing was queued for relay.
    expect($result['accepted'])->toBeTrue()
        ->and($result['applied'])->toBeFalse()
        ->and($result['detail'])->toBe('rate_limited');
    expect($store->isKeyRevoked($victimKey))->toBeFalse();

    $relayCount = (int) $db->query(
        "SELECT COUNT(*) FROM gossip_outbound WHERE payload LIKE '%".$claim['message_id']."%'"
    )->fetchColumn();
    expect($relayCount)->toBe(0);
});

it('under-budget issuers still honor claims normally', function () {
    $authority = govIdentity('okauth');
    $tag = 'okauthrecv';
    $store = govStore($tag);
    $client = govClient($tag, $store, [$authority->peerId()]);
    $victimKey = govIdentity('okvictim')->peerId();

    $claim = govClaimMessage($authority, $victimKey, 'legit');
    $result = $client->receiveGovernance($claim);

    expect($result['applied'])->toBeTrue()
        ->and($result['detail'])->toBe('authority')
        ->and($store->isKeyRevoked($victimKey))->toBeTrue();
});
