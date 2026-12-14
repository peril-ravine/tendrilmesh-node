<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Gossip;

use GuzzleHttp\Client;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;
use Psr\Log\LoggerInterface;
use TendrilMesh\Core\Gossip\GossipMessage;
use TendrilMesh\Core\Gossip\GossipValidator;
use TendrilMesh\Node\Config\NodeConfig;

/**
 * Node-side gossip participation. Uses the framework-agnostic tendrilmesh-core
 * GossipMessage + GossipValidator for message shape/signing/validation, and
 * Guzzle for the actual peer HTTP transport.
 *
 * The node keeps an in-memory (or file-backed) set of seen message IDs for
 * deduplication rather than a database.
 */
final class GossipClient
{
    private GossipValidator $validator;

    /** @var array<string, int> messageId => expiry timestamp */
    private array $seen = [];

    public function __construct(
        private readonly NodeConfig $config,
        private readonly Client $http,
        private readonly LoggerInterface $logger,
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

        $message = GossipMessage::create(
            GossipMessage::TYPE_PEER_DISCOVERY,
            $this->config->publicKey,
            ['location' => $this->config->address,
                'known_peers' => $knownPeerIds,
                'reputation_score' => $reputationScore,
                'trusted_peers' => $trustedPeers],
            $timestamp,
            $id,
            $reputationToken
        );
        $message['signature'] = $this->validator->sign($message);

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
            return ['accepted' => false, 'reason' => $result['error']];
        }

        $this->markSeen((string) $message['message_id']);

        return ['accepted' => true, 'reason' => null];
    }

    /**
     * @param  array<string, mixed>  $message
     * @param  array<int, string>  $peerUrls
     */
    public function fanOut(array $message, array $peerUrls): int
    {
        if ((int) $message['hop_count'] >= GossipMessage::MAX_HOPS) {
            return 0;
        }

        $forwarded = $message;
        $forwarded['hop_count'] = (int) $message['hop_count'] + 1;
        $forwarded['signature'] = $this->validator->sign($forwarded);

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

    private function isSeen(string $id): bool
    {
        $this->prune();

        return isset($this->seen[$id]);
    }

    private function markSeen(string $id): void
    {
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
