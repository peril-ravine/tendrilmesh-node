<?php

declare(strict_types=1);

use Trellis\Node\Tests\Support\KernelFactory;

function villageDefPath(string $tag): string
{
    return sys_get_temp_dir()."/trellis-node-{$tag}-site-".getmypid()
        ."/site-definitions/{$tag}.test.json";
}

it('serves a default /village page when the site opts in', function () {
    [$kernel, , , $config] = KernelFactory::make('vil');
    file_put_contents(villageDefPath('vil'), json_encode([
        'site' => ['title' => 'Vil Site'],
        'village' => true,
        'pages' => [],
    ]));

    $res = $kernel->handle('GET', '/api/rendering-config', '', 'vil.test',
        ['route' => '/village']);
    $body = json_decode($res->body, true);

    expect($res->status)->toBe(200)
        ->and($body['page']['route'])->toBe('/village')
        ->and(collect($body['sections'])->pluck('type')->all())
        ->toContain('villageScene');
});

it('does not inject /village without the opt-in flag', function () {
    [$kernel] = KernelFactory::make('novil');

    $res = $kernel->handle('GET', '/api/rendering-config', '', 'novil.test',
        ['route' => '/village']);

    expect($res->status)->toBe(404);
});

it('keeps a site-defined /village page untouched', function () {
    [$kernel] = KernelFactory::make('ownvil');
    file_put_contents(villageDefPath('ownvil'), json_encode([
        'site' => ['title' => 'Own Site'],
        'village' => true,
        'pages' => [[
            'slug' => 'village', 'title' => 'Custom Village',
            'route' => '/village',
            'sections' => [['id' => 's', 'type' => 'body', 'content' => ['html' => 'custom']]],
        ]],
    ]));

    $res = $kernel->handle('GET', '/api/rendering-config', '', 'ownvil.test',
        ['route' => '/village']);
    $body = json_decode($res->body, true);

    expect($res->status)->toBe(200)
        ->and($body['page']['title'])->toBe('Custom Village')
        ->and($body['sections'])->toHaveCount(1);
});

it('adds the village tab to a curated OPA views list', function () {
    [$kernel] = KernelFactory::make('viltab');
    file_put_contents(villageDefPath('viltab'), json_encode([
        'site' => ['title' => 'Tab Site'],
        'village' => true,
        'dashboard' => ['opa' => ['views' => ['overview', 'site']]],
        'pages' => [],
    ]));

    $res = $kernel->handle('GET', '/api/site-config', '', 'viltab.test');
    $body = json_decode($res->body, true);

    expect($res->status)->toBe(200)
        ->and($body['dashboard']['opa']['views'])->toContain('village');
});

it('leaves curated views alone without the village flag', function () {
    [$kernel] = KernelFactory::make('noviltab');
    file_put_contents(villageDefPath('noviltab'), json_encode([
        'site' => ['title' => 'NoTab Site'],
        'dashboard' => ['opa' => ['views' => ['overview', 'site']]],
        'pages' => [],
    ]));

    $res = $kernel->handle('GET', '/api/site-config', '', 'noviltab.test');
    $body = json_decode($res->body, true);

    expect($body['dashboard']['opa']['views'])->toBe(['overview', 'site']);
});
