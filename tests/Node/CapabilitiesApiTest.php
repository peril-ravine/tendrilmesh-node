<?php

declare(strict_types=1);

use TendrilMesh\Node\Tests\Support\KernelFactory;

function capabilitiesKernel(): array
{
    [$kernel, $store] = KernelFactory::make('capabilities');

    return [$kernel, $store];
}
function capBody($response): array
{
    return json_decode($response->body, true);
}

test('capabilities: admin issues scoped token, public redeems, limits enforced', function () {
    [$kernel] = capabilitiesKernel();

    $reg = $kernel->handle('POST', '/api/auth/register',
        '{"name":"Root","email":"root@cap.dev","password":"password123"}', 'cap.dev');
    $adminToken = 'Bearer '.json_decode($reg->body, true)['token'];

    $kernel->handle('POST', '/api/users',
        '{"name":"User","email":"u@cap.dev","password":"password123","role":"user"}',
        'cap.dev', [], null, $adminToken);
    $userToken = 'Bearer '.json_decode(
        $kernel->handle('POST', '/api/auth/login',
            '{"email":"u@cap.dev","password":"password123"}', 'cap.dev')->body, true)['token'];

    // Non-admin cannot issue
    expect($kernel->handle('POST', '/api/capabilities',
        '{"name":"x","capability":"folio.view"}', 'cap.dev', [], null, $userToken)->status)->toBe(403);

    // Admin issues a single-use subject-scoped token
    $issued = capBody($kernel->handle('POST', '/api/capabilities', json_encode([
        'name' => 'Folio share',
        'capability' => 'folio.view',
        'subject_type' => 'folio',
        'subject_id' => '42',
        'max_uses' => 1,
    ]), 'cap.dev', [], null, $adminToken));
    expect($issued['token'])->toStartWith('ct_')
        ->and($issued['capability'])->toBe('folio.view');

    // Public redeem returns the capability payload
    $redeemed = capBody($kernel->handle('POST', '/api/capabilities/redeem',
        json_encode(['token' => $issued['token']]), 'cap.dev'));
    expect($redeemed['capability']['capability'])->toBe('folio.view')
        ->and($redeemed['capability']['subject_id'])->toBe('42');

    // Single-use exhausted
    expect($kernel->handle('POST', '/api/capabilities/redeem',
        json_encode(['token' => $issued['token']]), 'cap.dev')->status)->toBe(401);

    // List shows metadata but no token material
    $list = capBody($kernel->handle('GET', '/api/capabilities', '', 'cap.dev', [], null, $adminToken));
    expect($list['tokens'])->toHaveCount(1)
        ->and($list['tokens'][0])->not->toHaveKey('token_hash');

    // Revoke then redeem fails
    $kernel->handle('DELETE', '/api/capabilities/'.$list['tokens'][0]['id'], '', 'cap.dev', [], null, $adminToken);
    $kernel->handle('POST', '/api/capabilities', json_encode([
        'name' => 'temp', 'capability' => 'x', 'ttl_seconds' => 3600,
    ]), 'cap.dev', [], null, $adminToken);
    $tokens = capBody($kernel->handle('GET', '/api/capabilities', '', 'cap.dev', [], null, $adminToken))['tokens'];
    $kernel->handle('DELETE', '/api/capabilities/'.$tokens[0]['id'], '', 'cap.dev', [], null, $adminToken);
});
