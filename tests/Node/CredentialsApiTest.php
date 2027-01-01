<?php

declare(strict_types=1);

use TendrilMesh\Node\Tests\Support\KernelFactory;

function credentialsKernel(): array
{
    [$kernel, $store] = KernelFactory::make('credentials');

    return [$kernel, $store];
}
function credentialsBody($response): array
{
    return json_decode($response->body, true);
}

test('credentials: issue, public verify, expiry, revoke', function () {
    [$kernel, $store] = credentialsKernel();

    // Admin registers first
    $reg = $kernel->handle('POST', '/api/auth/register',
        '{"name":"Root","email":"root@cred.dev","password":"password123"}', 'cred.dev');
    $adminToken = 'Bearer '.json_decode($reg->body, true)['token'];

    $kernel->handle('POST', '/api/users',
        '{"name":"Guide","email":"guide@cred.dev","password":"password123","role":"user"}',
        'cred.dev', [], null, $adminToken);
    $guideLogin = $kernel->handle('POST', '/api/auth/login',
        '{"email":"guide@cred.dev","password":"password123"}', 'cred.dev');
    $guideToken = 'Bearer '.json_decode($guideLogin->body, true)['token'];

    // Non-admin cannot attest for someone else
    $denied = $kernel->handle('POST', '/api/credentials',
        '{"subject":"other@cred.dev","type":"verified_guide"}',
        'cred.dev', [], null, $guideToken);
    expect($denied->status)->toBe(403);

    // Self-attestation works
    $self = $kernel->handle('POST', '/api/credentials',
        '{"subject":"guide@cred.dev","type":"member","payload":{"tier":"gold"}}',
        'cred.dev', [], null, $guideToken);
    expect($self->status)->toBe(201);

    // Admin issues verified credential with expiry
    $issued = $kernel->handle('POST', '/api/credentials',
        json_encode(['subject' => 'guide@cred.dev', 'type' => 'verified_guide',
            'payload' => ['wfr' => 'WFR-123'], 'expires_at' => '2099-01-01 00:00:00']),
        'cred.dev', [], null, $adminToken);
    expect($issued->status)->toBe(201);
    $cid = credentialsBody($issued)['credential']['id'];

    // Public verify endpoint (no auth)
    $verify = credentialsBody($kernel->handle('GET', '/api/credentials/verify', '', 'cred.dev',
        ['subject' => 'guide@cred.dev', 'type' => 'verified_guide']));
    expect($verify['verified'])->toBeTrue();
    expect($verify['credentials'][0]['payload']['wfr'])->toBe('WFR-123');

    // Wrong type → not verified
    $no = credentialsBody($kernel->handle('GET', '/api/credentials/verify', '', 'cred.dev',
        ['subject' => 'guide@cred.dev', 'type' => 'black_belt']));
    expect($no['verified'])->toBeFalse();

    // Force expiry → verify flips to false (read-time expiry sync)
    $store->db()->exec("UPDATE credentials SET expires_at = datetime('now', '-1 hour') WHERE id = {$cid}");
    $expired = credentialsBody($kernel->handle('GET', '/api/credentials/verify', '', 'cred.dev',
        ['subject' => 'guide@cred.dev', 'type' => 'verified_guide']));
    expect($expired['verified'])->toBeFalse();
    $store->db()->exec("UPDATE credentials SET expires_at = '2099-01-01 00:00:00' WHERE id = {$cid}");

    // Issuer can revoke; verify then false
    $revoke = $kernel->handle('POST', "/api/credentials/{$cid}/revoke",
        '{"reason":"lapsed"}', 'cred.dev', [], null, $adminToken);
    expect($revoke->status)->toBe(200);
    $after = credentialsBody($kernel->handle('GET', '/api/credentials/verify', '', 'cred.dev',
        ['subject' => 'guide@cred.dev', 'type' => 'verified_guide']));
    expect($after['verified'])->toBeFalse();
});
