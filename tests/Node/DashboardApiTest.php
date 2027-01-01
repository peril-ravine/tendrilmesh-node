<?php

declare(strict_types=1);

use TendrilMesh\Node\Http\Kernel;
use TendrilMesh\Node\Tests\Support\KernelFactory;

function dashboardKernel(): array
{
    [$kernel, $store] = KernelFactory::make('dashboard');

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

    // superAdmin is a TendrilMesh-Control (network) role — nodes reject it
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

test('admin can reset a user password and revoke their tokens', function () {
    [$kernel, $store] = dashboardKernel();
    $admin = registerUser($kernel, 'root@test.dev'); // first user = admin
    $target = registerUser($kernel, 'target@test.dev');
    $targetToken = 'Bearer '.$target['token'];
    $targetId = $target['user']['id'];

    // Target's token works before the reset.
    expect($kernel->handle('GET', '/api/profile', '', 'test.dev', [], null, $targetToken)->status)->toBe(200);

    $reset = $kernel->handle('PUT', "/api/users/{$targetId}/password",
        '{"password":"newpassword456"}', 'test.dev', [], null, 'Bearer '.$admin['token']);
    expect($reset->status)->toBe(200);

    // Old token is dead; the new password logs in, the old one doesn't.
    expect($kernel->handle('GET', '/api/profile', '', 'test.dev', [], null, $targetToken)->status)->toBe(401);
    $login = fn (string $pw) => json_decode($kernel->handle('POST', '/api/auth/login',
        json_encode(['email' => 'target@test.dev', 'password' => $pw]), 'test.dev')->body, true);
    expect($login('newpassword456')['token'] ?? null)->not->toBeNull()
        ->and($login('password123')['error'] ?? null)->not->toBeNull();

    // Short passwords and non-admins are rejected.
    expect($kernel->handle('PUT', "/api/users/{$targetId}/password",
        '{"password":"short"}', 'test.dev', [], null, 'Bearer '.$admin['token'])->status)->toBe(400);
    $other = registerUser($kernel, 'other@test.dev');
    expect($kernel->handle('PUT', "/api/users/{$targetId}/password",
        '{"password":"newpassword456"}', 'test.dev', [], null, 'Bearer '.$other['token'])->status)->toBe(403);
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

test('granular permissions persist and merge with role', function () {
    [$kernel] = dashboardKernel();
    $admin = registerUser($kernel, 'root@test.dev');
    $adminToken = 'Bearer '.$admin['token'];

    $create = $kernel->handle('POST', '/api/users',
        '{"name":"Vendor","email":"vendor@test.dev","password":"password123","role":"user"}',
        'test.dev', [], null, $adminToken);
    $vendorId = json_decode($create->body, true)['id'];

    // Grant explicit permissions
    $set = $kernel->handle('PUT', "/api/users/{$vendorId}/permissions",
        '{"permissions":["vendor","buyer_approver"]}', 'test.dev', [], null, $adminToken);
    expect($set->status)->toBe(200);

    // GET returns role + grants
    $perms = json_decode($kernel->handle('GET', "/api/users/{$vendorId}/permissions", '', 'test.dev',
        [], null, $adminToken)->body, true);
    expect($perms['permissions'])->toContain('user')
        ->toContain('vendor')
        ->toContain('buyer_approver');

    // Replace (not append) on second PUT
    $kernel->handle('PUT', "/api/users/{$vendorId}/permissions",
        '{"permissions":"strata_council"}', 'test.dev', [], null, $adminToken);
    $perms = json_decode($kernel->handle('GET', "/api/users/{$vendorId}/permissions", '', 'test.dev',
        [], null, $adminToken)->body, true);
    expect($perms['permissions'])->toContain('strata_council')
        ->not->toContain('vendor');

    // Non-admin cannot read or write permissions
    $vendorReg = registerUser($kernel, 'vendor2@test.dev');
    $vendorToken = 'Bearer '.$vendorReg['token'];
    expect($kernel->handle('GET', "/api/users/{$vendorId}/permissions", '', 'test.dev',
        [], null, $vendorToken)->status)->toBe(403)
        ->and($kernel->handle('PUT', "/api/users/{$vendorId}/permissions",
            '{"permissions":["admin"]}', 'test.dev', [], null, $vendorToken)->status)->toBe(403);
});

test('badges grant revoke expire and gate via hasBadge', function () {
    [$kernel, $store] = dashboardKernel();
    $admin = registerUser($kernel, 'root@test.dev');
    $adminToken = 'Bearer '.$admin['token'];

    $create = $kernel->handle('POST', '/api/users',
        '{"name":"Maker","email":"maker@test.dev","password":"password123","role":"user"}',
        'test.dev', [], null, $adminToken);
    $makerId = json_decode($create->body, true)['id'];

    // Grant a badge with expiry
    $grant = $kernel->handle('PUT', "/api/users/{$makerId}/badges",
        '{"badge":"laser_cutter_101","expires_at":"2099-01-01 00:00:00"}',
        'test.dev', [], null, $adminToken);
    expect($grant->status)->toBe(200);
    expect($store->hasBadge($makerId, 'laser_cutter_101'))->toBeTrue();

    // hasAnyBadge
    expect($store->hasAnyBadge($makerId, ['woodshop', 'laser_cutter_101']))->toBeTrue()
        ->and($store->hasAnyBadge($makerId, ['woodshop', 'metalshop']))->toBeFalse();

    // Profile exposes badges for the holder
    $makerReg = $kernel->handle('POST', '/api/auth/login',
        '{"email":"maker@test.dev","password":"password123"}', 'test.dev');
    $makerToken = 'Bearer '.json_decode($makerReg->body, true)['token'];
    $profile = json_decode($kernel->handle('GET', '/api/profile', '', 'test.dev',
        [], null, $makerToken)->body, true);
    expect($profile['badges'])->toContain('laser_cutter_101');

    // Expired badge does not count
    $store->grantBadge($makerId, 'expired_cert', null, '2000-01-01 00:00:00');
    expect($store->hasBadge($makerId, 'expired_cert'))->toBeFalse();

    // Revoke removes it
    $revoke = $kernel->handle('DELETE', "/api/users/{$makerId}/badges",
        '{"badge":"laser_cutter_101"}', 'test.dev', [], null, $adminToken);
    expect(json_decode($revoke->body, true)['removed'])->toBeTrue();
    expect($store->hasBadge($makerId, 'laser_cutter_101'))->toBeFalse();

    // Non-admin cannot manage badges
    expect($kernel->handle('PUT', "/api/users/{$makerId}/badges",
        '{"badge":"x"}', 'test.dev', [], null, $makerToken)->status)->toBe(403);
});

test('magic-link dev_url requires TENDRILMESH_DEV_MAGIC_LINK', function () {
    [$kernel, $store] = dashboardKernel();

    // Default (flag unset): no redeemable token leaks in the response.
    $req = $kernel->handle('POST', '/api/auth/magic-link',
        '{"email":"guest2@test.dev"}', 'test.dev');
    $body = json_decode($req->body, true);
    expect($req->status)->toBe(200)
        ->and($body['delivered'])->toBeFalse()
        ->and($body)->not->toHaveKey('dev_url');

    // Opt-in dev flag restores the dev_url escape hatch.
    putenv('TENDRILMESH_DEV_MAGIC_LINK=true');
    try {
        $req2 = $kernel->handle('POST', '/api/auth/magic-link',
            '{"email":"guest3@test.dev"}', 'test.dev');
        $body2 = json_decode($req2->body, true);
        expect($body2['dev_url'] ?? '')->toContain('magic_token=');
    } finally {
        putenv('TENDRILMESH_DEV_MAGIC_LINK');
    }
});

test('magic-link creates guest account and redeems single-use token', function () {
    [$kernel, $store] = dashboardKernel();
    putenv('TENDRILMESH_DEV_MAGIC_LINK=true');

    // Request a magic link for a new email — guest account created
    $req = $kernel->handle('POST', '/api/auth/magic-link',
        '{"email":"guest@test.dev"}', 'test.dev');
    $body = json_decode($req->body, true);
    expect($req->status)->toBe(200)
        ->and($body['sent'])->toBeTrue()
        ->and($body['expires_in'])->toBe(900)
        // No mail transport under test → dev_url carries the redeem link
        ->and($body['delivered'])->toBeFalse();
    expect($store->findUserByEmail('guest@test.dev'))->not->toBeNull();

    parse_str((string) parse_url($body['dev_url'], PHP_URL_QUERY), $qs);
    $magicToken = $qs['magic_token'] ?? '';
    expect($magicToken)->toStartWith('tr_');

    // Redeem for a full session
    $login = $kernel->handle('POST', '/api/auth/magic-login',
        json_encode(['token' => $magicToken]), 'test.dev');
    $session = json_decode($login->body, true);
    expect($login->status)->toBe(200)
        ->and($session['token'])->toStartWith('tr_')
        ->and($session['user']['email'])->toBe('guest@test.dev');

    // Single-use: second redemption fails
    $again = $kernel->handle('POST', '/api/auth/magic-login',
        json_encode(['token' => $magicToken]), 'test.dev');
    expect($again->status)->toBe(401);

    // Session token works for /api/auth/me
    $me = $kernel->handle('GET', '/api/auth/me', '', 'test.dev', [], null,
        'Bearer '.$session['token']);
    expect(json_decode($me->body, true)['email'])->toBe('guest@test.dev');

    // Bad input rejected
    expect($kernel->handle('POST', '/api/auth/magic-link',
        '{"email":"not-an-email"}', 'test.dev')->status)->toBe(400);

    putenv('TENDRILMESH_DEV_MAGIC_LINK');
});

test('sub-accounts link to parent and list correctly', function () {
    [$kernel, $store] = dashboardKernel();
    $admin = registerUser($kernel, 'root@test.dev');
    $adminToken = 'Bearer '.$admin['token'];
    $adminId = $admin['user']['id'];

    $create = $kernel->handle('POST', '/api/users',
        '{"name":"Junior Buyer","email":"junior@test.dev","password":"password123","role":"user"}',
        'test.dev', [], null, $adminToken);
    $juniorId = json_decode($create->body, true)['id'];

    $store->setUserParent($juniorId, $adminId);

    expect($store->findUser($juniorId)['parent_id'])->toBe($adminId);
    $subs = $store->subAccounts($adminId);
    expect($subs)->toHaveCount(1)->and($subs[0]['email'])->toBe('junior@test.dev');

    // Deleting the parent orphans (nulls) children rather than breaking FK
    $store->deleteUser($adminId);
    expect($store->findUser($juniorId)['parent_id'])->toBeNull();
});

test('signed proxy actor can use dashboard admin endpoints', function () {
    [$kernel] = dashboardKernel();
    $admin = registerUser($kernel, 'root@test.dev');

    $proxyActor = [
        'uid' => $admin['user']['id'],
        'email' => 'superadmin@control.test',
        'name' => 'Control Superadmin',
        'role' => 'superAdmin',
    ];

    // TendrilMesh-Control's remote proxy asserts identity via X-Village-Actor
    // claims passed as $proxyActor — dashboard API must honor them.
    $users = $kernel->handle('GET', '/api/users', '', 'test.dev',
        ['per_page' => '5'], null, null, [], null, $proxyActor);
    expect($users->status)->toBe(200);

    $profile = $kernel->handle('GET', '/api/profile', '', 'test.dev',
        [], null, null, [], null, $proxyActor);
    expect($profile->status)->toBe(200);

    // Non-privileged proxy claims are still rejected.
    $weak = $kernel->handle('GET', '/api/users', '', 'test.dev',
        [], null, null, [], null, ['uid' => 1, 'role' => 'user']);
    expect($weak->status)->toBe(401);
});
