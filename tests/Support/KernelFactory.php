<?php

declare(strict_types=1);

namespace Trellis\Node\Tests\Support;

use GuzzleHttp\Client;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use Trellis\Node\Api\BookingApi;
use Trellis\Node\Api\CapabilitiesApi;
use Trellis\Node\Api\ClaimsApi;
use Trellis\Node\Api\CommerceApi;
use Trellis\Node\Api\CommunityApi;
use Trellis\Node\Api\CredentialsApi;
use Trellis\Node\Api\DashboardApi;
use Trellis\Node\Api\DiagnosticsApi;
use Trellis\Node\Api\DigitalCommonsApi;
use Trellis\Node\Api\DomicileApi;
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
use Trellis\Node\Api\OrgsApi;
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
use Trellis\Node\Api\StripeApi;
use Trellis\Node\Api\StudioApi;
use Trellis\Node\Api\TelemetryApi;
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
use Trellis\Node\Security\FieldEncryptor;
use Trellis\Node\Site\SiteConfigStore;
use Trellis\Node\Stripe\StripeClient;

/**
 * Canonical test-kernel factory — mirrors Bootstrap wiring so every
 * Node test exercises the full API surface (no per-file drift).
 */
final class KernelFactory
{
    /**
     * @param  \Closure(): StripeClient|null  $stripeClientFactory
     *                                                              test hook for StripeApi's HTTP layer (MockHandler queues)
     * @return array{0: Kernel, 1: ContentStore, 2: SiteConfigStore, 3: NodeConfig}
     */
    public static function make(string $tag, ?\Closure $stripeClientFactory = null, array $turn = [], array $siteFlags = [], ?bool $meshEnabled = null): array
    {
        $pid = getmypid();
        $dbPath = sys_get_temp_dir()."/trellis-node-{$tag}-test-{$pid}.sqlite";
        $storage = sys_get_temp_dir()."/trellis-node-{$tag}-site-{$pid}";
        @unlink($dbPath);
        @mkdir($storage.'/site-definitions', 0777, true);
        file_put_contents($storage.'/site-definitions/'.$tag.'.test.json', json_encode([
            'site' => ['title' => ucfirst($tag).' Site'],
            'pages' => [['id' => 'home', 'title' => 'Home']],
            'sections' => [['id' => 'hero', 'type' => 'hero']],
        ] + $siteFlags));

        $config = new NodeConfig(
            controlUrl: 'http://control.test',
            publicKey: 'test-pubkey',
            displayName: $tag.'-node',
            signingKey: 'shared-signing-key',
            address: 'http://'.$tag.'.test:3000',
            port: 3000,
            region: 'us-east',
            storagePath: $storage,
            meshEnabled: $meshEnabled ?? true,
            turnUrls: $turn['urls'] ?? null,
            turnAuthSecret: $turn['secret'] ?? null,
        );
        $store = new ContentStore($dbPath);
        $logger = new Logger('test', [new NullHandler]);
        $sites = new SiteConfigStore($config);
        $assets = new AssetServer($config);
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

        $kernel = new Kernel(
            $config,
            $assets,
            new GossipClient($config, new Client, $logger),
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
            new CommerceApi($store),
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
        );

        return [$kernel, $store, $sites, $config];
    }
}
