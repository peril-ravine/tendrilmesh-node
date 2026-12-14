<?php

declare(strict_types=1);

use TendrilMesh\Node\Http\Kernel;
use TendrilMesh\Node\Tests\Support\KernelFactory;

function supportKernel(): array
{
    [$kernel, $store] = KernelFactory::make('supportticket');

    return [$kernel, $store];
}
function supportCall(Kernel $kernel, string $method, string $path, ?string $body, ?string $token, array $query = []): object
{
    return $kernel->handle($method, $path, $body ?? '', 'support.dev', $query, null, $token, []);
}

function supportToken(Kernel $kernel, string $email): string
{
    $kernel->handle('POST', '/api/auth/register',
        json_encode(['name' => 'U', 'email' => $email, 'password' => 'password123']), 'support.dev');
    $login = $kernel->handle('POST', '/api/auth/login',
        json_encode(['email' => $email, 'password' => 'password123']), 'support.dev');

    return 'Bearer '.json_decode($login->body, true)['token'];
}

test('support tickets require auth', function () {
    [$kernel] = supportKernel();

    expect(supportCall($kernel, 'GET', '/api/support/tickets', null, null)->status)->toBe(401);
    expect(supportCall($kernel, 'POST', '/api/support/tickets', '{"subject":"x","body":"y"}', null)->status)->toBe(401);
});

test('user submits ticket and sees own tickets only', function () {
    [$kernel] = supportKernel();
    $alice = supportToken($kernel, 'alice@support.dev'); // first user -> admin? no: register order
    $bob = supportToken($kernel, 'bob@support.dev');

    $post = supportCall($kernel, 'POST', '/api/support/tickets',
        '{"subject":"Player broken","body":"Crashes on /music","priority":"high"}', $bob);
    expect($post->status)->toBe(201);
    $ticket = json_decode($post->body, true)['ticket'];
    expect($ticket['status'])->toBe('open');
    expect($ticket['node_domain'])->toBe('support.dev');
    expect($ticket['priority'])->toBe('high');

    $bobList = json_decode(supportCall($kernel, 'GET', '/api/support/tickets', null, $bob)->body, true);
    expect(count($bobList['data']))->toBe(1);
    expect($bobList['data'][0]['id'])->toBe($ticket['id']);
    expect($bobList)->not->toHaveKey('summary');
});

test('admin sees all tickets and can update status', function () {
    [$kernel] = supportKernel();
    $admin = supportToken($kernel, 'root@support.dev'); // first registered -> admin
    $user = supportToken($kernel, 'fan@support.dev');

    supportCall($kernel, 'POST', '/api/support/tickets',
        '{"subject":"Bug A","body":"details"}', $user);

    $list = json_decode(supportCall($kernel, 'GET', '/api/support/tickets', null, $admin, ['status' => 'open'])->body, true);
    expect($list['summary']['open'])->toBe(1);
    expect($list['open'])->toBe(1);
    $id = $list['data'][0]['id'];

    $put = supportCall($kernel, 'PUT', "/api/support/tickets/{$id}",
        '{"status":"resolved","admin_notes":"fixed"}', $admin);
    expect($put->status)->toBe(200);
    $updated = json_decode($put->body, true)['ticket'];
    expect($updated['status'])->toBe('resolved');
    expect($updated['admin_notes'])->toBe('fixed');

    // Non-admin cannot triage
    expect(supportCall($kernel, 'PUT', "/api/support/tickets/{$id}",
        '{"status":"open"}', $user)->status)->toBe(403);
});

test('admin can toggle mesh peer trust', function () {
    [$kernel, $store] = supportKernel();
    $admin = supportToken($kernel, 'root2@support.dev');
    $user = supportToken($kernel, 'fan2@support.dev');

    // Seed a peer directly
    $store->upsertPeer('peer-1', 'http://peer1.test:3000', 42.0);

    // Non-admin forbidden
    expect(supportCall($kernel, 'PUT', '/api/admin/peers/peer-1/trust',
        '{"trusted":true}', $user)->status)->toBe(403);

    // Unauthenticated
    expect(supportCall($kernel, 'PUT', '/api/admin/peers/peer-1/trust',
        '{"trusted":true}', null)->status)->toBe(401);

    // Admin trusts
    expect(supportCall($kernel, 'PUT', '/api/admin/peers/peer-1/trust',
        '{"trusted":true,"level":80}', $admin)->status)->toBe(200);
    $peer = collect($store->peers())->firstWhere('peer_id', 'peer-1');
    expect((float) $peer['trust_level'])->toBe(80.0);
    expect($peer['trust_source'])->toBe('manual');

    // Admin revokes
    supportCall($kernel, 'PUT', '/api/admin/peers/peer-1/trust',
        '{"trusted":false}', $admin);
    $peer = collect($store->peers())->firstWhere('peer_id', 'peer-1');
    expect((float) $peer['trust_level'])->toBe(0.0);
});
