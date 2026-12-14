<?php

declare(strict_types=1);

use TendrilMesh\Node\Http\Kernel;
use TendrilMesh\Node\Tests\Support\KernelFactory;

function mediaKernel(): array
{
    [$kernel, $store] = KernelFactory::make('media');

    return [$kernel, $store];
}
function mediaRegister(Kernel $kernel, string $email): array
{
    $response = $kernel->handle('POST', '/api/auth/register',
        json_encode(['name' => ucfirst(explode('@', $email)[0]), 'email' => $email, 'password' => 'password123']),
        'media.dev');

    return json_decode($response->body, true);
}

function mediaToken(Kernel $kernel, string $email): string
{
    $login = $kernel->handle('POST', '/api/auth/login',
        json_encode(['email' => $email, 'password' => 'password123']), 'media.dev');

    return 'Bearer '.json_decode($login->body, true)['token'];
}

function mediaBody($response): array
{
    return json_decode($response->body, true) ?? [];
}

test('media assets + timestamped markers with resolve rights', function () {
    [$kernel] = mediaKernel();
    $admin = mediaRegister($kernel, 'director@media.dev');
    $adminToken = 'Bearer '.$admin['token'];
    $kernel->handle('POST', '/api/users',
        '{"name":"Reviewer","email":"rev@media.dev","password":"password123","role":"user"}',
        'media.dev', [], null, $adminToken);
    $revToken = mediaToken($kernel, 'rev@media.dev');

    // Register a video asset
    $asset = mediaBody($kernel->handle('POST', '/api/media/assets',
        json_encode(['title' => 'Rough Cut', 'kind' => 'video', 'path' => '/media/rc.mp4', 'duration_sec' => 600]),
        'media.dev', [], null, $adminToken));
    $mid = $asset['asset']['id'];
    expect($mid)->not->toBeNull();

    // Public listing
    $list = mediaBody($kernel->handle('GET', '/api/media/assets', '', 'media.dev'));
    expect($list['assets'])->toHaveCount(1);

    // Reviewer drops two timestamped notes
    mediaBody($kernel->handle('POST', "/api/media/assets/{$mid}/markers",
        '{"timestamp_sec":42,"body":"Cut the intro"}', 'media.dev', [], null, $revToken));
    $m2 = mediaBody($kernel->handle('POST', "/api/media/assets/{$mid}/markers",
        '{"timestamp_sec":130,"body":"Audio hot"}', 'media.dev', [], null, $revToken));

    // Detail includes markers
    $detail = mediaBody($kernel->handle('GET', "/api/media/assets/{$mid}", '', 'media.dev'));
    expect($detail['markers'])->toHaveCount(2);

    // Reviewer can resolve own marker
    $res = $kernel->handle('PATCH', "/api/media/markers/{$m2['marker']['id']}",
        '{"resolved":true}', 'media.dev', [], null, $revToken);
    expect($res->status)->toBe(200);

    // Unresolved filter
    $unres = mediaBody($kernel->handle('GET', "/api/media/assets/{$mid}/markers", '', 'media.dev', ['unresolved' => '1']));
    expect($unres['markers'])->toHaveCount(1);

    // Bad marker input rejected
    expect($kernel->handle('POST', "/api/media/assets/{$mid}/markers",
        '{"timestamp_sec":-1,"body":"x"}', 'media.dev', [], null, $revToken)->status)->toBe(422);
});
