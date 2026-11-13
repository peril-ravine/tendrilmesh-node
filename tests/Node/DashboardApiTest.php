<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use Trellis\Node\Api\DashboardApi;
use Trellis\Node\Assets\AssetServer;
use Trellis\Node\Auth\ApiAuth;
use Trellis\Node\Auth\AuthService;
use Trellis\Node\Config\NodeConfig;
use Trellis\Node\Content\ContentMerger;
use Trellis\Node\Content\ContentStore;
use Trellis\Node\Gossip\GossipClient;
use Trellis\Node\Http\Kernel;
use Trellis\Node\Site\SiteConfigStore;

function dashboardKernel(): array
{
    @unlink(sys_get_temp_dir().'/trellis-node-dashboard-test-'.getmypid().'.sqlite');
    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'test-node',
        signingKey: 'shared-signing-key',
        address: 'http://node.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: sys_get_temp_dir().'/trellis-node-site-test-'.getmypid(),
    );
    $store = new ContentStore(sys_get_temp_dir().'/trellis-node-dashboard-test-'.getmypid().'.sqlite');
    $logger = new Logger('test', [new NullHandler]);
    $auth = new ApiAuth($store);
    $authService = new AuthService($store);
    $dashboard = new DashboardApi($store, $config);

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
    );

    return [$kernel, $store];
}

function registerUser(Kernel $kernel, string $email, string $role = 'user'): array
{
    $response = $kernel->handle('POST', '/api/auth/register',
        json_encode(['name' => ucfirst(explode('@', $email)[0]), 'email' => $email, 'password' => 'password123']),
        'test.dev');
    $body = json_decode($response->body, true);

    if ($role !== 'user' && isset($body['user']['id'])) {
        // First user is auto-admin; promote/demote via direct store call is
        // covered by admin API tests — here we just return what we got.
    }

    return $body;
}

test('profile endpoint returns the current user', function () {
    [$kernel] = dashboardKernel();
    $reg = registerUser($kernel, 'ada@test.dev');
    $token = 'Bearer '.$reg['token'];

    $me = json_decode($kernel->handle('GET', '/api/profile', '', 'test.dev', [], null, $token)->body, true);

    expect($me['email'])->toBe('ada@test.dev')
        ->and($me['role'])->toBe('admin'); // first registered user
});

test('dashboard endpoints require authentication', function () {
    [$kernel] = dashboardKernel();

    expect($kernel->handle('GET', '/api/users', '', 'test.dev')->status)->toBe(401)
        ->and($kernel->handle('GET', '/api/profile', '', 'test.dev')->status)->toBe(401)
        ->and($kernel->handle('GET', '/api/assets/user', '', 'test.dev')->status)->toBe(401);
});

test('admin can list create update role and delete users', function () {
    [$kernel, $store] = dashboardKernel();
    $admin = registerUser($kernel, 'root@test.dev'); // first = admin
    $adminToken = 'Bearer '.$admin['token'];

    // Create a second user via admin API
    $create = $kernel->handle('POST', '/api/users',
        '{"name":"Bo","email":"bo@test.dev","password":"password123","role":"user"}',
        'test.dev', [], null, $adminToken);
    $created = json_decode($create->body, true);
    expect($create->status)->toBe(201)->and($created['role'])->toBe('user');
    $boId = $created['id'];

    // List users — paginator shape
    $list = json_decode($kernel->handle('GET', '/api/users', '', 'test.dev',
        ['per_page' => '10'], null, $adminToken)->body, true);
    expect($list['total'])->toBe(2)->and(count($list['data']))->toBe(2);

    // Search filter
    $search = json_decode($kernel->handle('GET', '/api/users', '', 'test.dev',
        ['search' => 'bo@'], null, $adminToken)->body, true);
    expect($search['total'])->toBe(1);

    // Promote to admin
    $role = $kernel->handle('PUT', "/api/users/{$boId}/role", '{"role":"admin"}',
        'test.dev', [], null, $adminToken);
    expect(json_decode($role->body, true)['role'])->toBe('admin');

    // superAdmin is a Trellis-Control (network) role — nodes reject it
    // on both create and update.
    $superCreate = $kernel->handle('POST', '/api/users',
        '{"name":"Net","email":"net@test.dev","password":"password123","role":"superAdmin"}',
        'test.dev', [], null, $adminToken);
    expect($superCreate->status)->toBe(400);
    $superRole = $kernel->handle('PUT', "/api/users/{$boId}/role", '{"role":"superAdmin"}',
        'test.dev', [], null, $adminToken);
    expect($superRole->status)->toBe(400)
        ->and($store->findUser($boId)['role'])->toBe('admin');

    // Update profile fields
    $update = $kernel->handle('PUT', "/api/users/{$boId}", '{"name":"Bobby"}',
        'test.dev', [], null, $adminToken);
    expect(json_decode($update->body, true)['name'])->toBe('Bobby');

    // Permissions endpoint
    $perms = json_decode($kernel->handle('GET', "/api/users/{$boId}/permissions", '', 'test.dev',
        [], null, $adminToken)->body, true);
    expect($perms['permissions'])->toContain('admin');

    // Profile schema
    $schema = json_decode($kernel->handle('GET', '/api/users/profile-schema', '', 'test.dev',
        [], null, $adminToken)->body, true);
    expect($schema)->toHaveKey('profile_fields');

    // Non-admin cannot manage users
    $bo = registerUser($kernel, 'cy@test.dev');
    $forbidden = $kernel->handle('GET', '/api/users', '', 'test.dev', [], null, 'Bearer '.$bo['token']);
    expect($forbidden->status)->toBe(403);

    // Delete user
    $delete = $kernel->handle('DELETE', "/api/users/{$boId}", '', 'test.dev', [], null, $adminToken);
    expect($delete->status)->toBe(200)
        ->and($store->findUser($boId))->toBeNull();
});

test('user cannot delete own account', function () {
    [$kernel] = dashboardKernel();
    $admin = registerUser($kernel, 'solo@test.dev');
    $token = 'Bearer '.$admin['token'];
    $id = $admin['user']['id'];

    $response = $kernel->handle('DELETE', "/api/users/{$id}", '', 'test.dev', [], null, $token);

    expect($response->status)->toBe(422);
});

test('profile preferences round-trip and merge', function () {
    [$kernel] = dashboardKernel();
    $reg = registerUser($kernel, 'prefs@test.dev');
    $token = 'Bearer '.$reg['token'];

    // Write a preference
    $put = $kernel->handle('PUT', '/api/auth/profile',
        '{"preferences":{"dashboard_layout":"cockpit","theme":"dark"}}',
        'test.dev', [], null, $token);
    $body = json_decode($put->body, true);
    expect($put->status)->toBe(200)
        ->and($body['preferences']['dashboard_layout'])->toBe('cockpit')
        ->and($body['preferences']['theme'])->toBe('dark');

    // Partial update merges instead of replacing
    $put2 = $kernel->handle('PUT', '/api/auth/profile',
        '{"preferences":{"dashboard_layout":"div2d"}}',
        'test.dev', [], null, $token);
    $body2 = json_decode($put2->body, true);
    expect($body2['preferences']['dashboard_layout'])->toBe('div2d')
        ->and($body2['preferences']['theme'])->toBe('dark');

    // GET /api/profile exposes them too
    $me = json_decode($kernel->handle('GET', '/api/profile', '', 'test.dev', [], null, $token)->body, true);
    expect($me['preferences']['dashboard_layout'])->toBe('div2d');
});

test('user assets list is empty then reflects uploads', function () {
    [$kernel, $store] = dashboardKernel();
    $user = registerUser($kernel, 'assets@test.dev');
    $token = 'Bearer '.$user['token'];
    $userId = $user['user']['id'];

    $empty = json_decode($kernel->handle('GET', '/api/assets/user', '', 'test.dev',
        [], null, $token)->body, true);
    expect($empty)->toBe([]);

    // Simulate an uploaded asset row (multipart upload itself needs a real request)
    $assetId = $store->addUserAsset($userId, 'pic.png', 'user-assets/pic.png', 'image');
    $store->setAvatarPath($userId, '/wasm/user-assets/pic.png');

    $assets = json_decode($kernel->handle('GET', '/api/assets/user', '', 'test.dev',
        ['asset_type' => 'image'], null, $token)->body, true);
    expect($assets)->toHaveCount(1)
        ->and($assets[0]['url'])->toBe('/wasm/user-assets/pic.png');

    // avatar/set picks it up
    $set = json_decode($kernel->handle('POST', '/api/profile/avatar/set',
        json_encode(['asset_id' => $assetId]), 'test.dev', [], null, $token)->body, true);
    expect($set['avatar_url'])->toBe('/wasm/user-assets/pic.png');

    // Delete the asset
    $del = $kernel->handle('DELETE', "/api/assets/user/{$assetId}", '', 'test.dev', [], null, $token);
    expect($del->status)->toBe(200);
});

test('asset upload endpoint is wired and rejects missing file', function () {
    [$kernel] = dashboardKernel();
    $user = registerUser($kernel, 'upload@test.dev');
    $token = 'Bearer '.$user['token'];

    // Route exists and reaches the handler — a real multipart body can't be
    // simulated through kernel->handle, so expect the no-file validation.
    $res = $kernel->handle('POST', '/api/assets/user', '', 'test.dev', [], null, $token);
    expect($res->status)->toBe(400);
    expect(json_decode($res->body, true)['error'] ?? '')->toContain('No file');

    // Unauthenticated is still rejected
    $anon = $kernel->handle('POST', '/api/assets/user', '', 'test.dev');
    expect($anon->status)->toBe(401);
});
