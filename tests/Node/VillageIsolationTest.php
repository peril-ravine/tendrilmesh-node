<?php

declare(strict_types=1);

use TendrilMesh\Node\Tests\Support\KernelFactory;

/**
 * Workstream J — village/social runtime is opt-in per site-def.
 * Nodes without `village: true` / `social: true` must not serve those
 * APIs (and must not auto-provision a village), while /api/village/info
 * still answers {hosted:false} so client dependency probes stay quiet.
 */
test('village and social APIs are off without site-def flags', function () {
    [$kernel] = KernelFactory::make('plainnode');

    $info = json_decode($kernel->handle('GET', '/api/village/info', '', 'plainnode.test')->body, true);
    expect($info)->toBe(['hosted' => false]);

    expect($kernel->handle('GET', '/api/village/members', '', 'plainnode.test')->status)->toBe(404)
        ->and($kernel->handle('GET', '/api/village/posts', '', 'plainnode.test')->status)->toBe(404)
        ->and($kernel->handle('GET', '/api/village/atlas', '', 'plainnode.test')->status)->toBe(404)
        ->and($kernel->handle('POST', '/api/village/join', '{}', 'plainnode.test')->status)->toBe(404)
        ->and($kernel->handle('GET', '/api/social/feed', '', 'plainnode.test')->status)->toBe(404)
        ->and($kernel->handle('GET', '/api/social/me', '', 'plainnode.test')->status)->toBe(404);
});

test('village flag enables the village runtime including its social surfaces', function () {
    [$kernel] = KernelFactory::make('villagenode', null, [], ['village' => true]);

    $info = json_decode($kernel->handle('GET', '/api/village/info', '', 'villagenode.test')->body, true);
    expect($info)->toHaveKey('village');

    // Village community surfaces live under the village flag.
    expect($kernel->handle('GET', '/api/village/members', '', 'villagenode.test')->status)->toBe(200)
        ->and($kernel->handle('GET', '/api/village/posts', '', 'villagenode.test')->status)->toBe(200);

    // Social follows the village flag while it remains part of the
    // village community (unauthenticated → 401, not 404).
    expect($kernel->handle('GET', '/api/social/feed', '', 'villagenode.test')->status)->toBe(401);
});

test('social flag alone enables social without the village runtime', function () {
    [$kernel] = KernelFactory::make('socialonly', null, [], ['social' => true]);

    expect($kernel->handle('GET', '/api/social/feed', '', 'socialonly.test')->status)->toBe(401)
        ->and($kernel->handle('GET', '/api/village/info', '', 'socialonly.test')->status)->toBe(200)
        ->and(json_decode($kernel->handle('GET', '/api/village/info', '', 'socialonly.test')->body, true))
        ->toBe(['hosted' => false])
        ->and($kernel->handle('GET', '/api/village/members', '', 'socialonly.test')->status)->toBe(404);
});
