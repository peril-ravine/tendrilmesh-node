<?php

declare(strict_types=1);

use TendrilMesh\Core\Gossip\GossipMessage;
use TendrilMesh\Core\Gossip\GossipValidator;
use TendrilMesh\Core\Identity\CanonicalJson;
use TendrilMesh\Core\Identity\PeerSigningKey;
use TendrilMesh\Node\Identity\NodeIdentity;

/**
 * Mint a mesh.delegation/1 grant exactly as issueDelegation does.
 *
 * @param  array<int, string>  $actions
 * @return array{claims: array<string, mixed>, issuer: string, sig: string}
 */
function govDelegation(NodeIdentity $authority, string $delegateKeyId, array $actions, int $ttl = 3600): array
{
    $claims = [
        'schema' => 'mesh.delegation/1',
        'delegate' => $delegateKeyId,
        'actions' => $actions,
        'expires_at' => time() + $ttl,
        'issued_at' => time(),
    ];

    return [
        'claims' => $claims,
        'issuer' => $authority->peerId(),
        'sig' => PeerSigningKey::base64UrlEncode(
            $authority->signingKey()->sign(CanonicalJson::encode($claims))
        ),
    ];
}

/** Governance claim carrying an embedded delegation. */
function govDelegatedClaim(NodeIdentity $signer, string $action, array $fields, ?array $delegation): array
{
    $gov = [
        'schema' => 'mesh.governance/1',
        'action' => $action,
        'issuer' => $signer->peerId(),
    ] + $fields;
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

it('honors a delegated sanction_peer claim and relays it', function () {
    $authority = govIdentity('del-auth');
    $delegate = govIdentity('del-delegate');
    $tag = 'deleg';
    $store = govStore($tag);
    $client = govClient($tag, $store, [$authority->peerId()]);

    $delegation = govDelegation($authority, $delegate->peerId(), ['sanction_peer', 'revoke_key']);
    $claim = govDelegatedClaim($delegate, 'sanction_peer',
        ['peer' => 'bad-actor', 'reason' => 'via delegate'], $delegation);
    $result = $client->receiveGovernance($claim, ['http://relay.test']);

    expect($result['accepted'])->toBeTrue()
        ->and($result['applied'])->toBeTrue()
        ->and($result['detail'])->toBe('delegated');
    expect($store->isPeerSanctioned('bad-actor'))->toBeTrue();
    expect(collect($store->sanctions())->firstWhere('peer', 'bad-actor')['source'])->toBe('delegated');
});

it('honors a delegated revoke_key claim', function () {
    $authority = govIdentity('del-auth2');
    $delegate = govIdentity('del-delegate2');
    $tag = 'deleg2';
    $store = govStore($tag);
    $client = govClient($tag, $store, [$authority->peerId()]);
    $victimKey = govIdentity('del-victim')->peerId();

    $delegation = govDelegation($authority, $delegate->peerId(), ['revoke_key']);
    $claim = govDelegatedClaim($delegate, 'revoke_key',
        ['key_id' => $victimKey, 'reason' => 'via delegate'], $delegation);
    $result = $client->receiveGovernance($claim);

    expect($result['applied'])->toBeTrue()
        ->and($result['detail'])->toBe('delegated')
        ->and($store->isKeyRevoked($victimKey))->toBeTrue();
});

it('rejects delegation claims that overreach or are malformed', function () {
    $authority = govIdentity('del-auth3');
    $delegate = govIdentity('del-delegate3');
    $victimKey = govIdentity('del-victim3')->peerId();

    // Each case tampers with a fresh valid claim; only the named
    // defect should differ.
    $cases = [
        'action not delegated' => function (array &$claim): void {
            // Delegation only covers revoke_key; claim asks sanction_peer.
            $claim['payload']['governance']['action'] = 'sanction_peer';
            $claim['payload']['governance']['peer'] = 'x';
            unset($claim['payload']['governance']['key_id']);
        },
        'expired delegation' => function (array &$claim): void {
            $claim['payload']['governance']['delegation']['claims']['expires_at'] = time() - 1;
            // Resign delegation with the authority key so only expiry is wrong.
            $auth = govIdentity('del-auth3');
            $d = $claim['payload']['governance']['delegation'];
            $d['sig'] = PeerSigningKey::base64UrlEncode(
                $auth->signingKey()->sign(CanonicalJson::encode($d['claims']))
            );
            $d['issuer'] = $auth->peerId();
            $claim['payload']['governance']['delegation'] = $d;
        },
        'forged delegation sig' => function (array &$claim): void {
            $claim['payload']['governance']['delegation']['sig'] =
                PeerSigningKey::base64UrlEncode(str_repeat("\x07", 64));
        },
        'wrong delegate' => function (array &$claim): void {
            $claim['payload']['governance']['delegation']['claims']['delegate'] = 'pk:ed25519:other';
            $auth = govIdentity('del-auth3');
            $d = $claim['payload']['governance']['delegation'];
            $d['sig'] = PeerSigningKey::base64UrlEncode(
                $auth->signingKey()->sign(CanonicalJson::encode($d['claims']))
            );
            $d['issuer'] = $auth->peerId();
            $claim['payload']['governance']['delegation'] = $d;
        },
    ];

    foreach ($cases as $why => $mutate) {
        $tag = 'deleg3-'.md5($why);
        $store = govStore($tag);
        $client = govClient($tag, $store, [$authority->peerId()]);

        $delegation = govDelegation($authority, $delegate->peerId(), ['revoke_key']);
        $claim = govDelegatedClaim($delegate, 'revoke_key',
            ['key_id' => $victimKey], $delegation);
        $mutate($claim);
        // Re-sign the outer envelope after tampering.
        $claim['peer_sig'] = GossipValidator::signPeer($delegate->signingKey(), $claim);
        $claim['signature'] = (new GossipValidator(GOV_HMAC_KEY))->sign($claim);

        $result = $client->receiveGovernance($claim);
        expect($result['applied'])->toBeFalse("{$why} should not apply")
            ->and($store->isKeyRevoked($victimKey))->toBeFalse();
    }
});

it('rejects delegation from a non-authority issuer and self-delegation', function () {
    $notAuthority = govIdentity('not-auth');
    $delegate = govIdentity('selfish');
    $tag = 'deleg4';
    $store = govStore($tag);
    // Receiver trusts del-auth4 only — not-auth's delegation is void.
    $authority = govIdentity('del-auth4');
    $client = govClient($tag, $store, [$authority->peerId()]);
    $victimKey = govIdentity('del-victim4')->peerId();

    // Delegation "issued" by a key that isn't a configured authority.
    $badDelegation = govDelegation($notAuthority, $delegate->peerId(), ['revoke_key']);
    $claim = govDelegatedClaim($delegate, 'revoke_key', ['key_id' => $victimKey], $badDelegation);
    $result = $client->receiveGovernance($claim);
    expect($result['applied'])->toBeFalse()
        ->and($store->isKeyRevoked($victimKey))->toBeFalse();

    // Self-delegation: authority delegates to itself but claim signed
    // by the same key — the direct authority path handles that case;
    // ensure embedded self-delegation doesn't confuse the check by
    // having a NON-authority sign with issuer==delegate.
    $selfishDelegation = govDelegation($notAuthority, $notAuthority->peerId(), ['revoke_key']);
    $claim2 = govDelegatedClaim($notAuthority, 'revoke_key', ['key_id' => $victimKey], $selfishDelegation);
    $result2 = $client->receiveGovernance($claim2);
    expect($result2['applied'])->toBeFalse()
        ->and($store->isKeyRevoked($victimKey))->toBeFalse();
});

it('issueDelegation mints verifiable grants bound to the signer', function () {
    $authority = govIdentity('mint-auth');
    $delegateKey = govIdentity('mint-delegate')->peerId();
    $tag = 'mint';
    $store = govStore($tag);
    $client = govClient($tag, $store, [$authority->peerId()], $authority);

    $delegation = $client->issueDelegation($delegateKey, ['sanction_peer'], 600);
    expect($delegation)->not->toBeNull()
        ->and($delegation['issuer'])->toBe($authority->peerId())
        ->and($delegation['claims']['delegate'])->toBe($delegateKey)
        ->and($delegation['claims']['actions'])->toBe(['sanction_peer'])
        ->and($delegation['claims']['expires_at'])->toBeGreaterThan(time());

    // The minted grant verifies when embedded in a real claim.
    $delegateIdentity = govIdentity('mint-delegate');
    // Rebind: the minted grant names $delegateKey which IS
    // mint-delegate's peerId (same storage → same identity).
    expect($delegateIdentity->peerId())->toBe($delegateKey);
    $claim = govDelegatedClaim($delegateIdentity, 'sanction_peer',
        ['peer' => 'minted-bad'], $delegation);
    $result = $client->receiveGovernance($claim);
    expect($result['applied'])->toBeTrue()
        ->and($result['detail'])->toBe('delegated')
        ->and($store->isPeerSanctioned('minted-bad'))->toBeTrue();
});
