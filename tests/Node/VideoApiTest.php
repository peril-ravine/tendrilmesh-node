<?php

declare(strict_types=1);

use TendrilMesh\Node\Http\Kernel;
use TendrilMesh\Node\Tests\Support\KernelFactory;

function videoKernel(): Kernel
{
    [$kernel] = KernelFactory::make('video');

    return $kernel;
}

function videoUser(Kernel $kernel, string $email, string $name = 'Member'): string
{
    $reg = json_decode($kernel->handle('POST', '/api/auth/register',
        json_encode(['name' => $name, 'email' => $email, 'password' => 'password123']),
        'video.test')->body, true);

    return 'Bearer '.$reg['token'];
}

// First registered user auto-becomes admin.
function videoAdmin(Kernel $kernel, string $email): string
{
    return videoUser($kernel, $email, 'Admin');
}

function videoJson($response): array
{
    return json_decode($response->body, true) ?? [];
}

function videoAuthed(Kernel $kernel, string $method, string $path, string $auth, array $body = []): array
{
    $response = $kernel->handle($method, $path, json_encode($body), 'video.test', [], null, $auth);

    return [$response->status, videoJson($response)];
}

test('video api requires authentication', function () {
    $kernel = videoKernel();

    expect($kernel->handle('GET', '/api/video/rooms', '', 'video.test')->status)->toBe(401)
        ->and($kernel->handle('POST', '/api/video/rooms', '{}', 'video.test')->status)->toBe(401);
});

test('room lifecycle: create, join, signal, leave, close', function () {
    $kernel = videoKernel();
    $admin = videoAdmin($kernel, 'admin@video.test');
    $member = videoUser($kernel, 'member@video.test', 'Member One');

    // Create room
    [$s, $b] = videoAuthed($kernel, 'POST', '/api/video/rooms', $admin, ['name' => 'Board call']);
    expect($s)->toBe(201)
        ->and($b['room']['name'])->toBe('Board call')
        ->and($b['room']['slug'])->toStartWith('v')
        ->and($b['room']['channel'])->toStartWith('video.room.v')
        ->and($b['room']['members'])->toBe([]);
    $slug = $b['room']['slug'];

    // Second create gets a distinct slug
    [, $b2] = videoAuthed($kernel, 'POST', '/api/video/rooms', $admin);
    expect($b2['room']['slug'])->not->toBe($slug)
        ->and($b2['room']['name'])->toBe('Call');

    // Admin joins, member joins
    [, $j1] = videoAuthed($kernel, 'POST', "/api/video/rooms/$slug/join", $admin);
    expect($j1['room']['members'])->toHaveCount(1)
        ->and($j1['room']['members'][0]['name'])->toBe('Admin');

    [, $j2] = videoAuthed($kernel, 'POST', "/api/video/rooms/$slug/join", $member);
    expect($j2['room']['members'])->toHaveCount(2);

    // Re-join is idempotent (still 2 members)
    [, $j3] = videoAuthed($kernel, 'POST', "/api/video/rooms/$slug/join", $member);
    expect($j3['room']['members'])->toHaveCount(2);

    // Room detail shows channel + roster
    [$gs, $gb] = videoAuthed($kernel, 'GET', "/api/video/rooms/$slug", $member);
    expect($gs)->toBe(200)
        ->and($gb['room']['channel'])->toBe('video.room.'.$slug.'.local');

    // Signal allowed for members
    [$ss, $sb] = videoAuthed($kernel, 'POST', "/api/video/rooms/$slug/signal", $member,
        ['type' => 'offer', 'to' => 'v-admin', 'data' => ['sdp' => 'x']]);
    expect($ss)->toBe(200)
        ->and($sb['type'])->toBe('offer')
        ->and($sb['to'])->toBe('v-admin');

    // Bad signal type rejected
    [$bs] = videoAuthed($kernel, 'POST', "/api/video/rooms/$slug/signal", $member, ['type' => 'hack']);
    expect($bs)->toBe(422);

    // Non-member cannot signal
    $outsider = videoUser($kernel, 'out@video.test', 'Outsider');
    [$os] = videoAuthed($kernel, 'POST', "/api/video/rooms/$slug/signal", $outsider,
        ['type' => 'offer', 'data' => []]);
    expect($os)->toBe(403);

    // Member leaves
    [, $lv] = videoAuthed($kernel, 'POST', "/api/video/rooms/$slug/leave", $member);
    expect($lv['left'])->toBeTrue();
    [, $after] = videoAuthed($kernel, 'GET', "/api/video/rooms/$slug", $admin);
    expect($after['room']['members'])->toHaveCount(1);

    // Outsider still can't signal after leaving
    [$os2] = videoAuthed($kernel, 'POST', "/api/video/rooms/$slug/signal", $member,
        ['type' => 'ice', 'data' => []]);
    expect($os2)->toBe(403);

    // Non-creator non-admin cannot close; creator can
    [, $dc] = videoAuthed($kernel, 'DELETE', "/api/video/rooms/$slug", $member);
    expect($dc['closed'] ?? null)->toBeNull();
    [$del, $db] = videoAuthed($kernel, 'DELETE', "/api/video/rooms/$slug", $admin);
    expect($del)->toBe(200)->and($db['closed'])->toBeTrue();

    // Closed room rejects joins
    [$cj, $jb] = videoAuthed($kernel, 'POST', "/api/video/rooms/$slug/join", $admin);
    expect($cj)->toBe(410);
});

test('room list shows member counts', function () {
    $kernel = videoKernel();
    $admin = videoAdmin($kernel, 'admin2@video.test');
    videoUser($kernel, 'm2@video.test', 'Second');

    [, $b] = videoAuthed($kernel, 'POST', '/api/video/rooms', $admin, ['name' => 'Standup']);
    $slug = $b['room']['slug'];
    videoAuthed($kernel, 'POST', "/api/video/rooms/$slug/join", $admin);

    [, $list] = videoAuthed($kernel, 'GET', '/api/video/rooms', $admin);
    $room = collect($list['rooms'])->firstWhere('slug', $slug);
    expect($room['member_count'])->toBe(1)
        ->and($room['name'])->toBe('Standup');
});

test('room creation is idempotent by ref', function () {
    $kernel = videoKernel();
    $admin = videoAdmin($kernel, 'admin3@video.test');

    [, $a] = videoAuthed($kernel, 'POST', '/api/video/rooms', $admin,
        ['name' => 'Board chat', 'ref' => 'conv-42']);
    [, $b] = videoAuthed($kernel, 'POST', '/api/video/rooms', $admin,
        ['name' => 'Different name', 'ref' => 'conv-42']);
    [, $c] = videoAuthed($kernel, 'POST', '/api/video/rooms', $admin,
        ['name' => 'Other', 'ref' => 'conv-43']);

    expect($b['room']['slug'])->toBe($a['room']['slug'])
        ->and($b['room']['name'])->toBe('Board chat')
        ->and($b['room']['ref'])->toBe('conv-42')
        ->and($c['room']['slug'])->not->toBe($a['room']['slug']);
});

test('signal inbox: members poll signals, own signals not echoed', function () {
    $kernel = videoKernel();
    $admin = videoAdmin($kernel, 'admin4@video.test');
    $member = videoUser($kernel, 'm4@video.test', 'Member Four');

    [, $b] = videoAuthed($kernel, 'POST', '/api/video/rooms', $admin);
    $slug = $b['room']['slug'];
    videoAuthed($kernel, 'POST', "/api/video/rooms/$slug/join", $admin);
    videoAuthed($kernel, 'POST', "/api/video/rooms/$slug/join", $member);

    // Admin signals member; member signals admin. Signal 1 targets a
    // user who isn't in the room ('u0') — the inbox filters it out.
    videoAuthed($kernel, 'POST', "/api/video/rooms/$slug/signal", $admin,
        ['type' => 'offer', 'to' => 'u0', 'data' => ['sdp' => 'x']]);
    [, $sig] = videoAuthed($kernel, 'POST', "/api/video/rooms/$slug/signal", $admin,
        ['type' => 'ice', 'to' => 'u2', 'data' => ['candidate' => 'c']]);

    // Member polls — sees only the signal addressed to them (seq 2),
    // not the one targeted at 'u0' and not their own (none sent).
    $poll = $kernel->handle('GET', "/api/video/rooms/$slug/signals", '',
        'video.test', ['after' => 0], null, $member);
    expect($poll->status)->toBe(200);
    $body = json_decode($poll->body, true);
    expect($body['signals'])->toHaveCount(1)
        ->and($body['latest'])->toBe(2)
        ->and($body['signals'][0]['from']['name'])->toBe('Admin')
        ->and($body['signals'][0]['seq'])->toBe(2)
        ->and($body['signals'][0]['to'])->toBe('u2');

    // after=1 → only second signal
    $poll2 = $kernel->handle('GET', "/api/video/rooms/$slug/signals", '',
        'video.test', ['after' => 1], null, $member);
    $body2 = json_decode($poll2->body, true);
    expect($body2['signals'])->toHaveCount(1)
        ->and($body2['signals'][0]['seq'])->toBe(2);

    // Member sends a signal; polling as member must not echo it back.
    videoAuthed($kernel, 'POST', "/api/video/rooms/$slug/signal", $member,
        ['type' => 'answer', 'to' => 'u1', 'data' => ['sdp' => 'a']]);
    $poll3 = $kernel->handle('GET', "/api/video/rooms/$slug/signals", '',
        'video.test', ['after' => 2], null, $member);
    $body3 = json_decode($poll3->body, true);
    expect($body3['signals'])->toHaveCount(0);

    // Admin sees both of their own signals' targets plus the member's
    // answer addressed to 'u1' — own signals are not echoed either.
    $pollAdmin = $kernel->handle('GET', "/api/video/rooms/$slug/signals", '',
        'video.test', ['after' => 0], null, $admin);
    $bodyAdmin = json_decode($pollAdmin->body, true);
    // seq1 ('u0') filtered for everyone; seq2 was admin's own → not
    // echoed; seq3 (member→'u1') visible to admin.
    expect($bodyAdmin['signals'])->toHaveCount(1)
        ->and($bodyAdmin['signals'][0]['seq'])->toBe(3);

    // Non-member cannot read the inbox.
    $outsider = videoUser($kernel, 'o5@video.test', 'Out');
    $poll4 = $kernel->handle('GET', "/api/video/rooms/$slug/signals", '',
        'video.test', [], null, $outsider);
    expect($poll4->status)->toBe(403);
});

test('ring and end broadcast call events for room members', function () {
    $kernel = videoKernel();
    $admin = videoAdmin($kernel, 'admin@video.test');
    $member = videoUser($kernel, 'member@video.test', 'Member One');

    [, $b] = videoAuthed($kernel, 'POST', '/api/video/rooms', $admin,
        ['name' => 'Chat call']);
    $slug = $b['room']['slug'];

    // Ring requires auth and an open room.
    expect($kernel->handle('POST', "/api/video/rooms/$slug/ring", '{}',
        'video.test')->status)->toBe(401);

    // Non-members cannot ring — the node would otherwise let any
    // authed user spam incoming-call prompts node-wide.
    [$nr] = videoAuthed($kernel, 'POST', "/api/video/rooms/$slug/ring", $member,
        ['conversation_id' => 7]);
    expect($nr)->toBe(403);

    videoAuthed($kernel, 'POST', "/api/video/rooms/$slug/join", $member);
    [$s, $r] = videoAuthed($kernel, 'POST', "/api/video/rooms/$slug/ring", $member,
        ['conversation_id' => 7]);
    expect($s)->toBe(200)->and($r['ringing'])->toBeTrue();

    [$s2, $e] = videoAuthed($kernel, 'POST', "/api/video/rooms/$slug/end", $member);
    expect($s2)->toBe(200)->and($e['ended'])->toBeTrue();

    // Unknown room → 404 on both.
    expect(videoAuthed($kernel, 'POST', '/api/video/rooms/vnosuchroom/ring', $member)[0])->toBe(404)
        ->and(videoAuthed($kernel, 'POST', '/api/video/rooms/vnosuchroom/end', $member)[0])->toBe(404);
});

test('conv-linked rooms are private to conversation participants', function () {
    $kernel = videoKernel();
    $admin = videoAdmin($kernel, 'admincv@video.test');
    $member = videoUser($kernel, 'membercv@video.test', 'Member CV');
    $outsider = videoUser($kernel, 'outcv@video.test', 'Outsider CV');

    // Real direct conversation between admin and member.
    $memberProfile = json_decode($kernel->handle('GET', '/api/auth/me', '',
        'video.test', [], null, $member)->body, true);
    $memberId = (int) ($memberProfile['id'] ?? 0);
    expect($memberId)->toBeGreaterThan(0);

    $conv = json_decode($kernel->handle('POST', '/api/conversations',
        json_encode(['type' => 'direct', 'participant_ids' => [$memberId]]),
        'video.test', [], null, $admin)->body, true);
    $convId = (int) ($conv['conversation']['id'] ?? 0);
    expect($convId)->toBeGreaterThan(0);

    // Room linked to that conversation.
    [, $b] = videoAuthed($kernel, 'POST', '/api/video/rooms', $admin,
        ['name' => 'Private call', 'ref' => 'conv-'.$convId]);
    $slug = $b['room']['slug'];

    // Outsider: invisible in list, 404 on detail/join/signal-inbox.
    [, $list] = videoAuthed($kernel, 'GET', '/api/video/rooms', $outsider);
    expect(collect($list['rooms'])->firstWhere('slug', $slug))->toBeNull();
    expect(videoAuthed($kernel, 'GET', "/api/video/rooms/$slug", $outsider)[0])->toBe(404);
    expect(videoAuthed($kernel, 'POST', "/api/video/rooms/$slug/join", $outsider)[0])->toBe(404);
    expect($kernel->handle('GET', "/api/video/rooms/$slug/signals", '',
        'video.test', [], null, $outsider)->status)->toBe(403);

    // Outsider cannot reuse the ref to probe the roster either.
    [, $probe] = videoAuthed($kernel, 'POST', '/api/video/rooms', $outsider,
        ['name' => 'Probe', 'ref' => 'conv-'.$convId]);
    expect($probe['error'] ?? '')->not->toBe('');

    // Participant sees it and can join.
    [, $list2] = videoAuthed($kernel, 'GET', '/api/video/rooms', $member);
    expect(collect($list2['rooms'])->firstWhere('slug', $slug))->not->toBeNull();
    [$js, $jb] = videoAuthed($kernel, 'POST', "/api/video/rooms/$slug/join", $member);
    expect($js)->toBe(200)->and($jb['room']['slug'])->toBe($slug);
});
