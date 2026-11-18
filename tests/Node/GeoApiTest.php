<?php

declare(strict_types=1);

use Trellis\Node\Tests\Support\KernelFactory;

function geoKernel(): array
{
    [$kernel, $store] = KernelFactory::make('geo');

    return [$kernel, $store];
}
function geoBody($response): array
{
    return json_decode($response->body, true);
}

test('geo: features CRUD + near zone matching', function () {
    [$kernel] = geoKernel();

    $reg = $kernel->handle('POST', '/api/auth/register',
        '{"name":"Mapper","email":"map@geo.dev","password":"password123"}', 'geo.dev');
    $token = 'Bearer '.json_decode($reg->body, true)['token'];

    // Auth required to create
    expect($kernel->handle('POST', '/api/geo/features',
        '{"kind":"point","geojson":{"type":"Point","coordinates":[-128.6,54.5]}}',
        'geo.dev')->status)->toBe(401);

    // Pickup zone polygon covering Prince Rupert area
    $zone = geoBody($kernel->handle('POST', '/api/geo/features',
        json_encode(['collection' => 'delivery', 'kind' => 'zone', 'properties' => ['name' => 'Rupert Core'],
            'geojson' => ['type' => 'Polygon', 'coordinates' => [[
                [-128.65, 54.45], [-128.55, 54.45], [-128.55, 54.55], [-128.65, 54.55], [-128.65, 54.45],
            ]]]]),
        'geo.dev', [], null, $token));
    $zoneId = $zone['feature']['id'];
    expect($zoneId)->not->toBeNull();

    // Point feature outside the zone
    geoBody($kernel->handle('POST', '/api/geo/features',
        '{"collection":"pois","kind":"point","geojson":{"type":"Point","coordinates":[-128.7,54.6]}}',
        'geo.dev', [], null, $token));

    // Inside polygon → contains match
    $near = geoBody($kernel->handle('GET', '/api/geo/near', '', 'geo.dev',
        ['lat' => '54.5', 'lng' => '-128.6', 'radius_km' => '5', 'collection' => 'delivery']));
    expect($near['features'])->toHaveCount(1);
    expect($near['features'][0]['match']['relation'])->toBe('contains');

    // Outside polygon, near point → near match
    $near2 = geoBody($kernel->handle('GET', '/api/geo/near', '', 'geo.dev',
        ['lat' => '54.6', 'lng' => '-128.7', 'radius_km' => '2', 'collection' => 'pois']));
    expect($near2['features'])->toHaveCount(1);
    expect($near2['features'][0]['match']['relation'])->toBe('near');

    // Far away → no match
    $far = geoBody($kernel->handle('GET', '/api/geo/near', '', 'geo.dev',
        ['lat' => '0', 'lng' => '0', 'radius_km' => '1', 'collection' => 'pois']));
    expect($far['features'])->toHaveCount(0);

    // Bad coords rejected
    expect($kernel->handle('GET', '/api/geo/near', '', 'geo.dev',
        ['lat' => 'abc', 'lng' => '0'])->status)->toBe(422);
});
