<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use Trellis\Node\Api\BookingApi;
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

function geoKernel(): array
{
    $pid = getmypid();
    @unlink(sys_get_temp_dir()."/trellis-node-geo-test-{$pid}.sqlite");
    $storage = sys_get_temp_dir()."/trellis-node-geo-site-{$pid}";
    @mkdir($storage.'/site-definitions', 0777, true);
    file_put_contents($storage.'/site-definitions/parent.test.json', json_encode([
        'site' => ['title' => 'Parent Site', 'tagline' => 'Base tagline'],
        'pages' => [['id' => 'home', 'title' => 'Home']],
        'sections' => [['id' => 'hero', 'type' => 'hero', 'config' => ['headline' => 'Parent Hero']]],
    ]));

    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'geo-node',
        signingKey: 'shared-signing-key',
        address: 'http://ten.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: $storage,
    );
    $store = new ContentStore(sys_get_temp_dir()."/trellis-node-geo-test-{$pid}.sqlite");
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
        new CredentialsApi($store),
        new GeoApi($store),
    );

    return [$kernel, $store];
}

function geoBody($response): array
{
    return json_decode($response->body, true);
}

test('geo: features CRUD + near zone matching', function () {
    [$kernel] = geoKernel();

    $reg = $kernel->handle('POST', '/api/auth/register',
        '{"name":"Mapper","email":"map@geo.dev","password":"password123"}', 'geo.dev');
    $token = 'Bearer '.json_decode($reg->body, true)['token'];

    // Auth required to create
    expect($kernel->handle('POST', '/api/geo/features',
        '{"kind":"point","geojson":{"type":"Point","coordinates":[-128.6,54.5]}}',
        'geo.dev')->status)->toBe(401);

    // Pickup zone polygon covering Prince Rupert area
    $zone = geoBody($kernel->handle('POST', '/api/geo/features',
        json_encode(['collection' => 'delivery', 'kind' => 'zone', 'properties' => ['name' => 'Rupert Core'],
            'geojson' => ['type' => 'Polygon', 'coordinates' => [[
                [-128.65, 54.45], [-128.55, 54.45], [-128.55, 54.55], [-128.65, 54.55], [-128.65, 54.45],
            ]]]]),
        'geo.dev', [], null, $token));
    $zoneId = $zone['feature']['id'];
    expect($zoneId)->not->toBeNull();

    // Point feature outside the zone
    geoBody($kernel->handle('POST', '/api/geo/features',
        '{"collection":"pois","kind":"point","geojson":{"type":"Point","coordinates":[-128.7,54.6]}}',
        'geo.dev', [], null, $token));

    // Inside polygon → contains match
    $near = geoBody($kernel->handle('GET', '/api/geo/near', '', 'geo.dev',
        ['lat' => '54.5', 'lng' => '-128.6', 'radius_km' => '5', 'collection' => 'delivery']));
    expect($near['features'])->toHaveCount(1);
    expect($near['features'][0]['match']['relation'])->toBe('contains');

    // Outside polygon, near point → near match
    $near2 = geoBody($kernel->handle('GET', '/api/geo/near', '', 'geo.dev',
        ['lat' => '54.6', 'lng' => '-128.7', 'radius_km' => '2', 'collection' => 'pois']));
    expect($near2['features'])->toHaveCount(1);
    expect($near2['features'][0]['match']['relation'])->toBe('near');

    // Far away → no match
    $far = geoBody($kernel->handle('GET', '/api/geo/near', '', 'geo.dev',
        ['lat' => '0', 'lng' => '0', 'radius_km' => '1', 'collection' => 'pois']));
    expect($far['features'])->toHaveCount(0);

    // Bad coords rejected
    expect($kernel->handle('GET', '/api/geo/near', '', 'geo.dev',
        ['lat' => 'abc', 'lng' => '0'])->status)->toBe(422);
});
