<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Reporting;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Log\LoggerInterface;
use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Content\ContentStore;
use TendrilMesh\Node\Identity\NodeIdentity;
use TendrilMesh\Node\Identity\PeerIdentityRegistry;

/**
 * Talks to the TendrilMesh control server: node registration (hello), peer
 * discovery, and reporting. Includes the single-use nonce required by the
 * control server's replay protection.
 */
final class ControlClient
{
    private ?ContentStore $store = null;

    public function __construct(
        private readonly NodeConfig $config,
        private readonly Client $http,
        private readonly LoggerInterface $logger,
        private readonly NodeIdentity|PeerIdentityRegistry|null $identity = null,
    ) {}

    /**
     * Attach the content store so the node credential issued by Control
     * at hello can be persisted in node_kv across requests.
     */
    public function setStore(ContentStore $store): void
    {
        $this->store = $store;
    }

    /** Resolve the current peer identity (rotation-aware). */
    private function currentIdentity(): ?NodeIdentity
    {
        return $this->identity instanceof PeerIdentityRegistry
            ? $this->identity->get()
            : $this->identity;
    }

    private function credential(): ?string
    {
        $credential = $this->store?->kvGet('control_credential');

        return is_string($credential) && $credential !== '' ? $credential : null;
    }

    private function credentialSig(string $message): ?string
    {
        $credential = $this->credential();

        return $credential === null
            ? null
            : hash_hmac('sha256', $message, $credential);
    }

    /**
     * Announce this node to the control server via POST /api/p2p/hello.
     *
     * @return array{ok: bool, peers: array<int, array<string, mixed>>, error: string|null}
     */
    public function hello(string $reputationToken): array
    {
        if (! $this->config->meshEnabled) {
            return ['ok' => false, 'peers' => [], 'error' => 'Mesh participation is disabled on this node.'];
        }

        $nonce = bin2hex(random_bytes(16));

        try {
            $response = $this->http->post("{$this->config->controlUrl}/api/p2p/hello", [
                'json' => [
                    'public_key' => $this->config->publicKey,
                    // W.3: advertise the mesh peer identity so Control's
                    // peer directory can bind peer_id ↔ address. Control
                    // relays but does not verify — binding is proven
                    // peer-to-peer via /api/p2p/identity.
                    'peer_id' => $this->currentIdentity()?->peerId(),
                    'address' => $this->config->address,
                    'signed_timestamp' => time(),
                    'nonce' => $nonce,
                    'reputation_token' => $reputationToken,
                    'display_name' => $this->config->displayName,
                    'port' => $this->config->port,
                    'geographic_region' => $this->config->region,
                    'metadata' => $this->helloMetadata(),
                    'credential_sig' => $this->credentialSig('hello:'.$nonce),
                ],
                'timeout' => 10,
            ]);

            $body = json_decode((string) $response->getBody(), true) ?: [];

            // First hello (or post-rotation) returns the contract
            // credential in plaintext exactly once — persist it.
            if (isset($body['node_credential']) && is_string($body['node_credential'])) {
                $this->store?->kvSet('control_credential', $body['node_credential']);
            }

            return ['ok' => true, 'peers' => $body['peers'] ?? [], 'error' => null];
        } catch (GuzzleException $e) {
            $this->logger->warning('Node hello failed', ['error' => $e->getMessage()]);

            return ['ok' => false, 'peers' => [], 'error' => $e->getMessage()];
        }
    }

    /**
     * Capability flags advertised in the P2P hello — remote_admin opts
     * the node into Control's remote administration, village marks it
     * as a village server for village-scoped admin surfaces.
     *
     * @return array<string, bool>|null
     */
    private function helloMetadata(): ?array
    {
        $metadata = [];
        if ($this->config->remoteAdmin) {
            $metadata['remote_admin'] = true;
        }
        if ($this->config->village) {
            $metadata['village'] = true;
        }

        return $metadata === [] ? null : $metadata;
    }

    /**
     * Liveness ping: tell the control server this node is alive so its
     * `last_seen` stays inside the peers endpoint's 24h window. Nodes
     * that never mesh-joined have no reputation token for /hello, so
     * this unauthenticated address ping is their only heartbeat.
     * Best-effort — failures are logged, never thrown.
     */
    public function markSeen(): bool
    {
        if (! $this->config->meshEnabled) {
            return false;
        }

        try {
            $this->http->post("{$this->config->controlUrl}/api/p2p/seen", [
                'json' => [
                    'address' => $this->config->address,
                    'credential_sig' => $this->credentialSig('seen:'.$this->config->address),
                ],
                'timeout' => 5,
            ]);

            return true;
        } catch (GuzzleException $e) {
            $this->logger->warning('Node seen ping failed', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Forward a support ticket to the control server's public submit
     * endpoint. Best-effort — failures are logged, never thrown.
     *
     * @param  array<string, mixed>  $payload
     */
    public function submitTicket(array $payload): bool
    {
        try {
            $this->http->post("{$this->config->controlUrl}/api/support/tickets", [
                'json' => $payload,
                'timeout' => 10,
            ]);

            return true;
        } catch (GuzzleException $e) {
            $this->logger->warning('Support ticket forward failed', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Forward village world-gap reports to the control plane for
     * collation. Best-effort — failures are logged, never thrown.
     *
     * @param  array<int, string>  $reports
     */
    public function reportVillageGaps(string $village, array $reports): bool
    {
        // Village gap reports collate at the village hub node (The
        // Village), not the control plane. When this node IS the hub
        // the caller has already stored them locally — skip the POST.
        $hub = $this->config->villageHubUrl ?? $this->config->controlUrl;
        if (rtrim($hub, '/') === rtrim($this->config->address, '/')) {
            return true;
        }
        try {
            $this->http->post(rtrim($hub, '/').'/api/village/gaps', [
                'json' => [
                    'village' => $village,
                    'node' => $this->config->publicKey,
                    'reports' => $reports,
                ],
                'timeout' => 10,
            ]);

            return true;
        } catch (GuzzleException $e) {
            $this->logger->warning('Village gap report forward failed', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Forward an avatar position report to the village hub so it can
     * keep the consolidated last-known-positions picture. Best-effort.
     *
     * @param  array<string, mixed>  $position
     */
    public function forwardVillagePosition(array $position): bool
    {
        $hub = $this->config->villageHubUrl;
        if (! is_string($hub) || $hub === '') {
            return false;
        }
        if (rtrim($hub, '/') === rtrim($this->config->address, '/')) {
            return true;
        }
        try {
            $this->http->post(rtrim($hub, '/').'/api/village/positions', [
                'json' => $position + ['forwarded_by' => $this->config->publicKey],
                'timeout' => 5,
            ]);

            return true;
        } catch (GuzzleException $e) {
            $this->logger->warning('Village position forward failed', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * POST a JSON payload to a peer/hub URL and return the decoded
     * body (empty array on failure). Used for village provisioning.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function postRemoteJson(string $url, array $payload, int $timeout = 10, array $headers = []): array
    {
        try {
            $response = $this->http->post($url, [
                'json' => $payload,
                'headers' => $headers,
                'timeout' => $timeout,
            ]);
            $body = json_decode((string) $response->getBody(), true);

            return is_array($body) ? $body : [];
        } catch (GuzzleException $e) {
            $this->logger->warning('Remote JSON post failed', [
                'url' => $url,
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * GET a JSON document from a peer node (best-effort).
     *
     * @return array<string, mixed>
     */
    public function fetchRemoteJson(string $url): array
    {
        try {
            $response = $this->http->get($url, ['timeout' => 4]);
            $body = json_decode((string) $response->getBody(), true);

            return is_array($body) ? $body : [];
        } catch (GuzzleException $e) {
            $this->logger->warning('Remote JSON fetch failed', [
                'url' => $url,
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * Fetch a peer node's village presence list (its home village).
     *
     * Returns null when the peer could not be reached, so callers can
     * distinguish "offline" from "online but empty".
     *
     * @return array<int, array<string, mixed>>|null
     */
    public function fetchRemoteVillagePresence(string $baseUrl): ?array
    {
        try {
            // federated=0 — peers return only their LOCAL presence, so
            // federation never recurses node-to-node.
            $response = $this->http->get(rtrim($baseUrl, '/').'/api/village/presence?federated=0', [
                'timeout' => 4,
            ]);
            $body = json_decode((string) $response->getBody(), true) ?: [];

            return is_array($body['presence'] ?? null) ? $body['presence'] : [];
        } catch (GuzzleException $e) {
            $this->logger->warning('Remote village presence fetch failed', [
                'peer' => $baseUrl,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Fetch the current peer list from the control server.
     *
     * @return array<int, array<string, mixed>>
     */
    public function fetchPeers(bool $regionScoped = true): array
    {
        if (! $this->config->meshEnabled) {
            return [];
        }

        try {
            $response = $this->http->get("{$this->config->controlUrl}/api/p2p/peers", [
                'query' => $regionScoped && $this->config->region
                    ? ['region' => $this->config->region]
                    : [],
                'timeout' => 10,
            ]);
            $body = json_decode((string) $response->getBody(), true) ?: [];

            return $body['peers'] ?? [];
        } catch (GuzzleException $e) {
            $this->logger->warning('Fetch peers failed', ['error' => $e->getMessage()]);

            return [];
        }
    }
}
