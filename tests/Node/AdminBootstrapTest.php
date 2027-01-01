<?php

declare(strict_types=1);

use TendrilMesh\Node\Content\ContentStore;

function adminBootstrapStore(): ContentStore
{
    $path = sys_get_temp_dir().'/tendrilmesh-admin-bootstrap-'.bin2hex(random_bytes(6)).'.sqlite';
    register_shutdown_function(static fn () => @unlink($path));

    return new ContentStore($path);
}

test('operator bootstrap creates an administrator with a hashed password', function () {
    $store = adminBootstrapStore();
    $password = 'temporary-password';
    $id = $store->ensureAdminUser('Site Owner', 'Owner@Example.test', password_hash($password, PASSWORD_DEFAULT));
    $user = $store->findUser($id);
    $credentials = $store->credentialsForEmail('owner@example.test');

    expect($user['email'])->toBe('owner@example.test')
        ->and($user['role'])->toBe('admin')
        ->and($credentials['password_hash'])->not->toBe($password)
        ->and(password_verify($password, $credentials['password_hash']))->toBeTrue();
});

test('operator bootstrap promotes an existing account, resets its password, and revokes sessions', function () {
    $store = adminBootstrapStore();
    $id = $store->createUser('Member', 'owner@example.test', password_hash('old-password', PASSWORD_DEFAULT), 'user');
    $token = $store->issueTokenForUser($id, 'access-token', 'access', 3600);

    $updatedId = $store->ensureAdminUser(
        'Site Owner',
        'OWNER@example.test',
        password_hash('temporary-password', PASSWORD_DEFAULT),
    );
    $user = $store->findUser($updatedId);
    $credentials = $store->credentialsForEmail('owner@example.test');

    expect($updatedId)->toBe($id)
        ->and($user['name'])->toBe('Site Owner')
        ->and($user['role'])->toBe('admin')
        ->and(password_verify('temporary-password', $credentials['password_hash']))->toBeTrue()
        ->and($store->findTokenId($token))->toBeNull();
});
