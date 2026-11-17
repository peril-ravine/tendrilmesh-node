<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use Trellis\Node\Api\BookingApi;
use Trellis\Node\Api\ClaimsApi;
use Trellis\Node\Api\CommerceApi;
use Trellis\Node\Api\CommunityApi;
use Trellis\Node\Api\DashboardApi;
use Trellis\Node\Api\DiagnosticsApi;
use Trellis\Node\Api\DigitalCommonsApi;
use Trellis\Node\Api\EventsApi;
use Trellis\Node\Api\GovernanceApi;
use Trellis\Node\Api\MediaApi;
use Trellis\Node\Api\MessagingApi;
use Trellis\Node\Api\MusicApi;
use Trellis\Node\Api\ObservabilityApi;
use Trellis\Node\Api\ReputationApi;
use Trellis\Node\Api\SchedulingApi;
use Trellis\Node\Api\SeriesApi;
use Trellis\Node\Api\SiteAdminApi;
use Trellis\Node\Api\SocialApi;
use Trellis\Node\Api\StorefrontApi;
use Trellis\Node\Api\TenancyApi;
use Trellis\Node\Api\VaultApi;
use Trellis\Node\Api\VillageApi;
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

function tenancyKernel(): array
{
    $pid = getmypid();
    @unlink(sys_get_temp_dir()."/trellis-node-tenancy-test-{$pid}.sqlite");
    $storage = sys_get_temp_dir()."/trellis-node-tenancy-site-{$pid}";
    @mkdir($storage.'/site-definitions', 0777, true);
    file_put_contents($storage.'/site-definitions/parent.test.json', json_encode([
        'site' => ['title' => 'Parent Site', 'tagline' => 'Base tagline'],
        'pages' => [['id' => 'home', 'title' => 'Home']],
        'sections' => [['id' => 'hero', 'type' => 'hero', 'config' => ['headline' => 'Parent Hero']]],
    ]));

    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'tenancy-node',
        signingKey: 'shared-signing-key',
        address: 'http://ten.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: $storage,
    );
    $store = new ContentStore(sys_get_temp_dir()."/trellis-node-tenancy-test-{$pid}.sqlite");
    $logger = new Logger('test', [new NullHandler]);
    $sites = new SiteConfigStore($config);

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
        new StorefrontApi($store),
        new GovernanceApi($store),
        new VaultApi($store, new FieldEncryptor('test-vault-key-0123456789abcdef0123456789abcdef')),
        new MediaApi($store),
        new TenancyApi($store, $sites),
    );

    return [$kernel, $store];
}

function tenancyBody($response): array
{
    return json_decode($response->body, true);
}

test('tenants: provision, merged site-config, suspend', function () {
    [$kernel] = tenancyKernel();

    // First registered user is admin
    $reg = $kernel->handle('POST', '/api/auth/register',
        '{"name":"Root","email":"root@ten.dev","password":"password123"}', 'ten.dev');
    $adminToken = 'Bearer '.json_decode($reg->body, true)['token'];

    // Non-admin cannot provision
    $kernel->handle('POST', '/api/users',
        '{"name":"Sub","email":"sub@ten.dev","password":"password123","role":"user"}',
        'ten.dev', [], null, $adminToken);
    $subLogin = $kernel->handle('POST', '/api/auth/login',
        '{"email":"sub@ten.dev","password":"password123"}', 'ten.dev');
    $subToken = 'Bearer '.json_decode($subLogin->body, true)['token'];

    $denied = $kernel->handle('POST', '/api/tenants',
        '{"slug":"acme","name":"Acme","base_domain":"parent.test"}',
        'ten.dev', [], null, $subToken);
    expect($denied->status)->toBe(403);

    // Provision tenant with overrides
    $created = $kernel->handle('POST', '/api/tenants',
        json_encode([
            'slug' => 'acme',
            'name' => 'Acme Collective',
            'base_domain' => 'parent.test',
            'overrides' => ['site' => ['title' => 'Acme Site'], 'feature_x' => true],
            'feature_flags' => ['market' => true],
        ]),
        'ten.dev', [], null, $adminToken);
    expect($created->status)->toBe(201);
    $body = tenancyBody($created);
    expect($body['tenant']['slug'])->toBe('acme');
    expect($body['tenant']['overrides']['site']['title'])->toBe('Acme Site');

    // Merged site-config: override wins, base fields preserved
    $cfg = tenancyBody($kernel->handle('GET', '/api/tenants/acme/site-config', '', 'ten.dev'));
    expect($cfg['site']['site']['title'])->toBe('Acme Site');
    expect($cfg['site']['site']['tagline'])->toBe('Base tagline');
    expect($cfg['site']['tenant']['slug'])->toBe('acme');
    expect($cfg['site']['tenant']['feature_flags']['market'])->toBeTrue();

    // Unknown base domain → 404
    $bad = $kernel->handle('POST', '/api/tenants',
        '{"slug":"ghost","name":"Ghost","base_domain":"missing.test"}',
        'ten.dev', [], null, $adminToken);
    expect($bad->status)->toBe(201); // provisions fine; config fetch fails
    $cfg404 = $kernel->handle('GET', '/api/tenants/ghost/site-config', '', 'ten.dev');
    expect($cfg404->status)->toBe(404);

    // Suspend → site-config 404
    $kernel->handle('PUT', '/api/tenants/acme/status',
        '{"status":"suspended"}', 'ten.dev', [], null, $adminToken);
    expect($kernel->handle('GET', '/api/tenants/acme/site-config', '', 'ten.dev')->status)->toBe(404);

    // List reflects status filter
    $active = tenancyBody($kernel->handle('GET', '/api/tenants', '', 'ten.dev', ['status' => 'active']));
    expect(array_column($active['tenants'], 'slug'))->toBe(['ghost']);
});
