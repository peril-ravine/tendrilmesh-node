<?php

declare(strict_types=1);

use TendrilMesh\Node\Tests\Support\KernelFactory;

function turnBody($response): array
{
    return json_decode($response->body, true) ?? [];
}

test('site-config injects ephemeral TURN credentials when configured', function () {
    [$kernel] = KernelFactory::make('turnx', null, [
        'urls' => ['turn:turn.example.com:3478?transport=udp', 'turns:turn.example.com:5349?transport=tcp'],
        'secret' => 'test-turn-secret',
    ]);

    $res = $kernel->handle('GET', '/api/site-config', '', 'turnx.test');
    expect($res->status)->toBe(200);

    $servers = turnBody($res)['video']['iceServers'] ?? [];
    $turn = collect($servers)->first(
        fn ($s) => str_ends_with((string) ($s['username'] ?? ''), ':tendrilmesh'));
    expect($turn)->not->toBeNull()
        ->and($turn['urls'])->toBe([
            'turn:turn.example.com:3478?transport=udp',
            'turns:turn.example.com:5349?transport=tcp',
        ]);

    // TURN REST API shape: "<expiry-unix>:<userid>" + HMAC-SHA1 credential.
    [$expiry, $user] = explode(':', (string) $turn['username']);
    expect($user)->toBe('tendrilmesh')
        ->and((int) $expiry)->toBeGreaterThan(time() + 3600)
        ->and((int) $expiry)->toBeLessThanOrEqual(time() + 86400 + 5);
    expect($turn['credential'])->toBe(
        base64_encode(hash_hmac('sha1', (string) $turn['username'], 'test-turn-secret', true)));
});

test('site-config leaves iceServers alone without TURN env config', function () {
    [$kernel] = KernelFactory::make('noturn');

    $res = $kernel->handle('GET', '/api/site-config', '', 'noturn.test');
    expect($res->status)->toBe(200);

    $servers = turnBody($res)['video']['iceServers'] ?? [];
    $leaked = collect($servers)->contains(
        fn ($s) => str_ends_with((string) ($s['username'] ?? ''), ':tendrilmesh'));
    expect($leaked)->toBeFalse();
});
