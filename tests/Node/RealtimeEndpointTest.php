<?php

declare(strict_types=1);

use Trellis\Node\Tests\Support\KernelFactory;

it('exposes realtime info publicly', function () {
    [$kernel] = KernelFactory::make('realtime');

    $res = $kernel->handle('GET', '/api/realtime', '', 'realtime.test');
    $body = json_decode($res->body, true);

    expect($res->status)->toBe(200)
        ->and($body)->toHaveKeys(['ws_url', 'site_domain'])
        ->and($body['site_domain'])->toBeString();
});
