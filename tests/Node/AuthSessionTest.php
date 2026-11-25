<?php

declare(strict_types=1);

use Trellis\Node\Http\Kernel;
use Trellis\Node\Tests\Support\KernelFactory;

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
