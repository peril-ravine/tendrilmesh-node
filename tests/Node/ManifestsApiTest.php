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
use Trellis\Node\Api\ManifestsApi;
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

function manifestsKernel(): array
{
    $pid = getmypid();
    @unlink(sys_get_temp_dir()."/trellis-node-mf-test-{$pid}.sqlite");
    $storage = sys_get_temp_dir()."/trellis-node-mf-site-{$pid}";
    @mkdir($storage.'/site-definitions', 0777, true);
    file_put_contents($storage.'/site-definitions/mf.test.json', json_encode([
        'site' => ['title' => 'MF Site'],
        'pages' => [['id' => 'home', 'title' => 'Home']],
        'sections' => [['id' => 'hero', 'type' => 'hero']],
    ]));

    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'mf-node',
        signingKey: 'shared-signing-key',
        address: 'http://mf.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: $storage,
    );
    $store = new ContentStore(sys_get_temp_dir()."/trellis-node-mf-test-{$pid}.sqlite");
    $logger = new Logger('test', [new NullHandler]);
    $sites = new SiteConfigStore($config);
    $webhooks = new WebhooksApi($store);
    $manifests = new ManifestsApi($store);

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
        $manifests,
    );

    return [$kernel, $store];
}

function mfBody($response): array
{
    return json_decode($response->body, true);
}

test('manifests: create, weigh entries, enforce payload/seats, lock, centroid', function () {
    [$kernel, $store] = manifestsKernel();

    $reg = $kernel->handle('POST', '/api/auth/register',
        '{"name":"Root","email":"root@mf.dev","password":"password123"}', 'mf.dev');
    $adminToken = 'Bearer '.json_decode($reg->body, true)['token'];

    $kernel->handle('POST', '/api/users',
        '{"name":"U","email":"u@mf.dev","password":"password123","role":"user"}',
        'mf.dev', [], null, $adminToken);
    $userToken = 'Bearer '.json_decode(
        $kernel->handle('POST', '/api/auth/login',
            '{"email":"u@mf.dev","password":"password123"}', 'mf.dev')->body, true)['token'];

    expect($kernel->handle('POST', '/api/manifests',
        json_encode(['name' => 'H-60 seat 4', 'max_payload_kg' => 500]),
        'mf.dev', [], null, $userToken)->status)->toBe(403);

    $created = json_decode($kernel->handle('POST', '/api/manifests', json_encode([
        'name' => 'H-60 seat 4', 'kind' => 'aircraft',
        'max_payload_kg' => 500, 'max_entries' => 4,
    ]), 'mf.dev', [], null, $adminToken)->body, true);
    $id = $created['manifest']['id'];
    expect($id)->toBeInt();

    // Two passengers + gear with moment arms
    foreach ([
        ['label' => 'Guide', 'kind' => 'passenger', 'weight_kg' => 80, 'moment_arm' => -1.2],
        ['label' => 'Guest 1', 'kind' => 'passenger', 'weight_kg' => 75, 'moment_arm' => 0.4],
        ['label' => 'Gear sled', 'kind' => 'cargo', 'weight_kg' => 120, 'moment_arm' => 1.8],
    ] as $e) {
        $r = json_decode($kernel->handle('POST', "/api/manifests/{$id}/entries",
            json_encode($e), 'mf.dev', [], null, $adminToken)->body, true);
        expect($r['summary']['balanced'])->toBeTrue();
    }

    $show = json_decode($kernel->handle('GET', "/api/manifests/{$id}", '', 'mf.dev')->body, true);
    expect($show['summary']['total_weight_kg'])->toBe(275)
        ->and($show['summary']['entry_count'])->toBe(3)
        ->and($show['summary']['centroid'])->not->toBeNull()
        ->and($show['entries'])->toHaveCount(3);

    // Payload overflow rejected
    $over = $kernel->handle('POST', "/api/manifests/{$id}/entries",
        json_encode(['label' => 'Too heavy', 'weight_kg' => 300]),
        'mf.dev', [], null, $adminToken);
    expect($over->status)->toBe(422);

    // Seat limit enforced
    $fourth = json_decode($kernel->handle('POST', "/api/manifests/{$id}/entries",
        json_encode(['label' => 'Guest 2', 'weight_kg' => 70]), 'mf.dev', [], null, $adminToken)->body, true);
    expect($fourth['entry']['id'])->toBeInt();
    $fifth = $kernel->handle('POST', "/api/manifests/{$id}/entries",
        json_encode(['label' => 'Guest 3', 'weight_kg' => 60]),
        'mf.dev', [], null, $adminToken);
    expect($fifth->status)->toBe(409);

    // Lock blocks further entries
    $kernel->handle('POST', "/api/manifests/{$id}/status",
        json_encode(['status' => 'locked']), 'mf.dev', [], null, $adminToken);
    $locked = $kernel->handle('POST', "/api/manifests/{$id}/entries",
        json_encode(['label' => 'Late', 'weight_kg' => 10]),
        'mf.dev', [], null, $adminToken);
    expect($locked->status)->toBe(409);

    // Public list works unauthenticated
    $list = json_decode($kernel->handle('GET', '/api/manifests', '', 'mf.dev')->body, true);
    expect($list['manifests'])->toHaveCount(1)
        ->and($list['manifests'][0]['status'])->toBe('locked');
});
