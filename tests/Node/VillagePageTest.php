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
