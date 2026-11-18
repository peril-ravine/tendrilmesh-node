<?php

declare(strict_types=1);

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
use Trellis\Node\Api\EventsApi;
use Trellis\Node\Api\GeoApi;
use Trellis\Node\Api\GovernanceApi;
use Trellis\Node\Api\LedgerApi;
use Trellis\Node\Api\MediaApi;
use Trellis\Node\Api\MessagingApi;
use Trellis\Node\Api\MusicApi;
use Trellis\Node\Api\ObservabilityApi;
use Trellis\Node\Api\ReputationApi;
use Trellis\Node\Api\SchedulingApi;
use Trellis\Node\Api\SearchApi;
use Trellis\Node\Api\SeriesApi;
use Trellis\Node\Api\SiteAdminApi;
use Trellis\Node\Api\SocialApi;
use Trellis\Node\Api\StorefrontApi;
use Trellis\Node\Api\TenancyApi;
use Trellis\Node\Api\VaultApi;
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

function webhooksKernel(): array
{
    $pid = getmypid();
    @unlink(sys_get_temp_dir()."/trellis-node-wh-test-{$pid}.sqlite");
    $storage = sys_get_temp_dir()."/trellis-node-wh-site-{$pid}";
    @mkdir($storage.'/site-definitions', 0777, true);
    file_put_contents($storage.'/site-definitions/wh.test.json', json_encode([
        'site' => ['title' => 'WH Site'],
        'pages' => [['id' => 'home', 'title' => 'Home']],
        'sections' => [['id' => 'hero', 'type' => 'hero']],
    ]));

    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'wh-node',
        signingKey: 'shared-signing-key',
        address: 'http://wh.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: $storage,
    );
    $store = new ContentStore(sys_get_temp_dir()."/trellis-node-wh-test-{$pid}.sqlite");
    $logger = new Logger('test', [new NullHandler]);
    $sites = new SiteConfigStore($config);
    $webhooks = new WebhooksApi($store);

    $kernel = new Kernel(
        $config,
        new AssetServer($config),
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
        new DigitalCommonsApi($store, $config),
        new CommunityApi($store),
        new SeriesApi($store),
        new EventsApi($store),
        new MusicApi($store),
        new MessagingApi($store),
        new CommerceApi($store),
        null, // timeline
        null, // realtime
        new DiagnosticsApi($store, $config, new AssetServer($config), $sites),
        null, // control
        new VillageApi($store, $config, null, null),
        new BookingApi($store, $sites),
        new SocialApi($store),
        null, // templates
        new WorkflowsApi($store),
        new SchedulingApi($store),
        new ClaimsApi($store),
        new StorefrontApi($store, null, $webhooks),
        new GovernanceApi($store),
        new VaultApi($store, new FieldEncryptor('test-vault-key-0123456789abcdef0123456789abcdef')),
        new MediaApi($store),
        new TenancyApi($store, $sites),
        new CredentialsApi($store),
        new GeoApi($store),
        new SearchApi($store),
        new CapabilitiesApi($store),
        new LedgerApi($store),
        $webhooks,
    );

    return [$kernel, $store];
}

function whBody($response): array
{
    return json_decode($response->body, true);
}

test('webhooks: register, queue, deliver-fail-safe, drain retries, secrets hidden', function () {
    [$kernel, $store] = webhooksKernel();

    $reg = $kernel->handle('POST', '/api/auth/register',
        '{"name":"Root","email":"root@wh.dev","password":"password123"}', 'wh.dev');
    $adminToken = 'Bearer '.json_decode($reg->body, true)['token'];

    $kernel->handle('POST', '/api/users',
        '{"name":"U","email":"u@wh.dev","password":"password123","role":"user"}',
        'wh.dev', [], null, $adminToken);
    $userToken = 'Bearer '.json_decode(
        $kernel->handle('POST', '/api/auth/login',
            '{"email":"u@wh.dev","password":"password123"}', 'wh.dev')->body, true)['token'];

    expect($kernel->handle('GET', '/api/admin/webhooks', '', 'wh.dev', [], null, $userToken)->status)->toBe(403);

    // Register a webhook pointing at an unreachable host — delivery must
    // fail safe (recorded, not thrown).
    $created = whBody($kernel->handle('POST', '/api/admin/webhooks', json_encode([
        'url' => 'http://127.0.0.1:1/gate',
        'events' => ['invoice.paid', 'tenancy.*'],
        'description' => 'gate controller',
    ]), 'wh.dev', [], null, $adminToken));
    expect($created['id'])->toBeInt()->and($created['secret'])->toHaveLength(48);

    // List hides the secret
    $list = whBody($kernel->handle('GET', '/api/admin/webhooks', '', 'wh.dev', [], null, $adminToken));
    expect($list['webhooks'][0])->not->toHaveKey('secret');

    // Test emit queues + attempts a delivery (fails, recorded)
    $test = whBody($kernel->handle('POST', '/api/admin/webhooks/test',
        json_encode(['event' => 'invoice.paid', 'payload' => ['order_id' => 1]]),
        'wh.dev', [], null, $adminToken));
    expect($test['deliveries_queued'])->toBe(1);

    $deliveries = whBody($kernel->handle('GET', '/api/admin/webhooks/deliveries', '', 'wh.dev', [], null, $adminToken));
    expect($deliveries['deliveries'][0]['status'])->toBe('failed')
        ->and($deliveries['deliveries'][0]['event'])->toBe('invoice.paid');

    // Drain returns counts, doesn't throw
    $drain = whBody($kernel->handle('POST', '/api/admin/webhooks/drain', '{}', 'wh.dev', [], null, $adminToken));
    expect($drain)->toHaveKeys(['delivered', 'failed']);

    // Unrelated event doesn't match
    $none = whBody($kernel->handle('POST', '/api/admin/webhooks/test',
        json_encode(['event' => 'unrelated.event']), 'wh.dev', [], null, $adminToken));
    expect($none['deliveries_queued'])->toBe(0);
});
