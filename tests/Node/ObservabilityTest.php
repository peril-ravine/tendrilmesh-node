<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use TendrilMesh\Node\Api\DashboardApi;
use TendrilMesh\Node\Api\ObservabilityApi;
use TendrilMesh\Node\Assets\AssetServer;
use TendrilMesh\Node\Auth\ApiAuth;
use TendrilMesh\Node\Auth\AuthService;
use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Content\ContentMerger;
use TendrilMesh\Node\Content\ContentStore;
use TendrilMesh\Node\Gossip\GossipClient;
use TendrilMesh\Node\Http\Kernel;
use TendrilMesh\Node\Site\SiteConfigStore;

function observabilityKernel(): array
{
    @unlink(sys_get_temp_dir().'/tendrilmesh-node-observability-test-'.getmypid().'.sqlite');
    seedSiteDefinition();
    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'test-node',
        signingKey: 'shared-signing-key',
        address: 'http://node.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: sys_get_temp_dir().'/tendrilmesh-node-site-test-'.getmypid(),
    );
    $store = new ContentStore(sys_get_temp_dir().'/tendrilmesh-node-observability-test-'.getmypid().'.sqlite');
    $logger = new Logger('test', [new NullHandler]);
    $auth = new ApiAuth($store);
    $authService = new AuthService($store);
    $dashboard = new DashboardApi($store, $config);
    $observability = new ObservabilityApi($store, $config);

    $kernel = new Kernel(
        $config,
        new AssetServer($config),
        new GossipClient($config, new Client, $logger),
        $logger,
        new SiteConfigStore($config),
        new ContentMerger($store),
        $store,
        $auth,
        $authService,
        $dashboard,
        $observability,
    );

    return [$kernel, $store];
}
function adminToken(Kernel $kernel): string
{
    $response = $kernel->handle('POST', '/api/auth/register',
        '{"name":"Root","email":"root@test.dev","password":"password123"}', 'test.dev');

    return 'Bearer '.json_decode($response->body, true)['token'];
}

test('observability endpoints require authentication', function () {
    [$kernel] = observabilityKernel();

    expect($kernel->handle('GET', '/api/dashboard/logs', '', 'test.dev')->status)->toBe(401)
        ->and($kernel->handle('GET', '/api/admin/nodes', '', 'test.dev')->status)->toBe(401)
        ->and($kernel->handle('GET', '/api/admin/analytics/summary', '', 'test.dev')->status)->toBe(401);
});

test('observability endpoints reject non-admin users', function () {
    [$kernel] = observabilityKernel();
    adminToken($kernel); // first user = admin

    $response = $kernel->handle('POST', '/api/auth/register',
        '{"name":"User","email":"user@test.dev","password":"password123"}', 'test.dev');
    $token = 'Bearer '.json_decode($response->body, true)['token'];

    expect($kernel->handle('GET', '/api/admin/nodes', '', 'test.dev', [], null, $token)->status)->toBe(403)
        ->and($kernel->handle('GET', '/api/dashboard/logs', '', 'test.dev', [], null, $token)->status)->toBe(403);
});

test('requests are logged and served by the logs endpoint', function () {
    [$kernel] = observabilityKernel();
    $token = adminToken($kernel);

    // Generate some traffic (each handle() call logs itself)
    $kernel->handle('GET', '/api/content/blog', '', 'test.dev');
    $kernel->handle('GET', '/nonexistent-page', '', 'test.dev');

    $response = $kernel->handle('GET', '/api/dashboard/logs', '', 'test.dev',
        ['limit' => '50'], null, $token);
    $body = json_decode($response->body, true);

    expect($response->status)->toBe(200)
        ->and($body)->toHaveKeys(['logs', 'total', 'page', 'limit', 'pages'])
        ->and($body['total'])->toBeGreaterThanOrEqual(3)
        ->and($body['logs'][0])->toHaveKeys(['timestamp', 'level', 'method', 'path', 'status']);

    // The 404 page request should be logged as WARNING
    $paths = array_column($body['logs'], 'path');
    expect($paths)->toContain('/nonexistent-page');
});

test('logs endpoint filters by level', function () {
    [$kernel] = observabilityKernel();
    $token = adminToken($kernel);

    $kernel->handle('GET', '/api/nope', '', 'test.dev'); // 404 -> WARNING
    $kernel->handle('GET', '/health', '', 'test.dev');   // 200 -> INFO

    $warnings = json_decode($kernel->handle('GET', '/api/dashboard/logs', '', 'test.dev',
        ['level' => 'WARNING'], null, $token)->body, true);
    $infos = json_decode($kernel->handle('GET', '/api/dashboard/logs', '', 'test.dev',
        ['level' => 'INFO'], null, $token)->body, true);

    expect(array_unique(array_column($warnings['logs'], 'level')))->toBe(['WARNING'])
        ->and(array_unique(array_column($infos['logs'], 'level')))->toBe(['INFO']);
});

test('analytics endpoints return traffic aggregates', function () {
    [$kernel] = observabilityKernel();
    $token = adminToken($kernel);

    // Pageviews: non-API GETs (9th arg is client IP)
    $kernel->handle('GET', '/', '', 'test.dev', [], 'http://google.com/', null, [], '127.0.0.1');
    $kernel->handle('GET', '/blog', '', 'test.dev', [], null, null, [], '127.0.0.1');
    $kernel->handle('GET', '/api/whatever', '', 'test.dev'); // not a pageview

    $summary = json_decode($kernel->handle('GET', '/api/admin/analytics/summary', '', 'test.dev',
        ['days' => '7'], null, $token)->body, true);

    expect($summary['pageviews'])->toBeGreaterThanOrEqual(2)
        ->and($summary)->toHaveKeys(['unique_sessions', 'top_pages'])
        ->and($summary['top_pages'][0])->toHaveKeys(['page_slug', 'views']);

    $pages = json_decode($kernel->handle('GET', '/api/admin/analytics/pages', '', 'test.dev',
        [], null, $token)->body, true);
    expect($pages['pages'])->toBeArray()->not->toBeEmpty();

    $referrers = json_decode($kernel->handle('GET', '/api/admin/analytics/referrers', '', 'test.dev',
        [], null, $token)->body, true);
    expect($referrers['referrers'])->toBeArray();
});

test('analytics exclude dashboard hits from top pages and referrers', function () {
    [$kernel, $store] = observabilityKernel();
    $token = adminToken($kernel);

    // Heavy admin traffic: dashboard loads + in-app navigation.
    for ($i = 0; $i < 5; $i++) {
        $store->logRequest('GET', '/dashboard', 200, 5, '127.0.0.1', 'http://test.dev/dashboard');
    }
    // Real visitor traffic.
    $store->logRequest('GET', '/', 200, 5, '127.0.0.2', 'https://google.com/');
    $store->logRequest('GET', '/about', 200, 5, '127.0.0.2', 'https://google.com/');

    $pages = json_decode($kernel->handle('GET', '/api/admin/analytics/pages', '', 'test.dev',
        ['days' => '7'], null, $token)->body, true);
    $slugs = array_column($pages['pages'], 'page_slug');
    expect($slugs)->not->toContain('/dashboard')
        ->and($slugs)->toContain('/')
        ->and($slugs)->toContain('/about');

    $referrers = json_decode($kernel->handle('GET', '/api/admin/analytics/referrers', '', 'test.dev',
        ['days' => '7'], null, $token)->body, true);
    $refs = array_column($referrers['referrers'], 'referrer');
    expect($refs)->not->toContain('http://test.dev/dashboard')
        ->and($refs)->toContain('https://google.com/');
});

test('node monitor endpoints report self and gossip peers', function () {
    [$kernel, $store] = observabilityKernel();
    $token = adminToken($kernel);

    $store->upsertPeer('peer-abc123', 'http://peer.test:4000', 25.0);

    $nodes = json_decode($kernel->handle('GET', '/api/admin/nodes', '', 'test.dev',
        [], null, $token)->body, true);
    expect($nodes['self'])->toHaveKeys(['host', 'uptime_seconds'])
        ->and($nodes['nodes'])->toHaveCount(3) // self + control (auto-bootstrap) + gossip peer
        ->and($nodes['nodes'][0]['display_name'])->toBe('test-node')
        ->and($nodes['nodes'][1]['status'])->toBe('active')
        ->and($nodes['nodes'][2]['status'])->toBe('active');

    $summary = json_decode($kernel->handle('GET', '/api/admin/nodes/metrics/summary', '', 'test.dev',
        [], null, $token)->body, true);
    expect($summary['nodes']['total'])->toBe(3)
        ->and($summary['nodes']['active'])->toBe(3)
        ->and($summary['reputation_distribution'])->toHaveKey('standard');

    $topology = json_decode($kernel->handle('GET', '/api/admin/nodes/topology', '', 'test.dev',
        [], null, $token)->body, true);
    expect($topology['nodes'])->toHaveCount(3)
        ->and($topology['edges'])->toHaveCount(2)
        ->and(collect($topology['edges'])->every(fn ($e) => $e['from'] === 1))->toBeTrue();

    $hist = json_decode($kernel->handle('GET', '/api/admin/nodes/reputation-histogram', '', 'test.dev',
        [], null, $token)->body, true);
    expect($hist['histogram'])->toHaveKey('0-10');

    $metrics = json_decode($kernel->handle('GET', '/api/admin/nodes/test-pubkey/metrics', '', 'test.dev',
        [], null, $token)->body, true);
    expect($metrics)->toHaveKeys(['display_name', 'requests_total', 'uptime_seconds']);
});

test('public stats endpoint returns request log aggregates', function () {
    [$kernel] = observabilityKernel();

    // Requests are logged after dispatch, so seed one first.
    $kernel->handle('GET', '/api/comments', '', 'test.dev');

    $response = $kernel->handle('GET', '/api/stats', '', 'test.dev');
    $data = json_decode($response->body, true);

    expect($response->status)->toBe(200)
        ->and($data)->toHaveKeys([
            'total_hits',
            'unique_visitors',
            'unique_nodes',
            'connections',
            'attached_nodes',
            'relay_status',
            'messages_received_last_hour',
            'passthrough_last_hour',
            'active_connections',
        ])
        ->and($data['connections'])->toBeNull()
        ->and($data['total_hits'])->toBeGreaterThanOrEqual(1);
});

test('admin nodes carry mesh-trust template fields', function () {
    [$kernel, $store] = observabilityKernel();
    $token = adminToken($kernel);
    $store->upsertPeer('peer-xyz', 'http://peer.test:4000', 30.0);

    $nodes = json_decode($kernel->handle('GET', '/api/admin/nodes', '', 'test.dev',
        [], null, $token)->body, true);

    $self = $nodes['nodes'][0];
    expect($self['is_self'])->toBeTrue()
        ->and($self['can_toggle'])->toBeFalse();

    $peer = collect($nodes['nodes'])->firstWhere('id', 'peer-xyz');
    expect($peer['can_toggle'])->toBeTrue()
        ->and($peer['toggle_url'])->toBe('/admin/peers/peer-xyz/trust')
        ->and($peer['address_label'])->toBe('peer.test:4000')
        ->and($peer)->toHaveKeys(['trusted', 'display_trust_label', 'source_label', 'trusted_peers_count']);

    expect($nodes['trusted_count'])->toBeInt()
        ->and($nodes['total'])->toBe(count($nodes['nodes']));
});
