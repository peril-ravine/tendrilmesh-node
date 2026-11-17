<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use Trellis\Node\Api\CommunityApi;
use Trellis\Node\Api\DashboardApi;
use Trellis\Node\Api\DigitalCommonsApi;
use Trellis\Node\Api\ObservabilityApi;
use Trellis\Node\Api\ReputationApi;
use Trellis\Node\Api\SiteAdminApi;
use Trellis\Node\Assets\AssetServer;
use Trellis\Node\Auth\ApiAuth;
use Trellis\Node\Auth\AuthService;
use Trellis\Node\Config\NodeConfig;
use Trellis\Node\Content\ContentMerger;
use Trellis\Node\Content\ContentStore;
use Trellis\Node\Gossip\GossipClient;
use Trellis\Node\Http\Kernel;
use Trellis\Node\Site\SiteConfigStore;

function communityKernel(): array
{
    @unlink(sys_get_temp_dir().'/trellis-node-community-sqlite-'.getmypid().'.sqlite');
    $storage = sys_get_temp_dir().'/trellis-node-community-test-'.getmypid();
    is_dir("{$storage}/site-definitions") or mkdir("{$storage}/site-definitions", 0755, true);
    file_put_contents("{$storage}/site-definitions/community.dev.json", json_encode([
        'site' => ['title' => 'Community', 'domain' => 'community.dev'],
        'pages' => [['slug' => 'home', 'route' => '/', 'title' => 'Home', 'sections' => []]],
    ]));

    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'community-node',
        signingKey: 'shared-signing-key',
        address: 'http://community.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: $storage,
    );
    $store = new ContentStore(sys_get_temp_dir().'/trellis-node-community-sqlite-'.getmypid().'.sqlite');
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
    );

    return [$kernel, $store];
}

function communityCall(Kernel $kernel, string $method, string $path, ?string $body, ?string $token, array $query = [], ?string $ip = null): object
{
    return $kernel->handle($method, $path, $body ?? '', 'community.dev', $query, null, $token, [], $ip);
}

function communityAdminToken(Kernel $kernel): string
{
    $response = $kernel->handle('POST', '/api/auth/register',
        '{"name":"Root","email":"root@community.dev","password":"password123"}', 'community.dev');

    return 'Bearer '.json_decode($response->body, true)['token'];
}

test('fan join validates and upserts by email', function () {
    [$kernel] = communityKernel();

    expect(communityCall($kernel, 'POST', '/api/fans', '{"name":"A"}', null)->status)->toBe(422);
    expect(communityCall($kernel, 'POST', '/api/fans', '{"name":"A","email":"bad"}', null)->status)->toBe(422);

    $first = communityCall($kernel, 'POST', '/api/fans',
        '{"name":"Fan One","email":"Fan@Example.com","city":"Portland","is_subscribed":true}', null);
    expect($first->status)->toBe(201);
    $fan = json_decode($first->body, true)['fan'];
    expect($fan['email'])->toBe('fan@example.com');
    expect($fan['is_subscribed'])->toBeTrue();

    // Re-join with same email updates rather than duplicating
    $second = communityCall($kernel, 'POST', '/api/fans',
        '{"name":"Fan Uno","email":"fan@example.com","city":"Seattle"}', null);
    $fan2 = json_decode($second->body, true)['fan'];
    expect($fan2['id'])->toBe($fan['id']);
    expect($fan2['name'])->toBe('Fan Uno');
    expect($fan2['city'])->toBe('Seattle');
});

test('comments require moderation before appearing publicly', function () {
    [$kernel] = communityKernel();
    $admin = communityAdminToken($kernel);

    // Validation
    expect(communityCall($kernel, 'POST', '/api/comments', '{"collection":"blog"}', null)->status)->toBe(422);
    expect(communityCall($kernel, 'POST', '/api/comments',
        '{"collection":"blog","slug":"x","body":"hi"}', null)->status)->toBe(422);

    // Submit — lands as pending, not visible publicly
    $post = communityCall($kernel, 'POST', '/api/comments',
        '{"collection":"blog","slug":"hello-world","author_name":"Reader","author_email":"r@example.com","body":"Great post!"}',
        null);
    expect($post->status)->toBe(201);
    expect(json_decode($post->body, true)['status'])->toBe('pending');

    $list = communityCall($kernel, 'GET', '/api/comments', null, null,
        ['collection' => 'blog', 'slug' => 'hello-world']);
    expect(json_decode($list->body, true)['total'])->toBe(0);

    // Admin sees it pending, approves it
    $pending = communityCall($kernel, 'GET', '/api/admin/comments', null, $admin,
        ['status' => 'pending']);
    $comments = json_decode($pending->body, true)['data'];
    expect(count($comments))->toBe(1);
    expect($comments[0]['date_label'])->toBe(substr((string) $comments[0]['created_at'], 0, 10));
    $id = $comments[0]['id'];

    expect(communityCall($kernel, 'PUT', "/api/admin/comments/{$id}/status",
        '{"status":"approved"}', $admin)->status)->toBe(200);

    $public = communityCall($kernel, 'GET', '/api/comments', null, null,
        ['collection' => 'blog', 'slug' => 'hello-world']);
    $pub = json_decode($public->body, true);
    expect($pub['total'])->toBe(1);
    expect($pub['data'][0]['author_name'])->toBe('Reader');
    // Public payload must not leak email/status internals
    expect($pub['data'][0])->not->toHaveKey('author_email');

    // Invalid status rejected
    expect(communityCall($kernel, 'PUT', "/api/admin/comments/{$id}/status",
        '{"status":"bogus"}', $admin)->status)->toBe(422);
});

test('community admin endpoints are admin-gated', function () {
    [$kernel] = communityKernel();
    communityAdminToken($kernel); // first user becomes admin

    expect(communityCall($kernel, 'GET', '/api/admin/fans', null, null)->status)->toBeIn([401, 403]);
    expect(communityCall($kernel, 'GET', '/api/admin/comments', null, null)->status)->toBeIn([401, 403]);

    // Non-admin user token also rejected
    $kernel->handle('POST', '/api/auth/register',
        '{"name":"Fan","email":"fan2@community.dev","password":"password123"}', 'community.dev');
    $login = $kernel->handle('POST', '/api/auth/login',
        '{"email":"fan2@community.dev","password":"password123"}', 'community.dev');
    $userToken = 'Bearer '.json_decode($login->body, true)['token'];
    expect(communityCall($kernel, 'GET', '/api/admin/fans', null, $userToken)->status)->toBe(403);
});

test('admin can search fans and moderate comments', function () {
    [$kernel, $store] = communityKernel();
    $admin = communityAdminToken($kernel);

    communityCall($kernel, 'POST', '/api/fans',
        '{"name":"Alice","email":"alice@example.com","city":"Portland"}', null);
    communityCall($kernel, 'POST', '/api/fans',
        '{"name":"Bob","email":"bob@example.com","city":"Austin"}', null);

    $search = communityCall($kernel, 'GET', '/api/admin/fans', null, $admin,
        ['search' => 'alice']);
    $fans = json_decode($search->body, true);
    expect($fans['total'])->toBe(1);
    expect($fans['data'][0]['name'])->toBe('Alice');
    expect($fans['data'][0]['joined_label'])->toBe(substr((string) $fans['data'][0]['join_date'], 0, 10));

    $city = communityCall($kernel, 'GET', '/api/admin/fans', null, $admin,
        ['city' => 'Austin']);
    expect(json_decode($city->body, true)['total'])->toBe(1);

    // Update fan subscription + delete
    $aliceId = $fans['data'][0]['id'];
    expect(communityCall($kernel, 'PUT', "/api/admin/fans/{$aliceId}",
        '{"is_subscribed":false}', $admin)->status)->toBe(200);
    expect($store->findFan($aliceId)['is_subscribed'])->toBe(0);
    expect(communityCall($kernel, 'DELETE', "/api/admin/fans/{$aliceId}", null, $admin)->status)->toBe(200);
    expect($store->findFan($aliceId))->toBeNull();
});

test('fan groups CRUD, membership, and public visibility', function () {
    [$kernel, $store] = communityKernel();
    $admin = communityAdminToken($kernel);

    // Create fans to group
    communityCall($kernel, 'POST', '/api/fans', '{"name":"Alice","email":"alice@example.com"}', null);
    communityCall($kernel, 'POST', '/api/fans', '{"name":"Bob","email":"bob@example.com"}', null);

    // Admin gates
    expect(communityCall($kernel, 'GET', '/api/admin/fan-groups', null, null)->status)->toBe(401);
    expect(communityCall($kernel, 'POST', '/api/admin/fan-groups', '{"name":"X"}', null)->status)->toBe(401);

    // Create group
    $create = communityCall($kernel, 'POST', '/api/admin/fan-groups',
        '{"name":"Front Row Club","description":"VIP fans","criteria":{"city":"Portland"}}', $admin);
    expect($create->status)->toBe(201);
    $group = json_decode($create->body, true)['group'];
    expect($group['slug'])->toBe('front-row-club')
        ->and($group['criteria']['city'])->toBe('Portland');

    // Name required
    expect(communityCall($kernel, 'POST', '/api/admin/fan-groups', '{}', $admin)->status)->toBe(422);

    // Add members (both fans)
    $fans = $store->fansPage([])['data'];
    foreach ($fans as $fan) {
        expect(communityCall($kernel, 'POST', "/api/admin/fan-groups/{$group['id']}/members",
            json_encode(['fan_id' => $fan['id']]), $admin)->status)->toBe(201);
    }
    // Duplicate add is idempotent
    expect(communityCall($kernel, 'POST', "/api/admin/fan-groups/{$group['id']}/members",
        json_encode(['fan_id' => $fans[0]['id']]), $admin)->status)->toBe(201);
    // Missing fan → 404
    expect(communityCall($kernel, 'POST', "/api/admin/fan-groups/{$group['id']}/members",
        '{"fan_id":9999}', $admin)->status)->toBe(404);

    // Public list shows member_count
    $list = communityCall($kernel, 'GET', '/api/fan-groups', null, null);
    $groups = json_decode($list->body, true)['data'];
    expect($groups)->toHaveCount(1)
        ->and($groups[0]['member_count'])->toBe(2)
        ->and($groups[0]['slug'])->toBe('front-row-club');

    // Public detail shows members (names only, no emails)
    $detail = communityCall($kernel, 'GET', '/api/fan-groups/front-row-club', null, null);
    $body = json_decode($detail->body, true);
    expect($body['group']['name'])->toBe('Front Row Club')
        ->and($body['members'])->toHaveCount(2)
        ->and($body['members'][0])->not->toHaveKey('email');

    // Unknown slug → 404
    expect(communityCall($kernel, 'GET', '/api/fan-groups/nope', null, null)->status)->toBe(404);

    // Update + archive hides from public
    expect(communityCall($kernel, 'PUT', "/api/admin/fan-groups/{$group['id']}",
        '{"description":"Updated"}', $admin)->status)->toBe(200);
    expect(communityCall($kernel, 'PUT', "/api/admin/fan-groups/{$group['id']}",
        '{"status":"archived"}', $admin)->status)->toBe(200);
    expect(communityCall($kernel, 'GET', '/api/fan-groups/front-row-club', null, null)->status)->toBe(404);

    // Remove member, then delete group
    expect(communityCall($kernel, 'DELETE',
        "/api/admin/fan-groups/{$group['id']}/members/{$fans[0]['id']}", null, $admin)->status)->toBe(200);
    expect($store->fanGroupMembers($group['id']))->toHaveCount(1);
    expect(communityCall($kernel, 'DELETE', "/api/admin/fan-groups/{$group['id']}", null, $admin)->status)->toBe(200);
    expect($store->findFanGroup($group['id']))->toBeNull();
});
