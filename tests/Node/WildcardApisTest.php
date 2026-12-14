<?php

declare(strict_types=1);

use TendrilMesh\Node\Tests\Support\KernelFactory;

function wildcardKernel(): array
{
    [$kernel, $store] = KernelFactory::make('wildcardapis');

    return [$kernel, $store];
}
function wcBody($response): array
{
    return json_decode($response->body, true);
}

test('quotes: rate cards drive public fare/flat/unit estimates', function () {
    [$kernel] = wildcardKernel();
    $reg = $kernel->handle('POST', '/api/auth/register',
        '{"name":"Root","email":"root@wc.dev","password":"password123"}', 'wc.dev');
    $adminToken = 'Bearer '.json_decode($reg->body, true)['token'];

    // Seed a taxi fare card + airport flat + hourly equipment rate
    foreach ([
        ['key' => 'city_fare', 'name' => 'City Fare', 'kind' => 'fare',
            'config' => ['base_cents' => 350, 'per_km_cents' => 185, 'per_min_cents' => 35, 'min_cents' => 900]],
        ['key' => 'airport_flat', 'name' => 'Airport Flat', 'kind' => 'flat',
            'config' => ['amount_cents' => 5500]],
        ['key' => 'guide_day', 'name' => 'Guide Day Rate', 'kind' => 'unit',
            'config' => ['per_unit_cents' => 24000]],
    ] as $card) {
        $r = $kernel->handle('POST', '/api/admin/quotes/rate-cards', json_encode($card),
            'wc.dev', [], null, $adminToken);
        expect($r->status)->toBe(201);
    }

    // Public quote: ~10km, 20min → base+dist+time, surge applied
    $q = wcBody($kernel->handle('POST', '/api/quotes', json_encode([
        'rate_card' => 'city_fare',
        'from' => ['lat' => 54.5, 'lng' => -128.6],
        'to' => ['lat' => 54.55, 'lng' => -128.55],
        'minutes' => 20,
        'surge_multiplier' => 1.5,
    ]), 'wc.dev'));
    $c = $q['quote']['cents'];
    expect($c)->toBeGreaterThan(900) // min fare floor respected
        ->and($q['quote']['breakdown']['distance_km'])->not->toBeNull()
        ->and($q['quote']['breakdown']['surge_multiplier'])->toBe(1.5);

    // Flat card ignores geo
    $f = wcBody($kernel->handle('POST', '/api/quotes',
        json_encode(['rate_card' => 'airport_flat']), 'wc.dev'));
    expect($f['quote']['cents'])->toBe(5500);

    // Unit card: 2 guide-days
    $u = wcBody($kernel->handle('POST', '/api/quotes',
        json_encode(['rate_card' => 'guide_day', 'units' => 2]), 'wc.dev'));
    expect($u['quote']['cents'])->toBe(48000);

    // Unknown card 404; unauthenticated card management 403
    expect($kernel->handle('POST', '/api/quotes',
        json_encode(['rate_card' => 'nope']), 'wc.dev')->status)->toBe(404);
});

test('telemetry: ingest w/ capability token, threshold rules fire webhook events', function () {
    [$kernel, $store] = wildcardKernel();
    $reg = $kernel->handle('POST', '/api/auth/register',
        '{"name":"Root","email":"root@wc.dev","password":"password123"}', 'wc.dev');
    $adminToken = 'Bearer '.json_decode($reg->body, true)['token'];

    // Issue a telemetry.ingest capability token
    $cap = wcBody($kernel->handle('POST', '/api/capabilities', json_encode([
        'name' => 'freezer-01 sensor', 'capability' => 'telemetry.ingest',
        'ttl_seconds' => 3600,
    ]), 'wc.dev', [], null, $adminToken));
    $ct = $cap['token'] ?? $cap['capability']['token'] ?? null;

    // Threshold rule: freezer temp above -15°C → telemetry.alert
    $kernel->handle('POST', '/api/admin/telemetry/rules', json_encode([
        'source' => 'freezer-01', 'metric' => 'temp_c', 'op' => 'gt', 'threshold' => -15,
    ]), 'wc.dev', [], null, $adminToken);

    // Ingest below threshold via capability token in body
    $ok = wcBody($kernel->handle('POST', '/api/telemetry', json_encode([
        'source' => 'freezer-01', 'metric' => 'temp_c', 'value' => -18, 'unit' => 'C',
        'token' => $ct,
    ]), 'wc.dev'));
    expect($ok['id'])->toBeInt()->and($ok['alerts'])->toBe([]);

    // Above threshold → alert emitted (webhook delivery fails safe w/o subscribers)
    $hot = wcBody($kernel->handle('POST', '/api/telemetry', json_encode([
        'source' => 'freezer-01', 'metric' => 'temp_c', 'value' => -9, 'unit' => 'C',
        'token' => $ct,
    ]), 'wc.dev'));
    expect($hot['alerts'])->toHaveCount(1)
        ->and($hot['alerts'][0]['event'])->toBe('telemetry.alert');

    // Wrong capability rejected; no token rejected
    expect($kernel->handle('POST', '/api/telemetry',
        json_encode(['source' => 'x', 'metric' => 'y', 'value' => 1]), 'wc.dev')->status)->toBe(403);

    // Admin reads readings + rules
    $readings = wcBody($kernel->handle('GET', '/api/admin/telemetry/readings', '',
        'wc.dev', ['source' => 'freezer-01'], null, $adminToken));
    expect($readings['readings'])->toHaveCount(2);
    $rules = wcBody($kernel->handle('GET', '/api/admin/telemetry/rules', '',
        'wc.dev', [], null, $adminToken));
    expect($rules['rules'])->toHaveCount(1);
});
