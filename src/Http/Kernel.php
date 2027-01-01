<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Http;

use Psr\Log\LoggerInterface;
use TendrilMesh\Core\Gossip\GossipMessage;
use TendrilMesh\Core\Identity\CanonicalJson;
use TendrilMesh\Core\Identity\PeerSigningKey;
use TendrilMesh\Node\Api\BookingApi;
use TendrilMesh\Node\Api\CapabilitiesApi;
use TendrilMesh\Node\Api\ClaimsApi;
use TendrilMesh\Node\Api\CommerceApi;
use TendrilMesh\Node\Api\CommunityApi;
use TendrilMesh\Node\Api\CredentialsApi;
use TendrilMesh\Node\Api\DashboardApi;
use TendrilMesh\Node\Api\DiagnosticsApi;
use TendrilMesh\Node\Api\DigitalCommonsApi;
use TendrilMesh\Node\Api\DomicileApi;
use TendrilMesh\Node\Api\EventsApi;
use TendrilMesh\Node\Api\GeoApi;
use TendrilMesh\Node\Api\GovernanceApi;
use TendrilMesh\Node\Api\LedgerApi;
use TendrilMesh\Node\Api\LibraryApi;
use TendrilMesh\Node\Api\ManifestsApi;
use TendrilMesh\Node\Api\MediaApi;
use TendrilMesh\Node\Api\MessagingApi;
use TendrilMesh\Node\Api\MusicApi;
use TendrilMesh\Node\Api\ObservabilityApi;
use TendrilMesh\Node\Api\OrgsApi;
use TendrilMesh\Node\Api\PencraftApi;
use TendrilMesh\Node\Api\ProjectsApi;
use TendrilMesh\Node\Api\QrApi;
use TendrilMesh\Node\Api\QuotesApi;
use TendrilMesh\Node\Api\ReputationApi;
use TendrilMesh\Node\Api\SchedulingApi;
use TendrilMesh\Node\Api\SearchApi;
use TendrilMesh\Node\Api\SeriesApi;
use TendrilMesh\Node\Api\SiteAdminApi;
use TendrilMesh\Node\Api\SocialApi;
use TendrilMesh\Node\Api\StorefrontApi;
use TendrilMesh\Node\Api\StripeApi;
use TendrilMesh\Node\Api\StudioApi;
use TendrilMesh\Node\Api\TelemetryApi;
use TendrilMesh\Node\Api\TemplatesApi;
use TendrilMesh\Node\Api\TenancyApi;
use TendrilMesh\Node\Api\TimelineApi;
use TendrilMesh\Node\Api\VaultApi;
use TendrilMesh\Node\Api\VideoApi;
use TendrilMesh\Node\Api\VillageApi;
use TendrilMesh\Node\Api\WebhooksApi;
use TendrilMesh\Node\Api\WorkflowsApi;
use TendrilMesh\Node\Assets\AssetServer;
use TendrilMesh\Node\Auth\ApiAuth;
use TendrilMesh\Node\Auth\AuthService;
use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Content\ContentMerger;
use TendrilMesh\Node\Content\ContentStore;
use TendrilMesh\Node\Gossip\GossipClient;
use TendrilMesh\Node\Identity\NodeIdentity;
use TendrilMesh\Node\Identity\PeerIdentityRegistry;
use TendrilMesh\Node\Realtime\ReverbBroadcaster;
use TendrilMesh\Node\Replication\ReplicationStore;
use TendrilMesh\Node\Reporting\ControlClient;
use TendrilMesh\Node\Resource\ResourceFetcher;
use TendrilMesh\Node\Resource\ResourceStore;
use TendrilMesh\Node\Security\RateLimiter;
use TendrilMesh\Node\Site\SiteConfigStore;
use TendrilMesh\Node\Workload\WorkloadRegistry;
use TendrilMesh\Node\Workload\WorkloadStore;

/**
 * Minimal front-controller kernel. No framework — just enough routing for a
 * node: serve the WASM site (shell + config API + assets), serve
 * content-addressed assets, and accept inbound gossip.
 */
final class Kernel
{
    public function __construct(
        private readonly NodeConfig $config,
        private readonly AssetServer $assets,
        private readonly GossipClient $gossip,
        private readonly LoggerInterface $logger,
        private readonly SiteConfigStore $sites,
        private readonly ?ContentMerger $content = null,
        private readonly ?ContentStore $contentStore = null,
        private readonly ?ApiAuth $auth = null,
        private readonly ?AuthService $authService = null,
        private readonly ?DashboardApi $dashboard = null,
        private readonly ?ObservabilityApi $observability = null,
        private readonly ?SiteAdminApi $siteAdmin = null,
        private readonly ?ReputationApi $reputation = null,
        private readonly ?DigitalCommonsApi $digitalCommons = null,
        private readonly ?CommunityApi $community = null,
        private readonly ?SeriesApi $series = null,
        private readonly ?EventsApi $events = null,
        private readonly ?MusicApi $music = null,
        private readonly ?MessagingApi $messaging = null,
        private readonly ?CommerceApi $commerce = null,
        private readonly ?TimelineApi $timeline = null,
        private readonly ?ReverbBroadcaster $realtime = null,
        private readonly ?DiagnosticsApi $diagnostics = null,
        private readonly ?ControlClient $control = null,
        private readonly ?VillageApi $village = null,
        private readonly ?BookingApi $booking = null,
        private readonly ?SocialApi $social = null,
        private readonly ?TemplatesApi $templates = null,
        private readonly ?WorkflowsApi $workflows = null,
        private readonly ?SchedulingApi $scheduling = null,
        private readonly ?ClaimsApi $claims = null,
        private readonly ?StorefrontApi $storefront = null,
        private readonly ?GovernanceApi $governance = null,
        private readonly ?VaultApi $vault = null,
        private readonly ?MediaApi $media = null,
        private readonly ?TenancyApi $tenancy = null,
        private readonly ?CredentialsApi $credentials = null,
        private readonly ?GeoApi $geo = null,
        private readonly ?SearchApi $search = null,
        private readonly ?CapabilitiesApi $capabilities = null,
        private readonly ?LedgerApi $ledger = null,
        private readonly ?WebhooksApi $webhooks = null,
        private readonly ?ManifestsApi $manifests = null,
        private readonly ?QuotesApi $quotes = null,
        private readonly ?TelemetryApi $telemetry = null,
        private readonly ?ProjectsApi $projects = null,
        private readonly ?LibraryApi $library = null,
        private readonly ?QrApi $qr = null,
        private readonly ?PencraftApi $pencraft = null,
        private readonly ?StudioApi $studio = null,
        private readonly ?VideoApi $video = null,
        private readonly ?StripeApi $stripe = null,
        private readonly ?DomicileApi $domicile = null,
        private readonly ?OrgsApi $orgs = null,
        private readonly NodeIdentity|PeerIdentityRegistry|null $identity = null,
        private readonly ?ReplicationStore $replication = null,
        private readonly ?WorkloadStore $workloads = null,
        private readonly ?WorkloadRegistry $workloadRegistry = null,
        private readonly ?ResourceStore $resources = null,
    ) {
        Response::setCorsOrigins($config->corsOrigins);
    }

    /**
     * @param  array<string, mixed>  $query  Query-string parameters ($_GET)
     * @param  array<string, mixed>  $files  Uploaded files ($_FILES)
     */
    public function handle(
        string $method,
        string $path,
        string $rawBody,
        ?string $host = null,
        array $query = [],
        ?string $referer = null,
        ?string $authorization = null,
        array $files = [],
        ?string $ip = null,
        ?array $proxyActor = null,
    ): Response {
        $start = microtime(true);

        // Rate limit sensitive write/auth endpoints before dispatch.
        if ($this->contentStore !== null && str_starts_with($path, '/api/')) {
            $limited = (new RateLimiter($this->contentStore))
                ->check($method, $path, $ip);
            if ($limited !== null) {
                return Response::json([
                    'error' => 'Rate limit exceeded — try again later.',
                    'retry_after' => $limited['retry_after'],
                ], 429);
            }
        }

        $response = $this->dispatch(
            $method, $path, $rawBody, $host, $query, $referer, $authorization, $files, $ip, $proxyActor
        );

        // Every successful mutating API call is broadcast so dashboards and
        // public pages live-update immediately instead of waiting for the
        // next poll tick.
        $this->broadcastMutation($method, $path, $host, $response->status);

        // Request log feeds the server-log viewer and traffic analytics.
        // Static WASM assets are excluded — they're noise, not traffic.
        if ($this->contentStore !== null && ! str_starts_with($path, '/wasm/')) {
            $this->contentStore->logRequest(
                $method,
                $path,
                $response->status,
                (int) round((microtime(true) - $start) * 1000),
                $ip,
                $referer,
            );

            // Surface request errors on the server-logs channel for the
            // log viewer widget (INFO traffic stays in the DB only).
            if ($response->status >= 400) {
                $this->realtime?->broadcast('log-emitted', ["server-logs.{$this->channelDomain($host)}"], [
                    'timestamp' => date('c'),
                    'level' => $response->status >= 500 ? 'ERROR' : 'WARNING',
                    'method' => $method,
                    'path' => $path,
                    'status' => $response->status,
                ]);
            }
            if ($this->shouldBroadcastTelemetry($method, $path, $response->status)) {
                $this->broadcastTelemetry($host);
            }
        }

        // Keep the mesh warm: peers only refresh last_seen when they
        // receive gossip, and gossip was previously only sent on join —
        // so every node went "stale" ~5 minutes after joining. Send a
        // peer_discovery heartbeat at most every HEARTBEAT_SECONDS,
        // driven opportunistically by incoming API traffic.
        if (str_starts_with($path, '/api/')) {
            $this->maybeGossipHeartbeat();
            $this->maybeHousekeeping();
        }

        return $response;
    }

    private const HOUSEKEEPING_SECONDS = 300;

    private const HEALTH_PURGE_SECONDS = 3600;

    /**
     * Periodic maintenance that must not depend on a specific endpoint
     * being hit: village reputation/event ticks and the health-record
     * retention purge. Runs at most every HOUSEKEEPING_SECONDS on API
     * traffic; sub-tasks self-gate on their own (longer) intervals.
     * Timestamp lives in node_kv because php -S rebuilds per request.
     */
    private function maybeHousekeeping(): void
    {
        if ($this->contentStore === null) {
            return;
        }
        try {
            $last = (int) ($this->contentStore->kvGet('housekeeping_last') ?? '0');
            if (time() - $last < self::HOUSEKEEPING_SECONDS) {
                return;
            }
            $this->contentStore->kvSet('housekeeping_last', (string) time());

            $this->village?->tick();

            $this->booking?->sendDueReminders();

            $purgeLast = (int) ($this->contentStore->kvGet('health_purge_last') ?? '0');
            if (time() - $purgeLast >= self::HEALTH_PURGE_SECONDS) {
                $this->contentStore->kvSet('health_purge_last', (string) time());
                $this->contentStore->purgeExpiredHealthRecords(false);
            }
        } catch (\Throwable) {
            // Housekeeping is best-effort — never break request handling.
        }
    }

    /**
     * Force a gossip heartbeat regardless of the opportunistic interval —
     * used by the `gossip:tick` artisan command.
     */
    public function tickGossip(): void
    {
        // W.2: drain durable outbound queue first (retries/dead-letters),
        // then the opportunistic announce heartbeat.
        try {
            $this->gossip->drainOutbound();
            $this->gossip->drainMailbox();
            $this->gossip->drainStateSync();
            $this->gossip->drainWorkload();
        } catch (\Throwable) {
            // Queue drain is best-effort — never break the tick.
        }
        $this->maybeGossipHeartbeat(force: true);
    }

    private const GOSSIP_HEARTBEAT_SECONDS = 240;

    private const CONTROL_SEEN_SECONDS = 1800;

    /**
     * W.3: a peer with no gossip/contact evidence for this long is
     * marked stale and skipped for gossip fan-out. Silence is not
     * death — stale peers stay mailbox-routable and any contact
     * clears the flag. 48h sits between Control's 24h directory
     * window and the 7d mailbox TTL.
     */
    private const PEER_STALE_SECONDS = 172800;

    /**
     * Fan a peer_discovery heartbeat out to all known peers when the last
     * one is older than GOSSIP_HEARTBEAT_SECONDS. Timestamp lives in
     * node_kv because php -S rebuilds the app per request.
     */
    private function maybeGossipHeartbeat(bool $force = false): void
    {
        if (! $this->config->meshEnabled || $this->contentStore === null) {
            return;
        }
        try {
            $last = (int) ($this->contentStore->kvGet('p2p_last_heartbeat') ?? '0');
            if (! $force && time() - $last < self::GOSSIP_HEARTBEAT_SECONDS) {
                return;
            }
            $this->ensureControlTrust();
            $this->maybeControlSeen();
            // W.3: refresh stale flags on the same throttle as the
            // heartbeat — cheap UPDATE, and contact since the last
            // sweep has already cleared flags via upsertPeer.
            $this->contentStore->markStalePeers(self::PEER_STALE_SECONDS);
            $this->markPeersStaleByDeliveryEvidence();
            $peerUrls = [];
            $knownPeerIds = [];
            foreach ($this->contentStore->peers() as $peer) {
                $address = $peer['address'] ?? null;
                // Stale peers are skipped as gossip targets — announcing
                // discovery to a silent peer wastes retries; they remain
                // knownPeerIds entries (dedup) and mailbox-routable.
                if ((int) ($peer['stale'] ?? 0) === 0
                    && is_string($address) && $address !== '') {
                    $peerUrls[] = rtrim($address, '/');
                }
                if (isset($peer['peer_id'])) {
                    $knownPeerIds[] = (string) $peer['peer_id'];
                }
            }
            // W.3 bootstrap independence: configured seeds are always
            // announce targets, so a node with zero known peers (or an
            // unreachable Control) still gossips discovery outward.
            foreach ($this->config->meshSeeds as $seed) {
                if (! in_array($seed, $peerUrls, true)) {
                    $peerUrls[] = $seed;
                }
            }
            // W.3.0 route preference: proven-healthy relays first —
            // ordering only, the durable queue still covers all targets.
            $peerUrls = $this->gossip->rankPeerUrls($peerUrls);
            if ($peerUrls === []) {
                return;
            }
            // Stamp before fan-out so a slow peer can't trigger a retry
            // storm on the next request.
            $this->contentStore->kvSet('p2p_last_heartbeat', (string) time());

            // W.1.1: a configured issuer attestation is this node's own
            // third-party endorsement — record it locally (idempotent
            // upsert) so recovery succession applies to inbound mail
            // addressed to a retired predecessor, then advertise it.
            if ($this->config->issuerAttestation !== null) {
                $this->gossip->recordPeerAttestation($this->config->issuerAttestation);
            }

            $token = (string) ($this->contentStore->kvGet('p2p_reputation_token') ?? '');
            $trustedPeers = [];
            foreach ($this->contentStore->peers() as $p) {
                if (((float) ($p['trust_level'] ?? 0)) > 0) {
                    $trustedPeers[] = [
                        'peer_id' => $p['peer_id'],
                        'address' => $p['address'],
                        'trust_level' => (float) $p['trust_level'],
                        'trust_source' => $p['trust_source'],
                    ];
                }
            }
            $this->gossip->announce($peerUrls, $knownPeerIds, $token, $this->tokenScore($token), $trustedPeers, $this->config->issuerAttestation);
        } catch (\Throwable) {
            // Heartbeats are best-effort — never break request handling.
        }
    }

    /**
     * W.3 reachability evidence: a peer whose gossip deliveries keep
     * dead-lettering is stale faster than the silence window — sustained
     * transport failure IS evidence of unreachability. Thresholds are
     * deliberately conservative: ≥3 consecutive failures, ≥1 dead-letter,
     * and no successful delivery in 7 days. Any success resets
     * consecutive_failures, so a flaky-but-alive peer is never marked.
     */
    private function markPeersStaleByDeliveryEvidence(): void
    {
        if ($this->gossip === null || $this->contentStore === null) {
            return;
        }
        $weekAgo = time() - 7 * 86400;
        foreach ($this->gossip->targetHealth() as $target => $h) {
            $recentSuccess = $h['last_success_at'] !== null && $h['last_success_at'] >= $weekAgo;
            if ($h['consecutive_failures'] >= 3
                && $h['dead_letters'] >= 1
                && ! $recentSuccess) {
                $this->contentStore->markPeerStaleByAddress((string) $target);
            }
        }
    }

    /**
     * Refresh this node's last_seen on the control server at most every
     * CONTROL_SEEN_SECONDS. Control's peers endpoint drops nodes whose
     * last_seen is older than 24h, which made village atlases lose peer
     * villages — nodes that never mesh-joined have no token for /hello,
     * so this ping is their heartbeat.
     */
    private function maybeControlSeen(): void
    {
        if ($this->control === null || $this->contentStore === null) {
            return;
        }
        $last = (int) ($this->contentStore->kvGet('p2p_last_control_seen') ?? '0');
        if (time() - $last < self::CONTROL_SEEN_SECONDS) {
            return;
        }
        $this->contentStore->kvSet('p2p_last_control_seen', (string) time());

        // Nodes that joined the mesh before the contract credential
        // existed pick it up here: re-hello with the stored reputation
        // token until Control issues a credential, then fall back to
        // the lightweight seen ping.
        $token = $this->contentStore->kvGet('p2p_reputation_token');
        if ($token !== null && $this->contentStore->kvGet('control_credential') === null) {
            $lastHello = (int) ($this->contentStore->kvGet('p2p_last_control_hello') ?? '0');
            if (time() - $lastHello >= 600) {
                $this->contentStore->kvSet('p2p_last_control_hello', (string) time());
                $this->control->hello($token);

                return;
            }
        }

        $this->control->markSeen();
    }

    /**
     * Every node trusts the control plane by default. The bootstrap
     * relationship is recorded here (not only on /api/p2p/join) so nodes
     * that never completed a mesh join still recognize control — and
     * heartbeats have a peer address to reach it at.
     */
    private function ensureControlTrust(): void
    {
        $controlUrl = rtrim((string) ($this->config->controlUrl ?? ''), '/');
        if ($controlUrl === '') {
            return;
        }
        foreach ($this->contentStore->peers() as $peer) {
            if (($peer['peer_id'] ?? '') === 'control') {
                return;
            }
        }
        $this->contentStore->bootstrapTrustedPeer('control', $controlUrl);
    }

    /**
     * Extract the self-reported reputation score embedded in a
     * reputation token (base64 json {score, ...}) for gossip payloads.
     * Returns 0.0 for missing/malformed tokens — peers treat it as a
     * hint, not proof.
     */
    private function tokenScore(string $token): float
    {
        if ($token === '') {
            return 0.0;
        }
        $decoded = json_decode((string) base64_decode($token, true), true);
        $score = is_array($decoded) ? ($decoded['score'] ?? null) : null;

        return is_numeric($score) ? (float) $score : 0.0;
    }

    /**
     * @param  array<string, mixed>  $query  Query-string parameters ($_GET)
     * @param  array<string, mixed>  $files  Uploaded files ($_FILES)
     */
    private function dispatch(
        string $method,
        string $path,
        string $rawBody,
        ?string $host = null,
        array $query = [],
        ?string $referer = null,
        ?string $authorization = null,
        array $files = [],
        ?string $ip = null,
        ?array $proxyActor = null,
    ): Response {
        $host = $host ?? 'localhost';

        // CORS preflight — the WASM frontend calls the API cross-origin
        if ($method === 'OPTIONS') {
            return Response::json(['ok' => true], 204);
        }

        // Stealth sites (`privacy.stealth` in the site definition): the
        // public surface shrinks to the sanitized config endpoints, a
        // whitelisted content read, auth, and the p2p mesh capability
        // surface. Anonymous callers get default-deny on everything
        // else; authenticated members are unaffected. Every response
        // also carries X-Robots-Tag: noindex, nofollow.
        $stealthSite = $this->stealthSite($host);
        // Reset every request — php -S reuses the process across
        // requests, and multi-domain nodes can serve stealth and
        // public sites from the same process.
        Response::setRobotsTag($stealthSite ? 'noindex, nofollow' : null);
        $stealthAnon = $stealthSite
            && $this->resolveActor($authorization, $proxyActor) === null;
        if ($stealthAnon
            && str_starts_with($path, '/api/')
            && ! $this->stealthApiAllowed($path)) {
            return Response::json(['error' => 'Authentication required'], 401);
        }

        // Peer identity (W.1): public key ids + self-issued attestation.
        // Public by nature — safe for any mesh peer or operator to fetch.
        if ($method === 'GET' && $path === '/api/p2p/identity') {
            $identity = $this->currentIdentity();
            if ($identity === null) {
                return Response::json(['error' => 'Peer identity not provisioned'], 503);
            }

            return Response::json([
                'identity' => $identity->publicDocument(),
                'attestation' => $identity->attestation(),
            ]);
        }

        // W.1 key rotation — operator-only (admin session required).
        // The previous signing key stays valid for its advertised grace
        // window; pass grace_seconds=0 for immediate revocation.
        if ($method === 'POST' && $path === '/api/p2p/identity/rotate') {
            $actor = $this->resolveActor($authorization, $proxyActor);
            if ($actor === null
                || ! in_array($actor['role'] ?? '', ['admin', 'superAdmin'], true)) {
                return Response::json(['error' => 'Unauthenticated'], 401);
            }
            $registry = $this->identity instanceof PeerIdentityRegistry ? $this->identity : null;
            if ($registry === null) {
                return Response::json(['error' => 'Peer identity not provisioned'], 503);
            }
            $input = json_decode($rawBody, true);
            $grace = max(0, (int) (is_array($input) ? ($input['grace_seconds'] ?? NodeIdentity::DEFAULT_GRACE_SECONDS) : NodeIdentity::DEFAULT_GRACE_SECONDS));
            $new = $registry->rotate($grace);

            return Response::json([
                'rotated' => true,
                'peer_id' => $new->peerId(),
                'signing' => $new->signingKey()->keyId(),
                'grace_seconds' => $grace,
            ]);
        }

        // W.1.1/W.1.2 trusted-issuer attestation + recovery evidence —
        // admin-only read of what this node has verified and recorded.
        if ($method === 'GET' && $path === '/api/p2p/identity/attestations') {
            $denied = $this->requireMeshAdmin($authorization, $proxyActor);
            if ($denied !== null) {
                return $denied;
            }

            return Response::json([
                'attestations' => $this->gossip->attestations(),
                'recoveries' => $this->gossip->recoveries(),
                'trusted_attesters' => $this->config->trustedAttesters,
            ]);
        }

        // W.9.0 mesh health: one admin-gated aggregate across every
        // mesh plane — identity, durable queues, peer evidence,
        // workloads, resources, replication, governance. Read-only.
        if ($method === 'GET' && $path === '/api/p2p/mesh/health') {
            $denied = $this->requireMeshAdmin($authorization, $proxyActor);
            if ($denied !== null) {
                return $denied;
            }
            $identity = $this->currentIdentity();
            $peers = $this->contentStore?->peers() ?? [];
            $fresh = count(array_filter($peers, static fn (array $p): bool => (int) ($p['stale'] ?? 0) === 0));

            return Response::json([
                'mesh_enabled' => $this->config->meshEnabled,
                'identity' => $identity === null ? null : [
                    'peer_id' => $identity->peerId(),
                    'node_id' => $identity->nodeId,
                ],
                'gossip' => $this->gossip->meshHealth(),
                'peers' => [
                    'total' => count($peers),
                    'fresh' => $fresh,
                    'stale' => count($peers) - $fresh,
                ],
                'workloads' => $this->workloads?->countsByStatus() ?? [],
                'resources' => $this->resources?->statusCounts() ?? [],
                'replication_conflicts' => $this->replication?->conflictCount() ?? 0,
            ]);
        }

        // Inbound gossip
        if ($method === 'POST' && $path === '/api/p2p/gossip') {
            $message = json_decode($rawBody, true);
            if (! is_array($message)) {
                return Response::json(['error' => 'Invalid JSON'], 400);
            }
            // W.7.0: governance claims ride config_update (spec maps it
            // to the governance class) — dispatch to the revocation
            // handler, which applies honored claims and relays them.
            // Not peer-upsert traffic, so it returns before that block.
            if (($message['type'] ?? null) === 'config_update'
                && isset($message['payload']['governance'])) {
                $result = $this->gossip->receiveGovernance($message, $this->meshPeerUrls());
                if (($result['accepted'] ?? false) && $this->contentStore !== null) {
                    $this->contentStore->recordMeshTelemetryEvent('received');
                }

                return Response::json($result);
            }
            $result = $this->gossip->receive($message);

            if ($result['accepted'] && $this->contentStore !== null) {
                $this->contentStore->recordMeshTelemetryEvent('received');
                $peerId = $message['from_peer_id'] ?? null;
                if (is_string($peerId) && $peerId !== '') {
                    $location = $message['payload']['location'] ?? null;
                    $score = $message['payload']['reputation_score'] ?? null;
                    // W.3 capability discovery: attested caps are
                    // evidence for routing, never authorization.
                    $caps = $message['payload']['attestation']['caps'] ?? null;
                    $this->contentStore->upsertPeer(
                        $peerId,
                        is_string($location) ? $location : null,
                        is_numeric($score) ? (float) $score : 0.0,
                        is_array($caps) ? array_values(array_filter($caps, 'is_string')) : null
                    );

                    // W.3.0 partition-heal convergence: trusted_peers
                    // are secondhand address hints — upserted via
                    // hintPeer (routing only, never freshness or
                    // trust) so a healed partition merges peer views
                    // without a relay being able to fake liveness.
                    $hints = $message['payload']['trusted_peers'] ?? null;
                    if (is_array($hints)) {
                        $selfPeer = $this->currentIdentity()?->peerId();
                        foreach (array_slice($hints, 0, 10) as $hint) {
                            if (! is_array($hint)) {
                                continue;
                            }
                            $hintId = $hint['peer_id'] ?? null;
                            $hintAddr = $hint['address'] ?? null;
                            if (! is_string($hintId) || $hintId === '' || strlen($hintId) > 128
                                || ($selfPeer !== null && $hintId === $selfPeer)
                                || ! is_string($hintAddr) || $hintAddr === '' || strlen($hintAddr) > 512
                                || preg_match('#^https?://#', $hintAddr) !== 1) {
                                continue;
                            }
                            $this->contentStore->hintPeer($hintId, rtrim($hintAddr, '/'));
                        }
                    }
                }

                // W.1.1 trusted-issuer attestation: a third-party
                // PeerAttestation document riding the gossip payload —
                // verified self-contained and recorded only when the
                // issuer is in this node's trusted_attesters. A
                // recovery_of claim additionally records succession so
                // mail addressed to a retired peer_id can resolve.
                $issuerAtt = $message['payload']['issuer_attestation'] ?? null;
                if (is_array($issuerAtt)) {
                    $this->gossip->recordPeerAttestation($issuerAtt);
                }
            }

            return Response::json($result, $result['accepted'] ? 200 : 200);
        }

        // Addressed mailbox transport (W.2): store-and-forward app
        // messages — no gossip fan-out. Inbound is open to mesh peers
        // (signature-verified); inbox read/consume/send are admin-only.
        if ($method === 'POST' && $path === '/api/p2p/mailbox') {
            $message = json_decode($rawBody, true);
            if (! is_array($message)) {
                return Response::json(['error' => 'Invalid JSON'], 400);
            }

            $result = $this->gossip->receiveMailbox($message);
            if (($result['accepted'] ?? false) && $this->contentStore !== null) {
                $this->contentStore->recordMeshTelemetryEvent('received');
                if (($result['relayed'] ?? false) === true) {
                    $this->contentStore->recordMeshTelemetryEvent('passthrough');
                }
            }

            return Response::json($result);
        }

        // Xylem device peers (Workstream S): device-held keys can't run
        // a listener or hold the shared HMAC key, so they authenticate
        // with a peer_sig over a CanonicalJson doc instead. Attach
        // sponsors a pull mailbox; inbox/pull drains it. Both are
        // gated on the node's devicePeers opt-in.
        if ($method === 'POST' && $path === '/api/p2p/device/attach') {
            return $this->devicePeerAuth('attach', $rawBody);
        }
        if ($method === 'POST' && $path === '/api/p2p/mailbox/inbox/pull') {
            return $this->devicePeerAuth('pull', $rawBody);
        }

        // State-sync transport (W.4): verified envelope → merge engine.
        // Transport accepts the batch; per-record outcomes come from
        // the replication store's causality merge, never silent wins.
        if ($method === 'POST' && $path === '/api/p2p/state-sync') {
            $message = json_decode($rawBody, true);
            if (! is_array($message)) {
                return Response::json(['error' => 'Invalid JSON'], 400);
            }
            $result = $this->gossip->receiveStateSync($message);
            if (! $result['accepted'] || $this->replication === null) {
                return Response::json($result, ($result['accepted'] ?? false) ? 200 : 200);
            }

            $outcomes = [];
            foreach ($result['records'] as $record) {
                $outcomes[] = $this->replication->applyRemote($record);
            }

            // Anti-entropy probe: echo per-type causal digests so the
            // requester can detect divergence cheaply (W.4.1).
            $digests = [];
            foreach (array_slice($result['digest_request'] ?? [], 0, 20) as $type) {
                if (is_string($type) && $type !== '') {
                    $digests[$type] = $this->replication->digest($type);
                }
            }

            // Pull-side anti-entropy: serve bounded pendingSync rows
            // for requested types (W.4.1). Caps keep a probe from
            // becoming an unbounded table dump.
            $syncRecords = [];
            $limit = max(1, min((int) ($result['records_request_limit'] ?? 100), 200));
            foreach (array_slice($result['records_request'] ?? [], 0, 10) as $type) {
                if (! is_string($type) || $type === '') {
                    continue;
                }
                foreach ($this->replication->pendingSync($type, null, $limit) as $row) {
                    $syncRecords[] = $row;
                }
            }

            return Response::json([
                'accepted' => true,
                'records' => count($result['records']),
                'outcomes' => $outcomes,
                'digests' => $digests,
                'sync_records' => $syncRecords,
                'peer_signature' => $result['peer_signature'] ?? null,
            ]);
        }

        // ---- replicated state API (W.4, admin-only) -------------------------

        // Local write: stamp + store a record that opts into replication.
        if ($method === 'POST' && $path === '/api/p2p/state/write') {
            $denied = $this->requireMeshAdmin($authorization, $proxyActor);
            if ($denied !== null) {
                return $denied;
            }
            if ($this->replication === null) {
                return Response::json(['error' => 'Replication store not configured'], 503);
            }
            $input = json_decode($rawBody, true);
            $type = is_array($input) ? ($input['record_type'] ?? null) : null;
            $id = is_array($input) ? ($input['record_id'] ?? null) : null;
            $payload = is_array($input) ? ($input['payload'] ?? null) : null;
            if (! is_string($type) || $type === '' || ! is_string($id) || $id === '' || ! is_array($payload)) {
                return Response::json(['error' => 'record_type, record_id, and payload (object) are required'], 422);
            }
            $expiresAt = isset($input['expires_at']) && is_numeric($input['expires_at']) ? (int) $input['expires_at'] : null;
            $record = $this->replication->writeLocal(
                $type, $id, $payload,
                (bool) ($input['tombstone'] ?? false),
                isset($input['owner']) && is_string($input['owner']) ? $input['owner'] : null,
                $expiresAt
            );

            return Response::json(['record' => $record->toArray()], 201);
        }

        if ($method === 'GET' && $path === '/api/p2p/state/records') {
            $denied = $this->requireMeshAdmin($authorization, $proxyActor);
            if ($denied !== null) {
                return $denied;
            }
            if ($this->replication === null) {
                return Response::json(['error' => 'Replication store not configured'], 503);
            }
            $type = $query['type'] ?? null;
            if (! is_string($type) || $type === '') {
                return Response::json(['error' => 'type query param is required'], 422);
            }

            return Response::json(['records' => $this->replication->records($type)]);
        }

        if ($method === 'GET' && $path === '/api/p2p/state/conflicts') {
            $denied = $this->requireMeshAdmin($authorization, $proxyActor);
            if ($denied !== null) {
                return $denied;
            }
            if ($this->replication === null) {
                return Response::json(['error' => 'Replication store not configured'], 503);
            }

            return Response::json([
                'conflicts' => $this->replication->conflicts(),
                'total' => $this->replication->conflictCount(),
            ]);
        }

        // Push pending records of a type to explicit peer URLs.
        if ($method === 'POST' && $path === '/api/p2p/state-sync/send') {
            $denied = $this->requireMeshAdmin($authorization, $proxyActor);
            if ($denied !== null) {
                return $denied;
            }
            if ($this->replication === null || $this->gossip === null) {
                return Response::json(['error' => 'Replication not configured'], 503);
            }
            $input = json_decode($rawBody, true);
            $type = is_array($input) ? ($input['record_type'] ?? null) : null;
            $targets = is_array($input) ? ($input['targets'] ?? null) : null;
            if (! is_string($type) || $type === '' || ! is_array($targets)) {
                return Response::json(['error' => 'record_type and targets (array) are required'], 422);
            }
            $urls = array_values(array_filter(array_map(
                static fn ($u) => is_string($u) ? rtrim($u, '/') : null, $targets
            )));
            if ($urls === []) {
                return Response::json(['error' => 'No valid target URLs'], 422);
            }
            $records = $this->replication->pendingSync($type);
            if ($records === []) {
                return Response::json(['delivered' => 0, 'records' => 0]);
            }

            $digestRequest = is_array($input['digest_request'] ?? null) ? $input['digest_request'] : [];

            return Response::json([
                'delivered' => $this->gossip->sendStateSync($records, $urls, $digestRequest),
                'records' => count($records),
            ]);
        }

        // W.5 workload transport: verified envelope → durable offer.
        // Transport accepts the offer; scheduling/execution is an
        // operator decision, never automatic.
        if ($method === 'POST' && $path === '/api/p2p/workload') {
            $message = json_decode($rawBody, true);
            if (! is_array($message)) {
                return Response::json(['error' => 'Invalid JSON'], 400);
            }
            $result = $this->gossip->receiveWorkload($message);
            if (! ($result['accepted'] ?? false)) {
                return Response::json($result);
            }

            // W.5.2: result notices resolve a sent offer — no offer
            // row is created for them.
            if (($result['result'] ?? null) !== null && $this->workloads !== null) {
                // W.5.3 result integrity: verify the executor's
                // signature over the result claims when its key is
                // known (recorded as peer evidence during envelope
                // verification). Unknown key → null, never assumed.
                $verified = null;
                $executor = $result['result']['executor'] ?? null;
                if (is_array($executor)
                    && isset($executor['peer_id'], $executor['sig'])
                    && is_string($executor['peer_id']) && is_string($executor['sig'])) {
                    $key = $this->gossip->peerKey($executor['peer_id']);
                    $sig = PeerSigningKey::base64UrlDecode($executor['sig']);
                    if ($key !== null && $sig !== null) {
                        $claims = [
                            'offer_id' => $result['result']['offer_id'],
                            'ref' => $result['result']['ref'],
                            'status' => $result['result']['status'],
                            'result' => $result['result']['result'],
                            'completed_at' => $result['result']['completed_at'],
                        ];
                        $verified = PeerSigningKey::verify(
                            CanonicalJson::encode($claims), $sig, (string) $key['public_key']
                        );
                    }
                }
                $resolved = $this->workloads->resolveSent($result['result'], $verified);

                return Response::json([
                    'accepted' => true,
                    'resolved' => $resolved,
                    'verified' => $verified,
                    'peer_signature' => $result['peer_signature'] ?? null,
                ]);
            }

            if ($result['offer'] === null || $this->workloads === null) {
                return Response::json($result);
            }
            $this->workloads->expireStale();
            $stored = $this->workloads->recordOffer($result['offer']);
            if ($stored === 'quota_exceeded') {
                // W.5.4: admission refused — the submitter sees a
                // retryable failure with the reason recorded.
                return Response::json([
                    'accepted' => false,
                    'reason' => 'quota_exceeded',
                    'offer_id' => $result['offer']['id'],
                ]);
            }

            // W.7.1 capability grants: verify the submitter's signed
            // mesh.capgrant/1 grant and enforce per-capability
            // 'require' policy. Authorization precedes the approval
            // gate — a missing/invalid grant rejects the offer for
            // audit before policy ever sees it. Only on first record.
            if ($stored === 'recorded' && $this->workloads !== null) {
                $grantVerified = $this->verifyCapabilityGrant($result['offer']);
                $this->workloads->setGrantVerification($result['offer']['id'], $grantVerified);
                if ($this->workloadGrantPolicy($result['offer']['capability']) === 'require'
                    && $grantVerified !== true) {
                    $reason = $grantVerified === false ? 'grant_invalid'
                        : (($result['offer']['grant'] ?? null) === null ? 'grant_missing' : 'grant_unverified');
                    $this->workloadApplyDecision(
                        $result['offer']['id'], WorkloadStore::STATUS_REJECTED, 'policy:grant:'.$reason
                    );

                    return Response::json([
                        'accepted' => false,
                        'reason' => $reason,
                        'offer_id' => $result['offer']['id'],
                        'peer_signature' => $result['peer_signature'] ?? null,
                    ]);
                }
            }

            // W.5.6 approval gate: capability policy decides without
            // an operator round-trip. 'auto' runs the shared decision
            // path (limits still apply, execution is synchronous in
            // this request); 'deny' rejects for audit. Only on first
            // record — duplicate redelivery must not re-execute.
            if ($stored === 'recorded' && $this->workloads !== null) {
                $policy = $this->workloadApprovalPolicy($result['offer']['capability']);
                if ($policy !== 'manual') {
                    $decision = $policy === 'auto'
                        ? WorkloadStore::STATUS_ACCEPTED
                        : WorkloadStore::STATUS_REJECTED;
                    $auto = $this->workloadApplyDecision(
                        $result['offer']['id'], $decision, 'policy:'.$policy
                    );
                    $autoPayload = json_decode((string) $auto->body, true) ?: [];

                    return Response::json($autoPayload + [
                        'accepted' => true,
                        'stored' => $stored,
                        'offer_id' => $result['offer']['id'],
                        'policy' => $policy,
                        'peer_signature' => $result['peer_signature'] ?? null,
                    ], $auto->status);
                }
            }

            return Response::json([
                'accepted' => true,
                'stored' => $stored,
                'offer_id' => $result['offer']['id'],
                'peer_signature' => $result['peer_signature'] ?? null,
            ]);
        }

        // W.6 resource transfer: verified-envelope requests for a
        // resource manifest or a single chunk. Content hashes in the
        // manifest are the integrity boundary — responses need no
        // signature of their own.
        if ($method === 'POST' && $path === '/api/p2p/resource') {
            $message = json_decode($rawBody, true);
            if (! is_array($message)) {
                return Response::json(['error' => 'Invalid JSON'], 400);
            }
            $result = $this->gossip->receiveResourceRequest($message);
            if (! ($result['accepted'] ?? false)) {
                return Response::json($result);
            }
            if ($this->resources === null) {
                return Response::json(['accepted' => false, 'reason' => 'resource_unavailable']);
            }
            $request = $result['request'];
            // W.7.3 serve gate: the manifest carries permission +
            // origin — non-public resources need a valid read grant
            // before EITHER the manifest or its chunks are served.
            $manifest = $this->resources->manifest($request['resource_id']);
            if ($manifest === null) {
                return Response::json(['accepted' => false, 'reason' => 'not_found']);
            }
            if (! $this->resourceServeAllowed($manifest, $request)) {
                return Response::json(['accepted' => false, 'reason' => 'permission_denied']);
            }
            if ($request['kind'] === 'manifest') {
                return Response::json([
                    'accepted' => true,
                    'manifest' => $manifest,
                    'peer_signature' => $result['peer_signature'] ?? null,
                ]);
            }
            $chunk = $this->resources->chunk($request['resource_id'], (int) $request['index']);
            if ($chunk === null) {
                return Response::json(['accepted' => false, 'reason' => 'not_found']);
            }

            return Response::json([
                'accepted' => true,
                'chunk' => [
                    'index' => $chunk['index'],
                    'sha256' => $chunk['sha256'],
                    'size' => $chunk['size'],
                    'data' => base64_encode($chunk['data']),
                ],
                'peer_signature' => $result['peer_signature'] ?? null,
            ]);
        }

        // Admin: list published mesh resources.
        if ($method === 'GET' && $path === '/api/p2p/resources') {
            $denied = $this->requireMeshAdmin($authorization, $proxyActor);
            if ($denied !== null) {
                return $denied;
            }
            if ($this->resources === null) {
                return Response::json(['error' => 'Resource store not configured'], 503);
            }

            return Response::json([
                'resources' => $this->resources->listResources(isset($query['limit']) ? (int) $query['limit'] : 100),
            ]);
        }

        // Admin: full manifest for a locally published resource.
        if ($method === 'GET' && preg_match('#^/api/p2p/resources/([0-9a-f]{64})$#', $path, $m) === 1) {
            $denied = $this->requireMeshAdmin($authorization, $proxyActor);
            if ($denied !== null) {
                return $denied;
            }
            if ($this->resources === null) {
                return Response::json(['error' => 'Resource store not configured'], 503);
            }
            $manifest = $this->resources->manifest($m[1]);
            if ($manifest === null) {
                return Response::json(['error' => 'Not found'], 404);
            }

            return Response::json(['manifest' => $manifest]);
        }

        // Admin: remove a resource — releases chunk refs; gcBlobs
        // then collects blobs no live resource still references.
        if ($method === 'DELETE' && preg_match('#^/api/p2p/resources/([0-9a-f]{64})$#', $path, $m) === 1) {
            $denied = $this->requireMeshAdmin($authorization, $proxyActor);
            if ($denied !== null) {
                return $denied;
            }
            if ($this->resources === null) {
                return Response::json(['error' => 'Resource store not configured'], 503);
            }
            $removed = $this->resources->removeResource($m[1]);
            $gc = $removed ? $this->resources->gcBlobs() : 0;

            return Response::json(['removed' => $removed, 'gc_blobs' => $gc], $removed ? 200 : 404);
        }

        // W.7.3: issue a read grant for a non-public resource. Only
        // the origin can authorize reads — the grant's issuer must
        // equal manifest.origin.peer_id, which is this node's peer
        // key id. The grant JSON is shared with the requester
        // out-of-band; they attach it to resource requests.
        if ($method === 'POST' && $path === '/api/p2p/resources/grant') {
            $denied = $this->requireMeshAdmin($authorization, $proxyActor);
            if ($denied !== null) {
                return $denied;
            }
            if ($this->resources === null || $this->gossip === null) {
                return Response::json(['error' => 'Resource transfer not configured'], 503);
            }
            $input = json_decode($rawBody, true);
            $resourceId = is_array($input) ? trim((string) ($input['resource_id'] ?? '')) : '';
            if ($resourceId === '') {
                return Response::json(['error' => 'resource_id is required'], 422);
            }
            $manifest = $this->resources->manifest($resourceId);
            if ($manifest === null) {
                return Response::json(['error' => 'Not found'], 404);
            }
            $localPeerId = $this->currentIdentity()?->peerId();
            if (($manifest['origin']['peer_id'] ?? null) !== $localPeerId) {
                return Response::json(['error' => 'Only the resource origin can issue read grants'], 403);
            }
            $grant = $this->gossip->issueResourceGrant(
                $resourceId,
                is_array($input) && is_string($input['peer'] ?? null) ? $input['peer'] : null,
                is_array($input) ? max(1, (int) ($input['ttl_seconds'] ?? 86400)) : 86400
            );
            if ($grant === null) {
                return Response::json(['error' => 'Grant issuance unavailable'], 503);
            }

            return Response::json(['grant' => $grant]);
        }

        // ---- governance / revocations (W.7.0, admin-only) -------------------
        // Operator revocations are sovereign and local — never
        // wire-accepted, never auto-gossiped. self-revoke and
        // claim-revocation broadcast signed claims mesh-wide.

        if ($method === 'GET' && $path === '/api/p2p/governance/revocations') {
            $denied = $this->requireMeshAdmin($authorization, $proxyActor);
            if ($denied !== null) {
                return $denied;
            }

            return Response::json(['revocations' => $this->gossip?->revocations() ?? []]);
        }

        if ($method === 'POST' && $path === '/api/p2p/governance/revoke') {
            $denied = $this->requireMeshAdmin($authorization, $proxyActor);
            if ($denied !== null) {
                return $denied;
            }
            $input = json_decode($rawBody, true);
            $keyId = is_array($input) ? trim((string) ($input['key_id'] ?? '')) : '';
            if ($keyId === '') {
                return Response::json(['error' => 'key_id is required'], 422);
            }
            $this->gossip?->revokePeerKeyLocal($keyId, is_array($input) ? (string) ($input['reason'] ?? '') : '');

            return Response::json(['revoked' => true, 'key_id' => $keyId]);
        }

        if ($method === 'POST' && $path === '/api/p2p/governance/unrevoke') {
            $denied = $this->requireMeshAdmin($authorization, $proxyActor);
            if ($denied !== null) {
                return $denied;
            }
            $input = json_decode($rawBody, true);
            $keyId = is_array($input) ? trim((string) ($input['key_id'] ?? '')) : '';
            if ($keyId === '') {
                return Response::json(['error' => 'key_id is required'], 422);
            }
            $lifted = $this->gossip?->unrevokePeerKeyLocal($keyId) ?? false;

            return Response::json(['unrevoked' => $lifted, 'key_id' => $keyId], $lifted ? 200 : 404);
        }

        // Retire one of this node's own keys: the key itself signs the
        // claim (works inside the rotation grace window), applied
        // locally first, then broadcast to all known peers.
        if ($method === 'POST' && $path === '/api/p2p/governance/self-revoke') {
            $denied = $this->requireMeshAdmin($authorization, $proxyActor);
            if ($denied !== null) {
                return $denied;
            }
            $input = json_decode($rawBody, true);
            $keyId = is_array($input) ? trim((string) ($input['key_id'] ?? '')) : '';
            if ($keyId === '') {
                return Response::json(['error' => 'key_id is required'], 422);
            }
            $result = $this->gossip?->retireOwnKey(
                $keyId,
                is_array($input) ? (string) ($input['reason'] ?? '') : '',
                $this->meshPeerUrls()
            ) ?? ['ok' => false, 'error' => 'governance_unavailable'];

            return Response::json($result, ($result['ok'] ?? false) ? 200 : 422);
        }

        // Authority-style revocation claim: signed by this node's
        // current key. Honored only by peers that list this key in
        // their governance_authorities — for nodes operating as a
        // mesh governance authority.
        if ($method === 'POST' && $path === '/api/p2p/governance/claim-revocation') {
            $denied = $this->requireMeshAdmin($authorization, $proxyActor);
            if ($denied !== null) {
                return $denied;
            }
            $input = json_decode($rawBody, true);
            $keyId = is_array($input) ? trim((string) ($input['key_id'] ?? '')) : '';
            if ($keyId === '') {
                return Response::json(['error' => 'key_id is required'], 422);
            }
            $sent = $this->gossip?->sendKeyRevocation(
                $keyId,
                is_array($input) ? (string) ($input['reason'] ?? '') : '',
                $this->meshPeerUrls(),
                null,
                is_array($input['delegation'] ?? null) ? $input['delegation'] : null
            ) ?? 0;

            return Response::json(['queued' => $sent, 'key_id' => $keyId]);
        }

        // ---- peer sanctions (W.7.2, admin-only) ------------------------------
        // Operator sanctions are sovereign and local — same posture as
        // operator revocations. claim-sanction broadcasts a signed
        // authority claim honored only by peers that trust this key.

        if ($method === 'GET' && $path === '/api/p2p/governance/sanctions') {
            $denied = $this->requireMeshAdmin($authorization, $proxyActor);
            if ($denied !== null) {
                return $denied;
            }

            return Response::json(['sanctions' => $this->gossip?->sanctions() ?? []]);
        }

        if ($method === 'POST' && $path === '/api/p2p/governance/sanction') {
            $denied = $this->requireMeshAdmin($authorization, $proxyActor);
            if ($denied !== null) {
                return $denied;
            }
            $input = json_decode($rawBody, true);
            $peer = is_array($input) ? trim((string) ($input['peer'] ?? '')) : '';
            if ($peer === '') {
                return Response::json(['error' => 'peer is required'], 422);
            }
            $this->gossip?->sanctionPeerLocal($peer, is_array($input) ? (string) ($input['reason'] ?? '') : '');

            return Response::json(['sanctioned' => true, 'peer' => $peer]);
        }

        if ($method === 'POST' && $path === '/api/p2p/governance/unsanction') {
            $denied = $this->requireMeshAdmin($authorization, $proxyActor);
            if ($denied !== null) {
                return $denied;
            }
            $input = json_decode($rawBody, true);
            $peer = is_array($input) ? trim((string) ($input['peer'] ?? '')) : '';
            if ($peer === '') {
                return Response::json(['error' => 'peer is required'], 422);
            }
            $lifted = $this->gossip?->unsanctionPeerLocal($peer) ?? false;

            return Response::json(['unsanctioned' => $lifted, 'peer' => $peer], $lifted ? 200 : 404);
        }

        if ($method === 'POST' && $path === '/api/p2p/governance/claim-sanction') {
            $denied = $this->requireMeshAdmin($authorization, $proxyActor);
            if ($denied !== null) {
                return $denied;
            }
            $input = json_decode($rawBody, true);
            $peer = is_array($input) ? trim((string) ($input['peer'] ?? '')) : '';
            if ($peer === '') {
                return Response::json(['error' => 'peer is required'], 422);
            }
            $sent = $this->gossip?->sendPeerSanction(
                $peer,
                is_array($input) ? (string) ($input['reason'] ?? '') : '',
                $this->meshPeerUrls(),
                null,
                is_array($input['delegation'] ?? null) ? $input['delegation'] : null
            ) ?? 0;

            return Response::json(['queued' => $sent, 'peer' => $peer]);
        }

        // W.7.6: mint a mesh.delegation/1 grant — authorizes the
        // named delegate key to issue the listed governance actions
        // until expiry. Shared with the delegate out-of-band; they
        // embed it as payload.governance.delegation on their claims.
        if ($method === 'POST' && $path === '/api/p2p/governance/delegate') {
            $denied = $this->requireMeshAdmin($authorization, $proxyActor);
            if ($denied !== null) {
                return $denied;
            }
            $input = json_decode($rawBody, true);
            $delegate = is_array($input) ? trim((string) ($input['delegate'] ?? '')) : '';
            $actions = is_array($input) ? ($input['actions'] ?? []) : [];
            if ($delegate === '' || ! is_array($actions) || $actions === []) {
                return Response::json(['error' => 'delegate and actions[] are required'], 422);
            }
            $actions = array_values(array_filter($actions, 'is_string'));
            if ($actions === [] || array_diff($actions, ['revoke_key', 'sanction_peer', 'publish_policy']) !== []) {
                return Response::json(['error' => 'actions must be revoke_key, sanction_peer and/or publish_policy'], 422);
            }
            $ttl = is_array($input) ? max(1, (int) ($input['ttl_seconds'] ?? 86400)) : 86400;
            $delegation = $this->gossip?->issueDelegation($delegate, $actions, $ttl);
            if ($delegation === null) {
                return Response::json(['error' => 'Delegation issuance unavailable'], 503);
            }

            return Response::json(['delegation' => $delegation]);
        }

        // ---- signed policy rollout (W.8.0, admin-only) ------------------------
        // Wire claims are authority/delegation-honored; these routes
        // are the operator's sovereign local view + control.

        if ($method === 'GET' && $path === '/api/p2p/governance/policies') {
            $denied = $this->requireMeshAdmin($authorization, $proxyActor);
            if ($denied !== null) {
                return $denied;
            }
            $policies = array_map(static function (array $p): array {
                $p['value'] = json_decode((string) $p['value'], true);

                return $p;
            }, $this->gossip?->policies() ?? []);

            return Response::json(['policies' => $policies]);
        }

        if ($method === 'GET' && preg_match('#^/api/p2p/governance/policies/([a-zA-Z0-9_.\-]{1,128})/history$#', $path, $m) === 1) {
            $denied = $this->requireMeshAdmin($authorization, $proxyActor);
            if ($denied !== null) {
                return $denied;
            }
            $history = array_map(static function (array $h): array {
                $h['value'] = json_decode((string) $h['value'], true);

                return $h;
            }, $this->gossip?->policyHistory($m[1]) ?? []);

            return Response::json(['history' => $history]);
        }

        // Operator-set local policy — bumps the local version,
        // never gossiped (same sovereignty as operator revocations).
        if ($method === 'POST' && $path === '/api/p2p/governance/policy-set') {
            $denied = $this->requireMeshAdmin($authorization, $proxyActor);
            if ($denied !== null) {
                return $denied;
            }
            $input = json_decode($rawBody, true);
            $name = is_array($input) ? trim((string) ($input['name'] ?? '')) : '';
            if ($name === '' || strlen($name) > 128 || ! is_array($input['value'] ?? null)) {
                return Response::json(['error' => 'name and object value are required'], 422);
            }
            $outcome = $this->gossip?->setLocalPolicy($name, $input['value']) ?? 'unavailable';

            return Response::json(['name' => $name, 'outcome' => $outcome]);
        }

        // Operator rollback — restores the previous archived version
        // as a new local version.
        if ($method === 'POST' && $path === '/api/p2p/governance/policy-rollback') {
            $denied = $this->requireMeshAdmin($authorization, $proxyActor);
            if ($denied !== null) {
                return $denied;
            }
            $input = json_decode($rawBody, true);
            $name = is_array($input) ? trim((string) ($input['name'] ?? '')) : '';
            if ($name === '') {
                return Response::json(['error' => 'name is required'], 422);
            }
            $rolled = $this->gossip?->rollbackPolicyLocal($name) ?? false;

            return Response::json(['rolled_back' => $rolled, 'name' => $name], $rolled ? 200 : 404);
        }

        // Broadcast a signed publish_policy claim mesh-wide.
        if ($method === 'POST' && $path === '/api/p2p/governance/claim-policy') {
            $denied = $this->requireMeshAdmin($authorization, $proxyActor);
            if ($denied !== null) {
                return $denied;
            }
            $input = json_decode($rawBody, true);
            $name = is_array($input) ? trim((string) ($input['name'] ?? '')) : '';
            if ($name === '' || strlen($name) > 128 || ! is_array($input['value'] ?? null)) {
                return Response::json(['error' => 'name and object value are required'], 422);
            }
            // Default version: one above local current — explicit
            // version overrides for staged/coordinated rollouts.
            $current = collect($this->gossip?->policies() ?? [])->firstWhere('name', $name);
            $version = isset($input['version']) && is_numeric($input['version'])
                ? max(1, (int) $input['version'])
                : ((int) ($current['version'] ?? 0)) + 1;
            $effectiveAt = isset($input['effective_at']) && is_numeric($input['effective_at'])
                ? (int) $input['effective_at'] : null;
            $sent = $this->gossip?->sendPolicyClaim(
                $name, $version, $input['value'], $this->meshPeerUrls(), $effectiveAt
            ) ?? 0;

            return Response::json(['queued' => $sent, 'name' => $name, 'version' => $version]);
        }

        // W.7.5 remediation evidence: everything durably observed
        // about a peer label or key id — bound keys, enforcement
        // entries, mailbox/gossip volume, workload offers, and
        // governance claims it issued. Read-only input to the
        // operator's sanction/revoke/rollback decision.
        if ($method === 'GET' && $path === '/api/p2p/governance/impact') {
            $denied = $this->requireMeshAdmin($authorization, $proxyActor);
            if ($denied !== null) {
                return $denied;
            }
            $peer = trim((string) ($query['peer'] ?? ''));
            if ($peer === '') {
                return Response::json(['error' => 'peer query param is required'], 422);
            }
            $impact = $this->gossip?->peerImpact($peer) ?? ['peer' => $peer];
            if ($this->workloads !== null) {
                $impact['workload_offers'] = $this->workloads->peerOfferCounts($peer);
            }

            return Response::json(['impact' => $impact]);
        }

        // Admin: pull a resource replica from a peer — manifest +
        // hash-verified chunks land in the local store. Resumable:
        // re-running skips chunks already held.
        if ($method === 'POST' && $path === '/api/p2p/resources/pull') {
            $denied = $this->requireMeshAdmin($authorization, $proxyActor);
            if ($denied !== null) {
                return $denied;
            }
            if ($this->resources === null || $this->gossip === null) {
                return Response::json(['error' => 'Resource transfer not configured'], 503);
            }
            $input = json_decode($rawBody, true);
            $peer = is_array($input) ? ($input['peer'] ?? null) : null;
            $id = is_array($input) ? ($input['id'] ?? null) : null;
            if (! is_string($peer) || $peer === '' || ! is_string($id) || $id === '') {
                return Response::json(['error' => 'peer and id are required'], 422);
            }
            $fetcher = new ResourceFetcher($this->gossip, $this->resources);
            $result = $fetcher->fetch(rtrim($peer, '/'), $id);

            return Response::json($result, ($result['ok'] ?? false) ? 200 : 502);
        }

        // Admin: list workload offers (?status=, ?limit=).
        if ($method === 'GET' && $path === '/api/p2p/workloads') {
            $denied = $this->requireMeshAdmin($authorization, $proxyActor);
            if ($denied !== null) {
                return $denied;
            }
            if ($this->workloads === null) {
                return Response::json(['error' => 'Workload store not configured'], 503);
            }
            $status = isset($query['status']) && is_string($query['status']) ? $query['status'] : null;

            return Response::json([
                'offers' => $this->workloads->listOffers($status, isset($query['limit']) ? (int) $query['limit'] : 100),
                'counts' => $this->workloads->countsByStatus(),
            ]);
        }

        // Admin: outbound offers this node submitted + their results.
        if ($method === 'GET' && $path === '/api/p2p/workloads/sent') {
            $denied = $this->requireMeshAdmin($authorization, $proxyActor);
            if ($denied !== null) {
                return $denied;
            }
            if ($this->workloads === null) {
                return Response::json(['error' => 'Workload store not configured'], 503);
            }
            $status = isset($query['status']) && is_string($query['status']) ? $query['status'] : null;

            return Response::json([
                'sent' => $this->workloads->listSent($status, isset($query['limit']) ? (int) $query['limit'] : 100),
            ]);
        }

        // Admin: operator decision on an offer — accept|reject|cancel|complete.
        if ($method === 'POST' && $path === '/api/p2p/workloads/decide') {
            $denied = $this->requireMeshAdmin($authorization, $proxyActor);
            if ($denied !== null) {
                return $denied;
            }
            if ($this->workloads === null) {
                return Response::json(['error' => 'Workload store not configured'], 503);
            }
            $input = json_decode($rawBody, true);
            $id = is_array($input) ? ($input['id'] ?? null) : null;
            $decision = is_array($input) ? ($input['decision'] ?? null) : null;
            $map = [
                'accept' => WorkloadStore::STATUS_ACCEPTED,
                'reject' => WorkloadStore::STATUS_REJECTED,
                'cancel' => WorkloadStore::STATUS_CANCELLED,
                'complete' => WorkloadStore::STATUS_COMPLETED,
            ];
            $status = is_string($decision) ? ($map[$decision] ?? null) : null;
            if (! is_string($id) || $id === '' || $status === null) {
                return Response::json(['error' => 'id and decision (accept|reject|cancel|complete) are required'], 422);
            }
            $actor = $this->resolveActor($authorization, $proxyActor);

            return $this->workloadApplyDecision(
                $id,
                $status,
                is_array($actor) ? (string) ($actor['email'] ?? $actor['id'] ?? 'admin') : 'admin'
            );
        }

        // Admin: executor heartbeat — renews an accepted offer's
        // lease. Fenced work (lapsed lease) returns 409; it cannot
        // be revived, only resubmitted.
        if ($method === 'POST' && $path === '/api/p2p/workloads/heartbeat') {
            $denied = $this->requireMeshAdmin($authorization, $proxyActor);
            if ($denied !== null) {
                return $denied;
            }
            if ($this->workloads === null) {
                return Response::json(['error' => 'Workload store not configured'], 503);
            }
            $input = json_decode($rawBody, true);
            $id = is_array($input) ? ($input['id'] ?? null) : null;
            if (! is_string($id) || $id === '') {
                return Response::json(['error' => 'id is required'], 422);
            }
            if (! $this->workloads->heartbeatOffer($id)) {
                return Response::json(['heartbeated' => false], 409);
            }
            $offer = $this->workloads->getOffer($id);

            return Response::json([
                'heartbeated' => true,
                'lease_expires_at' => $offer['lease_expires_at'] ?? null,
            ]);
        }

        // Admin: submit a workload offer — explicit targets, or
        // capability discovery resolves peer addresses for us.
        if ($method === 'POST' && $path === '/api/p2p/workloads/submit') {
            $denied = $this->requireMeshAdmin($authorization, $proxyActor);
            if ($denied !== null) {
                return $denied;
            }
            if ($this->gossip === null) {
                return Response::json(['error' => 'Gossip not configured'], 503);
            }
            $input = json_decode($rawBody, true);
            if (! is_array($input)) {
                return Response::json(['error' => 'Invalid JSON'], 400);
            }
            $capability = $input['capability'] ?? null;
            if (! is_string($capability) || $capability === '') {
                return Response::json(['error' => 'capability is required'], 422);
            }
            $deadline = isset($input['deadline']) && is_numeric($input['deadline'])
                ? (int) $input['deadline']
                : time() + 3600;
            if ($deadline <= time()) {
                return Response::json(['error' => 'deadline must be in the future'], 422);
            }

            // Explicit targets win; otherwise discover peers by capability.
            $urls = [];
            if (isset($input['targets']) && is_array($input['targets'])) {
                $urls = array_values(array_filter(array_map(
                    static fn ($u) => is_string($u) ? rtrim($u, '/') : null, $input['targets']
                )));
            } elseif ($this->contentStore !== null) {
                foreach ($this->contentStore->peersByCapability($capability) as $peer) {
                    if (is_string($peer['address'] ?? null) && $peer['address'] !== '') {
                        $urls[] = rtrim($peer['address'], '/');
                    }
                }
            }
            if ($urls === []) {
                return Response::json(['error' => 'No targets — pass targets[] or advertise the capability on a known peer'], 422);
            }

            // W.5.2: caller-generated correlation ref echoed back in
            // the workload.result — the sent-offer row resolves on it.
            $ref = bin2hex(random_bytes(16));
            // W.5.7 retry semantics: at_least_once (default) retries
            // till TTL; at_most_once dead-letters on first failure.
            $delivery = ($input['delivery'] ?? 'at_least_once') === 'at_most_once'
                ? 'at_most_once' : 'at_least_once';
            $delivered = $this->gossip->sendWorkload([
                'capability' => $capability,
                'deadline' => $deadline,
                'lease_seconds' => (int) ($input['lease_seconds'] ?? 0),
                'ref' => $ref,
                'delivery' => $delivery,
                'grant' => is_array($input['grant'] ?? null) ? $input['grant'] : null,
                'payload' => is_array($input['payload'] ?? null) ? $input['payload'] : [],
            ], $urls);

            if ($this->workloads !== null) {
                $this->workloads->recordSent($ref, $capability, $urls, null, [
                    'deadline' => $deadline,
                    'lease_seconds' => (int) ($input['lease_seconds'] ?? 0),
                    'delivery' => $delivery,
                    'payload' => is_array($input['payload'] ?? null) ? $input['payload'] : [],
                ]);
                $this->workloads->expireSentStale();
            }

            return Response::json(['delivered' => $delivered, 'targets' => count($urls), 'ref' => $ref]);
        }

        // Admin: capability view — what this node offers + what known
        // peers advertise (attested caps evidence, not authorization).
        if ($method === 'GET' && $path === '/api/p2p/capabilities') {
            $denied = $this->requireMeshAdmin($authorization, $proxyActor);
            if ($denied !== null) {
                return $denied;
            }
            $peers = [];
            if ($this->contentStore !== null) {
                foreach ($this->contentStore->peers() as $peer) {
                    $caps = json_decode((string) ($peer['caps'] ?? ''), true);
                    if (is_array($caps) && $caps !== []) {
                        $peers[] = [
                            'peer_id' => $peer['peer_id'],
                            'address' => $peer['address'],
                            'caps' => $caps,
                            'stale' => (bool) ($peer['stale'] ?? false),
                        ];
                    }
                }
            }

            return Response::json([
                'services' => array_values(array_unique(array_merge(
                    $this->config->meshCapabilities,
                    $this->workloadRegistry?->capabilities() ?? []
                ))),
                'peers' => $peers,
            ]);
        }

        if ($method === 'GET' && $path === '/api/p2p/mailbox/inbox') {
            $actor = $this->resolveActor($authorization, $proxyActor);
            if ($actor === null
                || ! in_array($actor['role'] ?? '', ['admin', 'superAdmin'], true)) {
                return Response::json(['error' => 'Unauthenticated'], 401);
            }

            return Response::json([
                'messages' => $this->gossip->inboxPending(),
                'stats' => $this->gossip->mailboxStats(),
            ]);
        }

        if ($method === 'POST' && $path === '/api/p2p/mailbox/inbox/consume') {
            $actor = $this->resolveActor($authorization, $proxyActor);
            if ($actor === null
                || ! in_array($actor['role'] ?? '', ['admin', 'superAdmin'], true)) {
                return Response::json(['error' => 'Unauthenticated'], 401);
            }
            $input = json_decode($rawBody, true);
            $messageId = is_array($input) ? ($input['message_id'] ?? null) : null;
            if (! is_string($messageId) || $messageId === '') {
                return Response::json(['error' => 'message_id is required'], 422);
            }

            // W.2.1: capture sender before consume flips state to
            // 'consumed' — the ack goes back to from_peer_id over any
            // route we have to it (best-effort; ack loss is safe).
            $pending = $this->gossip->inboxMessage($messageId);
            $consumed = $this->gossip->inboxConsume($messageId);
            if ($consumed) {
                $this->sendMailboxAck($messageId, $pending);
            }

            return Response::json(['consumed' => $consumed]);
        }

        if ($method === 'POST' && $path === '/api/p2p/mailbox/send') {
            $actor = $this->resolveActor($authorization, $proxyActor);
            if ($actor === null
                || ! in_array($actor['role'] ?? '', ['admin', 'superAdmin'], true)) {
                return Response::json(['error' => 'Unauthenticated'], 401);
            }
            $input = json_decode($rawBody, true);
            if (! is_array($input)) {
                return Response::json(['error' => 'Invalid JSON'], 400);
            }
            $to = $input['to'] ?? null;
            $body = $input['body'] ?? null;
            if (! is_string($to) || $to === '' || ! is_array($body)) {
                return Response::json(['error' => 'to (string) and body (object) are required'], 422);
            }
            // Resolve the target URL: explicit address wins, else look
            // the peer up in the discovered-peer table by peer_id.
            $targets = [];
            $address = $input['address'] ?? null;
            if (is_string($address) && $address !== '') {
                $targets[] = rtrim($address, '/');
            } else {
                $lookupIds = [$to];
                // W.1.2: a trusted recovery attestation may name a
                // successor for this retired peer_id — resolve routes
                // through it before giving up.
                $successor = $this->gossip->successorFor($to);
                if ($successor !== null) {
                    $lookupIds[] = $successor;
                }
                foreach ($this->contentStore?->peers() ?? [] as $peer) {
                    if (in_array($peer['peer_id'] ?? null, $lookupIds, true)
                        && is_string($peer['address'] ?? null) && $peer['address'] !== '') {
                        $targets[] = rtrim($peer['address'], '/');
                    }
                }
            }
            $relayed = false;
            if ($targets === []) {
                // W.2.0: no direct route — fan out to fresh known peers
                // as relays; the mesh forwards toward the recipient.
                // Bodies are recipient-sealed when its box key is known,
                // so relays carry ciphertext only.
                $targets = array_slice($this->meshPeerUrls(), 0, GossipMessage::FAN_OUT);
                $relayed = $targets !== [];
            }
            if ($targets === []) {
                return Response::json(['error' => 'No route to peer — unknown peer_id, no address given, and no relay peers known'], 422);
            }

            return Response::json([
                'delivered' => $this->gossip->sendMailbox($to, $body, $targets),
                'targets' => $targets,
                'relayed' => $relayed,
            ]);
        }

        // Mesh join: announce this node to the control server (hello),
        // receive the peer list, then gossip peer_discovery to peers.
        // Admin-only — joining the mesh is an operator action.
        if ($method === 'POST' && $path === '/api/p2p/join') {
            if (! $this->config->meshEnabled) {
                return Response::json(['error' => 'Mesh participation is disabled on this node'], 403);
            }
            $actor = $this->resolveActor($authorization, $proxyActor);
            if ($actor === null
                || ! in_array($actor['role'] ?? '', ['admin', 'superAdmin'], true)) {
                return Response::json(['error' => 'Unauthenticated'], 401);
            }
            $input = json_decode($rawBody, true);
            $token = is_array($input) ? ($input['reputation_token'] ?? null) : null;
            if (! is_string($token) || $token === '') {
                return Response::json(['error' => 'reputation_token is required'], 422);
            }
            if ($this->control === null) {
                return Response::json(['error' => 'Control client not configured'], 503);
            }

            // Persist the token so periodic heartbeats can keep the mesh
            // warm without requiring the operator to re-join.
            $this->contentStore?->kvSet('p2p_reputation_token', $token);

            $result = $this->control->hello($token);

            // Every node trusts the control plane by default — record a
            // bootstrap trust relationship so it shows up in the mesh view
            // and survives the automatic-threshold rule.
            if ($result['ok'] && $this->contentStore !== null) {
                $this->contentStore->bootstrapTrustedPeer('control', $this->config->controlUrl);
            }

            $announced = 0;
            $peerCount = count($result['peers']);

            // Gossip our discovery to returned peers (skip when announce=false
            // or the hello itself failed).
            if ($result['ok'] && ($input['announce'] ?? true) !== false && $peerCount > 0) {
                $peerUrls = [];
                $knownPeerIds = [];
                foreach ($result['peers'] as $peer) {
                    $address = $peer['address'] ?? null;
                    if (is_string($address) && $address !== '') {
                        $peerUrls[] = rtrim($address, '/');
                    }
                    // W.3: prefer the mesh peer_id (pk:ed25519:…) over
                    // Control's internal node id — knownPeerIds feeds
                    // gossip dedup which speaks the mesh namespace.
                    $peerKey = $peer['peer_id'] ?? $peer['id'] ?? null;
                    if (isset($peerKey)) {
                        $knownPeerIds[] = (string) $peerKey;
                    }
                }
                $announced = $this->gossip->announce(
                    $peerUrls, $knownPeerIds, $token, $this->tokenScore($token),
                    [], $this->config->issuerAttestation
                );
            }

            return Response::json([
                'ok' => $result['ok'],
                'peers' => $result['peers'],
                'peer_count' => $peerCount,
                'gossip_announced' => $announced,
                'error' => $result['error'],
            ], $result['ok'] ? 200 : 502);
        }

        // Content-addressed asset: /api/p2p/resource/{sha256}
        if ($method === 'GET' && preg_match('#^/api/p2p/resource/([a-f0-9]{64})$#', $path, $m)) {
            $file = $this->assets->contentAddressedPath($m[1]);
            if ($file === null) {
                return Response::json(['error' => 'Not found'], 404);
            }

            return Response::file($file, $this->assets->mimeFor($file));
        }

        // Health
        if ($method === 'GET' && $path === '/health') {
            // Stealth nodes don't advertise their display name — the
            // node name is an identifier, not health data.
            return Response::json($stealthSite
                ? ['status' => 'healthy']
                : ['status' => 'healthy', 'node' => $this->config->displayName]);
        }

        // Section content CMS: /api/content (list/create) + /api/content/{id}
        // (numeric id — distinct from /api/content/{collection}). GET requires
        // any authenticated user; writes require admin (enforced in the API).
        if ($this->siteAdmin !== null
            && ($path === '/api/content' || preg_match('#^/api/content/\d+$#', $path) === 1)) {
            $input = json_decode($rawBody, true);
            $result = $this->siteAdmin->content(
                $method, $path, $query, is_array($input) ? $input : [],
                $this->resolveActor($authorization, $proxyActor)
            );
            if ($method !== 'GET' && $result['status'] < 300) {
                $this->broadcastConfigUpdated($host);
            }

            return Response::json($result['body'], $result['status']);
        }

        // Content API: /api/content/{collection}[/{slug}]
        // GET is public; writes require a bearer token.
        if (preg_match('#^/api/content/([a-z0-9][a-z0-9-]*)(?:/([a-z0-9][a-z0-9-]*))?$#', $path, $m)) {
            return $this->contentResponse(
                $method, $m[1], $m[2] ?? null, $rawBody, $query, $authorization, $host,
                $stealthAnon
            );
        }

        // Dashboard API: /api/{profile,users,assets/user}
        if (preg_match('#^/api/(profile|users|assets/user|org)(/.*)?$#', $path, $m)) {
            return $this->dashboardResponse(
                $method, $m[1], $m[2] ?? '', $rawBody, $query, $authorization, $files, $proxyActor
            );
        }

        // Public website-request wizard: /api/wizard/submit
        if ($method === 'POST' && $path === '/api/wizard/submit' && $this->siteAdmin !== null) {
            $input = json_decode($rawBody, true);
            $result = $this->siteAdmin->wizardSubmit(is_array($input) ? $input : [], $ip);

            return Response::json($result['body'], $result['status']);
        }

        // Public form endpoints: contact messages + newsletter signup
        if ($this->siteAdmin !== null) {
            if ($method === 'POST' && $path === '/api/contact') {
                $input = json_decode($rawBody, true);
                $result = $this->siteAdmin->contactSubmit(is_array($input) ? $input : [], $ip);

                return Response::json($result['body'], $result['status']);
            }
            if ($method === 'POST' && $path === '/api/newsletter/subscribe') {
                $input = json_decode($rawBody, true);
                $result = $this->siteAdmin->newsletterSubscribe(is_array($input) ? $input : []);

                return Response::json($result['body'], $result['status']);
            }
            if ($method === 'POST' && $path === '/api/analytics/event') {
                $input = json_decode($rawBody, true);
                $result = $this->siteAdmin->analyticsEvent(is_array($input) ? $input : [], $ip);

                return Response::json($result['body'], $result['status']);
            }
        }

        // Public community endpoints: fan registration + comments
        if ($this->community !== null) {
            if ($method === 'POST' && $path === '/api/fans') {
                $input = json_decode($rawBody, true);
                $result = $this->community->fanJoin(is_array($input) ? $input : []);

                return Response::json($result['body'], $result['status']);
            }
            if ($method === 'GET' && $path === '/api/comments') {
                $result = $this->community->commentsList($query);

                return Response::json($result['body'], $result['status']);
            }
            if ($method === 'POST' && $path === '/api/comments') {
                $input = json_decode($rawBody, true);
                $actor = $this->resolveActor($authorization, $proxyActor);
                $result = $this->community->commentCreate(
                    is_array($input) ? $input : [], $ip, $actor['user_id'] ?? null
                );

                return Response::json($result['body'], $result['status']);
            }
            if ($method === 'GET' && $path === '/api/fan-groups') {
                $result = $this->community->fanGroupsList($query);

                return Response::json($result['body'], $result['status']);
            }
            if ($method === 'GET' && preg_match('#^/api/fan-groups/([a-z0-9][a-z0-9-]*)$#', $path, $m) === 1) {
                $result = $this->community->fanGroupDetail($m[1]);

                return Response::json($result['body'], $result['status']);
            }
        }

        // Public series endpoints: ordered collections of content items
        if ($this->series !== null) {
            if ($method === 'GET' && $path === '/api/series') {
                return Response::json($this->series->list($query)['body'], 200);
            }
            if ($method === 'GET' && preg_match('#^/api/series/([a-z0-9][a-z0-9-]*)$#', $path, $m) === 1) {
                $result = $this->series->detail($m[1]);

                return Response::json($result['body'], $result['status']);
            }
        }

        // Public project detail: the project's artifact surface
        // (series, outcomes, blog, gallery, milestones — privacy-aware)
        if ($this->projects !== null
            && $method === 'GET'
            && preg_match('#^/api/projects/([a-z0-9][a-z0-9-]*)$#', $path, $m) === 1) {
            $result = $this->projects->show($m[1]);

            return Response::json($result['body'], $result['status']);
        }

        // Public events & venues endpoints
        if ($this->events !== null) {
            if ($method === 'GET' && $path === '/api/venues') {
                return Response::json($this->events->venues($query)['body'], 200);
            }
            if ($method === 'GET' && preg_match('#^/api/venues/([a-z0-9][a-z0-9-]*)$#', $path, $m) === 1) {
                $result = $this->events->venue($m[1]);

                return Response::json($result['body'], $result['status']);
            }
            if ($method === 'GET' && $path === '/api/events') {
                return Response::json($this->events->events($query)['body'], 200);
            }
            if ($method === 'GET' && preg_match('#^/api/events/([a-z0-9][a-z0-9-]*)$#', $path, $m) === 1) {
                $result = $this->events->event($m[1]);

                return Response::json($result['body'], $result['status']);
            }
        }

        // Public music endpoints: songs enriched with tracks/projects/series,
        // plus project milestones.
        if ($this->music !== null) {
            if ($method === 'GET' && $path === '/api/songs') {
                return Response::json($this->music->songs($query)['body'], 200);
            }
            if ($method === 'GET' && preg_match('#^/api/songs/([a-z0-9][a-z0-9-]*)$#', $path, $m) === 1) {
                $result = $this->music->song($m[1]);

                return Response::json($result['body'], $result['status']);
            }
            if ($method === 'GET' && $path === '/api/milestones') {
                $result = $this->music->milestones($query);

                return Response::json($result['body'], $result['status']);
            }
        }

        // Public timeline endpoints
        if ($this->timeline !== null) {
            if ($method === 'GET' && $path === '/api/timeline') {
                return Response::json($this->timeline->index($query)['body'], 200);
            }
            if ($method === 'GET' && preg_match('#^/api/timeline/([a-z0-9][a-z0-9-]*)$#', $path, $m) === 1) {
                $result = $this->timeline->show($m[1]);

                return Response::json($result['body'], $result['status']);
            }
        }

        // Public telemetry stats for the LiveStats feed widget.
        if ($method === 'GET' && $path === '/api/stats' && $this->contentStore !== null) {
            $stats = $this->contentStore->statsSummary($this->config->meshEnabled);
            $connections = $this->realtime?->connectionCount();
            $stats['connections'] = $connections;
            $stats['reverb_connections'] = $connections;
            if ($connections !== null && $connections > 0) {
                $this->realtime?->broadcast(
                    'telemetry.updated',
                    ["site-updates.{$this->channelDomain($host)}"],
                    $stats
                );
            }

            return Response::json($stats);
        }

        // Digital commons file download (browser-opened URL; accepts
        // ?token= since a plain navigation can't send Authorization).
        if ($this->digitalCommons !== null
            && $method === 'GET'
            && preg_match('#^/api/digital-commons/resources/(\d+)/download$#', $path, $m)) {
            $token = $query['token'] ?? null;
            $authHeader = $authorization
                ?? (is_string($token) && $token !== '' ? 'Bearer '.$token : null);
            $actor = $this->auth?->actor($authHeader);
            if ($actor === null) {
                return Response::json(['error' => 'Unauthenticated'], 401);
            }
            $file = $this->digitalCommons->downloadFile((int) $m[1]);
            if ($file === null) {
                return Response::json(['error' => 'Not found'], 404);
            }

            // Stored mime is uploader-influenced — force attachment so an
            // HTML/SVG payload can't render as an active document on the
            // node origin.
            $name = preg_replace('/[\r\n"]/', '', (string) ($file['name'] ?? 'download'));

            return Response::file($file['path'], $file['mime'], false, [
                'Content-Disposition' => 'attachment; filename="'.($name !== '' ? $name : 'download').'"',
            ]);
        }

        // Digital commons API: /api/digital-commons/*
        if ($this->digitalCommons !== null && str_starts_with($path, '/api/digital-commons/')) {
            $input = json_decode($rawBody, true);
            $result = $this->digitalCommons->handle(
                $method, $path, $query, is_array($input) ? $input : [],
                $this->resolveActor($authorization, $proxyActor),
                $files, $host
            );
            if ($result !== null) {
                return Response::json($result['body'], $result['status']);
            }
        }

        // Booking & scheduling API: /api/booking/* (public catalog +
        // client appointments + practitioner admin; auth enforced inside)
        if ($this->booking !== null && str_starts_with($path, '/api/booking/')) {
            $input = json_decode($rawBody, true);
            $result = $this->booking->handle(
                $method, $path, $query, is_array($input) ? $input : [],
                $this->resolveActor($authorization, $proxyActor), $files, $host
            );

            if (isset($result['file']) && is_array($result['file'])) {
                return Response::file(
                    (string) $result['file']['path'],
                    (string) ($result['file']['mime'] ?? 'application/octet-stream'),
                    false,
                    ['Content-Disposition' => 'attachment; filename="document"'],
                );
            }

            return Response::json($result['body'], $result['status']);
        }

        // Workflow engine: /api/workflows/* (definitions, instances,
        // gated transitions with audit trail)
        if (($r = $this->dispatchSimple($this->workflows, ['/api/workflows'],
            $method, $path, $query, $rawBody, $authorization, $proxyActor)) !== null) {
            return $r;
        }

        // Serialized asset scheduling + rosters: /api/schedule/*
        if (($r = $this->dispatchSimple($this->scheduling, ['/api/schedule'],
            $method, $path, $query, $rawBody, $authorization, $proxyActor)) !== null) {
            return $r;
        }

        // Commerce ledger: /api/store/* + /api/admin/store/*
        if (($r = $this->dispatchSimple($this->storefront, ['/api/store', '/api/admin/store'],
            $method, $path, $query, $rawBody, $authorization, $proxyActor)) !== null) {
            return $r;
        }

        // Governance ballots: /api/governance/*
        if (($r = $this->dispatchSimple($this->governance, ['/api/governance'],
            $method, $path, $query, $rawBody, $authorization, $proxyActor)) !== null) {
            return $r;
        }

        // Organizations (guilds primitive): /api/orgs/*
        if (($r = $this->dispatchSimple($this->orgs, ['/api/orgs'],
            $method, $path, $query, $rawBody, $authorization, $proxyActor)) !== null) {
            return $r;
        }

        // Rich media + markers: /api/media/*
        if (($r = $this->dispatchSimple($this->media, ['/api/media'],
            $method, $path, $query, $rawBody, $authorization, $proxyActor)) !== null) {
            return $r;
        }

        // Shared asset library: /api/library/* (upload needs $_FILES;
        // multipart fields arrive via $_POST, JSON bodies via rawBody)
        if ($this->library !== null && str_starts_with($path, '/api/library')) {
            $decoded = json_decode($rawBody, true);
            $input = array_merge($_POST, is_array($decoded) ? $decoded : []);
            $result = $this->library->handle(
                $method, $path, $query, $input,
                $this->resolveActor($authorization, $proxyActor), $files
            );
            if ($result !== null) {
                return Response::json($result['body'], $result['status']);
            }
        }

        // Pencraft editorial board: /api/pencraft/*
        if (($r = $this->dispatchSimple($this->pencraft, ['/api/pencraft'],
            $method, $path, $query, $rawBody, $authorization, $proxyActor)) !== null) {
            return $r;
        }

        // Studio work surfaces: /api/studio/* (notes, tasks)
        if (($r = $this->dispatchSimple($this->studio, ['/api/studio'],
            $method, $path, $query, $rawBody, $authorization, $proxyActor)) !== null) {
            return $r;
        }

        // Domicile member space: /api/domicile/* (bind channel +
        // session management). Bespoke dispatch — the API needs the
        // raw authorization (to flag the current session) and the
        // host (site-def capability checks).
        if ($this->domicile !== null
            && ($path === '/api/domicile/bind' || str_starts_with($path, '/api/domicile/'))) {
            $input = json_decode($rawBody, true);
            $result = $this->domicile->handle(
                $method, $path, $query, is_array($input) ? $input : [],
                $this->resolveActor($authorization, $proxyActor),
                $authorization, $host
            );

            return Response::json($result['body'], $result['status']);
        }

        // Video room signaling: /api/video/*
        if (($r = $this->dispatchSimple($this->video, ['/api/video'],
            $method, $path, $query, $rawBody, $authorization, $proxyActor)) !== null) {
            return $r;
        }

        // Admin QR generation: /api/admin/qr (returns PNG bytes)
        if ($this->qr !== null && $path === '/api/admin/qr') {
            $input = json_decode($rawBody, true);
            $result = $this->qr->handle(
                $method, $path, $query, is_array($input) ? $input : [],
                $this->resolveActor($authorization, $proxyActor)
            );
            if ($result !== null) {
                if (isset($result['bytes'])) {
                    return Response::bytes($result['bytes'], $result['contentType']);
                }

                return Response::json($result['body'], $result['status']);
            }
        }

        // Federated search source: /api/search
        if ($this->search !== null && $path === '/api/search') {
            $result = $this->search->handle(
                $method, $path, $query,
                json_decode($rawBody, true) ?: [],
                $this->resolveActor($authorization, $proxyActor)
            );

            return Response::json($result['body'], $result['status']);
        }

        // Geospatial features: /api/geo/*
        if (($r = $this->dispatchSimple($this->geo, ['/api/geo'],
            $method, $path, $query, $rawBody, $authorization, $proxyActor)) !== null) {
            return $r;
        }

        // Outbound webhooks / IoT bridge: /api/admin/webhooks/*
        if (($r = $this->dispatchSimple($this->webhooks, ['/api/admin/webhooks'],
            $method, $path, $query, $rawBody, $authorization, $proxyActor)) !== null) {
            return $r;
        }

        // Load manifests: /api/manifests/*
        if (($r = $this->dispatchSimple($this->manifests, ['/api/manifests', '/api/manifests/'],
            $method, $path, $query, $rawBody, $authorization, $proxyActor)) !== null) {
            return $r;
        }

        // Quote engine: /api/quotes/* + /api/admin/quotes/*
        if (($r = $this->dispatchSimple($this->quotes, ['/api/quotes', '/api/admin/quotes'],
            $method, $path, $query, $rawBody, $authorization, $proxyActor)) !== null) {
            return $r;
        }

        // Telemetry ingest + rules: /api/telemetry + /api/admin/telemetry/*
        if ($this->telemetry !== null && (str_starts_with($path, '/api/telemetry') || str_starts_with($path, '/api/admin/telemetry'))) {
            $input = json_decode($rawBody, true);
            $rawToken = $authorization !== null && stripos($authorization, 'bearer ') === 0
                ? substr($authorization, 7) : null;
            $result = $this->telemetry->handle(
                $method, $path, $query, is_array($input) ? $input : [],
                $this->resolveActor($authorization, $proxyActor), $rawToken
            );

            return Response::json($result['body'], $result['status']);
        }

        // Double-entry ledger: /api/admin/ledger/*
        if (($r = $this->dispatchSimple($this->ledger, ['/api/admin/ledger'],
            $method, $path, $query, $rawBody, $authorization, $proxyActor)) !== null) {
            return $r;
        }

        // Capability tokens: /api/capabilities/*
        if (($r = $this->dispatchSimple($this->capabilities, ['/api/capabilities'],
            $method, $path, $query, $rawBody, $authorization, $proxyActor)) !== null) {
            return $r;
        }

        // Verifiable credentials: /api/credentials/*
        if (($r = $this->dispatchSimple($this->credentials, ['/api/credentials'],
            $method, $path, $query, $rawBody, $authorization, $proxyActor)) !== null) {
            return $r;
        }

        // Sub-tenancy: /api/tenants/*
        if (($r = $this->dispatchSimple($this->tenancy, ['/api/tenants'],
            $method, $path, $query, $rawBody, $authorization, $proxyActor)) !== null) {
            return $r;
        }

        // Privacy vault + share links: /api/vault/*
        if (($r = $this->dispatchSimple($this->vault, ['/api/vault'],
            $method, $path, $query, $rawBody, $authorization, $proxyActor)) !== null) {
            return $r;
        }

        // Stripe admin (I.9): /api/admin/stripe/* — key storage,
        // status, live connection test. Sync jobs land in S2–S4.
        if (($r = $this->dispatchSimple($this->stripe, ['/api/admin/stripe'],
            $method, $path, $query, $rawBody, $authorization, $proxyActor)) !== null) {
            return $r;
        }

        // Atomic claims + domain events: /api/claims/*
        if (($r = $this->dispatchSimple($this->claims, ['/api/claims'],
            $method, $path, $query, $rawBody, $authorization, $proxyActor)) !== null) {
            return $r;
        }

        // Reputation & trust API: /api/reputation/* + /api/trust/*
        // (backs the reputation_trust dashboard widget; auth enforced inside)
        if ($this->reputation !== null
            && (str_starts_with($path, '/api/reputation/') || str_starts_with($path, '/api/trust/'))) {
            $input = json_decode($rawBody, true);
            $result = $this->reputation->handle(
                $method, $path, $query, is_array($input) ? $input : [],
                $this->resolveActor($authorization, $proxyActor)
            );
            if ($result !== null) {
                return Response::json($result['body'], $result['status']);
            }
        }

        // Social API: /api/social/* (profiles, friend graph, feed,
        // topic communities) — the public social face. Opt-in per
        // site-def (`social: true`, or `village: true` while the
        // social surface is still part of the village community);
        // disabled nodes 404 (Workstream J). The bulletin board is a
        // platform primitive (Workstream O) — `/api/social/bulletin*`
        // stays reachable on nodes that set `bulletin: true` without
        // enabling the social graph.
        if ($this->social !== null && str_starts_with($path, '/api/social/')) {
            $bulletinPath = $path === '/api/social/bulletin'
                || str_starts_with($path, '/api/social/bulletin/');
            $enabled = $this->socialApiEnabled($host)
                || ($bulletinPath && $this->bulletinApiEnabled($host));
            if (! $enabled) {
                return Response::json(['error' => 'Not found'], 404);
            }
            $input = json_decode($rawBody, true);
            $result = $this->social->handle(
                $method, $path, $query, is_array($input) ? $input : [],
                $this->auth?->actor($authorization),
                $proxyActor, $host
            );
            if ($result !== null) {
                return Response::json($result['body'], $result['status']);
            }
        }

        // The Village API: /api/village/* (community, vouching,
        // presence). Opt-in per site-def (`village: true`) or the
        // admin hosting toggle; disabled nodes 404 everything except
        // /api/village/info, which answers {hosted:false} so client
        // dependency probes stay quiet without auto-provisioning a
        // village (Workstream J).
        if ($this->village !== null && str_starts_with($path, '/api/village/')) {
            if (! $this->villageApiEnabled($host)) {
                if ($path === '/api/village/info') {
                    return Response::json(['hosted' => false], 200);
                }

                return Response::json(['error' => 'Not found'], 404);
            }
            $input = json_decode($rawBody, true);
            $result = $this->village->handle(
                $method, $path, $query, is_array($input) ? $input : [],
                $this->auth?->actor($authorization),
                $proxyActor, $host
            );
            if ($result !== null) {
                return Response::json($result['body'], $result['status']);
            }
        }

        // Widget templates: /api/templates[/{key}] public read +
        // /api/admin/templates/{key} admin authoring (G.1).
        if ($this->templates !== null
            && (str_starts_with($path, '/api/templates')
                || str_starts_with($path, '/api/admin/templates'))) {
            $result = $this->templates->handle(
                $method, $path, (string) $host,
                $this->auth?->actor($authorization),
                $proxyActor,
                $rawBody,
            );
            if ($result !== null) {
                return Response::json($result['body'], $result['status']);
            }
        }

        // User auth API: /api/auth/{register,login,refresh,logout,me,profile}
        if (str_starts_with($path, '/api/auth/')) {
            return $this->authResponse(
                $method, substr($path, strlen('/api/auth/')), $rawBody, $authorization, $host
            );
        }

        // Realtime endpoint: WS URL + site domain for non-browser clients
        // (Flutter, scripts). Public — the app key is a Pusher-protocol
        // capability, not a secret. Empty ws_url means "poll instead".
        if ($method === 'GET' && $path === '/api/realtime') {
            return Response::json([
                'ws_url' => SiteShell::reverbWsUrl($host),
                'ws_urls' => SiteShell::reverbWsUrls($host),
                'site_domain' => (string) ($this->config->defaultSite ?? ''),
            ]);
        }

        // Node downloads: /downloads/{file} serves binaries kept in
        // storage/downloads (gitignored) — e.g. mobile APKs advertised
        // by the site-def's mobile.download manifest.
        if ($method === 'GET' && preg_match('#^/downloads/([A-Za-z0-9._-]+)$#', $path, $m) === 1) {
            $name = $m[1];
            if (str_contains($name, '..')) {
                return Response::json(['error' => 'Not found'], 404);
            }
            $file = rtrim($this->config->storagePath, '/').'/downloads/'.$name;
            if (! is_file($file)) {
                return Response::json(['error' => 'Not found'], 404);
            }
            $mime = str_ends_with(strtolower($name), '.apk')
                ? 'application/vnd.android.package-archive'
                : 'application/octet-stream';

            return Response::file($file, $mime);
        }

        // Site configuration API consumed by the Dart WASM frontend.
        // objectForDomain preserves empty JSON objects ({}) — the assoc
        // decode used for shell rendering would emit them as [].
        if ($method === 'GET' && $path === '/api/site-config') {
            try {
                $config = $this->mergedConfig($host);

                return Response::json(
                    $stealthAnon
                        ? $this->stealthSitePayload($config, $host)
                        : (array) $config
                );
            } catch (\Throwable $e) {
                return Response::json(['error' => $e->getMessage()], 404);
            }
        }

        // Rendering config — control-server parity endpoint. Returns the
        // merged page + sections for a route; the data is identical to what
        // page-config exposes publicly, so no auth is required.
        if ($method === 'GET' && $path === '/api/rendering-config') {
            try {
                $config = $this->mergedConfig($host);
                $route = $query['route'] ?? $this->pathFromReferer($referer);
                if ($stealthAnon
                    && ! in_array($route, $this->stealthPublicRoutes($host), true)) {
                    return Response::json(['error' => 'Page not found'], 404);
                }
                $page = $this->sites->pageObjectForRoute(
                    $config, is_string($route) ? $route : null
                );
                if ($page === null) {
                    return Response::json(['error' => 'Page not found'], 404);
                }
                if ($stealthAnon) {
                    $page = unserialize(serialize($page));
                    $page->title = '';
                }

                return Response::json([
                    'page' => $page,
                    'sections' => $page->sections ?? [],
                ]);
            } catch (\Throwable $e) {
                return Response::json(['error' => $e->getMessage()], 404);
            }
        }

        if ($method === 'GET' && $path === '/api/page-config') {
            try {
                $config = $this->mergedConfig($host);
                $route = $query['route'] ?? $this->pathFromReferer($referer);
                if ($stealthAnon) {
                    if (! in_array($route, $this->stealthPublicRoutes($host), true)) {
                        return Response::json(['error' => 'Page not found'], 404);
                    }
                    $payload = $this->stealthSitePayload($config, $host);
                    $currentPage = $this->sites->pageObjectForRoute(
                        $config, is_string($route) ? $route : null
                    );
                    if ($currentPage !== null) {
                        $currentPage = unserialize(serialize($currentPage));
                        $currentPage->title = '';
                    }

                    return Response::json([
                        'site' => $payload->site,
                        'currentPage' => $currentPage,
                        'pages' => $payload->pages,
                    ]);
                }
                $currentPage = $this->sites->pageObjectForRoute(
                    $config, is_string($route) ? $route : null
                );

                return Response::json([
                    'site' => $config->site ?? [],
                    'currentPage' => $currentPage,
                    'pages' => $config->pages ?? [],
                ]);
            } catch (\Throwable $e) {
                return Response::json(['error' => $e->getMessage()], 404);
            }
        }

        // Mesh peer trust toggle (admin): PUT /api/admin/peers/{peerId}/trust
        // {"trusted": bool, "level"?: float} — manual trust relationships.
        if ($method === 'PUT' && preg_match('#^/api/admin/peers/([^/]+)/trust$#', $path, $m)) {
            $actor = $this->resolveActor($authorization, $proxyActor);
            if ($actor === null) {
                return Response::json(['error' => 'Unauthenticated'], 401);
            }
            if (! in_array($actor['role'] ?? '', ['admin', 'superAdmin'], true)) {
                return Response::json(['error' => 'Forbidden'], 403);
            }
            $input = json_decode($rawBody, true);
            $input = is_array($input) ? $input : [];
            $peerId = urldecode($m[1]);
            $this->contentStore?->setPeerTrust(
                $peerId,
                (bool) ($input['trusted'] ?? false),
                isset($input['level']) ? (float) $input['level'] : null
            );

            return Response::json(['ok' => true]);
        }

        // Diagnostics API: /api/admin/diagnostics (admin only)
        if ($this->diagnostics !== null && $path === '/api/admin/diagnostics') {
            $actor = $this->resolveActor($authorization, $proxyActor);
            if ($actor === null) {
                return Response::json(['error' => 'Unauthenticated'], 401);
            }
            $result = $this->diagnostics->handle($method, $path, $query, $actor);
            if ($result !== null) {
                return Response::json($result['body'], $result['status']);
            }
        }

        // Observability API: /api/dashboard/logs + /api/admin/* (admin only)
        if ($this->observability !== null
            && ($path === '/api/dashboard/logs' || str_starts_with($path, '/api/admin/'))) {
            $actor = $this->resolveActor($authorization, $proxyActor);
            if ($actor === null) {
                return Response::json(['error' => 'Unauthenticated'], 401);
            }
            $result = $this->observability->handle($method, $path, $query, $actor);
            if ($result !== null) {
                return Response::json($result['body'], $result['status']);
            }
        }

        // Site admin API: /api/admin/{site-config,pages,design-tokens}
        if ($this->siteAdmin !== null && str_starts_with($path, '/api/admin/')) {
            $actor = $this->resolveActor($authorization, $proxyActor);
            if ($actor === null) {
                return Response::json(['error' => 'Unauthenticated'], 401);
            }
            $input = json_decode($rawBody, true);
            $result = $this->siteAdmin->admin(
                $method, $path, $host, $query, is_array($input) ? $input : [], $actor
            );
            if ($result !== null) {
                if ($method !== 'GET' && $result['status'] < 300) {
                    $this->broadcastConfigUpdated($host);
                }

                return Response::json($result['body'], $result['status']);
            }
        }

        // Support tickets: /api/support/tickets (any authenticated user may
        // submit; admins see all tickets + triage fields, users see their own)
        if ($path === '/api/support/tickets') {
            $actor = $this->resolveActor($authorization, $proxyActor);
            if ($actor === null) {
                return Response::json(['error' => 'Unauthenticated'], 401);
            }
            $isAdmin = in_array($actor['role'] ?? '', ['admin', 'superAdmin'], true);
            $input = json_decode($rawBody, true);
            $input = is_array($input) ? $input : [];

            if ($method === 'POST') {
                $subject = trim((string) ($input['subject'] ?? ''));
                $body = trim((string) ($input['body'] ?? ''));
                if ($subject === '' || $body === '') {
                    return Response::json(['error' => 'subject and body are required'], 422);
                }
                $ticket = $this->contentStore->createSupportTicket([
                    'subject' => $subject,
                    'body' => $body,
                    'category' => $input['category'] ?? 'general',
                    'priority' => $input['priority'] ?? 'normal',
                    'submitter_user_id' => $actor['user_id'] ?? null,
                    'submitter_name' => $actor['name'] ?? $actor['email'] ?? null,
                    'submitter_email' => $actor['email'] ?? null,
                    'node_domain' => $host,
                ]);
                // Forward to tendrilmesh-control so admins there can triage.
                $this->control?->submitTicket([
                    'subject' => $subject,
                    'body' => $body,
                    'category' => $input['category'] ?? 'general',
                    'priority' => $input['priority'] ?? 'normal',
                    'node_domain' => $host,
                    'submitter_name' => $actor['name'] ?? $actor['email'] ?? null,
                    'submitter_email' => $actor['email'] ?? null,
                    'submitter_user_id' => $actor['user_id'] ?? null,
                    'context' => [
                        'local_ticket_id' => $ticket['id'] ?? null,
                        'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? null,
                    ],
                ]);

                return Response::json(['ticket' => $ticket], 201);
            }

            if ($method === 'GET') {
                if ($isAdmin) {
                    $summary = $this->contentStore->supportTicketSummary();

                    return Response::json([
                        'data' => $this->contentStore->supportTickets($query),
                        'summary' => $summary,
                        'open' => $summary['open'],
                        'total' => $summary['total'],
                    ]);
                }

                return Response::json([
                    'data' => $this->contentStore->supportTickets($query, (int) ($actor['user_id'] ?? 0)),
                ]);
            }

        }

        // Support ticket updates (admin): /api/support/tickets/{id}
        if ($method === 'PUT' && str_starts_with($path, '/api/support/tickets/')) {
            $actor = $this->resolveActor($authorization, $proxyActor);
            if ($actor === null) {
                return Response::json(['error' => 'Unauthenticated'], 401);
            }
            if (! in_array($actor['role'] ?? '', ['admin', 'superAdmin'], true)) {
                return Response::json(['error' => 'Forbidden'], 403);
            }
            $id = (int) basename($path);
            $input = json_decode($rawBody, true);
            $input = is_array($input) ? $input : [];
            $this->contentStore->updateSupportTicket($id, $input);

            return Response::json(['ticket' => $this->contentStore->supportTicket($id)]);
        }

        // Community admin API: /api/admin/{fans,comments,fan-groups}
        if ($this->community !== null
            && (str_starts_with($path, '/api/admin/fans')
                || str_starts_with($path, '/api/admin/comments')
                || str_starts_with($path, '/api/admin/fan-groups'))) {
            $actor = $this->resolveActor($authorization, $proxyActor);
            if ($actor === null) {
                return Response::json(['error' => 'Unauthenticated'], 401);
            }
            $input = json_decode($rawBody, true);
            $result = $this->community->admin(
                $method, $path, $query, is_array($input) ? $input : [], $actor
            );
            if ($result !== null) {
                return Response::json($result['body'], $result['status']);
            }
        }

        // Series admin API: /api/admin/{series,series-sections,series-items}
        if ($this->series !== null
            && (str_starts_with($path, '/api/admin/series')
                || str_starts_with($path, '/api/admin/series-sections')
                || str_starts_with($path, '/api/admin/series-items'))) {
            $actor = $this->resolveActor($authorization, $proxyActor);
            if ($actor === null) {
                return Response::json(['error' => 'Unauthenticated'], 401);
            }
            $input = json_decode($rawBody, true);
            $result = $this->series->admin(
                $method, $path, $query, is_array($input) ? $input : [], $actor
            );
            if ($result !== null) {
                return Response::json($result['body'], $result['status']);
            }
        }

        // Projects workspace admin API:
        // /api/admin/projects/{slug}/{workspace,items,links} + /api/admin/project-links/{id}
        if ($this->projects !== null
            && (str_starts_with($path, '/api/admin/projects')
                || str_starts_with($path, '/api/admin/project-links'))) {
            $actor = $this->resolveActor($authorization, $proxyActor);
            if ($actor === null) {
                return Response::json(['error' => 'Unauthenticated'], 401);
            }
            $input = json_decode($rawBody, true);
            $result = $this->projects->admin(
                $method, $path, $query, is_array($input) ? $input : [], $actor
            );
            if ($result !== null) {
                return Response::json($result['body'], $result['status']);
            }
        }

        // Venues admin API: /api/admin/venues
        if ($this->events !== null && str_starts_with($path, '/api/admin/venues')) {
            $actor = $this->resolveActor($authorization, $proxyActor);
            if ($actor === null) {
                return Response::json(['error' => 'Unauthenticated'], 401);
            }
            $input = json_decode($rawBody, true);
            $result = $this->events->admin(
                $method, $path, $query, is_array($input) ? $input : [], $actor
            );
            if ($result !== null) {
                return Response::json($result['body'], $result['status']);
            }
        }

        // Music admin API: /api/admin/{song-tracks,milestones,song-projects}
        if ($this->music !== null
            && (str_starts_with($path, '/api/admin/song-tracks')
                || str_starts_with($path, '/api/admin/milestones')
                || str_starts_with($path, '/api/admin/song-projects'))) {
            $actor = $this->resolveActor($authorization, $proxyActor);
            if ($actor === null) {
                return Response::json(['error' => 'Unauthenticated'], 401);
            }
            $input = json_decode($rawBody, true);
            $result = $this->music->admin(
                $method, $path, $query, is_array($input) ? $input : [], $actor
            );
            if ($result !== null) {
                return Response::json($result['body'], $result['status']);
            }
        }

        // Timeline admin API: /api/admin/timeline-entries
        if ($this->timeline !== null && str_starts_with($path, '/api/admin/timeline-entries')) {
            $actor = $this->resolveActor($authorization, $proxyActor);
            if ($actor === null) {
                return Response::json(['error' => 'Unauthenticated'], 401);
            }
            $input = json_decode($rawBody, true);
            $result = $this->timeline->admin(
                $method, $path, $query, is_array($input) ? $input : [], $actor
            );
            if ($result !== null) {
                return Response::json($result['body'], $result['status']);
            }
        }

        // Commerce admin API: /api/admin/{merch-sales,donations,payment-settings}
        if ($this->commerce !== null
            && (str_starts_with($path, '/api/admin/merch-sales')
                || str_starts_with($path, '/api/admin/donations')
                || str_starts_with($path, '/api/admin/payment-settings'))) {
            $actor = $this->resolveActor($authorization, $proxyActor);
            if ($actor === null) {
                return Response::json(['error' => 'Unauthenticated'], 401);
            }
            $input = json_decode($rawBody, true);
            $result = $this->commerce->admin(
                $method, $path, $query, is_array($input) ? $input : [], $actor
            );
            if ($result !== null) {
                return Response::json($result['body'], $result['status']);
            }
        }

        // Messaging & notifications: /api/{conversations,notifications,
        // notification-preferences} + /api/admin/conversations
        // (auth enforced inside the API)
        if ($this->messaging !== null
            && (str_starts_with($path, '/api/conversations')
                || str_starts_with($path, '/api/notifications')
                || str_starts_with($path, '/api/notification-preferences')
                || str_starts_with($path, '/api/members')
                || str_starts_with($path, '/api/e2ee')
                || str_starts_with($path, '/api/presence')
                || str_starts_with($path, '/api/admin/conversations'))) {
            $input = json_decode($rawBody, true);
            $result = $this->messaging->handle(
                $method, $path, $query, is_array($input) ? $input : [],
                $this->resolveActor($authorization, $proxyActor)
            );
            if ($result !== null) {
                return Response::json($result['body'], $result['status']);
            }
        }

        // Public commerce endpoints: payment settings, merch checkout,
        // donations (light model — external checkout links)
        if ($this->commerce !== null) {
            if ($method === 'GET' && $path === '/api/payment-settings') {
                return Response::json($this->commerce->paymentSettings()['body'], 200);
            }
            if ($method === 'POST' && $path === '/api/commerce/checkout') {
                $input = json_decode($rawBody, true);
                $result = $this->commerce->checkout(is_array($input) ? $input : []);

                return Response::json($result['body'], $result['status']);
            }
            if ($method === 'POST' && $path === '/api/donations') {
                $input = json_decode($rawBody, true);
                $result = $this->commerce->donate(is_array($input) ? $input : []);

                return Response::json($result['body'], $result['status']);
            }
        }

        // Any other /api/* route is not owned by the node
        if (str_starts_with($path, '/api/')) {
            return Response::json(['error' => 'Not found'], 404);
        }

        // HEAD shares the GET surface for static assets and HTML shells —
        // health checks and caches probe with HEAD and only want headers.
        if ($method === 'GET' || $method === 'HEAD') {
            $headOnly = $method === 'HEAD';
            $schemeHost = $this->schemeHost($host);

            // Real files under storage/wasm (bundles, styles, assets).
            // Requests are prefixed /wasm/*; AssetServer resolves relative to
            // storage/wasm, so strip the prefix.
            $assetPath = preg_replace('#^/wasm#', '', $path) ?: '/';
            $file = $this->assets->localPath($assetPath);
            if ($file !== null) {
                // User uploads (avatars, library items) are untrusted —
                // an SVG served inline can run script in this origin and
                // reach same-origin storage. Sandbox the document so
                // scripts never execute, while <img> embeds still render.
                $headers = (str_contains($assetPath, 'user-assets/')
                        || str_contains($assetPath, 'library/'))
                    ? ['Content-Security-Policy' => "sandbox; default-src 'none'; style-src 'unsafe-inline'"]
                    : [];

                return Response::file($file, $this->assets->mimeFor($file), $headOnly, $headers);
            }

            // Stealth sites: robots.txt must disallow everything (the
            // package default is an empty Disallow — an open invitation),
            // and favicon files 404 since the shell emits no icon links.
            // Brand assets stay reachable for authenticated members —
            // asset requests can't carry credentials, so they can't be
            // split by caller; they're simply never linked publicly.
            if ($stealthSite) {
                if ($path === '/robots.txt') {
                    return Response::bytes("User-agent: *\nDisallow: /\n", 'text/plain', $headOnly);
                }
                if ($path === '/favicon.ico' || str_contains($path, 'favicon')) {
                    return Response::json(['error' => 'Not found'], 404, $headOnly);
                }
            }

            // Site public assets (brand images, favicon, uploads) — anything
            // that exists as a real file under public/ wins over the SPA
            // fallback.
            $publicFile = $this->assets->publicPath($path);
            if ($publicFile !== null) {
                return Response::file($publicFile, $this->assets->mimeFor($publicFile), $headOnly);
            }

            // HTML shells — dashboard gets its own app, everything else is the
            // public frontend (SPA fallback).
            try {
                $config = $this->sites->forDomain($host);
            } catch (\Throwable) {
                return Response::json(['error' => 'No site configured for this host'], 404);
            }

            // HTML shells carry the ?v= cache-bust for WASM assets, but the
            // shell itself must never be heuristically cached — otherwise a
            // stale shell pins browsers to an old bundle URL.
            $shellHeaders = ['Cache-Control' => 'no-cache, must-revalidate'];

            // Legacy/moved URLs: site-def `redirects` + tooling-emitted
            // redirects/{domain}.json rules resolve before any shell is
            // served, so old links get a real 301 instead of a soft-404.
            $redirect = $this->matchRedirect($path, $this->sites->redirectsForDomain($host));
            if ($redirect !== null) {
                [$to, $status] = $redirect;
                if ($query !== [] && ! str_contains($to, '?')) {
                    $to .= '?'.http_build_query($query);
                }

                return Response::redirect($to, $status, $headOnly);
            }

            // The admin dashboard is opt-in per site: nodes that define
            // site.dashboard get the dashboard app; everyone else falls
            // through to the public frontend (which renders its own
            // not-found for /dashboard). Domicile is the member
            // self-service app — always available.
            $hasDashboard = is_array($config['site']['dashboard'] ?? null)
                && $config['site']['dashboard'] !== [];
            if ($hasDashboard && str_starts_with($path, '/dashboard')) {
                return Response::html(SiteShell::dashboard($config, $schemeHost, $this->config->storagePath), 200, $headOnly, $shellHeaders);
            }
            if (str_starts_with($path, '/domicile')) {
                return Response::html(SiteShell::domicile($config, $schemeHost, $this->config->storagePath), 200, $headOnly, $shellHeaders);
            }
            if (str_starts_with($path, '/office')) {
                return Response::html(SiteShell::office($config, $schemeHost, $this->config->storagePath), 200, $headOnly, $shellHeaders);
            }
            if (str_starts_with($path, '/design')) {
                return Response::html(SiteShell::design($config, $schemeHost, $this->config->storagePath), 200, $headOnly, $shellHeaders);
            }

            return Response::html(SiteShell::frontend($config, $schemeHost, $this->config->storagePath), 200, $headOnly, $shellHeaders);
        }

        return Response::json(['error' => 'Not found'], 404);
    }

    /**
     * Whether the site definition for this host opted into stealth mode
     * (`privacy.stealth: true`). Reads the raw definition — the flag is
     * static config and doesn't need the content merge.
     */
    /**
     * Village runtime opt-in (Workstream J): site-def `village: true`
     * for the request host is the sole switch — the admin hosting
     * toggle only governs the settlement simulation inside an enabled
     * node, it does not enable the runtime by itself.
     */
    private function villageApiEnabled(string $host): bool
    {
        $config = $this->sites->objectForDomain($host);

        return ($config->village ?? null) === true;
    }

    /**
     * Social surface opt-in: `social: true` on the site-def, or the
     * village flag while social remains part of the village
     * community. A future standalone social node sets only
     * `social: true`.
     */
    private function socialApiEnabled(string $host): bool
    {
        if ($this->villageApiEnabled($host)) {
            return true;
        }
        $config = $this->sites->objectForDomain($host);

        return ($config->social ?? null) === true;
    }

    /**
     * Bulletin board opt-in (Workstream O.2): `bulletin: true` on the
     * site-def enables `/api/social/bulletin*` independently of the
     * social surface.
     */
    private function bulletinApiEnabled(string $host): bool
    {
        try {
            $config = $this->sites->objectForDomain($host);
        } catch (\Throwable) {
            return false;
        }

        return ($config->bulletin ?? null) === true;
    }

    private function stealthSite(string $host): bool
    {
        try {
            $config = $this->sites->objectForDomain($host);
        } catch (\Throwable) {
            return false;
        }
        $privacy = $config->privacy ?? null;

        return is_object($privacy) && ($privacy->stealth ?? null) === true;
    }

    /**
     * The `privacy` block as served by the site definition, or null.
     */
    private function stealthPrivacy(string $host): ?object
    {
        try {
            $config = $this->sites->objectForDomain($host);
        } catch (\Throwable) {
            return null;
        }
        $privacy = $config->privacy ?? null;

        return is_object($privacy) ? $privacy : null;
    }

    /**
     * Routes anonymous callers may still reach on a stealth site. The
     * config endpoints sanitize their payloads themselves; content
     * collections enforce `privacy.public_collections` + field
     * whitelists inside contentResponse; p2p is the mesh capability
     * surface (hash-addressed resources, gossip tokens) and auth is
     * obviously required for members to sign in at all.
     */
    /** Resolve the current peer identity (rotation-aware). */
    private function currentIdentity(): ?NodeIdentity
    {
        return $this->identity instanceof PeerIdentityRegistry
            ? $this->identity->get()
            : $this->identity;
    }

    /** Admin gate for mesh-plane mutation endpoints; null = allowed. */
    /**
     * W.5.6 shared decision path — used by the operator decide route
     * and by capability approval policy ('auto'/'deny') on receipt.
     * Enforces admission limits, applies the lifecycle transition,
     * executes registered handlers on accept, and pushes results.
     */
    private function workloadApplyDecision(string $id, string $status, string $actor): Response
    {
        if ($this->workloads === null) {
            return Response::json(['error' => 'Workload store not configured'], 503);
        }
        // W.5.4: accepting consumes execution capacity — enforce
        // per-peer + global concurrency limits before the
        // transition. 'accepted' is the only capacity-holding
        // status; offered/rejected/cancelled offers are free.
        if ($status === WorkloadStore::STATUS_ACCEPTED) {
            $pending = $this->workloads->getOffer($id);
            $limitReason = $pending !== null && $pending['status'] === WorkloadStore::STATUS_OFFERED
                ? $this->workloads->acceptLimitReason($pending['from_peer_id'])
                : null;
            if ($limitReason !== null) {
                return Response::json([
                    'decided' => false,
                    'reason' => $limitReason,
                ], 429);
            }
        }
        $ok = $this->workloads->decide($id, $status, $actor);
        if (! $ok) {
            return Response::json(['decided' => false], 409);
        }

        // W.5.1: accepting commits to execution — if a handler is
        // registered for the offer's capability, run it now and
        // store the result. No handler → stays 'accepted' (the
        // capability isn't implemented on this node yet).
        $execution = null;
        if ($status === WorkloadStore::STATUS_ACCEPTED && $this->workloadRegistry !== null) {
            $offer = $this->workloads->getOffer($id);
            $handler = $offer !== null ? $this->workloadRegistry->handlerFor($offer['capability']) : null;
            if ($offer !== null && $handler !== null) {
                $resultStored = false;
                try {
                    $result = $handler->execute($offer['payload'], [
                        'offer_id' => $offer['id'],
                        'from_peer_id' => $offer['from_peer_id'],
                        'deadline' => $offer['deadline'],
                        'lease_seconds' => $offer['lease_seconds'],
                        // W.7.1: verified grant claims — the handler's
                        // authority ceiling is the grant's scope.
                        // Null when absent/unverified/invalid.
                        'grant' => ($offer['grant_verified'] ?? null) === true
                            ? ($offer['grant']['claims'] ?? null)
                            : null,
                    ]);
                    $resultStored = $this->workloads->completeOffer($id, $result);
                    $execution = ['ran' => true, 'result' => $result];
                } catch (\Throwable $e) {
                    // Execution failure is data, not a transport
                    // error — record it as the offer's result.
                    $err = ['error' => $e->getMessage()];
                    $resultStored = $this->workloads->completeOffer($id, $err);
                    $execution = ['ran' => true, 'result' => $err];
                }
                // W.5.5 fencing: the lease may have lapsed during
                // execution — completeOffer then expires the offer
                // and the result must not be pushed as authoritative.
                if (! $resultStored) {
                    $execution['fenced'] = true;
                }

                // W.5.2: push the result back to the submitter —
                // resolve from_peer_id → address via the peer
                // directory (best-effort; a missing peer just
                // means the result stays local until they sync).
                if ($execution !== null && $resultStored && $this->contentStore !== null && $offer['from_peer_id'] !== '') {
                    foreach ($this->contentStore->peers() as $peer) {
                        if (($peer['peer_id'] ?? null) === $offer['from_peer_id']
                            && is_string($peer['address'] ?? null) && $peer['address'] !== '') {
                            try {
                                $this->gossip->sendWorkloadResult([
                                    'offer_id' => $offer['id'],
                                    'ref' => $offer['ref'] ?? null,
                                    'status' => 'completed',
                                    'result' => $execution['result'],
                                ], rtrim($peer['address'], '/'));
                            } catch (\Throwable) {
                                // Result return is best-effort —
                                // the offer's stored result is
                                // authoritative locally.
                            }
                            break;
                        }
                    }
                }
            } else {
                $execution = ['ran' => false, 'reason' => 'no_handler'];
            }
        }

        return Response::json(['decided' => true, 'execution' => $execution]);
    }

    /**
     * W.5.6 capability approval policy for an inbound offer:
     * 'auto' accepts+executes on receipt, 'deny' rejects on receipt,
     * anything else waits for an operator decision.
     */
    private function workloadApprovalPolicy(string $capability): string
    {
        // W.8.2: an active mesh.workload_approval policy overrides the
        // node's local config map — authority-signed rollout beats
        // site config, read per-decision so rollouts need no restart.
        $map = $this->meshPolicyMap('mesh.workload_approval') ?? $this->config->workloadApproval;
        $policy = $map[$capability] ?? $map['*'] ?? 'manual';

        return in_array($policy, ['auto', 'manual', 'deny'], true) ? $policy : 'manual';
    }

    /**
     * W.7.1 grant-requirement policy: 'require' refuses offers whose
     * capability grant is missing/invalid; anything else is
     * 'optional' (grant still recorded + verified for audit).
     */
    private function workloadGrantPolicy(string $capability): string
    {
        $map = $this->meshPolicyMap('mesh.workload_grants') ?? $this->config->workloadGrants;
        $policy = $map[$capability] ?? $map['*'] ?? 'optional';

        return $policy === 'require' ? 'require' : 'optional';
    }

    /**
     * W.8.2 policy consumption: the active value of a rolled-out mesh
     * policy as a string map, or null when absent/malformed. Values
     * are already signature-verified at apply time; per-decision
     * reads mean staged activations take effect immediately.
     *
     * @return array<string, string>|null
     */
    private function meshPolicyMap(string $name): ?array
    {
        $value = $this->gossip?->policyValue($name);
        if (! is_array($value)) {
            return null;
        }
        $out = [];
        foreach ($value as $key => $v) {
            if (is_string($key) && is_string($v)) {
                $out[$key] = $v;
            }
        }

        return $out === [] ? null : $out;
    }

    /**
     * W.7.1 capability-grant verification (MeshRuntime §2 axis 6 —
     * the only authority the runtime enforces on behalf of remote
     * actors). Tri-state like result verification:
     *   true  — grant present, well-formed, unexpired, capability-
     *           matched, issuer == offer's peer_sig key, signature
     *           verifies against recorded peer-key evidence
     *   false — definite failure (bad shape/claims/sig/issuer binding)
     *   null  — cannot decide (no grant presented, unsigned-peer
     *           offer, or issuer key unknown — TOFU gap, never assumed)
     *
     * @param  array<string, mixed>  $offer
     */
    private function verifyCapabilityGrant(array $offer): ?bool
    {
        $grant = $offer['grant'] ?? null;
        if (! is_array($grant)) {
            return null;
        }
        $claims = $grant['claims'] ?? null;
        $issuer = $grant['issuer'] ?? null;
        $sig = $grant['sig'] ?? null;
        if (! is_array($claims) || ! is_string($issuer) || $issuer === ''
            || ! is_string($sig) || $sig === '') {
            return false;
        }
        // Binding: the grant must be issued by the same peer key
        // that signed the offer envelope — a grant can't be
        // transplanted from another peer's offer.
        $peerKeyId = $offer['peer_key_id'] ?? null;
        if (! is_string($peerKeyId) || $peerKeyId === '') {
            return null; // unsigned-peer offer — nothing to bind to
        }
        if ($issuer !== $peerKeyId) {
            return false;
        }
        if (($claims['schema'] ?? null) !== 'mesh.capgrant/1'
            || ($claims['capability'] ?? null) !== $offer['capability']
            || ! isset($claims['expires_at'])
            || (int) $claims['expires_at'] <= time()) {
            return false;
        }
        $key = $this->gossip?->peerKey($issuer);
        if ($key === null) {
            return null;
        }
        $signature = PeerSigningKey::base64UrlDecode($sig);
        if ($signature === null) {
            return false;
        }

        return PeerSigningKey::verify(
            CanonicalJson::encode($claims), $signature, (string) $key['public_key']
        );
    }

    /**
     * W.7.3 resource serve gate: 'public' manifests serve to any
     * verified peer; every other permission level requires a valid
     * mesh.capgrant/1 read grant issued by the resource origin.
     *
     * @param  array<string, mixed>  $manifest
     * @param  array<string, mixed>  $request
     */
    private function resourceServeAllowed(array $manifest, array $request): bool
    {
        if (($manifest['permission'] ?? 'public') === 'public') {
            return true;
        }

        return $this->verifyResourceGrant(
            $request['grant'] ?? null,
            (string) ($request['resource_id'] ?? ''),
            (string) ($manifest['origin']['peer_id'] ?? ''),
            isset($request['peer_key_id']) && is_string($request['peer_key_id'])
                ? $request['peer_key_id'] : null
        );
    }

    /**
     * W.7.3 read-grant verification. Unlike workload grants there is
     * no TOFU gap: the issuer is the manifest's origin peer key id,
     * which embeds the public key, so verification is fully
     * self-contained and works on replicas serving onward.
     * Fail-closed — any defect denies the serve.
     */
    private function verifyResourceGrant(mixed $grant, string $resourceId, string $originPeerId, ?string $requesterKeyId): bool
    {
        if (! is_array($grant) || $resourceId === '' || $originPeerId === '') {
            return false;
        }
        $claims = $grant['claims'] ?? null;
        $issuer = $grant['issuer'] ?? null;
        $sig = $grant['sig'] ?? null;
        if (! is_array($claims) || ! is_string($issuer) || $issuer === ''
            || ! is_string($sig) || $sig === '') {
            return false;
        }
        // Authorization root: only the resource origin can grant
        // reads — a replica or third party can't mint access.
        if ($issuer !== $originPeerId) {
            return false;
        }
        if (($claims['schema'] ?? null) !== 'mesh.capgrant/1'
            || ($claims['capability'] ?? null) !== 'resource.read'
            || ! isset($claims['expires_at'])
            || (int) $claims['expires_at'] <= time()) {
            return false;
        }
        $scope = $claims['scope'] ?? null;
        if (! is_array($scope) || ($scope['resource_id'] ?? null) !== $resourceId) {
            return false;
        }
        // Optional requester binding: a peer-scoped grant only
        // serves the named peer signing key.
        if (isset($scope['peer']) && is_string($scope['peer']) && $scope['peer'] !== ''
            && $scope['peer'] !== $requesterKeyId) {
            return false;
        }
        $publicKey = PeerSigningKey::publicKeyFromKeyId($issuer);
        $signature = $publicKey === null ? null : PeerSigningKey::base64UrlDecode($sig);
        if ($signature === null) {
            return false;
        }

        return PeerSigningKey::verify(
            CanonicalJson::encode($claims), $signature, $publicKey
        );
    }

    private function requireMeshAdmin(?string $authorization, ?array $proxyActor): ?Response
    {
        $actor = $this->resolveActor($authorization, $proxyActor);
        if ($actor === null
            || ! in_array($actor['role'] ?? '', ['admin', 'superAdmin'], true)) {
            return Response::json(['error' => 'Unauthenticated'], 401);
        }

        return null;
    }

    /**
     * W.7.0: gossip/revocation fan-out targets — non-stale known peers
     * plus configured seeds (bootstrap independence, same rule as the
     * discovery heartbeat).
     *
     * @return array<int, string>
     */
    private function meshPeerUrls(): array
    {
        $urls = [];
        if ($this->contentStore !== null) {
            foreach ($this->contentStore->peers() as $peer) {
                $address = $peer['address'] ?? null;
                if ((int) ($peer['stale'] ?? 0) === 0
                    && is_string($address) && $address !== '') {
                    $urls[] = rtrim($address, '/');
                }
            }
        }
        foreach ($this->config->meshSeeds as $seed) {
            if (! in_array($seed, $urls, true)) {
                $urls[] = $seed;
            }
        }

        return $this->gossip->rankPeerUrls($urls);
    }

    /**
     * W.2.1 application ack: after the local app consumes an inbox
     * message, return a transport receipt to the origin so its
     * outbound row can record app_acked_at. Best-effort — the ack is
     * itself a mailbox message (never acked, never inboxed).
     *
     * @param  array<string, mixed>|null  $message  pre-consume inbox payload
     */
    private function sendMailboxAck(string $messageId, ?array $message): void
    {
        $fromPeer = $message['from_peer_id'] ?? null;
        if (! is_string($fromPeer) || $fromPeer === '' || $this->contentStore === null) {
            return;
        }
        $targets = [];
        foreach ($this->contentStore->peers() as $peer) {
            if (($peer['peer_id'] ?? null) === $fromPeer
                && (int) ($peer['stale'] ?? 0) === 0
                && is_string($peer['address'] ?? null) && $peer['address'] !== '') {
                $targets[] = rtrim($peer['address'], '/');
            }
        }
        if ($targets === []) {
            // No direct route — let the ack ride the relay mesh like
            // any other not-for-us-then-forwarded mail.
            $targets = array_slice($this->meshPeerUrls(), 0, GossipMessage::FAN_OUT);
        }
        if ($targets === []) {
            return;
        }
        $this->gossip->sendMailbox($fromPeer, ['kind' => 'mailbox.ack', 'message_id' => $messageId], $targets, $messageId);
    }

    /**
     * Xylem device-peer auth (Workstream S). Device peers prove key
     * possession with a `peer_sig` block over the CanonicalJson form of
     * the request doc (peer_sig excluded) — the same self-certifying
     * `pk:ed25519:` scheme gossip envelopes use, minus the shared HMAC
     * devices never hold.
     *
     * @return array{ok: bool, reason?: string, peer_id?: string, messages?: array<int, array<string, mixed>>, consumed?: int}|Response
     */
    private function devicePeerAuth(string $action, string $rawBody): Response
    {
        if (! $this->config->devicePeers) {
            return Response::json(['ok' => false, 'reason' => 'device_peers_disabled'], 403);
        }
        $doc = json_decode($rawBody, true);
        if (! is_array($doc)) {
            return Response::json(['error' => 'Invalid JSON'], 400);
        }
        $peerId = $doc['peer_id'] ?? null;
        $peerSig = $doc['peer_sig'] ?? null;
        $ts = $doc['ts'] ?? null;
        if (! is_string($peerId) || $peerId === '' || strlen($peerId) > 128
            || ! is_array($peerSig) || ! is_int($ts)) {
            return Response::json(['ok' => false, 'reason' => 'bad_request'], 400);
        }
        // Clock sanity: auth docs are single-use proofs of possession,
        // but a generous window tolerates device clock skew without
        // letting a captured doc live forever.
        if (abs(time() - $ts) > 3600) {
            return Response::json(['ok' => false, 'reason' => 'stale_timestamp'], 401);
        }
        $signed = $doc;
        unset($signed['peer_sig']);
        try {
            $bytes = CanonicalJson::encode($signed);
        } catch (\Throwable) {
            return Response::json(['ok' => false, 'reason' => 'bad_request'], 400);
        }
        $alg = $peerSig['alg'] ?? null;
        $keyId = $peerSig['key_id'] ?? null;
        $sigB64 = $peerSig['sig'] ?? null;
        $publicKey = is_string($keyId) ? PeerSigningKey::publicKeyFromKeyId($keyId) : null;
        $signature = is_string($sigB64) ? PeerSigningKey::base64UrlDecode($sigB64) : null;
        if ($alg !== 'ed25519' || $publicKey === null || $signature === null
            || ! PeerSigningKey::verify($bytes, $signature, $publicKey)) {
            return Response::json(['ok' => false, 'reason' => 'invalid_signature'], 401);
        }
        // A device signs as itself — the claimed peer_id must be the
        // signing key id, same rule as device-originated envelopes.
        if ($peerId !== $keyId) {
            return Response::json(['ok' => false, 'reason' => 'peer_id_mismatch'], 403);
        }

        if ($action === 'attach') {
            return Response::json($this->gossip->attachDevice($peerId, (string) $keyId));
        }

        $consume = ($doc['consume'] ?? false) === true;
        $result = $this->gossip->pullDeviceInbox($peerId, (string) $keyId, $consume);
        if (($result['ok'] ?? false) && $consume) {
            // Mirror the admin consume endpoint: the device taking
            // custody counts as application consumption, so emit the
            // transport ack back to each sender.
            foreach ($result['messages'] as $message) {
                if (is_array($message) && isset($message['message_id'])) {
                    $this->sendMailboxAck((string) $message['message_id'], $message);
                }
            }
        }

        return Response::json($result);
    }

    private function stealthApiAllowed(string $path): bool
    {
        return $path === '/api/site-config'
            || $path === '/api/page-config'
            || $path === '/api/rendering-config'
            || $path === '/api/social/bulletin/federated'
            || str_starts_with($path, '/api/content/')
            || str_starts_with($path, '/api/auth/')
            || str_starts_with($path, '/api/p2p/');
    }

    /**
     * Routes the anonymous public may view on a stealth site —
     * `privacy.public_pages` in the site definition. Anything else
     * 404s identically to a route that doesn't exist.
     *
     * @return list<string>
     */
    private function stealthPublicRoutes(string $host): array
    {
        $pages = $this->stealthPrivacy($host)->public_pages ?? [];
        if (! is_array($pages)) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn ($r) => is_string($r) ? $r : null, $pages
        )));
    }

    /**
     * `privacy.public_collections` — map of collection name to the
     * item fields anonymous callers may see. A collection absent from
     * the map is not publicly readable at all.
     *
     * @return array<string, list<string>>
     */
    private function stealthPublicCollections(string $host): array
    {
        $cols = $this->stealthPrivacy($host)->public_collections ?? null;
        if (! is_object($cols) && ! is_array($cols)) {
            return [];
        }
        $out = [];
        foreach ((array) $cols as $name => $fields) {
            if (! is_string($name) || ! is_array($fields)) {
                continue;
            }
            $out[$name] = array_values(array_filter(array_map(
                static fn ($f) => is_string($f) ? $f : null, $fields
            )));
        }

        return $out;
    }

    /**
     * Site config stripped to what an anonymous visitor on a stealth
     * site may see: theme/styling tokens and the public page list.
     * Title, description, SEO, brand, social, dashboard, and every
     * member-area block are removed; page titles are blanked since a
     * page title like the newspaper's name is itself an identifier.
     */
    private function stealthSitePayload(object $config, string $host): object
    {
        $site = $config->site ?? new \stdClass;
        $pubSite = new \stdClass;
        foreach (['theme', 'domain', 'colorScheme', 'designTokens', 'fonts', 'customCss'] as $k) {
            if (isset($site->$k)) {
                $pubSite->$k = $site->$k;
            }
        }
        $pubSite->title = '';
        $pubSite->description = '';

        $publicRoutes = $this->stealthPublicRoutes($host);
        $pages = [];
        foreach ((array) ($config->pages ?? []) as $page) {
            if (! is_object($page)) {
                continue;
            }
            $route = $page->route ?? null;
            if (! is_string($route) || ! in_array($route, $publicRoutes, true)) {
                continue;
            }
            // Clone before blanking — the merged config tree is shared
            // with authenticated responses in the same request.
            $p = unserialize(serialize($page));
            $p->title = '';
            $pages[] = $p;
        }

        $out = new \stdClass;
        $out->site = $pubSite;
        $out->pages = $pages;
        $out->auth = $config->auth ?? new \stdClass;

        return $out;
    }

    /**
     * Site config with content merged in, on a deep copy so ContentMerger's
     * in-place mutations never leak into the cached definition tree.
     */
    private function mergedConfig(string $host): object
    {
        $config = $this->sites->objectForDomain($host);
        // Deep clone: merge() mutates sections in place.
        $config = unserialize(serialize($config));

        $config = $this->content !== null ? $this->content->merge($config) : $config;

        // Opt-in village: a site definition carrying "village": true
        // gets a default /village page unless it defines its own
        // route — plus the OPA Village tab on curated dashboards.
        // (Workstream J: the site-def flag is the sole opt-in; the
        // admin hosting toggle only controls the settlement
        // simulation inside an enabled node.)
        if (($config->village ?? null) === true) {
            if ($this->sites->pageObjectForRoute($config, '/village') === null) {
                $this->injectDefaultVillagePage($config);
            }
            $this->ensureVillageDashboardTab($config);
        }

        // The member space: every node gets the default set of
        // member views (Workstream P) unless the site definition
        // curates its own allowlist — same pattern as the village
        // injection above.
        $this->ensureDomicileBlock($config);

        $this->injectTurnIceServers($config);

        return $config;
    }

    /**
     * TURN relay for calls: when TENDRILMESH_TURN_URLS +
     * TENDRILMESH_TURN_AUTH_SECRET are set, append an iceServers entry with
     * ephemeral credentials minted per the TURN REST API (coturn
     * `use-auth-secret` + `static-auth-secret`). Username carries a
     * 24h expiry; credential is base64(HMAC-SHA1(username, secret)) —
     * the secret itself never leaves the node env.
     */
    private function injectTurnIceServers(object $config): void
    {
        $urls = $this->config->turnUrls;
        $secret = $this->config->turnAuthSecret;
        if ($urls === null || $urls === [] || $secret === null || $secret === '') {
            return;
        }

        $username = (time() + 86400).':tendrilmesh';
        $credential = base64_encode(hash_hmac('sha1', $username, $secret, true));

        $video = $config->video ?? null;
        if (! $video instanceof \stdClass) {
            $video = new \stdClass;
            $config->video = $video;
        }
        $servers = $video->iceServers ?? [];
        if (! is_array($servers)) {
            $servers = [];
        }
        // Drop stale ephemeral entries before appending the fresh one.
        $servers = array_values(array_filter($servers, static function ($s) {
            $u = is_object($s) ? ($s->username ?? '') : (is_array($s) ? ($s['username'] ?? '') : '');

            return ! is_string($u) || ! str_ends_with($u, ':tendrilmesh');
        }));

        $entry = new \stdClass;
        $entry->urls = $urls;
        $entry->username = $username;
        $entry->credential = $credential;
        $servers[] = $entry;
        $video->iceServers = $servers;
    }

    /**
     * Domicile block (the user's space): `home` redirects signed-in
     * visitors from / to /domicile; `views` is the ordered allowlist
     * of member views. Context-conditional views carry `requires`
     * specs (DependencyService shape — endpoints relative to the API
     * base), so a node without a surface never shows its view. A
     * site-defined `domicile` block (top level or under site) wins and
     * is the complete allowlist.
     */
    private function ensureDomicileBlock(object $config): void
    {
        $existing = $config->domicile
            ?? (is_object($config->site ?? null) ? ($config->site->domicile ?? null) : null);
        if (is_object($existing)) {
            return;
        }

        $config->domicile = json_decode((string) json_encode([
            'home' => true,
            'views' => [
                'overview',
                'account',
                'notifications',
                'sessions',
                ['id' => 'messages', 'requires' => [
                    'endpoint' => '/conversations',
                ]],
                ['id' => 'appointments', 'requires' => [
                    'endpoint' => '/booking/services',
                    'expect' => 'nonempty',
                ]],
                ['id' => 'orders', 'requires' => [
                    'endpoint' => '/store/catalog',
                    'path' => 'items',
                    'expect' => 'nonempty',
                ]],
                'site',
                ['id' => 'village', 'requires' => [
                    'endpoint' => '/village/info',
                    'path' => 'hosted',
                    'expect' => true,
                ]],
            ],
        ]));
    }

    /**
     * Append a generic /village page (explorable village scene + intro)
     * to a merged site config that opted in via "village": true.
     */
    private function injectDefaultVillagePage(object $config): void
    {
        $siteTitle = (string) ($config->site->title ?? 'The Village');
        $page = json_decode((string) json_encode([
            'slug' => 'village',
            'title' => 'The Village',
            'route' => '/village',
            'meta' => [
                'description' => 'Visit the village — a trust-based community on the TendrilMesh mesh.',
                'keywords' => 'village, community, trust',
            ],
            'sections' => [
                [
                    'id' => 'village-header',
                    'type' => 'header',
                    'config' => ['showLogin' => true, 'logoText' => $siteTitle],
                    'content' => [
                        'navigation' => [
                            ['text' => 'Home', 'link' => '/'],
                            ['text' => 'Village', 'link' => '/village'],
                        ],
                    ],
                ],
                [
                    'id' => 'village-scene',
                    'type' => 'villageScene',
                    'config' => [],
                    'content' => [
                        'title' => 'The Village',
                        'view' => 'firstPerson',
                        'theme' => 'fairy',
                    ],
                ],
                [
                    'id' => 'village-about',
                    'type' => 'body',
                    'content' => [
                        'html' => '<p>Villages on the TendrilMesh mesh are places neighbors gather — everyone arrives as a <strong>stranger</strong>, denizens vouch for newcomers, and your wandering avatar keeps a journal of who you meet.</p><p>Sign in to enter the village.</p>',
                    ],
                ],
                [
                    'id' => 'village-footer',
                    'type' => 'footer',
                    'config' => ['variant' => 'noir'],
                    'content' => [
                        'brand' => [
                            'name' => $siteTitle,
                            'tagline' => 'Built on TendrilMesh.',
                            'logo' => '',
                        ],
                        'bottom' => [
                            'copyright' => '© '.$siteTitle.'. Built on TendrilMesh.',
                            'links' => [['text' => 'Home', 'link' => '/']],
                        ],
                    ],
                ],
            ],
        ]));
        if (! $page instanceof \stdClass) {
            return;
        }
        if (! isset($config->pages) || ! is_array($config->pages)) {
            $config->pages = [];
        }
        $config->pages[] = $page;
    }

    /**
     * OPA nav is an allowlist: `dashboard.opa.views` decides which tabs
     * exist, so hosting a village didn't surface the Village tab on
     * sites with a curated view list. Append the built-in 'village'
     * entry when missing; sites without a views list already get the
     * full registry (which includes Village).
     */
    private function ensureVillageDashboardTab(object $config): void
    {
        // Dashboard config lives at site.dashboard on site defs (and may
        // also arrive merged at top level) — check both.
        $dashboard = $config->dashboard
            ?? (is_object($config->site ?? null) ? ($config->site->dashboard ?? null) : null);
        $opa = is_object($dashboard) ? ($dashboard->opa ?? null) : null;
        if (! is_object($opa)) {
            return;
        }
        $views = $opa->views ?? null;
        if (! is_array($views) || $views === []) {
            return;
        }
        foreach ($views as $view) {
            $id = is_string($view) ? $view : (is_object($view) ? ($view->id ?? null) : null);
            if ($id === 'village') {
                return;
            }
        }
        $views[] = 'village';
        $opa->views = $views;
    }

    private function authResponse(
        string $method,
        string $action,
        string $rawBody,
        ?string $authorization,
        ?string $host = null,
    ): Response {
        if ($this->authService === null || $this->auth === null
            || $this->contentStore === null) {
            return Response::json(['error' => 'Auth unavailable'], 404);
        }

        $input = json_decode($rawBody, true);
        $input = is_array($input) ? $input : [];

        // Site-def opt-out: "auth": {"allow_registration": false} closes
        // self-serve account creation (register + magic-link) — private
        // nodes where membership is curated. Default stays open.
        $accountCreating = in_array($action, ['register', 'magic-link'], true);
        if ($accountCreating && $host !== null) {
            try {
                $cfg = $this->mergedConfig($host);
                if (($cfg->auth->allow_registration ?? true) === false) {
                    return Response::json(
                        ['error' => 'Registration is closed on this node.'], 403);
                }
            } catch (\Throwable) {
                // Config unreadable — don't lock anyone out over it.
            }
        }

        $result = match (true) {
            $method === 'POST' && $action === 'register' => $this->authService->register($input),
            $method === 'POST' && $action === 'login' => $this->authService->login($input),
            $method === 'POST' && $action === 'magic-link' => $this->authService->magicLink($input, $host),
            $method === 'POST' && $action === 'magic-login' => $this->authService->magicLogin($input),
            $method === 'POST' && $action === 'refresh' => $this->authService->refresh(
                $this->bearerToken($authorization) ?? ''
            ),
            $method === 'POST' && $action === 'logout' => $this->logout($authorization),
            $method === 'GET' && $action === 'me' => $this->authService->me($authorization, $this->auth),
            $method === 'PUT' && $action === 'profile' => $this->updateProfile($input, $authorization),
            default => ['status' => 404, 'body' => ['error' => 'Not found']],
        };

        return Response::json($result['body'], $result['status']);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function logout(?string $authorization): array
    {
        $actor = $this->auth?->actor($authorization);
        $token = $this->bearerToken($authorization);
        if ($actor === null || $token === null) {
            return ['status' => 401, 'body' => ['error' => 'Unauthenticated']];
        }
        $this->contentStore?->revokeToken($token);

        return ['status' => 200, 'body' => ['message' => 'Logged out successfully']];
    }

    /** @param array<string, mixed> $input @return array{status: int, body: array<string, mixed>} */
    private function updateProfile(array $input, ?string $authorization): array
    {
        $actor = $this->auth?->actor($authorization);
        if ($actor === null) {
            return ['status' => 401, 'body' => ['error' => 'Unauthenticated']];
        }

        return $this->authService?->updateProfile($actor, $input)
            ?? ['status' => 404, 'body' => ['error' => 'Not found']];
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $files
     */
    private function dashboardResponse(
        string $method,
        string $resource,
        string $rest,
        string $rawBody,
        array $query,
        ?string $authorization,
        array $files,
        ?array $proxyActor = null,
    ): Response {
        if ($this->dashboard === null || $this->auth === null) {
            return Response::json(['error' => 'Not found'], 404);
        }

        $actor = $this->resolveActor($authorization, $proxyActor);
        if ($actor === null) {
            return Response::json(['error' => 'Unauthenticated'], 401);
        }

        $input = json_decode($rawBody, true);
        $input = is_array($input) ? $input : [];
        $d = $this->dashboard;

        $result = match (true) {
            $resource === 'profile' && $method === 'GET' && $rest === '' => $d->profile($actor),
            $resource === 'profile' && $method === 'POST' && $rest === '/avatar' => $d->avatarUpload($actor, $files['avatar'] ?? []),
            $resource === 'profile' && $method === 'POST' && $rest === '/avatar/set' => $d->avatarSet($actor, $input),
            $resource === 'profile' && $method === 'DELETE' && $rest === '/avatar' => $d->avatarDelete($actor),
            $resource === 'assets/user' && $method === 'GET' && $rest === '' => $d->userAssets($actor, isset($query['asset_type']) ? (string) $query['asset_type'] : null),
            $resource === 'assets/user' && $method === 'POST' && $rest === '' => $d->userAssetUpload(
                $actor,
                $files['file'] ?? $files['avatar'] ?? [],
                isset($query['asset_type']) ? (string) $query['asset_type'] : null
            ),
            $resource === 'assets/user' && $method === 'DELETE'
                && preg_match('#^/(\d+)$#', $rest, $am) === 1 => $d->deleteUserAsset($actor, (int) $am[1]),
            $resource === 'users' && $method === 'GET' && $rest === '' => $d->usersPage($actor, $query),
            $resource === 'users' && $method === 'POST' && $rest === '' => $d->createUser($actor, $input),
            $resource === 'users' && $method === 'GET' && $rest === '/profile-schema' => $d->profileSchema(),
            $resource === 'users' && $rest !== '' => $this->userAction($d, $actor, $method, $rest, $input),
            $resource === 'org' && $method === 'GET' && $rest === '/tiers' => $d->orgTiers($actor),
            $resource === 'org' && $method === 'PUT' && $rest === '/tiers' => $d->setOrgTiers($actor, $input),
            default => ['status' => 404, 'body' => ['error' => 'Not found']],
        };

        return Response::json($result['body'], $result['status']);
    }

    /** @param array<string, mixed> $actor @param array<string, mixed> $input @return array{status: int, body: mixed} */
    private function userAction(
        DashboardApi $d,
        array $actor,
        string $method,
        string $rest,
        array $input,
    ): array {
        if (preg_match('#^/(\d+)(?:/(role|tier|permissions|badges|password))?$#', $rest, $m) !== 1) {
            return ['status' => 404, 'body' => ['error' => 'Not found']];
        }
        $id = (int) $m[1];
        $sub = $m[2] ?? '';

        return match (true) {
            $method === 'GET' && $sub === 'permissions' => $d->userPermissions($actor, $id),
            $method === 'PUT' && $sub === 'role' => $d->setUserRole($actor, $id, $input),
            $method === 'PUT' && $sub === 'tier' => $d->setUserTier($actor, $id, $input),
            $method === 'PUT' && $sub === 'permissions' => $d->setUserPermissions($actor, $id, $input),
            $method === 'PUT' && $sub === 'password' => $d->setUserPassword($actor, $id, $input),
            $method === 'GET' && $sub === 'badges' => $d->userBadges($actor, $id),
            $method === 'PUT' && $sub === 'badges' => $d->userBadges($actor, $id, $input),
            $method === 'DELETE' && $sub === 'badges' => $d->revokeUserBadge($actor, $id, $input),
            $method === 'PUT' && $sub === '' => $d->updateUser($actor, $id, $input),
            $method === 'DELETE' && $sub === '' => $d->deleteUser($actor, $id),
            default => ['status' => 405, 'body' => ['error' => 'Method not allowed']],
        };
    }

    private function bearerToken(?string $authorization): ?string
    {
        return $authorization !== null
            && preg_match('/^Bearer\s+(\S+)\s*$/i', $authorization, $m) === 1
            ? $m[1]
            : null;
    }

    /**
     * Project privacy propagation: content items tagged `project_slug`
     * are hidden publicly when their project is private
     * (`is_public: false`) or when the item itself opts out
     * (`is_public: false`). Admin `?all=1` reads bypass this.
     *
     * @param  array<int, \stdClass>  $items
     * @return array<int, \stdClass>
     */
    private function filterProjectPrivate(array $items): array
    {
        return array_values(array_filter($items, fn ($item) => $this->itemPubliclyVisible($item)));
    }

    /** @var array<string, bool> project privacy lookup cache */
    private array $projectPrivacyCache = [];

    /**
     * Reduce a content item to the whitelisted fields for anonymous
     * stealth reads. Handles both array and stdClass item shapes.
     *
     * @param  list<string>  $fields
     */
    private function stealthStripItem(mixed $item, array $fields): mixed
    {
        if (is_array($item)) {
            return array_intersect_key($item, array_flip($fields));
        }
        if (is_object($item)) {
            $out = new \stdClass;
            foreach ($fields as $f) {
                if (isset($item->$f)) {
                    $out->$f = $item->$f;
                }
            }

            return $out;
        }

        return $item;
    }

    private function itemPubliclyVisible(\stdClass $item): bool
    {
        $projectSlug = (string) ($item->project_slug ?? '');
        if ($projectSlug === '') {
            return true;
        }
        if (array_key_exists('is_public', get_object_vars($item))
            && ! filter_var($item->is_public, FILTER_VALIDATE_BOOLEAN)) {
            return false;
        }

        return $this->projectIsPublic($projectSlug);
    }

    private function projectIsPublic(string $slug): bool
    {
        if (! array_key_exists($slug, $this->projectPrivacyCache)) {
            $project = $this->contentStore?->find('projects', $slug);
            $this->projectPrivacyCache[$slug] = $project === null
                ? true // orphaned link — don't hide content for a missing project
                : filter_var($project->is_public ?? true, FILTER_VALIDATE_BOOLEAN);
        }

        return $this->projectPrivacyCache[$slug];
    }

    private function contentResponse(
        string $method,
        string $collection,
        ?string $slug,
        string $rawBody,
        array $query,
        ?string $authorization,
        string $host = 'localhost',
        bool $stealthAnon = false,
    ): Response {
        if ($this->contentStore === null) {
            return Response::json(['error' => 'Content store unavailable'], 404);
        }

        // Stealth sites: anonymous reads are limited to collections
        // declared in `privacy.public_collections`, and each item is
        // stripped to the whitelisted fields (e.g. a countdown only
        // needs `date` — titles, slugs, and timestamps stay private).
        $stealthFields = null;
        if ($stealthAnon) {
            $stealthFields = $this->stealthPublicCollections($host)[$collection] ?? null;
            if ($stealthFields === null || $stealthFields === []) {
                return Response::json(['error' => 'Authentication required'], 401);
            }
        }

        $store = $this->contentStore;

        if ($method === 'GET') {
            if ($slug !== null) {
                $item = $store->find($collection, $slug);
                if ($item === null || ! $this->itemPubliclyVisible($item)) {
                    return Response::json(['error' => 'Not found'], 404);
                }

                return Response::json(
                    $stealthFields !== null ? $this->stealthStripItem($item, $stealthFields) : $item
                );
            }

            // ?all=1 returns every status (drafts included) — admin only,
            // used by dashboard content widgets. Everyone else gets the
            // published list as before.
            $all = ($query['all'] ?? '') === '1' || ($query['all'] ?? '') === 'true';
            if ($all) {
                $actor = $this->auth?->actor($authorization);
                $role = $actor['role'] ?? '';
                if ($role === 'admin' || $role === 'superAdmin') {
                    return Response::json(['items' => $store->all($collection)]);
                }
            }

            $items = $store->published($collection);
            $items = $this->filterProjectPrivate($items);
            if ($stealthFields !== null) {
                $items = array_map(
                    fn ($item) => $this->stealthStripItem($item, $stealthFields),
                    $items
                );
            }

            return Response::json(['items' => $items]);
        }

        // Writes require auth
        $actor = $this->auth?->actor($authorization);
        if ($actor === null) {
            return Response::json(['error' => 'Unauthorized'], 401);
        }

        if ($method === 'POST' && $slug === null) {
            $payload = json_decode($rawBody, true);
            if (! is_array($payload)) {
                return Response::json(['error' => 'Invalid JSON body'], 400);
            }

            // Batch: {"items": [...]} or single item object
            $items = isset($payload['items']) && is_array($payload['items'])
                ? $payload['items']
                : [$payload];

            $slugs = [];
            foreach ($items as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $slugs[] = $store->upsert($collection, $item);
            }

            return Response::json(['ok' => true, 'collection' => $collection, 'slugs' => $slugs], 201);
        }

        if ($method === 'PUT' && $slug !== null) {
            $item = json_decode($rawBody, true);
            if (! is_array($item)) {
                return Response::json(['error' => 'Invalid JSON body'], 400);
            }
            $store->upsert($collection, $item, $slug);

            return Response::json($store->find($collection, $slug) ?? ['slug' => $slug], 200);
        }

        if ($method === 'DELETE' && $slug !== null) {
            $deleted = $store->delete($collection, $slug);

            return $deleted
                ? Response::json(['ok' => true])
                : Response::json(['error' => 'Not found'], 404);
        }

        return Response::json(['error' => 'Method not allowed'], 405);
    }

    /**
     * Broadcast every successful mutating /api/ request as `content.updated`
     * on `content-updates.<domain>` so subscribed clients can refresh
     * immediately. Excludes auth (login/logout noise), p2p gossip traffic,
     * and analytics ingest (high-volume, not user-visible state).
     *
     * Payload carries `path` + `method` always, and `collection` for
     * /api/content/{collection} routes — clients match widgets/views
     * against either.
     */
    private function broadcastMutation(string $method, string $path, string $host, int $status): void
    {
        if ($this->realtime === null
            || $status >= 400
            || ! in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)
            || ! str_starts_with($path, '/api/')
            || str_starts_with($path, '/api/auth/')
            || str_starts_with($path, '/api/p2p/')
            || str_starts_with($path, '/api/analytics/')
            // Village avatar telemetry — presence/explored/gaps/prefs posts
            // fire every few seconds per visitor; they are avatar state,
            // not content, and already have the village-updated channel.
            || str_starts_with($path, '/api/village/presence')
            || str_starts_with($path, '/api/village/explored')
            || str_starts_with($path, '/api/village/gaps')
            || str_starts_with($path, '/api/village/prefs')) {
            return;
        }

        $data = ['method' => $method, 'path' => $path, 'ts' => time()];
        if (preg_match('#^/api/content/([^/?]+)#', $path, $m) === 1) {
            $data['collection'] = $m[1];
        }

        $domain = $this->channelDomain($host);
        $this->realtime->broadcast('content.updated', ["content-updates.{$domain}"], $data);
    }

    private function shouldBroadcastTelemetry(string $method, string $path, int $status): bool
    {
        if ($status >= 400) {
            return false;
        }
        if ($method === 'GET'
            && ! str_starts_with($path, '/api/')
            && ! str_starts_with($path, '/wasm/')
            && preg_match('/\.[a-z0-9]{2,8}$/i', $path) !== 1) {
            return true;
        }

        return in_array($path, [
            '/api/analytics/event',
            '/api/p2p/gossip',
            '/api/p2p/mailbox',
        ], true);
    }

    private function broadcastTelemetry(string $host): void
    {
        if ($this->realtime === null || $this->contentStore === null) {
            return;
        }
        $this->realtime->broadcast(
            'telemetry.updated',
            ["site-updates.{$this->channelDomain($host)}"],
            $this->contentStore->statsSummary($this->config->meshEnabled)
        );
    }

    /**
     * Broadcast a site-config/page mutation (admin writes, section
     * content) as `config-updated` — the event the dashboard's
     * site configurator listens for.
     */
    private function broadcastConfigUpdated(string $host): void
    {
        $domain = $this->channelDomain($host);
        $this->realtime?->broadcast('config-updated', ["site-updates.{$domain}"], [
            'domain' => $domain,
            'ts' => time(),
        ]);
    }

    /**
     * Channel domain must match what clients subscribe to — the request
     * host (port stripped), same value SiteShell puts in the domain meta.
     * Using the site-definition domain would break single-site nodes
     * running under TENDRILMESH_SITE_DOMAIN on a different host.
     */
    /**
     * Match a request path against redirect rules. Returns [target, status]
     * or null. Rules: {"from","to","status"?}; `from` supports {param}
     * placeholders matching one path segment, substituted into `to`.
     * First match wins — put specific rules before generic patterns.
     *
     * @param  array<int, array<string, mixed>>  $rules
     * @return array{0: string, 1: int}|null
     */
    private function matchRedirect(string $path, array $rules): ?array
    {
        $pathSegments = explode('/', trim($path, '/'));

        foreach ($rules as $rule) {
            $from = $rule['from'] ?? null;
            $to = $rule['to'] ?? null;
            if (! is_string($from) || $from === '' || ! is_string($to) || $to === '') {
                continue;
            }
            $status = (int) ($rule['status'] ?? 301);
            if (! in_array($status, [301, 302, 307, 308], true)) {
                $status = 301;
            }

            if ($from === $path) {
                return [$to, $status];
            }
            if (! str_contains($from, '{')) {
                continue;
            }

            $fromSegments = explode('/', trim($from, '/'));
            if (count($fromSegments) !== count($pathSegments)) {
                continue;
            }

            $captures = [];
            $matched = true;
            foreach ($fromSegments as $i => $segment) {
                if (preg_match('/^\{([A-Za-z_][A-Za-z0-9_]*)\}$/', $segment, $m) === 1) {
                    $captures[$m[1]] = $pathSegments[$i];

                    continue;
                }
                if ($segment !== $pathSegments[$i]) {
                    $matched = false;
                    break;
                }
            }
            if (! $matched) {
                continue;
            }

            $target = $to;
            foreach ($captures as $name => $value) {
                $target = str_replace('{'.$name.'}', rawurlencode($value), $target);
            }
            // A placeholder the `to` side doesn't consume means the rule
            // was written for a different shape — skip rather than emit
            // a literal "{" into a Location header.
            if (str_contains($target, '{')) {
                continue;
            }

            return [$target, $status];
        }

        return null;
    }

    private function channelDomain(string $host): string
    {
        $host = strtolower($host);
        if (str_contains($host, ':')) {
            $host = explode(':', $host, 2)[0];
        }

        return $host;
    }

    private function pathFromReferer(?string $referer): ?string
    {
        if ($referer === null || $referer === '') {
            return null;
        }

        $path = parse_url($referer, PHP_URL_PATH);

        return is_string($path) && $path !== '' ? $path : null;
    }

    private function schemeHost(string $host): string
    {
        $scheme = 'http';
        if (($_SERVER['HTTPS'] ?? '') === 'on'
            || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') {
            $scheme = 'https';
        }

        // Preserve the port from the Host header for dev servers
        $port = '';
        if (preg_match('/:(\d+)$/', $host, $m) && ! in_array($m[1], ['80', '443'], true)) {
            $port = ':'.$m[1];
        }

        $bare = preg_replace('/:\d+$/', '', $host);

        return "{$scheme}://{$bare}{$port}";
    }

    /**
     * Resolve the request actor, falling back to a Control-plane proxy
     * identity when it carries an admin role. The proxy signature is
     * only minted by TendrilMesh-Control for authenticated dashboard users,
     * so an admin/superAdmin claim here is trusted for node admin APIs
     * (users, analytics, site admin) exactly like a local admin token.
     *
     * @return array<string, mixed>|null
     */
    /**
     * Dispatch to an API using the standard {status, body} contract.
     * Returns null when no prefix matches so the next dispatcher runs.
     *
     * @param  list<string>  $prefixes
     */
    private function dispatchSimple(
        ?object $api,
        array $prefixes,
        string $method,
        string $path,
        array $query,
        string $rawBody,
        ?string $authorization,
        ?array $proxyActor,
    ): ?Response {
        if ($api === null) {
            return null;
        }
        foreach ($prefixes as $prefix) {
            if (! str_starts_with($path, $prefix)) {
                continue;
            }
            $input = json_decode($rawBody, true);
            $result = $api->handle(
                $method, $path, $query, is_array($input) ? $input : [],
                $this->resolveActor($authorization, $proxyActor)
            );

            return Response::json($result['body'], $result['status']);
        }

        return null;
    }

    private function resolveActor(?string $authorization, ?array $proxyActor): ?array
    {
        $actor = $this->auth?->actor($authorization);
        if ($actor !== null) {
            return $actor;
        }
        if ($proxyActor !== null
            && in_array($proxyActor['role'] ?? '', ['admin', 'superAdmin'], true)) {
            return [
                'user_id' => $proxyActor['uid'] ?? null,
                'email' => $proxyActor['email'] ?? null,
                'name' => $proxyActor['name'] ?? null,
                'role' => $proxyActor['role'],
            ];
        }

        return null;
    }
}
