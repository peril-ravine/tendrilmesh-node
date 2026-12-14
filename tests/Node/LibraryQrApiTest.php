<?php

declare(strict_types=1);

use TendrilMesh\Node\Http\Kernel;
use TendrilMesh\Node\Tests\Support\KernelFactory;

function bmhKernel(): Kernel
{
    [$kernel] = KernelFactory::make('bmh');

    return $kernel;
}

function bmhRegister(Kernel $kernel, string $email): array
{
    $response = $kernel->handle('POST', '/api/auth/register',
        json_encode(['name' => 'Board Member', 'email' => $email, 'password' => 'password123']),
        'bmh.test');

    return json_decode($response->body, true);
}

function bmhToken(Kernel $kernel, string $email): string
{
    $login = $kernel->handle('POST', '/api/auth/login',
        json_encode(['email' => $email, 'password' => 'password123']), 'bmh.test');

    return 'Bearer '.json_decode($login->body, true)['token'];
}

test('library assets list is public and starts empty', function () {
    $kernel = bmhKernel();

    $response = $kernel->handle('GET', '/api/library/assets', '', 'bmh.test');
    $body = json_decode($response->body, true);

    expect($response->status)->toBe(200)
        ->and($body['assets'])->toBeArray()->toBeEmpty();
});

test('library upload requires authentication', function () {
    $kernel = bmhKernel();

    $response = $kernel->handle('POST', '/api/library/upload', '', 'bmh.test', [], null, null, [
        'file' => ['name' => 'a.txt', 'type' => 'text/plain', 'tmp_name' => '/tmp/x', 'error' => UPLOAD_ERR_OK, 'size' => 1],
    ]);
    $body = json_decode($response->body, true);

    expect($response->status)->toBe(401)
        ->and($body['error'])->toContain('Authentication');
});

test('library upload rejects missing file', function () {
    $kernel = bmhKernel();
    $reg = bmhRegister($kernel, 'ed@bmh.test');
    $token = 'Bearer '.$reg['token'];

    $response = $kernel->handle('POST', '/api/library/upload', '', 'bmh.test', [], null, $token, []);
    $body = json_decode($response->body, true);

    expect($response->status)->toBe(422)
        ->and($body['error'])->toContain('file');
});

test('qr endpoint is admin-only and returns svg by default', function () {
    $kernel = bmhKernel();

    // Unauthenticated → 403
    $anon = $kernel->handle('GET', '/api/admin/qr', '', 'bmh.test', ['text' => 'hi']);
    expect($anon->status)->toBe(403);

    // Regular user → 403 (register admin FIRST so reader stays 'user')
    bmhRegister($kernel, 'admin@bmh.test');
    $reg = bmhRegister($kernel, 'reader@bmh.test');
    $userToken = 'Bearer '.$reg['token'];
    $user = $kernel->handle('GET', '/api/admin/qr', '', 'bmh.test', ['text' => 'hi'], null, $userToken);
    expect($user->status)->toBe(403);

    // Admin → SVG bytes
    $adminToken = bmhToken($kernel, 'admin@bmh.test');

    $qr = $kernel->handle('GET', '/api/admin/qr', '', 'bmh.test', ['text' => 'https://bmh-private.com', 'size' => '8'], null, $adminToken);
    expect($qr->status)->toBe(200)
        ->and($qr->contentType)->toContain('svg')
        ->and($qr->body)->toContain('<svg');
});

test('qr endpoint validates text and format', function () {
    $kernel = bmhKernel();
    bmhRegister($kernel, 'admin2@bmh.test');
    $adminToken = bmhToken($kernel, 'admin2@bmh.test');

    $empty = $kernel->handle('GET', '/api/admin/qr', '', 'bmh.test', [], null, $adminToken);
    expect($empty->status)->toBe(422);

    // PNG without GD → clean 422, not a 500
    $png = $kernel->handle('GET', '/api/admin/qr', '', 'bmh.test', ['text' => 'x', 'format' => 'png'], null, $adminToken);
    $body = json_decode($png->body, true);
    expect($png->status)->toBe(422)->and($body['error'])->toContain('QR render failed');
});

test('releases collection feeds the public countdown endpoint', function () {
    $kernel = bmhKernel();
    $reg = bmhRegister($kernel, 'sec@bmh.test');
    $token = 'Bearer '.$reg['token'];

    $kernel->handle('POST', '/api/content/releases',
        '{"title":"Issue 1","date":"2027-01-15"}', 'bmh.test', [], null, $token);

    $list = json_decode($kernel->handle('GET', '/api/content/releases', '', 'bmh.test')->body, true);
    expect($list['items'])->toHaveCount(1)
        ->and($list['items'][0]['title'])->toBe('Issue 1')
        ->and($list['items'][0]['date'])->toBe('2027-01-15');
});
