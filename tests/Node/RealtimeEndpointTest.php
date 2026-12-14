<?php

declare(strict_types=1);

use TendrilMesh\Node\Http\SiteShell;
use TendrilMesh\Node\Tests\Support\KernelFactory;

it('exposes realtime info publicly', function () {
    [$kernel] = KernelFactory::make('realtime');

    $res = $kernel->handle('GET', '/api/realtime', '', 'realtime.test');
    $body = json_decode($res->body, true);

    expect($res->status)->toBe(200)
        ->and($body)->toHaveKeys(['ws_url', 'site_domain'])
        ->and($body['site_domain'])->toBeString();
});

it('advertises the client-facing host when reverb is loopback', function () {
    $env = $_ENV;
    $_ENV['REVERB_APP_KEY'] = 'test-key';
    $_ENV['REVERB_HOST'] = '127.0.0.1';
    $_ENV['REVERB_PORT'] = '8190';
    $_ENV['REVERB_SCHEME'] = 'http';

    try {
        // LAN client → ws URL carries the LAN host, not loopback.
        $lan = SiteShell::reverbWsUrl('192.168.1.104:3600');
        expect($lan)->toContain('ws://192.168.1.104:8190')
            ->not->toContain('127.0.0.1');

        // Localhost client → loopback stays.
        $local = SiteShell::reverbWsUrl('localhost:3600');
        expect($local)->toContain('ws://127.0.0.1:8190');

        // Explicit non-loopback REVERB_HOST always wins.
        $_ENV['REVERB_HOST'] = 'reverb.example.com';
        $prod = SiteShell::reverbWsUrl('192.168.1.104:3600');
        expect($prod)->toContain('ws://reverb.example.com:8190');
    } finally {
        $_ENV = $env;
    }
});
