<?php

declare(strict_types=1);

use TendrilMesh\Node\Http\Kernel;
use TendrilMesh\Node\Tests\Support\KernelFactory;

function schedKernel(): array
{
    [$kernel, $store] = KernelFactory::make('scheduling');

    return [$kernel, $store];
}
function schedRegister(Kernel $kernel, string $email): array
{
    $response = $kernel->handle('POST', '/api/auth/register',
        json_encode(['name' => ucfirst(explode('@', $email)[0]), 'email' => $email, 'password' => 'password123']),
        'sched.dev');

    return json_decode($response->body, true);
}

function schedToken(Kernel $kernel, string $email): string
{
    $login = $kernel->handle('POST', '/api/auth/login',
        json_encode(['email' => $email, 'password' => 'password123']), 'sched.dev');

    return 'Bearer '.json_decode($login->body, true)['token'];
}

function schedBody($response): array
{
    return json_decode($response->body, true) ?? [];
}

test('asset admin requires admin or scheduler permission', function () {
    [$kernel] = schedKernel();
    $admin = schedRegister($kernel, 'boss@sched.dev');
    $adminToken = 'Bearer '.$admin['token'];

    // Unauthenticated
    expect($kernel->handle('GET', '/api/schedule/assets', '', 'sched.dev')->status)->toBe(401);

    // Plain user cannot create assets
    $create = $kernel->handle('POST', '/api/users',
        '{"name":"Tech","email":"tech@sched.dev","password":"password123","role":"user"}',
        'sched.dev', [], null, $adminToken);
    $techId = json_decode($create->body, true)['id'];
    $userToken = schedToken($kernel, 'tech@sched.dev');
    $deny = $kernel->handle('POST', '/api/schedule/assets',
        '{"key":"mill","name":"Mill"}', 'sched.dev', [], null, $userToken);
    expect($deny->status)->toBe(403);

    // Grant scheduler permission → allowed
    $kernel->handle('PUT', "/api/users/{$techId}/permissions",
        '{"permissions":["scheduler"]}', 'sched.dev', [], null, $adminToken);
    $ok = $kernel->handle('POST', '/api/schedule/assets',
        '{"key":"mill","name":"Mill","buffer_min":15}', 'sched.dev', [], null, $userToken);
    expect($ok->status)->toBe(200);
});

test('serialized bookings: conflicts, buffer, reschedule, availability', function () {
    [$kernel] = schedKernel();
    $admin = schedRegister($kernel, 'boss@sched.dev');
    $adminToken = 'Bearer '.$admin['token'];

    $kernel->handle('POST', '/api/schedule/assets',
        '{"key":"cnc","name":"CNC Router","buffer_min":30}', 'sched.dev', [], null, $adminToken);

    // First booking 10:00–11:00
    $b1 = schedBody($kernel->handle('POST', '/api/schedule/bookings',
        '{"asset":"cnc","starts_at":"2026-03-02T10:00:00Z","ends_at":"2026-03-02T11:00:00Z","ref_type":"job","ref_id":"J-1"}',
        'sched.dev', [], null, $adminToken));
    expect($b1['id'] ?? null)->not->toBeNull();

    // Overlapping booking rejected
    $conflict = $kernel->handle('POST', '/api/schedule/bookings',
        '{"asset":"cnc","starts_at":"2026-03-02T10:30:00Z","ends_at":"2026-03-02T11:30:00Z"}',
        'sched.dev', [], null, $adminToken);
    expect($conflict->status)->toBe(409);

    // Buffer-padded conflict: 11:15 start is inside 30-min buffer → rejected
    $buffered = $kernel->handle('POST', '/api/schedule/bookings',
        '{"asset":"cnc","starts_at":"2026-03-02T11:15:00Z","ends_at":"2026-03-02T12:00:00Z"}',
        'sched.dev', [], null, $adminToken);
    expect($buffered->status)->toBe(409);

    // After buffer (11:30+) OK
    $b2 = schedBody($kernel->handle('POST', '/api/schedule/bookings',
        '{"asset":"cnc","starts_at":"2026-03-02T11:30:00Z","ends_at":"2026-03-02T12:30:00Z"}',
        'sched.dev', [], null, $adminToken));
    expect($b2['id'] ?? null)->not->toBeNull();

    // Reschedule b2 into b1's window → conflict
    $assetId = schedBody($kernel->handle('GET', '/api/schedule/assets', '', 'sched.dev', [], null, $adminToken))['assets'][0]['id'];
    $resched = $kernel->handle('PATCH', "/api/schedule/bookings/{$b2['id']}",
        '{"starts_at":"2026-03-02T10:45:00Z","ends_at":"2026-03-02T11:45:00Z"}',
        'sched.dev', [], null, $adminToken);
    expect($resched->status)->toBe(409);

    // Cancel frees the slot
    expect($kernel->handle('DELETE', "/api/schedule/bookings/{$b2['id']}", '', 'sched.dev', [], null, $adminToken)->status)->toBe(200);
    $rebook = schedBody($kernel->handle('POST', '/api/schedule/bookings',
        json_encode(['asset_id' => $assetId, 'starts_at' => '2026-03-02T11:45:00Z', 'ends_at' => '2026-03-02T12:30:00Z']),
        'sched.dev', [], null, $adminToken));
    expect($rebook['id'] ?? null)->not->toBeNull();

    // Availability shows gaps minus padded bookings
    $avail = schedBody($kernel->handle('GET', '/api/schedule/availability', '', 'sched.dev',
        ['asset_id' => $assetId, 'from' => '2026-03-02T09:00:00Z', 'to' => '2026-03-02T14:00:00Z'],
        null, $adminToken));
    $free = $avail['free'] ?? [];
    // Busy 09:30–11:30 (booking 10-11 + 30m buffer both sides overlaps)
    // and 11:00–13:00 (11:15-12:00 + buffer). Expect first free to start ≥13:00
    // or a gap before 09:30.
    expect($avail['buffer_min'])->toBe(30);
    $firstFreeEnd = null;
    foreach ($free as $w) {
        if (($w['to'] ?? '') > '2026-03-02T13:00:00+00:00') {
            $firstFreeEnd = $w;
            break;
        }
    }
    expect($firstFreeEnd)->not->toBeNull();
});

test('non-holder cannot modify another users booking; shifts roster works', function () {
    [$kernel] = schedKernel();
    $admin = schedRegister($kernel, 'boss@sched.dev');
    $adminToken = 'Bearer '.$admin['token'];
    $kernel->handle('POST', '/api/schedule/assets',
        '{"key":"kiln","name":"Kiln"}', 'sched.dev', [], null, $adminToken);

    $kernel->handle('POST', '/api/users',
        '{"name":"A","email":"a@sched.dev","password":"password123","role":"user"}',
        'sched.dev', [], null, $adminToken);
    $kernel->handle('POST', '/api/users',
        '{"name":"B","email":"b@sched.dev","password":"password123","role":"user"}',
        'sched.dev', [], null, $adminToken);
    $tokenA = schedToken($kernel, 'a@sched.dev');
    $tokenB = schedToken($kernel, 'b@sched.dev');

    $booking = schedBody($kernel->handle('POST', '/api/schedule/bookings',
        '{"asset":"kiln","starts_at":"2026-03-03T09:00:00Z","ends_at":"2026-03-03T10:00:00Z"}',
        'sched.dev', [], null, $tokenA));
    expect($booking['id'] ?? null)->not->toBeNull();

    // B cannot cancel A's booking
    expect($kernel->handle('DELETE', "/api/schedule/bookings/{$booking['id']}", '', 'sched.dev', [], null, $tokenB)->status)->toBe(403);
    // A can
    expect($kernel->handle('DELETE', "/api/schedule/bookings/{$booking['id']}", '', 'sched.dev', [], null, $tokenA)->status)->toBe(200);

    // Shifts: user rosters self only
    $shift = schedBody($kernel->handle('POST', '/api/schedule/shifts',
        '{"starts_at":"2026-03-03T08:00:00Z","ends_at":"2026-03-03T16:00:00Z","role":"clerk"}',
        'sched.dev', [], null, $tokenA));
    expect($shift['id'] ?? null)->not->toBeNull();
    $roster = schedBody($kernel->handle('GET', '/api/schedule/shifts', '', 'sched.dev',
        ['from' => '2026-03-01', 'to' => '2026-03-10'], null, $adminToken));
    expect($roster['shifts'])->toHaveCount(1);

    // B cannot delete A's shift; A can
    expect($kernel->handle('DELETE', "/api/schedule/shifts/{$shift['id']}", '', 'sched.dev', [], null, $tokenB)->status)->toBe(403);
    expect($kernel->handle('DELETE', "/api/schedule/shifts/{$shift['id']}", '', 'sched.dev', [], null, $tokenA)->status)->toBe(200);
});

test('group bookings: atomic multi-asset lock (constraint scheduling)', function () {
    [$kernel] = schedKernel();
    $admin = schedRegister($kernel, 'mgr@clinic.dev');
    $adminToken = 'Bearer '.$admin['token'];

    // Triple-lock assets: operatory room + provider + xray suite
    foreach ([
        ['key' => 'op3', 'name' => 'Operatory 3'],
        ['key' => 'dentist.k', 'name' => 'Dr. K'],
        ['key' => 'xray.a', 'name' => 'X-Ray Suite A'],
    ] as $a) {
        $kernel->handle('POST', '/api/schedule/assets',
            json_encode($a), 'sched.dev', [], null, $adminToken);
    }

    // Atomic triple booking
    $group = schedBody($kernel->handle('POST', '/api/schedule/bookings', json_encode([
        'assets' => ['op3', 'dentist.k', 'xray.a'],
        'starts_at' => '2026-03-02T09:00:00Z',
        'ends_at' => '2026-03-02T09:30:00Z',
        'ref_type' => 'appointment', 'ref_id' => 'APT-1',
        'note' => 'hygiene + dentist check',
    ]), 'sched.dev', [], null, $adminToken));
    expect($group['group_id'] ?? null)->not->toBeNull()
        ->and($group['bookings'])->toHaveCount(3);

    // Any single asset conflicting → whole group rejected
    $kernel->handle('POST', '/api/schedule/bookings', json_encode([
        'asset' => 'op3', 'starts_at' => '2026-03-02T10:00:00Z', 'ends_at' => '2026-03-02T10:30:00Z',
    ]), 'sched.dev', [], null, $adminToken);
    $clash = $kernel->handle('POST', '/api/schedule/bookings', json_encode([
        'assets' => ['op3', 'dentist.k', 'xray.a'],
        'starts_at' => '2026-03-02T09:15:00Z',
        'ends_at' => '2026-03-02T09:45:00Z',
    ]), 'sched.dev', [], null, $adminToken);
    expect($clash->status)->toBe(409);

    // Verify no partial bookings leaked: only the direct op3 booking exists in window
    $list = schedBody($kernel->handle('GET', '/api/schedule/bookings', '', 'sched.dev',
        [], null, $adminToken));
    // 3 group bookings + 1 direct op3 booking; the rejected clash added none
    expect($list['bookings'])->toHaveCount(4)
        ->and(array_sum(array_map(fn ($b) => $b['group_id'] !== null ? 1 : 0, $list['bookings'])))->toBe(3);
});

test('solve: finds valid resource combination across pools', function () {
    [$kernel] = schedKernel();
    $admin = schedRegister($kernel, 'ops@lodge.dev');
    $adminToken = 'Bearer '.$admin['token'];

    // Pools: 3 cabins, 2 guides, 4 heli seats
    foreach (['cabin-1', 'cabin-2', 'cabin-3'] as $k) {
        $kernel->handle('POST', '/api/schedule/assets', json_encode(['key' => $k, 'name' => $k]), 'sched.dev', [], null, $adminToken);
    }
    foreach (['guide-a', 'guide-b'] as $k) {
        $kernel->handle('POST', '/api/schedule/assets', json_encode(['key' => $k, 'name' => $k]), 'sched.dev', [], null, $adminToken);
    }
    foreach (['seat-1', 'seat-2', 'seat-3', 'seat-4'] as $k) {
        $kernel->handle('POST', '/api/schedule/assets', json_encode(['key' => $k, 'name' => $k]), 'sched.dev', [], null, $adminToken);
    }

    // Book guide-a and cabin-1 in the target window
    $kernel->handle('POST', '/api/schedule/bookings', json_encode([
        'assets' => ['guide-a', 'cabin-1'],
        'starts_at' => '2026-03-02T10:00:00Z', 'ends_at' => '2026-03-02T12:00:00Z',
    ]), 'sched.dev', [], null, $adminToken);

    $sol = schedBody($kernel->handle('POST', '/api/schedule/solve', json_encode([
        'starts_at' => '2026-03-02T10:00:00Z', 'ends_at' => '2026-03-02T12:00:00Z',
        'requirements' => [
            ['label' => 'cabin', 'any_of' => ['cabin-1', 'cabin-2', 'cabin-3'], 'count' => 1],
            ['label' => 'guide', 'any_of' => ['guide-a', 'guide-b'], 'count' => 1],
            ['label' => 'seats', 'any_of' => ['seat-1', 'seat-2', 'seat-3', 'seat-4'], 'count' => 2],
        ],
    ]), 'sched.dev', [], null, $adminToken));

    expect($sol['assignment']['cabin'])->toHaveCount(1)
        ->and($sol['assignment']['guide'])->toBe(['guide-b']) // guide-a is busy
        ->and($sol['assignment']['seats'])->toHaveCount(2)
        ->and($sol['assignment']['cabin'][0])->not->toBe('cabin-1'); // cabin-1 busy

    // Impossible: need 2 guides, only guide-b free
    $impossible = $kernel->handle('POST', '/api/schedule/solve', json_encode([
        'starts_at' => '2026-03-02T10:00:00Z', 'ends_at' => '2026-03-02T12:00:00Z',
        'requirements' => [
            ['label' => 'guides', 'any_of' => ['guide-a', 'guide-b'], 'count' => 2],
        ],
    ]), 'sched.dev', [], null, $adminToken);
    expect($impossible->status)->toBe(422);
});
