<?php

declare(strict_types=1);

use TendrilMesh\Node\Tests\Support\KernelFactory;

function webhooksKernel(): array
{
    [$kernel, $store] = KernelFactory::make('webhooks');

    return [$kernel, $store];
}
function whBody($response): array
{
    return json_decode($response->body, true);
}

test('webhooks: register, queue, deliver-fail-safe, drain retries, secrets hidden', function () {
    [$kernel, $store] = webhooksKernel();

    $reg = $kernel->handle('POST', '/api/auth/register',
        '{"name":"Root","email":"root@wh.dev","password":"password123"}', 'wh.dev');
    $adminToken = 'Bearer '.json_decode($reg->body, true)['token'];

    $kernel->handle('POST', '/api/users',
        '{"name":"U","email":"u@wh.dev","password":"password123","role":"user"}',
        'wh.dev', [], null, $adminToken);
    $userToken = 'Bearer '.json_decode(
        $kernel->handle('POST', '/api/auth/login',
            '{"email":"u@wh.dev","password":"password123"}', 'wh.dev')->body, true)['token'];

    expect($kernel->handle('GET', '/api/admin/webhooks', '', 'wh.dev', [], null, $userToken)->status)->toBe(403);

    // Register a webhook pointing at an unreachable host — delivery must
    // fail safe (recorded, not thrown).
    $created = whBody($kernel->handle('POST', '/api/admin/webhooks', json_encode([
        'url' => 'http://127.0.0.1:1/gate',
        'events' => ['invoice.paid', 'tenancy.*'],
        'description' => 'gate controller',
    ]), 'wh.dev', [], null, $adminToken));
    expect($created['id'])->toBeInt()->and($created['secret'])->toHaveLength(48);

    // List hides the secret
    $list = whBody($kernel->handle('GET', '/api/admin/webhooks', '', 'wh.dev', [], null, $adminToken));
    expect($list['webhooks'][0])->not->toHaveKey('secret');

    // Test emit queues + attempts a delivery (fails, recorded)
    $test = whBody($kernel->handle('POST', '/api/admin/webhooks/test',
        json_encode(['event' => 'invoice.paid', 'payload' => ['order_id' => 1]]),
        'wh.dev', [], null, $adminToken));
    expect($test['deliveries_queued'])->toBe(1);

    $deliveries = whBody($kernel->handle('GET', '/api/admin/webhooks/deliveries', '', 'wh.dev', [], null, $adminToken));
    expect($deliveries['deliveries'][0]['status'])->toBe('failed')
        ->and($deliveries['deliveries'][0]['event'])->toBe('invoice.paid');

    // Drain returns counts, doesn't throw
    $drain = whBody($kernel->handle('POST', '/api/admin/webhooks/drain', '{}', 'wh.dev', [], null, $adminToken));
    expect($drain)->toHaveKeys(['delivered', 'failed']);

    // Unrelated event doesn't match
    $none = whBody($kernel->handle('POST', '/api/admin/webhooks/test',
        json_encode(['event' => 'unrelated.event']), 'wh.dev', [], null, $adminToken));
    expect($none['deliveries_queued'])->toBe(0);
});
