<?php

declare(strict_types=1);

namespace Trellis\Node;

use GuzzleHttp\Client;
use Monolog\Handler\StreamHandler;
use Monolog\Logger;
use Psr\Log\LoggerInterface;
use Trellis\Node\Api\BookingApi;
use Trellis\Node\Api\CapabilitiesApi;
use Trellis\Node\Api\ClaimsApi;
use Trellis\Node\Api\CommerceApi;
use Trellis\Node\Api\CommunityApi;
use Trellis\Node\Api\CredentialsApi;
use Trellis\Node\Api\DashboardApi;
use Trellis\Node\Api\DiagnosticsApi;
use Trellis\Node\Api\DigitalCommonsApi;
use Trellis\Node\Api\EventsApi;
use Trellis\Node\Api\GeoApi;
use Trellis\Node\Api\GovernanceApi;
use Trellis\Node\Api\LedgerApi;
use Trellis\Node\Api\LibraryApi;
use Trellis\Node\Api\ManifestsApi;
use Trellis\Node\Api\MediaApi;
use Trellis\Node\Api\MessagingApi;
use Trellis\Node\Api\MusicApi;
use Trellis\Node\Api\ObservabilityApi;
use Trellis\Node\Api\PencraftApi;
use Trellis\Node\Api\ProjectsApi;
use Trellis\Node\Api\QrApi;
use Trellis\Node\Api\QuotesApi;
use Trellis\Node\Api\ReputationApi;
use Trellis\Node\Api\SchedulingApi;
use Trellis\Node\Api\SearchApi;
use Trellis\Node\Api\SeriesApi;
use Trellis\Node\Api\SiteAdminApi;
use Trellis\Node\Api\SocialApi;
use Trellis\Node\Api\StorefrontApi;
use Trellis\Node\Api\StudioApi;
use Trellis\Node\Api\TelemetryApi;
use Trellis\Node\Api\TemplatesApi;
use Trellis\Node\Api\TenancyApi;
use Trellis\Node\Api\TimelineApi;
use Trellis\Node\Api\VaultApi;
use Trellis\Node\Api\VideoApi;
use Trellis\Node\Api\VillageApi;
use Trellis\Node\Api\WebhooksApi;
use Trellis\Node\Api\WorkflowsApi;
use Trellis\Node\Assets\AssetServer;
use Trellis\Node\Auth\ApiAuth;
use Trellis\Node\Auth\AuthService;
use Trellis\Node\Config\NodeConfig;
use Trellis\Node\Content\ContentMerger;
use Trellis\Node\Content\ContentStore;
use Trellis\Node\Gossip\GossipClient;
use Trellis\Node\Http\Kernel;
use Trellis\Node\Mail\Mailer;
use Trellis\Node\Realtime\ReverbBroadcaster;
use Trellis\Node\Reporting\ControlClient;
use Trellis\Node\Security\FieldEncryptor;
use Trellis\Node\Site\SiteConfigStore;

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

    public VaultApi $vault;

    public MediaApi $media;

    public LibraryApi $library;

    public QrApi $qr;

    public PencraftApi $pencraft;

    public StudioApi $studio;

    public VideoApi $video;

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

        $this->logger = new Logger('trellis-node');
        $this->logger->pushHandler(new StreamHandler('php://stderr'));

        $http = new Client;

        $this->assets = new AssetServer($this->config);
        $this->gossip = new GossipClient($this->config, $http, $this->logger);
        $this->control = new ControlClient($this->config, $http, $this->logger);
        $this->sites = new SiteConfigStore($this->config);
        $encryptor = FieldEncryptor::fromEnv();
        $this->content = new ContentStore(
            $this->config->contentDbPath
                ?? rtrim($this->config->storagePath, '/').'/content.sqlite',
            $encryptor,
            (int) (getenv('TRELLIS_RECORD_RETENTION_YEARS') ?: 10)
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
        $this->commerce = new CommerceApi($this->content);
        $this->mailer = Mailer::fromEnv($this->config->storagePath);
        $this->booking = new BookingApi($this->content, $this->sites, $this->config->signingKey, $this->mailer);
        $this->village = new VillageApi($this->content, $this->config, $realtime, $this->control, $this->sites);
        $this->social = new SocialApi($this->content, $realtime, $this->config);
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
        $this->vault = new VaultApi($this->content, $encryptor);
        $this->media = new MediaApi($this->content);
        $this->library = new LibraryApi($this->content, $this->config->storagePath);
        $this->qr = new QrApi($this->content);
        $this->pencraft = new PencraftApi($this->content);
        $this->studio = new StudioApi($this->content);
        $this->video = new VideoApi($this->content, $realtime, $this->config);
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
        );
    }
}
