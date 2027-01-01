<?php

declare(strict_types=1);

use TendrilMesh\Node\Tests\Support\KernelFactory;

test('rate limiter blocks repeated writes from one ip', function () {
    [$kernel] = KernelFactory::make('ratelimit');

    $ip = '203.0.113.10';
    $statuses = [];
    // Booking appointments: 10 per 5 minutes per IP.
    for ($i = 0; $i < 11; $i++) {
        $r = $kernel->handle('POST', '/api/booking/appointments', '{}',
            'ratelimit.test', [], null, null, [], $ip);
        $statuses[] = $r->status;
    }
    expect($statuses)->toContain(429)
        ->and(end($statuses))->toBe(429);

    // A different IP is unaffected.
    $other = $kernel->handle('POST', '/api/booking/appointments', '{}',
        'ratelimit.test', [], null, null, [], '203.0.113.11');
    expect($other->status)->not->toBe(429);

    // Requests without an IP are not limited.
    $noIp = $kernel->handle('POST', '/api/booking/appointments', '{}',
        'ratelimit.test');
    expect($noIp->status)->not->toBe(429);
});

test('rate limiter leaves normal traffic alone', function () {
    [$kernel] = KernelFactory::make('ratelimit2');

    // A handful of GETs and one auth call stay under every threshold.
    for ($i = 0; $i < 5; $i++) {
        $r = $kernel->handle('GET', '/api/village/info', '',
            'ratelimit2.test', [], null, null, [], '198.51.100.7');
        expect($r->status)->not->toBe(429);
    }
});
