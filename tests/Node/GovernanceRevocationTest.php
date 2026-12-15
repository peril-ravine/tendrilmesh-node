<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use TendrilMesh\Core\Gossip\GossipMessage;
use TendrilMesh\Core\Gossip\GossipValidator;
use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Gossip\GossipClient;
use TendrilMesh\Node\Gossip\GossipStore;
use TendrilMesh\Node\Identity\NodeIdentity;
use TendrilMesh\Node\Tests\Support\KernelFactory;

const GOV_HMAC_KEY = 'shared-signing-key';

function govStorage(string $tag): string
{
    // Deterministic per tag+pid — config, store, and identity for a
    // tag must all resolve the same directory.
    return sys_get_temp_dir().'/tendrilmesh-gov-'.$tag.'-'.getmypid();
}

function govConfig(string $tag, array $authorities = []): NodeConfig
{
    return new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'pk-'.$tag,
        displayName: $tag,
        signingKey: GOV_HMAC_KEY,
        address: 'http://'.$tag.'.test:3000',
        port: 3000,
        region: 'us',
        storagePath: govStorage($tag),
        meshEnabled: true,
        governanceAuthorities: $authorities,
    );
}

function govStore(string $tag): GossipStore
{
    return new GossipStore(govStorage($tag).'/gossip.sqlite');
}

function govIdentity(string $tag): NodeIdentity
{
    $config = govConfig($tag);

    return NodeIdentity::loadOrCreate($config->storagePath, $tag, 'http://'.$tag.'.test:3000');
}

function govClient(string $tag, ?GossipStore $store = null, array $authorities = [], ?NodeIdentity $identity = null): GossipClient
{
    return new GossipClient(
        govConfig($tag, $authorities),
        new Client,
        new Logger('test', [new NullHandler]),
        $store ?? govStore($tag),
        $identity
    );
}

/**
 * Build a governance claim envelope exactly as sendKeyRevocation
 * does — peer_sig by $signer, then shared HMAC over everything.
 */
function govClaimMessage(NodeIdentity $signer, string $targetKeyId, string $reason = ''): array
{
    $message = GossipMessage::create(
        GossipMessage::TYPE_CONFIG_UPDATE,
        'gov-issuer',
        ['governance' => [
            'schema' => 'mesh.governance/1',
            'action' => 'revoke_key',
            'key_id' => $targetKeyId,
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

/** Dual-signed ordinary gossip message (peer_discovery). */
function govGossipMessage(NodeIdentity $identity, string $id): array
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
    $message['signature'] = (new GossipValidator(GOV_HMAC_KEY))->sign($message);

    return $message;
}

it('revocation store records, queries, lifts, and hides revoked keys', function () {
    $store = govStore('store');
    $store->recordPeerKey('pk:ed25519:aaa', 'pub-a', 'peer-a', 'box-a');

    expect($store->isKeyRevoked('pk:ed25519:aaa'))->toBeFalse()
        ->and($store->peerKey('pk:ed25519:aaa'))->not->toBeNull()
        ->and($store->boxKeyForPeer('peer-a'))->toBe('box-a');

    $store->revokeKey('pk:ed25519:aaa', 'peer-a', 'compromised', 'operator');

    expect($store->isKeyRevoked('pk:ed25519:aaa'))->toBeTrue()
        ->and($store->peerKey('pk:ed25519:aaa'))->toBeNull()       // dead evidence
        ->and($store->boxKeyForPeer('peer-a'))->toBeNull();        // box key dies too

    $rows = $store->revocations();
    expect($rows)->toHaveCount(1)
        ->and($rows[0]['source'])->toBe('operator')
        ->and($rows[0]['reason'])->toBe('compromised');

    // Source precedence: wire sources can't downgrade 'operator',
    // and 'operator' upgrades anything.
    $store->revokeKey('pk:ed25519:bbb', null, null, 'self', 'pk:ed25519:bbb');
    $store->revokeKey('pk:ed25519:bbb', null, null, 'authority', 'pk:auth');
    expect(collect($store->revocations())->firstWhere('key_id', 'pk:ed25519:bbb')['source'])->toBe('self');
    $store->revokeKey('pk:ed25519:bbb', null, null, 'operator');
    expect(collect($store->revocations())->firstWhere('key_id', 'pk:ed25519:bbb')['source'])->toBe('operator');

    expect($store->unrevokeKey('pk:ed25519:aaa'))->toBeTrue()
        ->and($store->isKeyRevoked('pk:ed25519:aaa'))->toBeFalse()
        ->and($store->unrevokeKey('pk:ed25519:aaa'))->toBeFalse();
});

it('honors a self-revocation and then rejects the retired key', function () {
    $tag = 'selfrev';
    $store = govStore($tag);
    $retiring = govIdentity($tag);   // the key being retired
    $client = govClient($tag, $store);

    $claim = govClaimMessage($retiring, $retiring->peerId(), 'rotation cleanup');
    $result = $client->receiveGovernance($claim);

    expect($result['accepted'])->toBeTrue()
        ->and($result['applied'])->toBeTrue()
        ->and($result['detail'])->toBe('self');
    expect($store->isKeyRevoked($retiring->peerId()))->toBeTrue();

    // The retired key's subsequent envelopes are refused at the
    // envelope layer — every message class, not just governance.
    $gossip = govGossipMessage($retiring, 'after-revoke-'.bin2hex(random_bytes(4)));
    $rejected = $client->receive($gossip);
    expect($rejected['accepted'])->toBeFalse()
        ->and($rejected['reason'])->toBe('Revoked peer key')
        ->and($rejected['peer_signature'])->toBe('revoked');

    // And its recorded key evidence reads as unknown.
    expect($client->peerKey($retiring->peerId()))->toBeNull();
});

it('ignores revocation claims from non-authority keys and never relays them', function () {
    $tag = 'unauth';
    $store = govStore($tag);
    $attacker = govIdentity('attacker');
    $victimKey = govIdentity('victim')->peerId();
    $client = govClient($tag, $store); // no authorities configured

    $claim = govClaimMessage($attacker, $victimKey, 'hostile');
    $result = $client->receiveGovernance($claim, ['http://relay-peer.test']);

    expect($result['accepted'])->toBeTrue()       // envelope valid
        ->and($result['applied'])->toBeFalse()    // claim unauthorized
        ->and($result['detail'])->toBe('unauthorized');
    expect($store->isKeyRevoked($victimKey))->toBeFalse();

    // No relay rows for the ignored claim — unauthorized claims
    // must not amplify through the mesh.
    $rows = (new PDO('sqlite:'.govStorage($tag).'/gossip.sqlite'))
        ->query("SELECT COUNT(*) FROM gossip_outbound WHERE payload LIKE '%".$claim['message_id']."%'")
        ->fetchColumn();
    expect((int) $rows)->toBe(0);
});

it('honors authority claims and relays them to known peers', function () {
    $authority = govIdentity('auth');
    $tag = 'authrecv';
    $store = govStore($tag);
    $victimKey = govIdentity('victim2')->peerId();
    $client = govClient($tag, $store, [$authority->peerId()]);

    $claim = govClaimMessage($authority, $victimKey, 'sanctioned');
    $result = $client->receiveGovernance($claim, ['http://relay-a.test', 'http://relay-b.test']);

    expect($result['accepted'])->toBeTrue()
        ->and($result['applied'])->toBeTrue()
        ->and($result['detail'])->toBe('authority');
    expect($store->isKeyRevoked($victimKey))->toBeTrue();

    // Honored claims re-enqueue for epidemic spread — one outbound
    // row per relay target, same message_id.
    $db = new PDO('sqlite:'.govStorage($tag).'/gossip.sqlite');
    $count = (int) $db->query(
        "SELECT COUNT(*) FROM gossip_outbound WHERE payload LIKE '%".$claim['message_id']."%'"
    )->fetchColumn();
    expect($count)->toBe(2);
});

it('rejects a claim whose issuer field disagrees with the signing key', function () {
    $authority = govIdentity('auth2');
    $tag = 'issuer';
    $store = govStore($tag);
    $victimKey = govIdentity('victim3')->peerId();
    $client = govClient($tag, $store, [$authority->peerId()]);

    // Authority key signs, but claims a different issuer — malformed,
    // ignored even though the signer is trusted.
    $claim = govClaimMessage($authority, $victimKey);
    $claim['payload']['governance']['issuer'] = 'pk:ed25519:someone-else';
    // Re-sign after tampering: peer_sig + HMAC must cover the lie.
    $claim['peer_sig'] = GossipValidator::signPeer($authority->signingKey(), $claim);
    $claim['signature'] = (new GossipValidator(GOV_HMAC_KEY))->sign($claim);

    $result = $client->receiveGovernance($claim);
    expect($result['applied'])->toBeFalse()
        ->and($store->isKeyRevoked($victimKey))->toBeFalse();
});

it('retireOwnKey signs with the retiring key and applies locally first', function () {
    $tag = 'retire';
    $storage = govStorage($tag);
    $config = govConfig($tag);
    $oldIdentity = NodeIdentity::loadOrCreate($storage, $tag, 'http://'.$tag.'.test:3000');
    $oldKeyId = $oldIdentity->peerId();

    // Rotate with grace — the outgoing key stays signable. The new
    // identity (fresh load) resolves it via signingKeyFor.
    $oldIdentity->rotate(3600);
    $newIdentity = NodeIdentity::loadOrCreate($storage, $tag, 'http://'.$tag.'.test:3000');
    $store = new GossipStore($storage.'/gossip.sqlite');
    $client = new GossipClient($config, new Client, new Logger('test', [new NullHandler]), $store, $newIdentity);

    $result = $client->retireOwnKey($oldKeyId, 'post-rotation cleanup', []);
    expect($result['ok'])->toBeTrue()
        ->and($store->isKeyRevoked($oldKeyId))->toBeTrue()
        ->and($store->revocations()[0]['source'])->toBe('self');

    // A key we don't own can't be retired through this path.
    $foreign = $client->retireOwnKey('pk:ed25519:foreign', '', []);
    expect($foreign['ok'])->toBeFalse()
        ->and($foreign['error'])->toBe('not_own_key');
});

it('admin governance routes enforce auth and drive the store', function () {
    [$kernel] = KernelFactory::make('govkern', null, [], [], null, null, [
        'governanceAuthorities' => [],
    ]);
    $register = $kernel->handle('POST', '/api/auth/register',
        json_encode(['name' => 'Root', 'email' => 'root@gov.test', 'password' => 'password123']),
        'gov.test');
    $token = 'Bearer '.json_decode($register->body, true)['token'];

    // Unauthenticated → 401 on every governance route.
    expect($kernel->handle('GET', '/api/p2p/governance/revocations', '', 'gov.test')->status)->toBe(401);
    expect($kernel->handle('POST', '/api/p2p/governance/revoke', '{"key_id":"pk:x"}', 'gov.test')->status)->toBe(401);

    // Operator revoke → listed → unrevoke.
    $rev = $kernel->handle('POST', '/api/p2p/governance/revoke',
        json_encode(['key_id' => 'pk:ed25519:dead', 'reason' => 'test']), 'gov.test', [], null, $token);
    expect($rev->status)->toBe(200);

    $list = json_decode($kernel->handle('GET', '/api/p2p/governance/revocations', '', 'gov.test', [], null, $token)->body, true);
    expect(collect($list['revocations'])->firstWhere('key_id', 'pk:ed25519:dead')['source'])->toBe('operator');

    $un = $kernel->handle('POST', '/api/p2p/governance/unrevoke',
        json_encode(['key_id' => 'pk:ed25519:dead']), 'gov.test', [], null, $token);
    expect(json_decode($un->body, true)['unrevoked'])->toBeTrue();

    // Missing key_id → 422.
    expect($kernel->handle('POST', '/api/p2p/governance/revoke', '{}', 'gov.test', [], null, $token)->status)->toBe(422);
});
