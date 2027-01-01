<?php

declare(strict_types=1);

use TendrilMesh\Node\Http\Kernel;
use TendrilMesh\Node\Tests\Support\KernelFactory;

function asKernel(): Kernel
{
    [$kernel] = KernelFactory::make('auth-session');

    return $kernel;
}

function asJson($response): array
{
    return json_decode($response->body, true) ?? [];
}

test('password change revokes all sessions for the user', function () {
    $kernel = asKernel();

    $reg = asJson($kernel->handle('POST', '/api/auth/register',
        json_encode(['name' => 'A', 'email' => 'a@auth.dev', 'password' => 'password123']),
        'auth.dev'));
    $oldToken = 'Bearer '.$reg['token'];

    // Sanity: old token works.
    expect($kernel->handle('GET', '/api/auth/me', '', 'auth.dev', [], null, $oldToken)->status)->toBe(200);

    // Change password via profile PUT.
    $res = $kernel->handle('PUT', '/api/auth/profile',
        json_encode(['password' => 'newpassword456']),
        'auth.dev', [], null, $oldToken);
    expect($res->status)->toBe(200);

    // The session that made the change is dead too — re-auth required.
    expect($kernel->handle('GET', '/api/auth/me', '', 'auth.dev', [], null, $oldToken)->status)->toBe(401);

    // Old password no longer logs in; new one does.
    expect($kernel->handle('POST', '/api/auth/login',
        json_encode(['email' => 'a@auth.dev', 'password' => 'password123']),
        'auth.dev')->status)->toBe(401);
    $login = asJson($kernel->handle('POST', '/api/auth/login',
        json_encode(['email' => 'a@auth.dev', 'password' => 'newpassword456']),
        'auth.dev'));
    expect($login['token'] ?? null)->not->toBeNull();
});

test('profile update without password keeps the session alive', function () {
    $kernel = asKernel();

    $reg = asJson($kernel->handle('POST', '/api/auth/register',
        json_encode(['name' => 'B', 'email' => 'b@auth.dev', 'password' => 'password123']),
        'auth.dev'));
    $token = 'Bearer '.$reg['token'];

    $res = $kernel->handle('PUT', '/api/auth/profile',
        json_encode(['name' => 'Bobby']),
        'auth.dev', [], null, $token);
    expect($res->status)->toBe(200);
    expect($kernel->handle('GET', '/api/auth/me', '', 'auth.dev', [], null, $token)->status)->toBe(200);
});

test('site def auth.allow_registration=false closes register and magic-link', function () {
    [$kernel] = KernelFactory::make('regclosed');

    $defPath = sys_get_temp_dir().'/tendrilmesh-node-regclosed-site-'.getmypid()
        .'/site-definitions/regclosed.test.json';
    $def = json_decode((string) file_get_contents($defPath), true);
    $def['auth'] = ['allow_registration' => false];
    file_put_contents($defPath, json_encode($def));

    $host = 'regclosed.test';
    $reg = $kernel->handle('POST', '/api/auth/register',
        json_encode(['name' => 'New', 'email' => 'new@regclosed.dev', 'password' => 'password123']),
        $host);
    expect($reg->status)->toBe(403);
    expect(asJson($reg)['error'] ?? '')->toContain('Registration is closed');

    $magic = $kernel->handle('POST', '/api/auth/magic-link',
        json_encode(['email' => 'new@regclosed.dev']), $host);
    expect($magic->status)->toBe(403);

    // Login is untouched — existing members still get in.
    $login = $kernel->handle('POST', '/api/auth/login',
        json_encode(['email' => 'new@regclosed.dev', 'password' => 'password123']), $host);
    expect($login->status)->not->toBe(403);
});
