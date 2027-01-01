<?php

declare(strict_types=1);

use TendrilMesh\Node\Http\Kernel;
use TendrilMesh\Node\Tests\Support\KernelFactory;

function claimsKernel(): array
{
    [$kernel, $store] = KernelFactory::make('claims');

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
