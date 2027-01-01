<?php

declare(strict_types=1);

use TendrilMesh\Node\Http\Kernel;
use TendrilMesh\Node\Tests\Support\KernelFactory;

function eventsKernel(): array
{
    [$kernel, $store] = KernelFactory::make('events');

    return [$kernel, $store];
}
function eventsCall(Kernel $kernel, string $method, string $path, ?string $body, ?string $token, array $query = []): object
{
    return $kernel->handle($method, $path, $body ?? '', 'events.dev', $query, null, $token);
}

function eventsAdmin(Kernel $kernel): string
{
    $response = $kernel->handle('POST', '/api/auth/register',
        '{"name":"Root","email":"root@events.dev","password":"password123"}', 'events.dev');

    return 'Bearer '.json_decode($response->body, true)['token'];
}

test('venues CRUD and event venue resolution', function () {
    [$kernel, $store] = eventsKernel();
    $token = eventsAdmin($kernel);

    // Venue CRUD
    $create = eventsCall($kernel, 'POST', '/api/admin/venues',
        '{"name":"The Chapel","location":"Portland, OR","address":"123 Main St","rating":5}', $token);
    $venue = json_decode($create->body, true)['venue'];
    expect($create->status)->toBe(201)
        ->and($venue['slug'])->toBe('the-chapel')
        ->and($venue['rating'])->toBe(5);

    // Event content item referencing the venue
    $store->upsert('events', [
        'title' => 'Ravine Live',
        'slug' => 'ravine-live',
        'start_at' => '2027-06-01 20:00:00',
        'venue_slug' => 'the-chapel',
        'status' => 'published',
    ]);

    // Public events list resolves venue
    $list = eventsCall($kernel, 'GET', '/api/events', null, null);
    $events = json_decode($list->body, true)['data'];
    expect($events)->toHaveCount(1)
        ->and($events[0]['venue']['name'])->toBe('The Chapel')
        ->and($events[0]['venue']['address'])->toBe('123 Main St');

    // Single event + upcoming filter
    $one = eventsCall($kernel, 'GET', '/api/events/ravine-live', null, null);
    expect(json_decode($one->body, true)['event']['venue']['slug'])->toBe('the-chapel');
    $upcoming = eventsCall($kernel, 'GET', '/api/events', null, null, ['upcoming' => '1']);
    expect(json_decode($upcoming->body, true)['total'])->toBe(1);

    // Public venue endpoints
    $venues = eventsCall($kernel, 'GET', '/api/venues', null, null);
    expect(json_decode($venues->body, true)['total'])->toBe(1);
    $venueDetail = eventsCall($kernel, 'GET', '/api/venues/the-chapel', null, null);
    expect(json_decode($venueDetail->body, true)['venue']['name'])->toBe('The Chapel');

    // Free-text venue strings survive (no venue_slug → no clobbering)
    $store->upsert('events', [
        'title' => 'Warehouse Show',
        'slug' => 'warehouse-show',
        'venue' => 'The Foundry, Portland OR',
        'status' => 'published',
    ]);
    $warehouse = eventsCall($kernel, 'GET', '/api/events/warehouse-show', null, null);
    $warehousePayload = json_decode($warehouse->body, true)['event'];
    expect($warehousePayload['venue'])->toBe('The Foundry, Portland OR');

    // Draft-status payload hidden from single-event endpoint
    $store->upsert('events', ['title' => 'Secret Show', 'slug' => 'secret', 'status' => 'draft']);
    expect(eventsCall($kernel, 'GET', '/api/events/secret', null, null)->status)->toBe(404);
});

test('venues admin gates', function () {
    [$kernel] = eventsKernel();
    eventsAdmin($kernel);

    expect(eventsCall($kernel, 'GET', '/api/admin/venues', null, null)->status)->toBe(401);

    eventsCall($kernel, 'POST', '/api/auth/register',
        '{"name":"Fan","email":"fan@events.dev","password":"password123"}', 'events.dev');
    $fanLogin = eventsCall($kernel, 'POST', '/api/auth/login',
        '{"email":"fan@events.dev","password":"password123"}', null);
    $fanToken = 'Bearer '.json_decode($fanLogin->body, true)['token'];
    expect(eventsCall($kernel, 'GET', '/api/admin/venues', null, $fanToken)->status)->toBe(403);
});
