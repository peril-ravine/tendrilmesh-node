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
use Trellis\Node\Api\MessagingApi;
use Trellis\Node\Api\MusicApi;
use Trellis\Node\Api\ObservabilityApi;
use Trellis\Node\Api\ReputationApi;
use Trellis\Node\Api\SchedulingApi;
use Trellis\Node\Api\SeriesApi;
use Trellis\Node\Api\SiteAdminApi;
use Trellis\Node\Api\SocialApi;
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
use Trellis\Node\Site\SiteConfigStore;

function claimsKernel(): array
{
    @unlink(sys_get_temp_dir().'/trellis-node-claims-test-'.getmypid().'.sqlite');
    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'claims-node',
        signingKey: 'shared-signing-key',
        address: 'http://sched.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: sys_get_temp_dir().'/trellis-node-claims-site-'.getmypid(),
    );
    $store = new ContentStore(sys_get_temp_dir().'/trellis-node-claims-test-'.getmypid().'.sqlite');
    $logger = new Logger('test', [new NullHandler]);
    $auth = new ApiAuth($store);
    $sites = new SiteConfigStore($config);

    $kernel = new Kernel(
        $config,
        new AssetServer($config),
        new GossipClient($config, new Client, $logger),
        $logger,
        $sites,
        new ContentMerger($store),
        $store,
        $auth,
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
    );

    return [$kernel, $store];
}

function claimsRegister(Kernel $kernel, string $email): array
{
    $response = $kernel->handle('POST', '/api/auth/register',
        json_encode(['name' => ucfirst(explode('@', $email)[0]), 'email' => $email, 'password' => 'password123']),
        'claims.dev');

    return json_decode($response->body, true);
}

function claimsToken(Kernel $kernel, string $email): string
{
    $login = $kernel->handle('POST', '/api/auth/login',
        json_encode(['email' => $email, 'password' => 'password123']), 'claims.dev');

    return 'Bearer '.json_decode($login->body, true)['token'];
}

function claimsBody($response): array
{
    return json_decode($response->body, true) ?? [];
}

test('atomic claim: first wins, idempotent self, release frees', function () {
    [$kernel] = claimsKernel();
    $admin = claimsRegister($kernel, 'boss@claims.dev');
    $adminToken = 'Bearer '.$admin['token'];
    $kernel->handle('POST', '/api/users',
        '{"name":"A","email":"a@claims.dev","password":"password123","role":"user"}',
        'claims.dev', [], null, $adminToken);
    $kernel->handle('POST', '/api/users',
        '{"name":"B","email":"b@claims.dev","password":"password123","role":"user"}',
        'claims.dev', [], null, $adminToken);
    $tokenA = claimsToken($kernel, 'a@claims.dev');
    $tokenB = claimsToken($kernel, 'b@claims.dev');

    // Unauthenticated rejected
    expect($kernel->handle('GET', '/api/claims', '', 'claims.dev')->status)->toBe(401);

    // A claims the only demo slot
    $c1 = claimsBody($kernel->handle('POST', '/api/claims',
        '{"resource_type":"demo_slot","resource_id":"slot-1","ttl_minutes":60}',
        'claims.dev', [], null, $tokenA));
    expect($c1['claim']['id'] ?? null)->not->toBeNull();

    // B is rejected with holder info
    $deny = $kernel->handle('POST', '/api/claims',
        '{"resource_type":"demo_slot","resource_id":"slot-1"}',
        'claims.dev', [], null, $tokenB);
    expect($deny->status)->toBe(409);
    expect(claimsBody($deny)['holder'])->not->toBeNull();

    // A re-claiming is idempotent (same id)
    $again = claimsBody($kernel->handle('POST', '/api/claims',
        '{"resource_type":"demo_slot","resource_id":"slot-1"}',
        'claims.dev', [], null, $tokenA));
    expect($again['claim']['id'])->toBe($c1['claim']['id']);

    // B cannot release A's claim
    expect($kernel->handle('POST', "/api/claims/{$c1['claim']['id']}/release", '', 'claims.dev', [], null, $tokenB)->status)->toBe(403);

    // A releases → B can now claim
    expect($kernel->handle('POST', "/api/claims/{$c1['claim']['id']}/release", '', 'claims.dev', [], null, $tokenA)->status)->toBe(200);
    $c2 = claimsBody($kernel->handle('POST', '/api/claims',
        '{"resource_type":"demo_slot","resource_id":"slot-1"}',
        'claims.dev', [], null, $tokenB));
    expect($c2['claim']['id'] ?? null)->not->toBeNull();

    // List filters work
    $list = claimsBody($kernel->handle('GET', '/api/claims', '', 'claims.dev',
        ['resource_type' => 'demo_slot', 'status' => 'active'], null, $adminToken));
    expect(collect($list['claims'])->where('status', 'active')->count())->toBe(1);
});

test('expired claims free the resource automatically', function () {
    [$kernel, $store] = claimsKernel();
    $admin = claimsRegister($kernel, 'boss@claims.dev');
    $adminToken = 'Bearer '.$admin['token'];

    $c = claimsBody($kernel->handle('POST', '/api/claims',
        '{"resource_type":"flash_sale","resource_id":"item-9","ttl_minutes":1}',
        'claims.dev', [], null, $adminToken));
    expect($c['claim']['id'] ?? null)->not->toBeNull();

    // Force expiry in the DB
    $store->transaction(function () use ($store) {
        $store->db()->exec("UPDATE claims SET expires_at = datetime('now', '-1 minute') WHERE status = 'active'");
    });

    // Same user or another can claim again once expired
    $c2 = claimsBody($kernel->handle('POST', '/api/claims',
        '{"resource_type":"flash_sale","resource_id":"item-9"}',
        'claims.dev', [], null, $adminToken));
    expect($c2['claim']['id'] ?? null)->not->toBeNull();
});
