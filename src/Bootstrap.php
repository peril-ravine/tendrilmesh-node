<?php

declare(strict_types=1);

namespace TendrilMesh\Node;

use GuzzleHttp\Client;
use Monolog\Handler\StreamHandler;
use Monolog\Logger;
use Psr\Log\LoggerInterface;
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
use TendrilMesh\Node\Gossip\GossipStore;
use TendrilMesh\Node\Http\Kernel;
use TendrilMesh\Node\Identity\NodeIdentity;
use TendrilMesh\Node\Identity\PeerIdentityRegistry;
use TendrilMesh\Node\Mail\Mailer;
use TendrilMesh\Node\Realtime\ReverbBroadcaster;
use TendrilMesh\Node\Replication\ReplicationStore;
use TendrilMesh\Node\Reporting\ControlClient;
use TendrilMesh\Node\Resource\ResourceStore;
use TendrilMesh\Node\Security\FieldEncryptor;
use TendrilMesh\Node\Site\SiteConfigStore;
use TendrilMesh\Node\Workload\Handlers\PingHandler;
use TendrilMesh\Node\Workload\Handlers\WasmWorkloadHandler;
use TendrilMesh\Node\Workload\WorkloadRegistry;
use TendrilMesh\Node\Workload\WorkloadStore;

/**
 * Wires the node's collaborators together. Deliberately tiny — no container,
 * just explicit construction, matching the lightweight node goal.
 */
final class Bootstrap
{
    public NodeConfig $config;

    public LoggerInterface $logger;

    public AssetServer $assets;

    public GossipClient $gossip;

    public GossipStore $gossipStore;

    public NodeIdentity $identity;

    /** Shared swappable identity reference — rotates via /api/p2p/identity/rotate. */
    public PeerIdentityRegistry $identityRegistry;

    /** W.4 replicated state store (replication.sqlite). */
    public ReplicationStore $replication;

    /** W.5 workload offer lifecycle store (workloads.sqlite). */
    public WorkloadStore $workloads;

    /** W.5.1 capability → execution handler registry. */
    public WorkloadRegistry $workloadRegistry;

    /** W.6 mesh resource registry (resources.sqlite + blob store). */
    public ResourceStore $resources;

    public ControlClient $control;

    public SiteConfigStore $sites;

    public ContentStore $content;

    public ApiAuth $auth;

    public AuthService $authService;

    public DashboardApi $dashboard;

    public ObservabilityApi $observability;

    public DiagnosticsApi $diagnostics;

    public SiteAdminApi $siteAdmin;

    public ReputationApi $reputation;

    public DigitalCommonsApi $digitalCommons;

    public CommunityApi $community;

    public SeriesApi $series;

    public ProjectsApi $projects;

    public EventsApi $events;

    public MusicApi $music;

    public TimelineApi $timeline;

    public MessagingApi $messaging;

    public CommerceApi $commerce;

    public BookingApi $booking;

    public Mailer $mailer;

    public VillageApi $village;

    public SocialApi $social;

    public TemplatesApi $templates;

    public WorkflowsApi $workflows;

    public SchedulingApi $scheduling;

    public ClaimsApi $claims;

    public StorefrontApi $storefront;

    public GovernanceApi $governance;

    public OrgsApi $orgs;

    public VaultApi $vault;

    public MediaApi $media;

    public LibraryApi $library;

    public QrApi $qr;

    public PencraftApi $pencraft;

    public StudioApi $studio;

    public DomicileApi $domicile;

    public VideoApi $video;

    public StripeApi $stripe;

    public TenancyApi $tenancy;

    public CredentialsApi $credentials;

    public GeoApi $geo;

    public CapabilitiesApi $capabilities;

    public LedgerApi $ledger;

    public WebhooksApi $webhooks;

    public ManifestsApi $manifests;

    public QuotesApi $quotes;

    public TelemetryApi $telemetry;

    public SearchApi $search;

    public Kernel $kernel;

    public function __construct()
    {
        $this->config = NodeConfig::fromEnv();

        $this->logger = new Logger('tendrilmesh-node');
        $this->logger->pushHandler(new StreamHandler('php://stderr'));

        $http = new Client;

        $this->assets = new AssetServer($this->config);
        // W.2: durable gossip queues/dedup — gossip.sqlite is a sibling of
        // content.sqlite so queue state survives restarts independently.
        $this->gossipStore = new GossipStore(
            rtrim($this->config->storagePath, '/').'/gossip.sqlite'
        );
        // W.1: per-peer mesh identity — ed25519 signing + X25519 box keys,
        // provisioned once under storage/identity/ (0600). peer_id is the
        // signing key id; distinct from the control-plane publicKey.
        $this->identity = NodeIdentity::loadOrCreate(
            $this->config->storagePath,
            $this->config->publicKey !== '' ? $this->config->publicKey : $this->config->displayName,
            $this->config->address
        );
        $this->identityRegistry = new PeerIdentityRegistry($this->identity);
        // W.4: replicated state — own sqlite, merge policies default to
        // deterministic LWW with conflicts always surfaced for review.
        $this->replication = new ReplicationStore(
            rtrim($this->config->storagePath, '/').'/replication.sqlite',
            $this->config->replicationPolicies,
            $this->identity->peerId()
        );
        // W.5: inbound workload offers — durable lifecycle store.
        $this->workloads = new WorkloadStore(
            rtrim($this->config->storagePath, '/').'/workloads.sqlite',
            $this->config->workloadLimits
        );
        // W.5.1: capability → handler registry. mesh.ping is the
        // built-in proof handler; real capabilities register here.
        $this->workloadRegistry = new WorkloadRegistry;
        $this->workloadRegistry->register('mesh.ping', new PingHandler(
            $this->identityRegistry->get()->peerId(),
            $this->identityRegistry->get()->nodeId,
        ));
        // W.5.8: WASM-sandboxed capabilities — each configured module
        // runs in a subprocess via the operator's runtime template.
        $sandbox = $this->config->workloadSandbox;
        foreach (($sandbox['modules'] ?? []) as $capability => $modulePath) {
            $runtime = $sandbox['runtime'] ?? [];
            if ($runtime === []) {
                throw new \RuntimeException(
                    "workload_sandbox module '{$capability}' configured without a runtime command"
                );
            }
            $this->workloadRegistry->register($capability, new WasmWorkloadHandler(
                $runtime,
                (string) $modulePath,
                (int) ($sandbox['timeout_seconds'] ?? 5),
                (int) ($sandbox['max_output_bytes'] ?? 65536),
            ));
        }
        // W.6: mesh resource registry — manifests + content-addressed
        // chunk blobs (dedup is free: identical chunks share a hash).
        $this->resources = new ResourceStore(
            rtrim($this->config->storagePath, '/').'/resources.sqlite',
            rtrim($this->config->storagePath, '/').'/blobs',
            $this->config->resourceCache
        );
        // W.2.0 multi-hop mail: relay candidates are this node's fresh
        // known peers (resolved lazily — $this->content is assigned
        // below, before any message can arrive).
        $this->gossip = new GossipClient(
            $this->config, $http, $this->logger, $this->gossipStore, $this->identityRegistry,
            function (string $excludePeerId): array {
                $urls = [];
                foreach ($this->content->peers() as $peer) {
                    if (($peer['peer_id'] ?? null) === $excludePeerId
                        || (int) ($peer['stale'] ?? 0) !== 0) {
                        continue;
                    }
                    $address = $peer['address'] ?? null;
                    if (is_string($address) && $address !== '' && $address !== $this->config->address) {
                        $urls[] = rtrim($address, '/');
                    }
                }

                return $urls;
            }
        );
        $this->control = new ControlClient($this->config, $http, $this->logger, $this->identityRegistry);
        $this->sites = new SiteConfigStore($this->config);
        $encryptor = FieldEncryptor::fromEnv();
        $this->content = new ContentStore(
            $this->config->contentDbPath
                ?? rtrim($this->config->storagePath, '/').'/content.sqlite',
            $encryptor,
            // TENDRILMESH_* canonical; TRELLIS_* legacy alias (X.11 rebrand).
            (int) (((($v = getenv('TENDRILMESH_RECORD_RETENTION_YEARS')) !== false) ? $v
                : (getenv('TRELLIS_RECORD_RETENTION_YEARS') ?: '10')) ?: 10)
        );
        $this->control->setStore($this->content);
        $this->auth = new ApiAuth($this->content, $this->config->adminToken);
        $this->authService = new AuthService($this->content);
        $this->dashboard = new DashboardApi($this->content, $this->config);
        $this->observability = new ObservabilityApi($this->content, $this->config);
        $this->diagnostics = new DiagnosticsApi($this->content, $this->config, $this->assets, $this->sites);
        $this->siteAdmin = new SiteAdminApi($this->sites, $this->content);
        $this->reputation = new ReputationApi($this->content, $this->config);
        $this->digitalCommons = new DigitalCommonsApi($this->content, $this->config, $this->sites);
        $this->community = new CommunityApi($this->content);
        $this->series = new SeriesApi($this->content);
        $this->projects = new ProjectsApi($this->content);
        $this->events = new EventsApi($this->content);
        $this->music = new MusicApi($this->content);
        $this->timeline = new TimelineApi($this->content);
        $realtime = ReverbBroadcaster::fromEnv($http, $this->logger);
        $this->messaging = new MessagingApi($this->content, $realtime, $this->config);
        $this->studio = new StudioApi($this->content);
        $this->commerce = new CommerceApi($this->content, $this->studio);
        $this->mailer = Mailer::fromEnv($this->config->storagePath);
        $this->booking = new BookingApi($this->content, $this->sites, $this->config->signingKey, $this->mailer);
        $this->village = new VillageApi($this->content, $this->config, $realtime, $this->control, $this->sites);
        $this->social = new SocialApi($this->content, $realtime, $this->config, $this->control, $this->sites);
        $this->templates = new TemplatesApi($this->content, $this->config, $this->sites, $this->control);
        $this->webhooks = new WebhooksApi($this->content);
        $this->workflows = new WorkflowsApi($this->content, $realtime, $this->webhooks, $this->config);
        $this->scheduling = new SchedulingApi($this->content, $realtime, $this->config);
        $this->claims = new ClaimsApi($this->content, $realtime, $this->config);
        $this->manifests = new ManifestsApi($this->content);
        $this->quotes = new QuotesApi($this->content);
        $this->telemetry = new TelemetryApi($this->content, $this->webhooks);
        $this->storefront = new StorefrontApi($this->content, $realtime, $this->webhooks, $this->config);
        $this->governance = new GovernanceApi($this->content, $realtime, $this->config);
        $this->orgs = new OrgsApi($this->content, $realtime, $this->config);
        $this->vault = new VaultApi($this->content, $encryptor);
        $this->media = new MediaApi($this->content);
        $this->library = new LibraryApi($this->content, $this->config->storagePath);
        $this->qr = new QrApi($this->content);
        $this->pencraft = new PencraftApi($this->content);
        $this->domicile = new DomicileApi(
            $this->content, $this->sites,
            $this->dashboard, $this->messaging, $this->booking,
            $this->storefront, $this->social, $this->village,
        );
        $this->video = new VideoApi($this->content, $realtime, $this->config);
        $this->stripe = new StripeApi($this->content, $encryptor);
        $this->tenancy = new TenancyApi($this->content, $this->sites);
        $this->credentials = new CredentialsApi($this->content);
        $this->geo = new GeoApi($this->content);
        $this->capabilities = new CapabilitiesApi($this->content);
        $this->ledger = new LedgerApi($this->content);
        $this->search = new SearchApi($this->content);
        $this->kernel = new Kernel(
            $this->config,
            $this->assets,
            $this->gossip,
            $this->logger,
            $this->sites,
            new ContentMerger($this->content),
            $this->content,
            $this->auth,
            $this->authService,
            $this->dashboard,
            $this->observability,
            $this->siteAdmin,
            $this->reputation,
            $this->digitalCommons,
            $this->community,
            $this->series,
            $this->events,
            $this->music,
            $this->messaging,
            $this->commerce,
            $this->timeline,
            $realtime,
            $this->diagnostics,
            $this->control,
            $this->village,
            $this->booking,
            $this->social,
            $this->templates,
            $this->workflows,
            $this->scheduling,
            $this->claims,
            $this->storefront,
            $this->governance,
            $this->vault,
            $this->media,
            $this->tenancy,
            $this->credentials,
            $this->geo,
            $this->search,
            $this->capabilities,
            $this->ledger,
            $this->webhooks,
            $this->manifests,
            $this->quotes,
            $this->telemetry,
            $this->projects,
            $this->library,
            $this->qr,
            $this->pencraft,
            $this->studio,
            $this->video,
            $this->stripe,
            $this->domicile,
            $this->orgs,
            $this->identityRegistry,
            $this->replication,
            $this->workloads,
            $this->workloadRegistry,
            $this->resources,
        );
    }
}
