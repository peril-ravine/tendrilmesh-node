<?php

declare(strict_types=1);

use TendrilMesh\Node\Tests\Support\KernelFactory;

function manifestsKernel(): array
{
    [$kernel, $store] = KernelFactory::make('manifests');

    return [$kernel, $store];
}
function mfBody($response): array
{
    return json_decode($response->body, true);
}

test('manifests: create, weigh entries, enforce payload/seats, lock, centroid', function () {
    [$kernel, $store] = manifestsKernel();

    $reg = $kernel->handle('POST', '/api/auth/register',
        '{"name":"Root","email":"root@mf.dev","password":"password123"}', 'mf.dev');
    $adminToken = 'Bearer '.json_decode($reg->body, true)['token'];

    $kernel->handle('POST', '/api/users',
        '{"name":"U","email":"u@mf.dev","password":"password123","role":"user"}',
        'mf.dev', [], null, $adminToken);
    $userToken = 'Bearer '.json_decode(
        $kernel->handle('POST', '/api/auth/login',
            '{"email":"u@mf.dev","password":"password123"}', 'mf.dev')->body, true)['token'];

    expect($kernel->handle('POST', '/api/manifests',
        json_encode(['name' => 'H-60 seat 4', 'max_payload_kg' => 500]),
        'mf.dev', [], null, $userToken)->status)->toBe(403);

    $created = json_decode($kernel->handle('POST', '/api/manifests', json_encode([
        'name' => 'H-60 seat 4', 'kind' => 'aircraft',
        'max_payload_kg' => 500, 'max_entries' => 4,
    ]), 'mf.dev', [], null, $adminToken)->body, true);
    $id = $created['manifest']['id'];
    expect($id)->toBeInt();

    // Two passengers + gear with moment arms
    foreach ([
        ['label' => 'Guide', 'kind' => 'passenger', 'weight_kg' => 80, 'moment_arm' => -1.2],
        ['label' => 'Guest 1', 'kind' => 'passenger', 'weight_kg' => 75, 'moment_arm' => 0.4],
        ['label' => 'Gear sled', 'kind' => 'cargo', 'weight_kg' => 120, 'moment_arm' => 1.8],
    ] as $e) {
        $r = json_decode($kernel->handle('POST', "/api/manifests/{$id}/entries",
            json_encode($e), 'mf.dev', [], null, $adminToken)->body, true);
        expect($r['summary']['balanced'])->toBeTrue();
    }

    $show = json_decode($kernel->handle('GET', "/api/manifests/{$id}", '', 'mf.dev')->body, true);
    expect($show['summary']['total_weight_kg'])->toBe(275)
        ->and($show['summary']['entry_count'])->toBe(3)
        ->and($show['summary']['centroid'])->not->toBeNull()
        ->and($show['entries'])->toHaveCount(3);

    // Payload overflow rejected
    $over = $kernel->handle('POST', "/api/manifests/{$id}/entries",
        json_encode(['label' => 'Too heavy', 'weight_kg' => 300]),
        'mf.dev', [], null, $adminToken);
    expect($over->status)->toBe(422);

    // Seat limit enforced
    $fourth = json_decode($kernel->handle('POST', "/api/manifests/{$id}/entries",
        json_encode(['label' => 'Guest 2', 'weight_kg' => 70]), 'mf.dev', [], null, $adminToken)->body, true);
    expect($fourth['entry']['id'])->toBeInt();
    $fifth = $kernel->handle('POST', "/api/manifests/{$id}/entries",
        json_encode(['label' => 'Guest 3', 'weight_kg' => 60]),
        'mf.dev', [], null, $adminToken);
    expect($fifth->status)->toBe(409);

    // Lock blocks further entries
    $kernel->handle('POST', "/api/manifests/{$id}/status",
        json_encode(['status' => 'locked']), 'mf.dev', [], null, $adminToken);
    $locked = $kernel->handle('POST', "/api/manifests/{$id}/entries",
        json_encode(['label' => 'Late', 'weight_kg' => 10]),
        'mf.dev', [], null, $adminToken);
    expect($locked->status)->toBe(409);

    // Public list works unauthenticated
    $list = json_decode($kernel->handle('GET', '/api/manifests', '', 'mf.dev')->body, true);
    expect($list['manifests'])->toHaveCount(1)
        ->and($list['manifests'][0]['status'])->toBe('locked');
});
