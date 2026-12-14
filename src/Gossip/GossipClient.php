<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Gossip;

use GuzzleHttp\Client;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;
use Psr\Log\LoggerInterface;
use TendrilMesh\Core\Gossip\GossipMessage;
use TendrilMesh\Core\Gossip\GossipValidator;
use TendrilMesh\Core\Identity\PeerSigningKey;
use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Identity\NodeIdentity;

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

    public function __construct(
        private readonly NodeConfig $config,
        private readonly Client $http,
        private readonly LoggerInterface $logger,
        private readonly ?GossipStore $store = null,
        private readonly ?NodeIdentity $identity = null,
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
    public function announce(array $peerUrls, array $knownPeerIds, string $reputationToken, float $reputationScore = 0.0, array $trustedPeers = []): int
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
        if ($this->identity !== null) {
            $payload['identity'] = $this->identity->publicDocument();
            $payload['attestation'] = $this->identity->attestation();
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
        if ($this->identity !== null) {
            $message['peer_sig'] = GossipValidator::signPeer($this->identity->signingKey(), $message);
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
     * @return array{accepted: bool, reason: string|null}
     */
    public function receive(array $message): array
    {
        if (! $this->config->meshEnabled) {
            return ['accepted' => false, 'reason' => 'mesh_disabled'];
        }

        $result = $this->validator->validate(
            $message,
            reputationCheck: null, // node trusts control-server-issued tokens; full check optional
            duplicateCheck: fn (string $id): bool => $this->isSeen($id),
        );

        if (! $result['valid']) {
            // Poison-message handling: quarantine for operator review —
            // except routine replays, which are expected traffic, not poison.
            $reason = (string) ($result['error'] ?? 'invalid');
            if (! str_starts_with($reason, 'Duplicate')) {
                $this->store?->quarantine($message, $reason);
            }

            return ['accepted' => false, 'reason' => $result['error']];
        }

        // W.1 dual-sign verification: peer_sig is optional during the
        // HMAC transition, but when present it MUST verify — a bad
        // ed25519 signature is tamper evidence, not a legacy message.
        $peerSigStatus = 'absent';
        if (isset($message['peer_sig'])) {
            if (! GossipValidator::verifyPeer($message)) {
                $this->store?->quarantine($message, 'invalid_peer_signature');

                return ['accepted' => false, 'reason' => 'Invalid peer signature', 'peer_signature' => 'invalid'];
            }
            // Origin binding: an advertised identity key that disagrees
            // with the signing key is a forgery attempt.
            $identityKey = $message['payload']['identity']['signing'] ?? null;
            $sigKeyId = $message['peer_sig']['key_id'] ?? null;
            if (is_string($identityKey) && $identityKey !== '' && $identityKey !== $sigKeyId) {
                $this->store?->quarantine($message, 'identity_key_mismatch');

                return ['accepted' => false, 'reason' => 'Identity key mismatch', 'peer_signature' => 'invalid'];
            }
            $publicKey = PeerSigningKey::publicKeyFromKeyId((string) $sigKeyId);
            if ($publicKey !== null) {
                $this->store?->recordPeerKey(
                    (string) $sigKeyId, $publicKey,
                    isset($message['from_peer_id']) ? (string) $message['from_peer_id'] : null
                );
            }
            $peerSigStatus = 'verified';
        }

        $this->markSeen((string) $message['message_id'], isset($message['from_peer_id']) ? (string) $message['from_peer_id'] : null);

        return ['accepted' => true, 'reason' => null, 'peer_signature' => $peerSigStatus];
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
