<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Tests\Support;

use GuzzleHttp\Client;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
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
use TendrilMesh\Node\Gossip\GossipStore;
use TendrilMesh\Node\Http\Kernel;
use TendrilMesh\Node\Identity\NodeIdentity;
use TendrilMesh\Node\Identity\PeerIdentityRegistry;
use TendrilMesh\Node\Replication\ReplicationStore;
use TendrilMesh\Node\Resource\ResourceStore;
use TendrilMesh\Node\Security\FieldEncryptor;
use TendrilMesh\Node\Site\SiteConfigStore;
use TendrilMesh\Node\Stripe\StripeClient;
use TendrilMesh\Node\Workload\Handlers\PingHandler;
use TendrilMesh\Node\Workload\Handlers\WasmWorkloadHandler;
use TendrilMesh\Node\Workload\WorkloadRegistry;
use TendrilMesh\Node\Workload\WorkloadStore;

/**
 * Canonical test-kernel factory — mirrors Bootstrap wiring so every
 * Node test exercises the full API surface (no per-file drift).
 */
final class KernelFactory
{
    /**
     * @param  \Closure(): StripeClient|null  $stripeClientFactory
     *                                                              test hook for StripeApi's HTTP layer (MockHandler queues)
     * @return array{0: Kernel, 1: ContentStore, 2: SiteConfigStore, 3: NodeConfig, 4: NodeIdentity, 5: GossipClient, 6: ResourceStore}
     */
    public static function make(string $tag, ?\Closure $stripeClientFactory = null, array $turn = [], array $siteFlags = [], ?bool $meshEnabled = null, ?GossipClient $gossip = null, array $configOverrides = []): array
    {
        $pid = getmypid();
        $dbPath = sys_get_temp_dir()."/tendrilmesh-node-{$tag}-test-{$pid}.sqlite";
        $storage = sys_get_temp_dir()."/tendrilmesh-node-{$tag}-site-{$pid}";
        @unlink($dbPath);
        @mkdir($storage.'/site-definitions', 0777, true);
        file_put_contents($storage.'/site-definitions/'.$tag.'.test.json', json_encode([
            'site' => ['title' => ucfirst($tag).' Site'],
            'pages' => [['id' => 'home', 'title' => 'Home']],
            'sections' => [['id' => 'hero', 'type' => 'hero']],
        ] + $siteFlags));

        $config = new NodeConfig(
            controlUrl: 'http://control.test',
            publicKey: $configOverrides['publicKey'] ?? 'test-pubkey',
            displayName: $tag.'-node',
            signingKey: 'shared-signing-key',
            address: 'http://'.$tag.'.test:3000',
            port: 3000,
            region: 'us-east',
            storagePath: $storage,
            meshEnabled: $meshEnabled ?? true,
            turnUrls: $turn['urls'] ?? null,
            turnAuthSecret: $turn['secret'] ?? null,
            meshSeeds: $configOverrides['meshSeeds'] ?? [],
            replicationPolicies: $configOverrides['replicationPolicies'] ?? [],
            meshCapabilities: $configOverrides['meshCapabilities'] ?? [],
            workloadLimits: $configOverrides['workloadLimits'] ?? [],
            workloadApproval: $configOverrides['workloadApproval'] ?? [],
            workloadSandbox: $configOverrides['workloadSandbox'] ?? [],
            resourceCache: $configOverrides['resourceCache'] ?? [],
            governanceAuthorities: $configOverrides['governanceAuthorities'] ?? [],
            workloadGrants: $configOverrides['workloadGrants'] ?? [],
            trustedAttesters: $configOverrides['trustedAttesters'] ?? [],
            issuerAttestation: $configOverrides['issuerAttestation'] ?? null,
            devicePeers: $configOverrides['devicePeers'] ?? false,
        );
        $store = new ContentStore($dbPath);
        $logger = new Logger('test', [new NullHandler]);
        $sites = new SiteConfigStore($config);
        $assets = new AssetServer($config);
        // W.1 parity with Bootstrap: every test kernel gets a real
        // provisioned peer identity (persisted under the test storage).
        $identity = NodeIdentity::loadOrCreate(
            $storage,
            $config->publicKey !== '' ? $config->publicKey : $config->displayName,
            $config->address
        );
        $identityRegistry = new PeerIdentityRegistry($identity);
        $encryptor = new FieldEncryptor('test-vault-key-0123456789abcdef0123456789abcdef');
        $webhooks = new WebhooksApi($store);
        $domicile = new DomicileApi(
            $store, $sites,
            new DashboardApi($store, $config),
            new MessagingApi($store),
            new BookingApi($store, $sites),
            new StorefrontApi($store, null, $webhooks),
            new SocialApi($store, null, $config, null, $sites),
            new VillageApi($store, $config, null, null),
        );

        $gossipClient = $gossip ?? new GossipClient(
            $config, new Client, $logger,
            new GossipStore($storage.'/gossip.sqlite'), $identityRegistry,
            // W.2.0 parity with Bootstrap: relay candidates = fresh peers.
            function (string $excludePeerId) use ($store, $config): array {
                $urls = [];
                foreach ($store->peers() as $peer) {
                    if (($peer['peer_id'] ?? null) === $excludePeerId
                        || (int) ($peer['stale'] ?? 0) !== 0) {
                        continue;
                    }
                    $address = $peer['address'] ?? null;
                    if (is_string($address) && $address !== '' && $address !== $config->address) {
                        $urls[] = rtrim($address, '/');
                    }
                }

                return $urls;
            }
        );
        // W.4 parity with Bootstrap: replicated-state store per kernel.
        $replication = new ReplicationStore(
            $storage.'/replication.sqlite', $config->replicationPolicies, $identity->peerId()
        );
        // W.5 parity: workload offer store per kernel.
        $workloads = new WorkloadStore($storage.'/workloads.sqlite', $config->workloadLimits);
        // W.5.1 parity: capability handler registry (mesh.ping built-in).
        $workloadRegistry = new WorkloadRegistry;
        $workloadRegistry->register('mesh.ping', new PingHandler(
            $identityRegistry->get()->peerId(),
            $identityRegistry->get()->nodeId,
        ));
        // W.5.8 parity: WASM-sandboxed capabilities from config.
        $sandbox = $config->workloadSandbox;
        foreach (($sandbox['modules'] ?? []) as $capability => $modulePath) {
            $workloadRegistry->register($capability, new WasmWorkloadHandler(
                $sandbox['runtime'] ?? [],
                (string) $modulePath,
                (int) ($sandbox['timeout_seconds'] ?? 5),
                (int) ($sandbox['max_output_bytes'] ?? 65536),
            ));
        }

        // W.6 parity: mesh resource store per kernel.
        $resources = new ResourceStore($storage.'/resources.sqlite', $storage.'/blobs', $config->resourceCache);

        $kernel = new Kernel(
            $config,
            $assets,
            $gossipClient,
            $logger,
            $sites,
            new ContentMerger($store),
            $store,
            new ApiAuth($store),
            new AuthService($store),
            new DashboardApi($store, $config),
            new ObservabilityApi($store, $config),
            new SiteAdminApi($sites, $store),
            new ReputationApi($store, $config),
            new DigitalCommonsApi($store, $config, $sites),
            new CommunityApi($store),
            new SeriesApi($store),
            new EventsApi($store),
            new MusicApi($store),
            new MessagingApi($store),
            new CommerceApi($store, new StudioApi($store)),
            new TimelineApi($store),
            null, // realtime
            new DiagnosticsApi($store, $config, $assets, $sites),
            null, // control
            new VillageApi($store, $config, null, null),
            new BookingApi($store, $sites),
            new SocialApi($store, null, $config, null, $sites),
            null, // templates
            new WorkflowsApi($store, null, $webhooks),
            new SchedulingApi($store),
            new ClaimsApi($store),
            new StorefrontApi($store, null, $webhooks),
            new GovernanceApi($store),
            new VaultApi($store, $encryptor),
            new MediaApi($store),
            new TenancyApi($store, $sites),
            new CredentialsApi($store),
            new GeoApi($store),
            new SearchApi($store),
            new CapabilitiesApi($store),
            new LedgerApi($store),
            $webhooks,
            new ManifestsApi($store),
            new QuotesApi($store),
            new TelemetryApi($store, $webhooks),
            new ProjectsApi($store),
            new LibraryApi($store, $storage),
            new QrApi($store),
            new PencraftApi($store),
            new StudioApi($store),
            new VideoApi($store),
            new StripeApi($store, $encryptor, $stripeClientFactory),
            $domicile,
            new OrgsApi($store),
            $identityRegistry,
            $replication,
            $workloads,
            $workloadRegistry,
            $resources,
        );

        return [$kernel, $store, $sites, $config, $identity, $gossipClient, $resources];
    }
}
