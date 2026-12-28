<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Gossip;

use GuzzleHttp\Client;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;
use Psr\Log\LoggerInterface;
use TendrilMesh\Core\Gossip\GossipMessage;
use TendrilMesh\Core\Gossip\GossipValidator;
use TendrilMesh\Core\Identity\CanonicalJson;
use TendrilMesh\Core\Identity\PeerAttestation;
use TendrilMesh\Core\Identity\PeerBoxKey;
use TendrilMesh\Core\Identity\PeerSigningKey;
use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Identity\NodeIdentity;
use TendrilMesh\Node\Identity\PeerIdentityRegistry;
use TendrilMesh\Node\Replication\ReplicatedRecord;

/**
 * Node-side gossip participation. Uses the framework-agnostic tendrilmesh-core
 * GossipMessage + GossipValidator for message shape/signing/validation, and
 * Guzzle for the actual peer HTTP transport.
 *
 * Dedup and outbound delivery state live in GossipStore (W.2) when one is
 * configured — durable across restarts. Without a store the client falls
 * back to an in-memory seen-set and fire-and-forget fan-out (test mode).
 */
final class GossipClient
{
    private GossipValidator $validator;

    /** @var array<string, int> messageId => expiry timestamp (fallback only) */
    private array $seen = [];

    /**
     * @param  (callable(string): array<int, string>)|null  $mailboxRelayResolver
     *                                                                             W.2.0 multi-hop mail: given the sender's peer id, returns
     *                                                                             candidate relay base URLs (fresh known peers). Null disables
     *                                                                             relaying — not-for-us mail quarantines as before.
     */
    public function __construct(
        private readonly NodeConfig $config,
        private readonly Client $http,
        private readonly LoggerInterface $logger,
        private readonly ?GossipStore $store = null,
        private readonly NodeIdentity|PeerIdentityRegistry|null $identity = null,
        private readonly ?\Closure $mailboxRelayResolver = null,
    ) {
        $this->validator = new GossipValidator($config->signingKey);
    }

    /**
     * Build, sign, and fan a peer_discovery message to a set of peer URLs.
     *
     * @param  array<int, string>  $peerUrls
     * @param  array<int, string>  $knownPeerIds
     * @param  float  $reputationScore  self-reported mesh reputation —
     *                                  receivers use it as the per-relationship "estimation" that
     *                                  drives automatic trust
     * @return int peers successfully contacted
     */
    public function announce(array $peerUrls, array $knownPeerIds, string $reputationToken, float $reputationScore = 0.0, array $trustedPeers = [], ?array $issuerAttestation = null): int
    {
        if (! $this->config->meshEnabled) {
            return 0;
        }

        $timestamp = time();
        $id = GossipMessage::generateId(
            GossipMessage::TYPE_PEER_DISCOVERY,
            $this->config->publicKey,
            $timestamp,
            bin2hex(random_bytes(8))
        );

        $payload = [
            'location' => $this->config->address,
            'known_peers' => $knownPeerIds,
            'reputation_score' => $reputationScore,
            'trusted_peers' => $trustedPeers,
        ];
        // W.1: advertise this node's per-peer identity (public key ids +
        // attestation claims only — never secret material).
        if ($this->identity() !== null) {
            $payload['identity'] = $this->identity()?->publicDocument();
            // W.5: service capabilities ride the signed attestation —
            // capability discovery is evidence for routing, and the
            // signature binds the claim to this peer_id.
            $payload['attestation'] = $this->identity()?->attestation(
                array_values(array_unique(array_merge(['tm.gossip/1'], $this->config->meshCapabilities)))
            );
        }
        // W.1.1: a trusted-issuer attestation obtained out-of-band —
        // receivers verify it self-contained and record it mesh-wide.
        if ($issuerAttestation !== null) {
            $payload['issuer_attestation'] = $issuerAttestation;
        }

        $message = GossipMessage::create(
            GossipMessage::TYPE_PEER_DISCOVERY,
            $this->config->publicKey,
            $payload,
            $timestamp,
            $id,
            $reputationToken
        );
        // W.1 dual-sign: per-peer ed25519 signature first (covers origin
        // content, not hop bookkeeping), then the shared HMAC covers the
        // whole envelope including peer_sig — legacy peers still verify.
        if (($identity = $this->identity()) !== null) {
            $message['peer_sig'] = GossipValidator::signPeer($identity->signingKey(), $message);
        }
        $message['signature'] = $this->validator->sign($message);

        if ($this->store !== null) {
            // Durable path: enqueue per-target obligations, then attempt
            // immediate delivery. Unreachable peers retry via drainOutbound.
            $this->store->enqueue($message, $peerUrls);

            return $this->drainOutbound();
        }

        return $this->fanOut($message, $peerUrls);
    }

    /**
     * Receive an incoming gossip message: validate, dedup, and report acceptance.
     *
     * @param  array<string, mixed>  $message
     * @return array{accepted: bool, reason: string|null, peer_signature?: string}
     */
    public function receive(array $message): array
    {
        if (! $this->config->meshEnabled) {
            return ['accepted' => false, 'reason' => 'mesh_disabled'];
        }

        $check = $this->checkEnvelope($message);
        if (! $check['ok']) {
            return ['accepted' => false, 'reason' => $check['reason'], 'peer_signature' => $check['peer_signature']];
        }

        $this->markSeen((string) $message['message_id'], isset($message['from_peer_id']) ? (string) $message['from_peer_id'] : null);

        return ['accepted' => true, 'reason' => null, 'peer_signature' => $check['peer_signature']];
    }

    /**
     * Receive an addressed mailbox message (W.2): same envelope checks
     * as gossip, plus recipient matching, then durable inbox storage.
     * "accepted" here means durably stored in the inbox — still not
     * application delivery (MeshRuntime §4.3).
     *
     * @param  array<string, mixed>  $message
     * @return array{accepted: bool, reason: string|null, peer_signature?: string}
     */
    public function receiveMailbox(array $message): array
    {
        if (! $this->config->meshEnabled) {
            return ['accepted' => false, 'reason' => 'mesh_disabled'];
        }
        if ($this->store === null) {
            return ['accepted' => false, 'reason' => 'mailbox_unavailable'];
        }

        $check = $this->checkEnvelope($message);
        if (! $check['ok']) {
            return ['accepted' => false, 'reason' => $check['reason'], 'peer_signature' => $check['peer_signature']];
        }

        $to = $message['payload']['to'] ?? null;
        if (! is_string($to)) {
            $this->store->quarantine($message, 'mailbox_not_for_us');

            return ['accepted' => false, 'reason' => 'Not addressed to this node', 'peer_signature' => $check['peer_signature']];
        }
        // Xylem device peers: mail addressed to a sponsored device id
        // is stored for pull delivery — the node is only a mailbox
        // custodian, not the recipient.
        $deviceAddressed = $this->store->isSponsoredDevice($to);
        if (! $deviceAddressed && ! $this->acceptsRecipient($to)) {
            // W.2.0 multi-hop: verified mail not addressed to us may
            // still be forwardable — epidemic relay, hop-bounded, and
            // never stored in an intermediate inbox (relay ≠ delivery).
            if ($this->relayMailbox($message)) {
                return ['accepted' => true, 'reason' => 'relayed', 'peer_signature' => $check['peer_signature'], 'relayed' => true];
            }
            $this->store->quarantine($message, 'mailbox_not_for_us');

            return ['accepted' => false, 'reason' => 'Not addressed to this node', 'peer_signature' => $check['peer_signature']];
        }

        // W.2.1 application ack: a transport receipt for a message this
        // node originated — updates the outbound row, never enters the
        // application inbox, and is never itself acked.
        $ackOf = $message['payload']['ack_of'] ?? null;
        if (is_string($ackOf) && $ackOf !== '') {
            $this->markSeen((string) $message['message_id'], isset($message['from_peer_id']) ? (string) $message['from_peer_id'] : null);
            $this->store->markMailboxAppAcked($ackOf);

            return ['accepted' => true, 'reason' => 'ack', 'peer_signature' => $check['peer_signature']];
        }

        // Open sealed bodies before they reach the inbox — the durable
        // store holds plaintext for the local application only. Device-
        // addressed mail stays sealed: the custodian node holds no key
        // for it; the device opens it after pulling.
        $body = $message['payload']['body'] ?? null;
        if (! $deviceAddressed && is_array($body) && ($body['encoding'] ?? null) === 'sealed') {
            $opened = $this->openSealedBody($body);
            if ($opened === null) {
                $this->store->quarantine($message, 'mailbox_undecryptable');

                return ['accepted' => false, 'reason' => 'Undecryptable mailbox body', 'peer_signature' => $check['peer_signature']];
            }
            $message['payload']['body'] = $opened;
        }

        // W.2.2 admission caps: an authentic peer can still flood the
        // inbox — bound per-sender and total pending rows. Checked
        // before markSeen so retries succeed once backlog drains;
        // over-quota mail is refused, never quarantined (not poison).
        $fromPeer = isset($message['from_peer_id'])
            ? (string) $message['from_peer_id'] : '';
        $admission = $this->store->inboxAdmission($fromPeer);
        if ($admission !== null) {
            return ['accepted' => false, 'reason' => $admission, 'peer_signature' => $check['peer_signature']];
        }

        $this->markSeen((string) $message['message_id'], $fromPeer !== '' ? $fromPeer : null);
        $stored = $this->store->inboxStore($message);

        return [
            'accepted' => $stored,
            'reason' => $stored ? null : 'duplicate',
            'peer_signature' => $check['peer_signature'],
        ];
    }

    /**
     * Queue + attempt delivery of an addressed mailbox message to the
     * given peer base URLs. No gossip fan-out — direct store-and-forward.
     *
     * @param  array<int, string>  $targetUrls  resolved peer base URLs
     * @return int peers that accepted (durably stored in their inbox)
     */
    public function sendMailbox(string $to, array $body, array $targetUrls, ?string $ackOf = null): int
    {
        if (! $this->config->meshEnabled || $this->store === null || $targetUrls === []) {
            return 0;
        }

        $timestamp = time();
        $id = GossipMessage::generateId(
            GossipMessage::TYPE_MAILBOX,
            $this->config->publicKey,
            $timestamp,
            bin2hex(random_bytes(8))
        );
        // Recipient-only encryption (W.1): when the peer's advertised
        // X25519 box key is known, seal the body — relays and inbox
        // stores see ciphertext, never plaintext (MeshRuntime §5).
        $bodyPayload = $body;
        $boxKeyId = $this->store?->boxKeyForPeer($to);
        $boxPublicKey = is_string($boxKeyId) ? PeerBoxKey::publicKeyFromKeyId($boxKeyId) : null;
        if ($boxPublicKey !== null) {
            $sealed = PeerBoxKey::sealTo((string) json_encode($body, JSON_THROW_ON_ERROR), $boxPublicKey);
            $bodyPayload = [
                'encoding' => 'sealed',
                'box_key_id' => $boxKeyId,
                'ciphertext' => PeerSigningKey::base64UrlEncode($sealed),
            ];
        }

        $payload = ['to' => $to, 'body' => $bodyPayload];
        if ($ackOf !== null && $ackOf !== '') {
            $payload['ack_of'] = $ackOf;
        }
        $message = GossipMessage::create(
            GossipMessage::TYPE_MAILBOX,
            $this->config->publicKey,
            $payload,
            $timestamp,
            $id,
            ''
        );
        $message['ttl'] = GossipMessage::MAILBOX_TTL;
        if (($identity = $this->identity()) !== null) {
            $message['peer_sig'] = GossipValidator::signPeer($identity->signingKey(), $message);
        }
        $message['signature'] = $this->validator->sign($message);
        // Origin marks its own id seen: relay copies that loop back are
        // rejected as duplicates instead of re-flooding the mesh.
        $this->markSeen($id, $this->config->publicKey);

        $this->store->enqueueMailbox($message, $targetUrls);

        return $this->drainMailbox();
    }

    /**
     * Drain due mailbox outbound rows — direct POST to each peer's
     * /api/p2p/mailbox. Returns count durably accepted: a `relayed`
     * response means custody transferred to that peer's outbound
     * queue, which satisfies this row's delivery obligation.
     */
    public function drainMailbox(int $limit = 25): int
    {
        if (! $this->config->meshEnabled || $this->store === null) {
            return 0;
        }

        $delivered = 0;
        foreach ($this->store->dueMailbox($limit) as $row) {
            $message = json_decode($row['payload'], true);
            if (! is_array($message)) {
                $this->store->markMailboxDeadLetter($row['id'], 'corrupt_payload');

                continue;
            }
            try {
                $response = $this->http->post(
                    "{$row['target_url']}/api/p2p/mailbox",
                    ['json' => $message, 'timeout' => 5, 'connect_timeout' => 2]
                );
                $body = json_decode((string) $response->getBody(), true);
                if ($response->getStatusCode() < 400 && ($body['accepted'] ?? false)) {
                    $this->store->markMailboxDelivered($row['id']);
                    $delivered++;
                } else {
                    $this->store->markMailboxFailed($row['id'], 'rejected:'.($body['reason'] ?? 'unknown'), (int) ($message['ttl'] ?? GossipMessage::MAILBOX_TTL), (int) ($message['timestamp'] ?? time()));
                }
            } catch (\Throwable $e) {
                $this->store->markMailboxFailed($row['id'], $e->getMessage(), (int) ($message['ttl'] ?? GossipMessage::MAILBOX_TTL), (int) ($message['timestamp'] ?? time()));
            }
        }

        return $delivered;
    }

    /**
     * W.2.0 multi-hop relay: forward a verified not-for-us mailbox
     * message onward through known peers. Hop-increment + HMAC re-sign
     * via forwardedPayload; peer_sig stays the origin's. Bounded by
     * MAX_HOPS and FAN_OUT, health-ranked targets, durable enqueue —
     * the relay takes custody, it does not deliver.
     */
    private function relayMailbox(array $message): bool
    {
        $forwarded = $this->forwardedPayload($message);
        if ($forwarded === null || $this->store === null || $this->mailboxRelayResolver === null) {
            return false;
        }
        $excludePeer = isset($message['from_peer_id']) ? (string) $message['from_peer_id'] : '';
        $candidates = ($this->mailboxRelayResolver)($excludePeer);
        $targets = array_slice($this->store->rankTargets($candidates), 0, GossipMessage::FAN_OUT);
        if ($targets === []) {
            return false;
        }
        if ($this->store->enqueueMailbox($forwarded, $targets) === 0) {
            return false;
        }
        $this->markSeen((string) $message['message_id'], $excludePeer !== '' ? $excludePeer : null);
        $this->drainMailbox();

        return true;
    }

    /**
     * Pending inbox messages for the local application, and consume.
     *
     * @return array<int, array<string, mixed>>
     */
    public function inboxPending(int $limit = 50): array
    {
        return $this->store?->inboxPending($limit) ?? [];
    }

    public function inboxConsume(string $messageId): bool
    {
        return $this->store?->inboxConsume($messageId) ?? false;
    }

    /** Fetch a still-new inbox message's decoded payload (pre-consume). */
    public function inboxMessage(string $messageId): ?array
    {
        return $this->store?->inboxMessage($messageId);
    }

    /**
     * Xylem device peers (Workstream S): sponsor a device-held peer id
     * for pull-based mail delivery. Only reachable when the node opted
     * into devicePeers — callers must authenticate the device key first.
     */
    public function attachDevice(string $peerId, string $keyId): array
    {
        if ($this->store === null || ! $this->config->devicePeers) {
            return ['ok' => false, 'reason' => 'device_peers_disabled'];
        }
        $this->store->sponsorDevice($peerId, $keyId);

        return ['ok' => true, 'peer_id' => $peerId];
    }

    /**
     * Pull pending inbox rows addressed to a sponsored device peer.
     * With $consume the rows transition to 'consumed' — callers should
     * send application acks for consumed messages like the admin
     * consume endpoint does.
     *
     * @return array{ok: bool, reason: string|null, messages: array<int, array<string, mixed>>, consumed: int}
     */
    public function pullDeviceInbox(string $peerId, string $keyId, bool $consume = false, int $limit = 50): array
    {
        if ($this->store === null || ! $this->config->devicePeers) {
            return ['ok' => false, 'reason' => 'device_peers_disabled', 'messages' => [], 'consumed' => 0];
        }
        // Pull is only for devices that attached first — an
        // authenticated-but-unsponsored key gets nothing.
        if (! $this->store->isSponsoredDevice($peerId)) {
            return ['ok' => false, 'reason' => 'not_sponsored', 'messages' => [], 'consumed' => 0];
        }
        $this->store->sponsorDevice($peerId, $keyId);
        $messages = $this->store->deviceInboxPending($peerId, $limit);
        $consumed = 0;
        if ($consume) {
            $consumed = $this->store->inboxConsumeIds(
                array_map(static fn (array $m): string => (string) $m['message_id'], $messages)
            );
        }

        return ['ok' => true, 'reason' => null, 'messages' => $messages, 'consumed' => $consumed];
    }

    /** @return array{outbound_queued: int, outbound_dead_letter: int, inbox_new: int} */
    public function mailboxStats(): array
    {
        return $this->store?->mailboxStats() ?? ['outbound_queued' => 0, 'outbound_dead_letter' => 0, 'inbox_new' => 0];
    }

    /** Look up recorded peer key evidence by peer signing key id. */
    public function peerKey(string $keyId): ?array
    {
        return $this->store?->peerKey($keyId);
    }

    /**
     * W.1.1 trusted-issuer attestation intake: verify a PeerAttestation
     * document and, when its issuer is in trusted_attesters, record it
     * (plus any recovery_of succession) durably. Self-contained — the
     * signature covers the claims, so relayed copies verify anywhere.
     *
     * @return string|null 'trusted' | 'untrusted' | 'invalid:…' | null (no store)
     */
    public function recordPeerAttestation(array $attestation): ?string
    {
        if ($this->store === null) {
            return null;
        }
        $result = PeerAttestation::verify($attestation);
        if (! $result['valid']) {
            return 'invalid:'.$result['error'];
        }
        $issuer = $attestation['issuer'] ?? [];
        $issuerKeyId = is_array($issuer) ? (string) ($issuer['key_id'] ?? '') : '';
        if ($issuerKeyId === '' || ! in_array($issuerKeyId, $this->config->trustedAttesters, true)) {
            return 'untrusted';
        }
        $this->store->recordAttestation($attestation);
        // W.1.2: recovery_of (extra claim merged at top level) records
        // that this attested peer_id succeeds the named retired key.
        $recoveryOf = $attestation['recovery_of'] ?? null;
        if (is_string($recoveryOf) && $recoveryOf !== '' && $recoveryOf !== ($attestation['peer_id'] ?? null)) {
            $this->store->recordRecovery(
                (string) $attestation['peer_id'], $recoveryOf, $issuerKeyId, (int) ($attestation['exp'] ?? 0)
            );
        }

        return 'trusted';
    }

    /** @return array<int, array<string, mixed>> */
    public function attestations(): array
    {
        return $this->store?->attestations() ?? [];
    }

    /** @return array<int, array<string, mixed>> */
    public function recoveries(): array
    {
        return $this->store?->recoveries() ?? [];
    }

    /** Unexpired successor peer_id for a retired/compromised id. */
    public function successorFor(string $oldPeerId): ?string
    {
        return $this->store?->successorFor($oldPeerId);
    }

    /** Is $oldPeerId a recorded unexpired predecessor of $newPeerId? */
    public function hasRecovery(string $oldPeerId, string $newPeerId): bool
    {
        return $this->store?->hasRecovery($oldPeerId, $newPeerId) ?? false;
    }

    // ---- governance / revocations (W.7.0) ---------------------------------

    /**
     * Operator revocation — a sovereign local decision. Enforced here,
     * never accepted from the wire, and deliberately NOT gossiped:
     * each node decides which keys it refuses to trust.
     */
    public function revokePeerKeyLocal(string $keyId, string $reason = ''): void
    {
        $this->store?->revokeKey($keyId, null, $reason !== '' ? $reason : null, 'operator');
    }

    /** Operator correction path — lift a local revocation. */
    public function unrevokePeerKeyLocal(string $keyId): bool
    {
        return $this->store !== null && $this->store->unrevokeKey($keyId);
    }

    /** @return array<int, array<string, mixed>> */
    public function revocations(): array
    {
        return $this->store?->revocations() ?? [];
    }

    /**
     * Broadcast a key-revocation claim on the governance carrier
     * (config_update + payload.governance, schema mesh.governance/1).
     * The claim is honored by receivers only when self-authenticating
     * (target == signing key) or when the signing key is one of their
     * configured governance authorities.
     *
     * @param  array<int, string>  $peerUrls
     * @return int peers the claim was queued/delivered to
     */
    public function sendKeyRevocation(string $targetKeyId, string $reason, array $peerUrls, ?PeerSigningKey $signingKey = null, ?array $delegation = null): int
    {
        if (! $this->config->meshEnabled || $this->store === null || $peerUrls === []) {
            return 0;
        }
        $identity = $this->identity();
        if ($identity === null) {
            return 0;
        }
        $signing = $signingKey ?? $identity->signingKey();

        $timestamp = time();
        $message = GossipMessage::create(
            GossipMessage::TYPE_CONFIG_UPDATE,
            $this->config->publicKey,
            ['governance' => [
                'schema' => 'mesh.governance/1',
                'action' => 'revoke_key',
                'key_id' => $targetKeyId,
                'reason' => $reason,
                'issuer' => $signing->keyId(),
                'delegation' => $delegation,
            ]],
            $timestamp,
            GossipMessage::generateId(
                GossipMessage::TYPE_CONFIG_UPDATE,
                $this->config->publicKey,
                $timestamp,
                bin2hex(random_bytes(8))
            ),
            ''
        );
        // Revocations should outlive routine gossip — a key retired
        // today must stay dead across the mesh's multi-day partitions.
        $message['ttl'] = 2592000;
        $message['peer_sig'] = GossipValidator::signPeer($signing, $message);
        $message['signature'] = $this->validator->sign($message);
        $this->markSeen((string) $message['message_id'], $this->config->publicKey);

        $this->store->enqueue($message, $peerUrls);

        return $this->drainOutbound();
    }

    /**
     * Retire one of this node's own signing keys mesh-wide: the key
     * itself signs the claim (proof of possession — covers the
     * rotation grace window, where the outgoing key can still sign).
     * Applied locally first so our own envelopes die immediately.
     *
     * @param  array<int, string>  $peerUrls
     * @return array{ok: bool, sent?: int, error?: string}
     */
    public function retireOwnKey(string $keyId, string $reason, array $peerUrls): array
    {
        $identity = $this->identity();
        $signing = $identity?->signingKeyFor($keyId);
        if ($identity === null || $signing === null) {
            return ['ok' => false, 'error' => 'not_own_key'];
        }
        $this->store?->revokeKey($keyId, $identity->peerId(), $reason !== '' ? $reason : null, 'self', $signing->keyId());
        $sent = $this->sendKeyRevocation($keyId, $reason, $peerUrls, $signing);

        return ['ok' => true, 'sent' => $sent];
    }

    /**
     * Classify a revocation claim's authority: 'self' when the target
     * is the signing key itself (proof of possession), 'authority'
     * when the signer is a configured governance authority, else null.
     * Relayed copies keep the original peer_sig, so multi-hop claims
     * are honored wherever the issuer is trusted — never
     * re-attributed to the forwarder.
     */
    private function governanceSource(string $targetKeyId, string $sigKeyId): ?string
    {
        if ($targetKeyId === $sigKeyId) {
            return 'self';
        }
        if (in_array($sigKeyId, $this->config->governanceAuthorities, true)) {
            return 'authority';
        }

        return null;
    }

    /**
     * W.7.6 delegation chains: a governance claim may carry an
     * embedded mesh.delegation/1 grant — {claims, issuer, sig} where
     * claims name the delegate (must be this claim's signing key),
     * the allowed actions, and an expiry; issuer must be a
     * configured governance authority other than the delegate.
     * Verified self-contained from the key id's embedded public
     * key, so it survives multi-hop relay unchanged. Returns
     * 'delegated' or null.
     */
    private function delegatedSource(array $gov, string $action, string $sigKeyId): ?string
    {
        $delegation = $gov['delegation'] ?? null;
        if (! is_array($delegation)) {
            return null;
        }
        $claims = $delegation['claims'] ?? null;
        $issuer = $delegation['issuer'] ?? null;
        $sig = $delegation['sig'] ?? null;
        if (! is_array($claims) || ! is_string($issuer) || $issuer === ''
            || ! is_string($sig) || $sig === '') {
            return null;
        }
        if ($issuer === $sigKeyId
            || ! in_array($issuer, $this->config->governanceAuthorities, true)) {
            return null;
        }
        if (($claims['schema'] ?? null) !== 'mesh.delegation/1'
            || ($claims['delegate'] ?? null) !== $sigKeyId
            || ! isset($claims['expires_at'])
            || (int) $claims['expires_at'] <= time()
            || ! is_array($claims['actions'] ?? null)
            || ! in_array($action, $claims['actions'], true)) {
            return null;
        }
        $publicKey = PeerSigningKey::publicKeyFromKeyId($issuer);
        $signature = $publicKey === null ? null : PeerSigningKey::base64UrlDecode($sig);
        if ($signature === null) {
            return null;
        }

        return PeerSigningKey::verify(
            CanonicalJson::encode($claims), $signature, $publicKey
        ) ? 'delegated' : null;
    }

    /**
     * W.7.6: mint a mesh.delegation/1 grant authorizing $delegateKeyId
     * to issue the given governance actions until expiry. Shared
     * with the delegate out-of-band; they embed it as
     * payload.governance.delegation on their claims.
     *
     * @param  array<int, string>  $actions  e.g. ['revoke_key','sanction_peer']
     * @return array{claims: array<string, mixed>, issuer: string, sig: string}|null
     */
    public function issueDelegation(string $delegateKeyId, array $actions, int $ttlSeconds = 86400, ?PeerSigningKey $signingKey = null): ?array
    {
        $identity = $this->identity();
        if ($identity === null || $delegateKeyId === '' || $actions === [] || $ttlSeconds <= 0) {
            return null;
        }
        $signing = $signingKey ?? $identity->signingKey();
        $timestamp = time();
        $claims = [
            'schema' => 'mesh.delegation/1',
            'delegate' => $delegateKeyId,
            'actions' => array_values($actions),
            'expires_at' => $timestamp + $ttlSeconds,
            'issued_at' => $timestamp,
        ];

        return [
            'claims' => $claims,
            'issuer' => $signing->keyId(),
            'sig' => PeerSigningKey::base64UrlEncode(
                $signing->sign(CanonicalJson::encode($claims))
            ),
        ];
    }

    // ---- peer sanctions (W.7.2) ---------------------------------------------

    /**
     * Operator sanction — a sovereign local decision, same posture as
     * operator revocation: enforced here, never wire-accepted, never
     * auto-gossiped.
     */
    public function sanctionPeerLocal(string $peer, string $reason = ''): void
    {
        $this->store?->sanctionPeer($peer, $reason !== '' ? $reason : null, 'operator');
    }

    /** Operator correction path — lift a local sanction. */
    public function unsanctionPeerLocal(string $peer): bool
    {
        return $this->store !== null && $this->store->unsanctionPeer($peer);
    }

    /** @return array<int, array<string, mixed>> */
    public function sanctions(): array
    {
        return $this->store?->sanctions() ?? [];
    }

    /**
     * W.7.5 remediation evidence — everything durably observed
     * about a peer label or key id.
     *
     * @return array<string, mixed>
     */
    public function peerImpact(string $peer): array
    {
        return $this->store?->peerImpact($peer) ?? ['peer' => $peer];
    }

    // ---- signed policy rollout (W.8.0) -------------------------------------

    /** W.9.0 gossip-plane health aggregate for the mesh-health endpoint. */
    public function meshHealth(): array
    {
        return $this->store?->meshHealth() ?? [];
    }

    /** W.3.0 relay selection: order targets by observed delivery health. */
    public function rankPeerUrls(array $urls): array
    {
        return $this->store?->rankTargets($urls) ?? $urls;
    }

    /** @return array<int, array<string, mixed>> */
    public function policies(): array
    {
        return $this->store?->policies() ?? [];
    }

    /** @return array<int, array<string, mixed>> */
    public function policyHistory(string $name): array
    {
        return $this->store?->policyHistory($name) ?? [];
    }

    /** Active policy value decoded, or null. */
    public function policyValue(string $name): mixed
    {
        return $this->store?->policyValue($name);
    }

    /** Operator-set local policy — version bumps locally, never wire. */
    public function setLocalPolicy(string $name, array $value): string
    {
        try {
            $json = CanonicalJson::encode($value);
        } catch (\Throwable) {
            return 'invalid';
        }

        return $this->store?->setLocalPolicy($name, $json) ?? 'unavailable';
    }

    /** Operator rollback — restores the previous archived version. */
    public function rollbackPolicyLocal(string $name): bool
    {
        return $this->store !== null && $this->store->rollbackPolicy($name);
    }

    /**
     * Broadcast a mesh.policy/1 publish claim. Version is explicit —
     * concurrent publishers at the same version surface as conflicts
     * at receivers (by design, never silently resolved).
     *
     * @param  array<string, mixed>  $value
     * @param  array<int, string>  $peerUrls
     * @return int peers the claim was queued/delivered to
     */
    public function sendPolicyClaim(string $name, int $version, array $value, array $peerUrls, ?int $effectiveAt = null, ?PeerSigningKey $signingKey = null): int
    {
        if (! $this->config->meshEnabled || $this->store === null || $peerUrls === []) {
            return 0;
        }
        $identity = $this->identity();
        if ($identity === null) {
            return 0;
        }
        $signing = $signingKey ?? $identity->signingKey();

        $gov = [
            'schema' => 'mesh.governance/1',
            'action' => 'publish_policy',
            'policy' => $name,
            'version' => $version,
            'value' => $value,
            'effective_at' => $effectiveAt,
            'issuer' => $signing->keyId(),
        ];
        $timestamp = time();
        $message = GossipMessage::create(
            GossipMessage::TYPE_CONFIG_UPDATE,
            $this->config->publicKey,
            ['governance' => $gov],
            $timestamp,
            GossipMessage::generateId(
                GossipMessage::TYPE_CONFIG_UPDATE,
                $this->config->publicKey,
                $timestamp,
                bin2hex(random_bytes(8))
            ),
            ''
        );
        $message['ttl'] = 2592000;
        $message['peer_sig'] = GossipValidator::signPeer($signing, $message);
        $message['signature'] = $this->validator->sign($message);
        $this->markSeen((string) $message['message_id'], $this->config->publicKey);

        $this->store->enqueue($message, $peerUrls);

        return $this->drainOutbound();
    }

    /**
     * Broadcast a peer-sanction claim on the governance carrier.
     * Authority-only by design — receivers honor it only when the
     * signing key is one of their configured governance authorities.
     *
     * @param  array<int, string>  $peerUrls
     * @return int peers the claim was queued/delivered to
     */
    public function sendPeerSanction(string $peer, string $reason, array $peerUrls, ?PeerSigningKey $signingKey = null, ?array $delegation = null): int
    {
        if (! $this->config->meshEnabled || $this->store === null || $peerUrls === []) {
            return 0;
        }
        $identity = $this->identity();
        if ($identity === null) {
            return 0;
        }
        $signing = $signingKey ?? $identity->signingKey();

        $timestamp = time();
        $message = GossipMessage::create(
            GossipMessage::TYPE_CONFIG_UPDATE,
            $this->config->publicKey,
            ['governance' => [
                'schema' => 'mesh.governance/1',
                'action' => 'sanction_peer',
                'peer' => $peer,
                'reason' => $reason,
                'issuer' => $signing->keyId(),
                'delegation' => $delegation,
            ]],
            $timestamp,
            GossipMessage::generateId(
                GossipMessage::TYPE_CONFIG_UPDATE,
                $this->config->publicKey,
                $timestamp,
                bin2hex(random_bytes(8))
            ),
            ''
        );
        $message['ttl'] = 2592000;
        $message['peer_sig'] = GossipValidator::signPeer($signing, $message);
        $message['signature'] = $this->validator->sign($message);
        $this->markSeen((string) $message['message_id'], $this->config->publicKey);

        $this->store->enqueue($message, $peerUrls);

        return $this->drainOutbound();
    }

    /**
     * Receive a governance claim (config_update carrying
     * payload.governance). Envelope checks are identical to gossip —
     * a claim from a revoked key never lands. Honored claims
     * (self-revocation or configured-authority) apply to the durable
     * revocation list and relay onward; unauthorized claims are
     * accepted-but-ignored and never amplified.
     *
     * @param  array<string, mixed>  $message
     * @param  array<int, string>  $relayUrls  peers to re-enqueue honored claims to
     * @return array{accepted: bool, reason: ?string, applied: bool, detail?: string, peer_signature?: string}
     */
    public function receiveGovernance(array $message, array $relayUrls = []): array
    {
        if (! $this->config->meshEnabled) {
            return ['accepted' => false, 'reason' => 'mesh_disabled', 'applied' => false];
        }
        if ($this->store === null) {
            return ['accepted' => false, 'reason' => 'governance_unavailable', 'applied' => false];
        }
        // W.8.0: staged-rollout sweep rides governance traffic.
        $this->store->activateDuePolicies();

        $check = $this->checkEnvelope($message);
        if (! $check['ok']) {
            return ['accepted' => false, 'reason' => $check['reason'], 'applied' => false, 'peer_signature' => $check['peer_signature']];
        }
        $this->markSeen(
            (string) $message['message_id'],
            isset($message['from_peer_id']) ? (string) $message['from_peer_id'] : null
        );

        $sigKeyId = (string) ($message['peer_sig']['key_id'] ?? '');
        $gov = $message['payload']['governance'] ?? null;
        $applied = false;
        $detail = 'ignored';

        $govOk = is_array($gov)
            && ($gov['schema'] ?? null) === 'mesh.governance/1'
            && is_string($gov['issuer'] ?? null)
            && $gov['issuer'] === $sigKeyId
            && $sigKeyId !== '';
        $action = is_array($gov) ? ($gov['action'] ?? null) : null;

        // Decide honorability first — W.7.4 rate-limits honored
        // claims per issuer before either store write or relay.
        $honor = null; // 'self'|'authority'|'delegated' + apply data
        if ($govOk && $action === 'revoke_key'
            && is_string($gov['key_id'] ?? null) && $gov['key_id'] !== '') {
            // W.7.6: direct authority fails → try an embedded
            // mesh.delegation/1 chain (claim-level signature).
            $source = $this->governanceSource($gov['key_id'], $sigKeyId)
                ?? $this->delegatedSource($gov, 'revoke_key', $sigKeyId);
            if ($source !== null) {
                $honor = ['kind' => 'revoke_key', 'source' => $source, 'key_id' => $gov['key_id']];
            }
        } elseif ($govOk && $action === 'publish_policy'
            && is_string($gov['policy'] ?? null) && $gov['policy'] !== ''
            && strlen($gov['policy']) <= 128
            && isset($gov['version']) && is_numeric($gov['version'])
            && (int) $gov['version'] >= 1
            && is_array($gov['value'] ?? null)) {
            // W.8.0 signed policy rollout — authority or delegated.
            $source = in_array($sigKeyId, $this->config->governanceAuthorities, true)
                ? 'authority'
                : $this->delegatedSource($gov, 'publish_policy', $sigKeyId);
            // A key can't delegate-publish a policy naming itself as
            // issuer-confusion; issuer binding is already enforced
            // by $govOk (issuer == signing key).
            if ($source !== null) {
                $honor = [
                    'kind' => 'publish_policy', 'source' => $source,
                    'policy' => $gov['policy'], 'version' => (int) $gov['version'],
                    'value' => $gov['value'],
                    'effective_at' => isset($gov['effective_at']) && is_numeric($gov['effective_at'])
                        ? (int) $gov['effective_at'] : null,
                ];
            }
        } elseif ($govOk && $action === 'sanction_peer'
            && is_string($gov['peer'] ?? null) && $gov['peer'] !== '') {
            // Peer sanctions need authority — direct or delegated;
            // there is no self-sanction (a peer blocking itself is
            // meaningless) and relayed copies keep the original
            // issuer binding.
            $source = in_array($sigKeyId, $this->config->governanceAuthorities, true)
                ? 'authority'
                : $this->delegatedSource($gov, 'sanction_peer', $sigKeyId);
            if ($source !== null) {
                $honor = ['kind' => 'sanction_peer', 'source' => $source, 'peer' => $gov['peer']];
            }
        }

        if ($honor !== null) {
            if (! $this->store->governanceRateOk($sigKeyId)) {
                // W.7.4 abuse control: issuer over budget — accept the
                // envelope but don't apply or amplify.
                $detail = 'rate_limited';
            } else {
                $reason = isset($gov['reason']) && is_string($gov['reason']) ? $gov['reason'] : null;
                if ($honor['kind'] === 'publish_policy') {
                    // W.8.0: versioned apply — stale/conflict/
                    // duplicate are surfaced via detail, never
                    // applied or relayed.
                    $outcome = $this->store->applyPolicy(
                        $honor['policy'],
                        $honor['version'],
                        CanonicalJson::encode($honor['value']),
                        json_encode($gov) ?: null,
                        $sigKeyId,
                        $honor['source'],
                        $honor['effective_at']
                    );
                    if ($outcome === 'applied' || $outcome === 'pending') {
                        $this->store->logGovernanceClaim($sigKeyId, (string) $action);
                        $applied = true;
                        $detail = $honor['source'];
                    } else {
                        $detail = $outcome;
                    }
                } else {
                    if ($honor['kind'] === 'revoke_key') {
                        $this->store->revokeKey($honor['key_id'], $sigKeyId, $reason, $honor['source'], $sigKeyId);
                    } else {
                        $this->store->sanctionPeer($honor['peer'], $reason, $honor['source'], $sigKeyId);
                    }
                    $this->store->logGovernanceClaim($sigKeyId, (string) $action);
                    $applied = true;
                    $detail = $honor['source'];
                }
            }
        } elseif ($govOk && (
            ($action === 'revoke_key' && is_string($gov['key_id'] ?? null) && $gov['key_id'] !== '')
            || ($action === 'sanction_peer' && is_string($gov['peer'] ?? null) && $gov['peer'] !== '')
            || ($action === 'publish_policy' && is_string($gov['policy'] ?? null) && $gov['policy'] !== '')
        )) {
            // Well-formed claim from an unauthorized issuer.
            $detail = 'unauthorized';
        }

        // Relay honored claims only — unauthorized claims must not
        // amplify. The original message re-enqueues raw; drainOutbound
        // applies hop+1 and re-signs the HMAC at send time.
        if ($applied && $relayUrls !== []) {
            $this->store->enqueue($message, $relayUrls);
        }

        return [
            'accepted' => true,
            'reason' => null,
            'applied' => $applied,
            'detail' => $detail,
            'peer_signature' => $check['peer_signature'],
        ];
    }

    /**
     * W.3 reachability evidence: per-target delivery health learned
     * from outbound queue outcomes. Keyed by target_url.
     *
     * @return array<string, array{delivered: int, failed: int, dead_letters: int, consecutive_failures: int, last_success_at: ?int, last_failure_at: ?int}>
     */
    public function targetHealth(): array
    {
        return $this->store?->targetHealth() ?? [];
    }

    // ---- state-sync transport (W.4) ----------------------------------------

    /**
     * Queue + attempt delivery of a state-sync batch (replicated record
     * updates) to the given peer base URLs. Transport only — the merge
     * engine on the receiving node decides what applies.
     *
     * @param  array<int, array<string, mixed>>  $records  ReplicatedRecord::toArray() rows
     * @param  array<int, string>  $targetUrls
     * @param  array<int, string>  $digestRequest  record types to echo digests for (anti-entropy)
     * @return int peers that accepted the batch
     */
    public function sendStateSync(array $records, array $targetUrls, array $digestRequest = []): int
    {
        if (! $this->config->meshEnabled || $this->store === null || $targetUrls === []) {
            return 0;
        }

        $timestamp = time();
        $id = GossipMessage::generateId(
            GossipMessage::TYPE_STATE_SYNC,
            $this->config->publicKey,
            $timestamp,
            bin2hex(random_bytes(8))
        );

        $body = ['records' => array_values($records)];
        if ($digestRequest !== []) {
            $body['digest_request'] = array_values(array_unique($digestRequest));
        }

        $message = GossipMessage::create(
            GossipMessage::TYPE_STATE_SYNC,
            $this->config->publicKey,
            $body,
            $timestamp,
            $id,
            ''
        );
        $message['ttl'] = GossipMessage::STATE_SYNC_TTL;
        if (($identity = $this->identity()) !== null) {
            $message['peer_sig'] = GossipValidator::signPeer($identity->signingKey(), $message);
        }
        $message['signature'] = $this->validator->sign($message);

        $this->store->enqueueStateSync($message, $targetUrls);

        return $this->drainStateSync();
    }

    /** Drain due state-sync deliveries. */
    public function drainStateSync(int $limit = 25): int
    {
        if (! $this->config->meshEnabled || $this->store === null) {
            return 0;
        }

        $delivered = 0;
        foreach ($this->store->dueStateSync($limit) as $row) {
            $message = json_decode($row['payload'], true);
            if (! is_array($message)) {
                $this->store->markStateSyncDeadLetter($row['id'], 'corrupt_payload');

                continue;
            }
            try {
                $response = $this->http->post(
                    "{$row['target_url']}/api/p2p/state-sync",
                    ['json' => $message, 'timeout' => 10, 'connect_timeout' => 3]
                );
                $body = json_decode((string) $response->getBody(), true);
                if ($response->getStatusCode() < 400 && ($body['accepted'] ?? false)) {
                    $this->store->markStateSyncDelivered($row['id']);
                    $delivered++;
                } else {
                    $this->store->markStateSyncFailed($row['id'], 'rejected:'.($body['reason'] ?? 'unknown'), (int) ($message['ttl'] ?? GossipMessage::STATE_SYNC_TTL), (int) ($message['timestamp'] ?? time()));
                }
            } catch (\Throwable $e) {
                $this->store->markStateSyncFailed($row['id'], $e->getMessage(), (int) ($message['ttl'] ?? GossipMessage::STATE_SYNC_TTL), (int) ($message['timestamp'] ?? time()));
            }
        }

        return $delivered;
    }

    /**
     * Verify + parse an inbound state-sync envelope. Returns the decoded
     * ReplicatedRecord list for the caller's merge engine — transport
     * never decides what applies.
     *
     * @param  array<string, mixed>  $message
     * @return array{accepted: bool, reason: ?string, records: array<int, ReplicatedRecord>, digest_request?: array<int, string>, records_request?: array<int, string>, records_request_limit?: int, peer_signature?: string}
     */
    public function receiveStateSync(array $message): array
    {
        if (! $this->config->meshEnabled) {
            return ['accepted' => false, 'reason' => 'mesh_disabled', 'records' => []];
        }
        if ($this->store === null) {
            return ['accepted' => false, 'reason' => 'state_sync_unavailable', 'records' => []];
        }

        $check = $this->checkEnvelope($message);
        if (! $check['ok']) {
            return ['accepted' => false, 'reason' => $check['reason'], 'records' => [], 'peer_signature' => $check['peer_signature']];
        }

        $digestRequest = $message['payload']['digest_request'] ?? null;
        $digestRequest = is_array($digestRequest)
            ? array_values(array_filter($digestRequest, 'is_string'))
            : [];
        $recordsRequest = $message['payload']['records_request'] ?? null;
        $recordsRequest = is_array($recordsRequest)
            ? array_values(array_filter($recordsRequest, 'is_string'))
            : [];
        $recordsRequestLimit = isset($message['payload']['records_request_limit'])
            ? (int) $message['payload']['records_request_limit']
            : 100;

        $raw = $message['payload']['records'] ?? null;
        $records = [];
        if ($raw !== null) {
            if (! is_array($raw) || count($raw) > 200) {
                $this->store->quarantine($message, 'state_sync_bad_payload');

                return ['accepted' => false, 'reason' => 'Invalid records payload', 'records' => [], 'peer_signature' => $check['peer_signature']];
            }
            foreach ($raw as $row) {
                $record = is_array($row) ? ReplicatedRecord::fromArray($row) : null;
                if ($record === null) {
                    $this->store->quarantine($message, 'state_sync_bad_record');

                    return ['accepted' => false, 'reason' => 'Invalid record in batch', 'records' => [], 'peer_signature' => $check['peer_signature']];
                }
                $records[] = $record;
            }
        }

        // A probe carries no records — valid anti-entropy traffic, but
        // an empty payload with no request is noise.
        if ($records === [] && $digestRequest === [] && $recordsRequest === []) {
            $this->store->quarantine($message, 'state_sync_bad_payload');

            return ['accepted' => false, 'reason' => 'Invalid records payload', 'records' => [], 'peer_signature' => $check['peer_signature']];
        }

        $this->markSeen((string) $message['message_id'], isset($message['from_peer_id']) ? (string) $message['from_peer_id'] : null);

        return ['accepted' => true, 'reason' => null, 'records' => $records, 'digest_request' => $digestRequest, 'records_request' => $recordsRequest, 'records_request_limit' => $recordsRequestLimit, 'peer_signature' => $check['peer_signature']];
    }

    /**
     * Anti-entropy probe (W.4.1): send a signed state-sync envelope
     * carrying only a digest_request to one peer and return its
     * {type: digest} map. Synchronous — digests are cheap and the
     * caller decides whether a follow-up record push is warranted.
     *
     * @param  array<int, string>  $types
     * @return array{ok: bool, digests?: array<string, string>, error?: string}
     */
    public function requestStateDigests(string $peerUrl, array $types): array
    {
        if ($types === []) {
            return ['ok' => false, 'error' => 'empty_types'];
        }
        $res = $this->postStateProbe($peerUrl, ['digest_request' => array_values($types)]);
        if (! $res['ok']) {
            return $res;
        }

        return ['ok' => true, 'digests' => is_array($res['body']['digests'] ?? null) ? $res['body']['digests'] : []];
    }

    /**
     * Pull-side anti-entropy (W.4.1): ask a peer for its pendingSync
     * records of the given types; the receiver includes bounded rows
     * in the response body. Returns raw record arrays — the caller's
     * merge engine decides what applies.
     *
     * @param  array<int, string>  $types
     * @return array{ok: bool, records?: array<int, array<string, mixed>>, error?: string}
     */
    public function requestStateRecords(string $peerUrl, array $types, int $perTypeLimit = 100): array
    {
        if ($types === []) {
            return ['ok' => false, 'error' => 'empty_types'];
        }
        $res = $this->postStateProbe($peerUrl, [
            'records_request' => array_values($types),
            'records_request_limit' => max(1, min($perTypeLimit, 200)),
        ]);
        if (! $res['ok']) {
            return $res;
        }

        return ['ok' => true, 'records' => is_array($res['body']['sync_records'] ?? null) ? $res['body']['sync_records'] : []];
    }

    /**
     * Signed state-sync probe POST (empty records + request fields).
     *
     * @param  array<string, mixed>  $extra  payload fields alongside records:[]
     * @return array{ok: bool, body?: array<string, mixed>, error?: string}
     */
    private function postStateProbe(string $peerUrl, array $extra): array
    {
        if (! $this->config->meshEnabled || $this->store === null) {
            return ['ok' => false, 'error' => 'state_sync_unavailable'];
        }

        $timestamp = time();
        $message = GossipMessage::create(
            GossipMessage::TYPE_STATE_SYNC,
            $this->config->publicKey,
            ['records' => []] + $extra,
            $timestamp,
            GossipMessage::generateId(
                GossipMessage::TYPE_STATE_SYNC,
                $this->config->publicKey,
                $timestamp,
                bin2hex(random_bytes(8))
            ),
            ''
        );
        $message['ttl'] = GossipMessage::STATE_SYNC_TTL;
        if (($identity = $this->identity()) !== null) {
            $message['peer_sig'] = GossipValidator::signPeer($identity->signingKey(), $message);
        }
        $message['signature'] = $this->validator->sign($message);

        try {
            $response = $this->http->post(
                rtrim($peerUrl, '/').'/api/p2p/state-sync',
                ['json' => $message, 'timeout' => 15, 'connect_timeout' => 3]
            );
            $body = json_decode((string) $response->getBody(), true);
            if (! is_array($body) || ($body['accepted'] ?? false) !== true) {
                return ['ok' => false, 'error' => 'rejected:'.($body['reason'] ?? 'bad_response')];
            }

            return ['ok' => true, 'body' => $body];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    // ---- workload transport (W.5) ------------------------------------------

    /**
     * Queue + attempt delivery of a capability workload offer to peer
     * base URLs. Workloads are scheduled by capability, addressed to
     * a peer endpoint — transport never executes anything.
     *
     * @param  array{capability: string, deadline: int, lease_seconds?: int, payload?: array<string, mixed>}  $work
     * @param  array<int, string>  $targetUrls
     * @return int peers that accepted the offer
     */
    public function sendWorkload(array $work, array $targetUrls): int
    {
        if (! $this->config->meshEnabled || $this->store === null || $targetUrls === []) {
            return 0;
        }

        $timestamp = time();
        $id = GossipMessage::generateId(
            GossipMessage::TYPE_WORKLOAD,
            $this->config->publicKey,
            $timestamp,
            bin2hex(random_bytes(8))
        );

        // W.5.7 retry semantics: at_least_once (default) retries the
        // durable outbound row until TTL; at_most_once dead-letters
        // on first failure — for work where a duplicate execution is
        // worse than a lost offer.
        $delivery = ($work['delivery'] ?? 'at_least_once') === 'at_most_once'
            ? 'at_most_once' : 'at_least_once';

        // W.7.1 capability grant: optional signed mesh.capgrant/1
        // claims bound to this offer's capability. The grant is
        // signed by the same peer key that signs the envelope, so
        // executors can verify issuer == peer_sig.key_id. No
        // identity → no grant (require-policy executors will refuse).
        $grant = null;
        if (isset($work['grant']) && is_array($work['grant'])
            && ($identity = $this->identity()) !== null) {
            $expiresAt = (int) ($work['grant']['expires_at'] ?? 0);
            if ($expiresAt > $timestamp) {
                $claims = [
                    'schema' => 'mesh.capgrant/1',
                    'capability' => $work['capability'],
                    'scope' => is_array($work['grant']['scope'] ?? null) ? $work['grant']['scope'] : [],
                    'expires_at' => $expiresAt,
                    'issued_at' => $timestamp,
                ];
                $grant = [
                    'claims' => $claims,
                    'issuer' => $identity->peerId(),
                    'sig' => PeerSigningKey::base64UrlEncode(
                        $identity->signingKey()->sign(CanonicalJson::encode($claims))
                    ),
                ];
            }
        }

        $message = GossipMessage::create(
            GossipMessage::TYPE_WORKLOAD,
            $this->config->publicKey,
            [
                'workload' => [
                    'schema' => 'workload.offer/1',
                    'capability' => $work['capability'],
                    'deadline' => (int) $work['deadline'],
                    'lease_seconds' => (int) ($work['lease_seconds'] ?? 0),
                    'ref' => isset($work['ref']) && is_string($work['ref']) ? $work['ref'] : null,
                    'delivery' => $delivery,
                    'grant' => $grant,
                    'payload' => $work['payload'] ?? [],
                ],
            ],
            $timestamp,
            $id,
            ''
        );
        $message['ttl'] = GossipMessage::WORKLOAD_TTL;
        if (($identity = $this->identity()) !== null) {
            $message['peer_sig'] = GossipValidator::signPeer($identity->signingKey(), $message);
        }
        $message['signature'] = $this->validator->sign($message);

        $this->store->enqueueWorkload($message, $targetUrls, $delivery === 'at_most_once' ? 1 : 8);

        return $this->drainWorkload();
    }

    /** Drain due workload outbound deliveries to /api/p2p/workload. */
    public function drainWorkload(int $limit = 25): int
    {
        if (! $this->config->meshEnabled || $this->store === null) {
            return 0;
        }

        $delivered = 0;
        foreach ($this->store->dueWorkload($limit) as $row) {
            $message = json_decode($row['payload'], true);
            if (! is_array($message)) {
                $this->store->markWorkloadDeadLetter($row['id'], 'corrupt_payload');

                continue;
            }
            try {
                $response = $this->http->post(
                    "{$row['target_url']}/api/p2p/workload",
                    ['json' => $message, 'timeout' => 10, 'connect_timeout' => 3]
                );
                $body = json_decode((string) $response->getBody(), true);
                if ($response->getStatusCode() < 400 && ($body['accepted'] ?? false)) {
                    $this->store->markWorkloadDelivered($row['id']);
                    $delivered++;
                } else {
                    $this->store->markWorkloadFailed($row['id'], 'rejected:'.($body['reason'] ?? 'unknown'), (int) ($message['ttl'] ?? GossipMessage::WORKLOAD_TTL), (int) ($message['timestamp'] ?? time()));
                }
            } catch (\Throwable $e) {
                $this->store->markWorkloadFailed($row['id'], $e->getMessage(), (int) ($message['ttl'] ?? GossipMessage::WORKLOAD_TTL), (int) ($message['timestamp'] ?? time()));
            }
        }

        return $delivered;
    }

    /**
     * Verify + parse an inbound workload envelope. Returns the decoded
     * offer for the caller's WorkloadStore — transport never decides
     * acceptance, scheduling, or execution.
     *
     * @param  array<string, mixed>  $message
     * @return array{accepted: bool, reason: ?string, offer: ?array<string, mixed>, result?: ?array<string, mixed>, peer_signature?: string}
     */
    public function receiveWorkload(array $message): array
    {
        if (! $this->config->meshEnabled) {
            return ['accepted' => false, 'reason' => 'mesh_disabled', 'offer' => null];
        }
        if ($this->store === null) {
            return ['accepted' => false, 'reason' => 'workload_unavailable', 'offer' => null];
        }

        $check = $this->checkEnvelope($message);
        if (! $check['ok']) {
            return ['accepted' => false, 'reason' => $check['reason'], 'offer' => null, 'peer_signature' => $check['peer_signature']];
        }

        $work = $message['payload']['workload'] ?? null;
        $schema = is_array($work) ? ($work['schema'] ?? null) : null;

        // W.5.2: result notices correlate back to a sent offer —
        // transport verifies, the caller's store resolves.
        if ($schema === 'workload.result/1') {
            $hasRef = isset($work['ref']) && is_string($work['ref']) && $work['ref'] !== '';
            $hasOfferId = isset($work['offer_id']) && is_string($work['offer_id']) && $work['offer_id'] !== '';
            if ((! $hasRef && ! $hasOfferId) || ! isset($work['status']) || ! is_string($work['status'])) {
                $this->store->quarantine($message, 'workload_bad_result');

                return ['accepted' => false, 'reason' => 'Invalid workload result', 'offer' => null, 'peer_signature' => $check['peer_signature']];
            }
            $this->markSeen((string) $message['message_id'], isset($message['from_peer_id']) ? (string) $message['from_peer_id'] : null);

            return [
                'accepted' => true,
                'reason' => null,
                'offer' => null,
                'result' => [
                    'offer_id' => $hasOfferId ? $work['offer_id'] : null,
                    'ref' => $hasRef ? $work['ref'] : null,
                    'status' => $work['status'],
                    'result' => is_array($work['result'] ?? null) ? $work['result'] : [],
                    'completed_at' => isset($work['completed_at']) ? (int) $work['completed_at'] : null,
                    'executor' => is_array($work['executor'] ?? null) ? $work['executor'] : null,
                ],
                'peer_signature' => $check['peer_signature'],
            ];
        }

        if (! is_array($work)
            || $schema !== 'workload.offer/1'
            || ! is_string($work['capability'] ?? null) || $work['capability'] === ''
            || ! isset($work['deadline']) || ! is_numeric($work['deadline'])
            || (int) $work['deadline'] <= time()) {
            $this->store->quarantine($message, 'workload_bad_payload');

            return ['accepted' => false, 'reason' => 'Invalid workload offer', 'offer' => null, 'peer_signature' => $check['peer_signature']];
        }

        $this->markSeen((string) $message['message_id'], isset($message['from_peer_id']) ? (string) $message['from_peer_id'] : null);

        return [
            'accepted' => true,
            'reason' => null,
            'offer' => [
                'id' => (string) $message['message_id'],
                'capability' => $work['capability'],
                'from_peer_id' => isset($message['from_peer_id']) ? (string) $message['from_peer_id'] : '',
                'schema' => 'workload.offer/1',
                'deadline' => (int) $work['deadline'],
                'lease_seconds' => (int) ($work['lease_seconds'] ?? 0),
                'ref' => isset($work['ref']) && is_string($work['ref']) ? $work['ref'] : null,
                'delivery' => ($work['delivery'] ?? 'at_least_once') === 'at_most_once' ? 'at_most_once' : 'at_least_once',
                // W.7.1: the peer key that signed this envelope —
                // grant issuer binding checks against it.
                'peer_key_id' => isset($message['peer_sig']['key_id'])
                    ? (string) $message['peer_sig']['key_id'] : null,
                'grant' => $this->parseGrant($work['grant'] ?? null),
                'payload' => is_array($work['payload'] ?? null) ? $work['payload'] : [],
            ],
            'peer_signature' => $check['peer_signature'],
        ];
    }

    /**
     * W.7.1: shape-check an inbound capability grant. Anything that
     * isn't {claims:array, issuer:string, sig:string} parses as no
     * grant — verification decides validity, not transport.
     *
     * @return array{claims: array<string, mixed>, issuer: string, sig: string}|null
     */
    private function parseGrant(mixed $grant): ?array
    {
        if (! is_array($grant)
            || ! is_array($grant['claims'] ?? null)
            || ! is_string($grant['issuer'] ?? null) || $grant['issuer'] === ''
            || ! is_string($grant['sig'] ?? null) || $grant['sig'] === '') {
            return null;
        }

        return [
            'claims' => $grant['claims'],
            'issuer' => $grant['issuer'],
            'sig' => $grant['sig'],
        ];
    }

    /**
     * W.6 resource transfer: verify an inbound resource_request
     * envelope and decode the request. Two schemas:
     *   resource.manifest_request/1 {resource_id}
     *   resource.chunk_request/1    {resource_id, index}
     * Responses are plain authenticated-channel JSON — chunk and
     * manifest integrity is guaranteed by content hashes, not by
     * response signing.
     *
     * @param  array<string, mixed>  $message
     * @return array{accepted: bool, reason: ?string, request: ?array{kind: string, resource_id: string, index: ?int}, peer_signature?: string}
     */
    public function receiveResourceRequest(array $message): array
    {
        if (! $this->config->meshEnabled) {
            return ['accepted' => false, 'reason' => 'mesh_disabled', 'request' => null];
        }
        if ($this->store === null) {
            return ['accepted' => false, 'reason' => 'resource_unavailable', 'request' => null];
        }

        $check = $this->checkEnvelope($message);
        if (! $check['ok']) {
            return ['accepted' => false, 'reason' => $check['reason'], 'request' => null, 'peer_signature' => $check['peer_signature']];
        }

        $res = $message['payload']['resource'] ?? null;
        $schema = is_array($res) ? ($res['schema'] ?? null) : null;
        $resourceId = is_array($res) ? ($res['resource_id'] ?? null) : null;

        $request = null;
        if ($schema === 'resource.manifest_request/1' && is_string($resourceId) && $resourceId !== '') {
            $request = ['kind' => 'manifest', 'resource_id' => $resourceId, 'index' => null];
        } elseif ($schema === 'resource.chunk_request/1'
            && is_string($resourceId) && $resourceId !== ''
            && isset($res['index']) && is_numeric($res['index'])) {
            $request = ['kind' => 'chunk', 'resource_id' => $resourceId, 'index' => (int) $res['index']];
        }

        if ($request !== null) {
            // W.7.3: the requester's signing key + any presented
            // mesh.capgrant/1 read grant — the serve gate decides.
            $request['peer_key_id'] = isset($message['peer_sig']['key_id'])
                ? (string) $message['peer_sig']['key_id'] : null;
            $request['grant'] = $this->parseGrant($res['grant'] ?? null);
        }

        if ($request === null) {
            $this->store->quarantine($message, 'resource_bad_payload');

            return ['accepted' => false, 'reason' => 'Invalid resource request', 'request' => null, 'peer_signature' => $check['peer_signature']];
        }

        $this->markSeen((string) $message['message_id'], isset($message['from_peer_id']) ? (string) $message['from_peer_id'] : null);

        return ['accepted' => true, 'reason' => null, 'request' => $request, 'peer_signature' => $check['peer_signature']];
    }

    /**
     * W.6 fetch side: request a resource manifest from a peer.
     *
     * @return array{ok: bool, manifest?: array<string, mixed>, error?: string}
     */
    public function requestResourceManifest(string $peerUrl, string $resourceId, ?array $grant = null): array
    {
        $res = $this->postResourceProbe($peerUrl, [
            'schema' => 'resource.manifest_request/1',
            'resource_id' => $resourceId,
            // W.7.3: non-public resources require a read grant.
            'grant' => $grant,
        ]);
        if (! $res['ok']) {
            return $res;
        }
        $manifest = $res['body']['manifest'] ?? null;
        if (! is_array($manifest)) {
            return ['ok' => false, 'error' => 'no_manifest'];
        }

        return ['ok' => true, 'manifest' => $manifest];
    }

    /**
     * W.6 fetch side: request one chunk from a peer.
     *
     * @return array{ok: bool, chunk?: array{index: int, sha256: string, size: int, data: string}, error?: string}
     */
    public function requestResourceChunk(string $peerUrl, string $resourceId, int $index, ?array $grant = null): array
    {
        $res = $this->postResourceProbe($peerUrl, [
            'schema' => 'resource.chunk_request/1',
            'resource_id' => $resourceId,
            'index' => $index,
            'grant' => $grant,
        ]);
        if (! $res['ok']) {
            return $res;
        }
        $chunk = $res['body']['chunk'] ?? null;
        if (! is_array($chunk) || ! isset($chunk['data']) || ! is_string($chunk['data'])) {
            return ['ok' => false, 'error' => 'no_chunk'];
        }

        return ['ok' => true, 'chunk' => $chunk];
    }

    /**
     * W.7.3: issue a mesh.capgrant/1 read grant for a resource this
     * node originated. The grant is bearer-shaped — scope.resource_id
     * binds it to one resource, scope.peer optionally binds it to one
     * requester key id; expires_at bounds its life. Only meaningful
     * when this node is the resource origin: receivers verify
     * issuer == manifest.origin.peer_id.
     *
     * @return array{claims: array<string, mixed>, issuer: string, sig: string}|null
     */
    public function issueResourceGrant(string $resourceId, ?string $peerKeyId = null, int $ttlSeconds = 86400): ?array
    {
        $identity = $this->identity();
        if ($identity === null || $resourceId === '' || $ttlSeconds <= 0) {
            return null;
        }
        $timestamp = time();
        $scope = ['resource_id' => $resourceId];
        if ($peerKeyId !== null && $peerKeyId !== '') {
            $scope['peer'] = $peerKeyId;
        }
        $claims = [
            'schema' => 'mesh.capgrant/1',
            'capability' => 'resource.read',
            'scope' => $scope,
            'expires_at' => $timestamp + $ttlSeconds,
            'issued_at' => $timestamp,
        ];

        return [
            'claims' => $claims,
            'issuer' => $identity->peerId(),
            'sig' => PeerSigningKey::base64UrlEncode(
                $identity->signingKey()->sign(CanonicalJson::encode($claims))
            ),
        ];
    }

    /**
     * Signed resource_request probe POST — synchronous, like the
     * state-sync probes: request/response, never queued.
     *
     * @param  array<string, mixed>  $resource
     * @return array{ok: bool, body?: array<string, mixed>, error?: string}
     */
    private function postResourceProbe(string $peerUrl, array $resource): array
    {
        if (! $this->config->meshEnabled || $this->store === null) {
            return ['ok' => false, 'error' => 'resource_unavailable'];
        }

        $timestamp = time();
        $message = GossipMessage::create(
            GossipMessage::TYPE_RESOURCE_REQUEST,
            $this->config->publicKey,
            ['resource' => $resource],
            $timestamp,
            GossipMessage::generateId(
                GossipMessage::TYPE_RESOURCE_REQUEST,
                $this->config->publicKey,
                $timestamp,
                bin2hex(random_bytes(8))
            ),
            ''
        );
        $message['ttl'] = GossipMessage::TTL;
        if (($identity = $this->identity()) !== null) {
            $message['peer_sig'] = GossipValidator::signPeer($identity->signingKey(), $message);
        }
        $message['signature'] = $this->validator->sign($message);

        try {
            $response = $this->http->post(
                rtrim($peerUrl, '/').'/api/p2p/resource',
                ['json' => $message, 'timeout' => 15, 'connect_timeout' => 3]
            );
            $body = json_decode((string) $response->getBody(), true);
            if (! is_array($body) || ($body['accepted'] ?? false) !== true) {
                return ['ok' => false, 'error' => 'rejected:'.($body['reason'] ?? 'bad_response')];
            }

            return ['ok' => true, 'body' => $body];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * W.5.2 result return: send a workload.result/1 notice back to
     * the offer's origin peer. Same durable queue — results are small
     * and deadline-adjacent, so they share the offer TTL budget.
     *
     * @param  array{offer_id?: string, ref?: string, status: string, result: array<string, mixed>}  $resultMsg
     * @return int peers that accepted
     */
    public function sendWorkloadResult(array $resultMsg, string $targetUrl): int
    {
        if (! $this->config->meshEnabled || $this->store === null || $targetUrl === '') {
            return 0;
        }

        $timestamp = time();
        $completedAt = time();
        $claims = [
            'offer_id' => $resultMsg['offer_id'] ?? null,
            'ref' => $resultMsg['ref'] ?? null,
            'status' => $resultMsg['status'],
            'result' => $resultMsg['result'],
            'completed_at' => $completedAt,
        ];

        // W.5.3 result integrity: the executor signs the result claims
        // with its peer key — a result can't be transplanted onto a
        // different offer or forged by a relay. The envelope peer_sig
        // proves transport origin; this binds outcome → offer.
        $executor = null;
        if (($identity = $this->identity()) !== null) {
            $executor = [
                'peer_id' => $identity->peerId(),
                'sig' => PeerSigningKey::base64UrlEncode(
                    $identity->signingKey()->sign(CanonicalJson::encode($claims))
                ),
            ];
        }

        $message = GossipMessage::create(
            GossipMessage::TYPE_WORKLOAD,
            $this->config->publicKey,
            [
                'workload' => [
                    'schema' => 'workload.result/1',
                    'offer_id' => $claims['offer_id'],
                    'ref' => $claims['ref'],
                    'status' => $claims['status'],
                    'result' => $claims['result'],
                    'completed_at' => $completedAt,
                    'executor' => $executor,
                ],
            ],
            $timestamp,
            GossipMessage::generateId(
                GossipMessage::TYPE_WORKLOAD,
                $this->config->publicKey,
                $timestamp,
                bin2hex(random_bytes(8))
            ),
            ''
        );
        $message['ttl'] = GossipMessage::WORKLOAD_TTL;
        if (($identity = $this->identity()) !== null) {
            $message['peer_sig'] = GossipValidator::signPeer($identity->signingKey(), $message);
        }
        $message['signature'] = $this->validator->sign($message);

        $this->store->enqueueWorkload($message, [$targetUrl]);

        return $this->drainWorkload();
    }

    /**
     * Shared envelope verification for gossip + mailbox: structure,
     * signature, TTL/hops, dedup, and dual-sign peer_sig checks.
     * Does NOT markSeen — callers do that only on acceptance.
     *
     * @param  array<string, mixed>  $message
     * @return array{ok: bool, reason: ?string, peer_signature: string}
     */
    private function checkEnvelope(array $message): array
    {
        // Xylem device peers (Workstream S) authenticate with peer_sig
        // alone — no shared-HMAC `signature`. The device path is opt-in
        // per node (config->devicePeers) and restricted to mailbox-class
        // traffic; a device key may only claim its own key id as
        // from_peer_id. Nodes keep the full validate() path unchanged.
        $hasHmac = is_string($message['signature'] ?? null) && $message['signature'] !== '';
        $devicePath = false;
        if ($hasHmac || ! $this->config->devicePeers) {
            $result = $this->validator->validate(
                $message,
                reputationCheck: null, // node trusts control-server-issued tokens; full check optional
                duplicateCheck: fn (string $id): bool => $this->isSeen($id),
            );
        } else {
            $result = $this->validator->validatePeerSigned(
                $message,
                reputationCheck: null,
                duplicateCheck: fn (string $id): bool => $this->isSeen($id),
            );
            $devicePath = true;
        }

        if (! $result['valid']) {
            // Poison-message handling: quarantine for operator review —
            // except routine replays, which are expected traffic, not poison.
            $reason = (string) ($result['error'] ?? 'invalid');
            if (! str_starts_with($reason, 'Duplicate')) {
                $this->store?->quarantine($message, $reason);
            }

            return ['ok' => false, 'reason' => $result['error'], 'peer_signature' => 'absent'];
        }

        if ($devicePath && $message['type'] !== GossipMessage::TYPE_MAILBOX) {
            $this->store?->quarantine($message, 'device_non_mailbox');

            return ['ok' => false, 'reason' => 'Device peers may only originate mailbox messages', 'peer_signature' => 'absent'];
        }

        // W.1 dual-sign verification: peer_sig is optional during the
        // HMAC transition, but when present it MUST verify — a bad
        // ed25519 signature is tamper evidence, not a legacy message.
        // On the device path peer_sig is the ONLY authentication, so it
        // is mandatory.
        if (! isset($message['peer_sig'])) {
            // W.1 cutover: nodes that opted into require_peer_sig reject
            // unsigned-peer envelopes outright. Not quarantined — unsigned
            // traffic from not-yet-cutover peers is expected transition
            // noise, not poison.
            if ($this->config->requirePeerSig || $devicePath) {
                return ['ok' => false, 'reason' => 'Missing peer signature', 'peer_signature' => 'absent'];
            }
            // W.7.2: peer sanctions bind the from_peer_id label — they
            // apply even to unsigned transition traffic.
            if ($this->store !== null
                && $this->store->isPeerSanctioned((string) ($message['from_peer_id'] ?? ''))) {
                return ['ok' => false, 'reason' => 'Sanctioned peer', 'peer_signature' => 'sanctioned'];
            }

            return ['ok' => true, 'reason' => null, 'peer_signature' => 'absent'];
        }
        if (! GossipValidator::verifyPeer($message)) {
            $this->store?->quarantine($message, 'invalid_peer_signature');

            return ['ok' => false, 'reason' => 'Invalid peer signature', 'peer_signature' => 'invalid'];
        }
        // Origin binding: an advertised identity key that disagrees
        // with the signing key is a forgery attempt. During a rotation
        // grace window the advertised signing_prev key is also valid —
        // but only while its self-asserted grace_until is in the future.
        $sigKeyId = $message['peer_sig']['key_id'] ?? null;
        // Device peers sign as themselves: from_peer_id must be the
        // signing key id — a device key cannot originate mail under
        // another peer's label.
        if ($devicePath && $message['from_peer_id'] !== $sigKeyId) {
            $this->store?->quarantine($message, 'device_peer_id_mismatch');

            return ['ok' => false, 'reason' => 'Device peer_id must equal signing key', 'peer_signature' => 'invalid'];
        }
        $identityBlock = $message['payload']['identity'] ?? null;
        if (is_array($identityBlock)) {
            $advertised = array_values(array_filter([
                $identityBlock['signing'] ?? null,
                $identityBlock['signing_prev']['key_id'] ?? null,
            ], 'is_string'));
            if ($advertised !== [] && ! in_array($sigKeyId, $advertised, true)) {
                $this->store?->quarantine($message, 'identity_key_mismatch');

                return ['ok' => false, 'reason' => 'Identity key mismatch', 'peer_signature' => 'invalid'];
            }
            $prevId = $identityBlock['signing_prev']['key_id'] ?? null;
            if (is_string($prevId) && $prevId === $sigKeyId) {
                $graceUntil = (int) ($identityBlock['signing_prev']['grace_until'] ?? 0);
                if ($graceUntil <= time()) {
                    $this->store?->quarantine($message, 'prev_key_grace_expired');

                    return ['ok' => false, 'reason' => 'Previous signing key grace expired', 'peer_signature' => 'invalid'];
                }
            }
        }
        // W.7.0 revocation: a revoked peer key stops being trusted at
        // processing time (MeshRuntime §6). Not quarantined — traffic
        // from a just-revoked key is expected transition noise, and
        // the revoked key leaves no new evidence behind.
        if ($this->store !== null && $this->store->isKeyRevoked((string) $sigKeyId)) {
            return ['ok' => false, 'reason' => 'Revoked peer key', 'peer_signature' => 'revoked'];
        }
        // W.7.2 peer sanctions: the from_peer_id label itself, plus
        // any key previously recorded under a sanctioned label — a
        // sanctioned peer can't evade by rotating keys or relabeling.
        // Checked before evidence recording so sanctioned traffic
        // leaves no new key evidence behind.
        if ($this->store !== null
            && ($this->store->isPeerSanctioned((string) ($message['from_peer_id'] ?? ''))
                || $this->store->isKeyLabelSanctioned((string) $sigKeyId))) {
            return ['ok' => false, 'reason' => 'Sanctioned peer', 'peer_signature' => 'sanctioned'];
        }
        $publicKey = PeerSigningKey::publicKeyFromKeyId((string) $sigKeyId);
        if ($publicKey !== null) {
            // Also capture the advertised X25519 box key — mailbox payload
            // encryption (W.1) seals to it when known.
            $boxKeyId = $message['payload']['identity']['encryption'] ?? null;
            $this->store?->recordPeerKey(
                (string) $sigKeyId, $publicKey,
                isset($message['from_peer_id']) ? (string) $message['from_peer_id'] : null,
                is_string($boxKeyId) ? $boxKeyId : null
            );
        }

        return ['ok' => true, 'reason' => null, 'peer_signature' => 'verified'];
    }

    /**
     * Open a sealed mailbox body with this node's box key. Returns the
     * decoded body array, or null when the box key is absent/undecryptable.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>|null
     */
    private function openSealedBody(array $body): ?array
    {
        if ($this->identity() === null) {
            return null;
        }
        $ciphertext = PeerSigningKey::base64UrlDecode((string) ($body['ciphertext'] ?? ''));
        if ($ciphertext === null) {
            return null;
        }
        try {
            $opened = $this->identity()?->boxKey()->open($ciphertext);
        } catch (\Throwable) {
            return null;
        }
        $decoded = json_decode($opened, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Does this mailbox `to` field name this node? Matches any of the
     * node's known identifiers: control-plane publicKey, W.1 peer_id,
     * or its advertised address.
     */
    private function acceptsRecipient(string $to): bool
    {
        if ($to === $this->config->publicKey
            || $to === $this->config->address
            || ($this->identity() !== null && $to === $this->identity()?->peerId())) {
            return true;
        }
        // W.1.2 recovery: mail addressed to a retired peer_id this node
        // has a trusted succession record for still reaches us.
        $peerId = $this->identity()?->peerId();
        if ($peerId !== null && $this->hasRecovery($to, $peerId)) {
            return true;
        }

        return false;
    }

    /**
     * Drain due outbound queue rows. Returns the number of peers that
     * accepted (relay-accepted/delivered — see MeshRuntime §4.3; this is
     * transport acceptance, not application delivery).
     */
    public function drainOutbound(int $limit = 25): int
    {
        if (! $this->config->meshEnabled || $this->store === null) {
            return 0;
        }

        $stats = ['delivered' => 0, 'retried' => 0, 'dead_lettered' => 0];
        foreach ($this->store->dueForDelivery($limit) as $row) {
            $message = json_decode($row['payload'], true);
            if (! is_array($message)) {
                $this->store->markDeadLetter($row['id'], 'corrupt_payload');
                $stats['dead_lettered']++;

                continue;
            }

            try {
                $forwarded = $this->forwardedPayload($message);
                if ($forwarded === null) {
                    $this->store->markDeadLetter($row['id'], 'hop_limit');
                    $stats['dead_lettered']++;

                    continue;
                }
                $response = $this->http->post(
                    "{$row['target_url']}/api/p2p/gossip",
                    [
                        'json' => $forwarded,
                        'timeout' => 3,
                        'connect_timeout' => 2,
                    ]
                );
                $body = json_decode((string) $response->getBody(), true);
                if ($response->getStatusCode() < 400 && ($body['accepted'] ?? false)) {
                    $this->store->markDelivered($row['id']);
                    $stats['delivered']++;
                } else {
                    $this->store->markFailed($row['id'], 'rejected:'.($body['reason'] ?? 'unknown'), (int) ($message['ttl'] ?? GossipMessage::TTL), (int) ($message['timestamp'] ?? time()));
                    $stats['retried']++;
                }
            } catch (\Throwable $e) {
                $this->store->markFailed($row['id'], $e->getMessage(), (int) ($message['ttl'] ?? GossipMessage::TTL), (int) ($message['timestamp'] ?? time()));
                $stats['retried']++;
            }
        }
        $this->store->pruneDelivered();

        return $stats['delivered'];
    }

    /**
     * @param  array<string, mixed>  $message
     * @param  array<int, string>  $peerUrls
     */
    public function fanOut(array $message, array $peerUrls): int
    {
        $forwarded = $this->forwardedPayload($message);
        if ($forwarded === null) {
            return 0;
        }

        // Fan out in parallel — a dead peer must not serialize 10s
        // timeouts across FAN_OUT peers inside a request handler.
        $promises = [];
        foreach (array_slice($peerUrls, 0, GossipMessage::FAN_OUT) as $url) {
            $promises[$url] = $this->http->postAsync("{$url}/api/p2p/gossip", [
                'json' => $forwarded,
                'timeout' => 3,
                'connect_timeout' => 2,
            ]);
        }

        $contacted = 0;
        foreach (Utils::settle($promises)->wait() as $url => $result) {
            if ($result['state'] === PromiseInterface::FULFILLED) {
                $contacted++;
            } else {
                $reason = $result['reason'] instanceof \Throwable ? $result['reason']->getMessage() : 'unknown';
                $this->logger->debug('Gossip fan-out: peer unreachable', ['url' => $url, 'error' => $reason]);
            }
        }

        return $contacted;
    }

    /**
     * Hop-increment + re-sign for forwarding. Returns null at MAX_HOPS.
     *
     * @param  array<string, mixed>  $message
     * @return array<string, mixed>|null
     */
    private function forwardedPayload(array $message): ?array
    {
        if ((int) ($message['hop_count'] ?? 0) >= GossipMessage::MAX_HOPS) {
            return null;
        }

        $forwarded = $message;
        $forwarded['hop_count'] = (int) $message['hop_count'] + 1;
        // Relays re-sign the shared HMAC (hop changed) but must NOT
        // re-sign peer_sig — it authenticates the origin, not the relay.
        // peer_sig excludes hop_count precisely so forwarding can't
        // invalidate it (MeshRuntime §5: relays never re-sign as origin).
        $forwarded['signature'] = $this->validator->sign($forwarded);

        return $forwarded;
    }

    /** Resolve the current identity — registry-aware so rotations apply live. */
    private function identity(): ?NodeIdentity
    {
        return $this->identity instanceof PeerIdentityRegistry
            ? $this->identity->get()
            : $this->identity;
    }

    private function isSeen(string $id): bool
    {
        if ($this->store !== null) {
            return $this->store->isSeen($id);
        }
        $this->prune();

        return isset($this->seen[$id]);
    }

    private function markSeen(string $id, ?string $fromPeer = null): void
    {
        if ($this->store !== null) {
            $this->store->markSeen($id, $fromPeer, GossipMessage::TTL);

            return;
        }
        $this->seen[$id] = time() + GossipMessage::TTL;
    }

    private function prune(): void
    {
        $now = time();
        foreach ($this->seen as $id => $expiry) {
            if ($expiry < $now) {
                unset($this->seen[$id]);
            }
        }
    }
}
