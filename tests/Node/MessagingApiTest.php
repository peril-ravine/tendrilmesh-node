<?php

declare(strict_types=1);

use TendrilMesh\Node\Http\Kernel;
use TendrilMesh\Node\Tests\Support\KernelFactory;

function messagingKernel(): array
{
    [$kernel, $store] = KernelFactory::make('messaging');

    return [$kernel, $store];
}
function msgCall(Kernel $kernel, string $method, string $path, ?string $body, ?string $token, array $query = []): object
{
    return $kernel->handle($method, $path, $body ?? '', 'msg.dev', $query, null, $token);
}

/** @return array{token: string, user: array<string, mixed>} */
function msgRegister(Kernel $kernel, string $name, string $email): array
{
    $response = $kernel->handle('POST', '/api/auth/register',
        json_encode(['name' => $name, 'email' => $email, 'password' => 'password123']), 'msg.dev');
    $body = json_decode($response->body, true);

    return ['token' => 'Bearer '.$body['token'], 'user' => $body['user']];
}

test('conversations, messages, notifications end to end', function () {
    [$kernel, $store] = messagingKernel();
    $alice = msgRegister($kernel, 'Alice', 'alice@msg.dev');   // first user → admin
    $bob = msgRegister($kernel, 'Bob', 'bob@msg.dev');

    // Auth required
    expect(msgCall($kernel, 'GET', '/api/conversations', null, null)->status)->toBe(401);
    expect(msgCall($kernel, 'GET', '/api/notifications', null, null)->status)->toBe(401);

    // Create direct conversation (Bob → Alice)
    $create = msgCall($kernel, 'POST', '/api/conversations',
        json_encode(['type' => 'direct', 'subject' => 'Hey', 'participant_ids' => [$alice['user']['id']]]),
        $bob['token']);
    expect($create->status)->toBe(201);
    $conv = json_decode($create->body, true)['conversation'];
    expect($conv['type'])->toBe('direct')
        ->and($conv['participants'])->toHaveCount(2);

    // Validation: direct needs participants
    expect(msgCall($kernel, 'POST', '/api/conversations', '{"type":"direct"}', $bob['token'])->status)->toBe(422);
    expect(msgCall($kernel, 'POST', '/api/conversations', '{"type":"bogus","participant_ids":[1]}', $bob['token'])->status)->toBe(422);

    // Bob sends a message → Alice gets a notification
    $msg = msgCall($kernel, 'POST', "/api/conversations/{$conv['id']}/messages",
        '{"body":"Hello Alice!"}', $bob['token']);
    expect($msg->status)->toBe(201);
    expect($store->unreadNotificationCount((int) $alice['user']['id']))->toBe(1);

    // Empty body rejected
    expect(msgCall($kernel, 'POST', "/api/conversations/{$conv['id']}/messages", '{}', $bob['token'])->status)->toBe(422);

    // Alice sees unread count + conversation preview
    $aliceConvs = json_decode(msgCall($kernel, 'GET', '/api/conversations', null, $alice['token'])->body, true)['data'];
    expect($aliceConvs)->toHaveCount(1)
        ->and($aliceConvs[0]['unread_count'])->toBe(1)
        ->and($aliceConvs[0]['last_message'])->toBe('Hello Alice!');

    // Non-participant (a third user) gets 404
    $carol = msgRegister($kernel, 'Carol', 'carol@msg.dev');
    expect(msgCall($kernel, 'GET', "/api/conversations/{$conv['id']}", null, $carol['token'])->status)->toBe(404);
    expect(msgCall($kernel, 'POST', "/api/conversations/{$conv['id']}/messages", '{"body":"x"}', $carol['token'])->status)->toBe(404);

    // Alice reads → unread clears
    expect(msgCall($kernel, 'POST', "/api/conversations/{$conv['id']}/read", null, $alice['token'])->status)->toBe(200);
    $aliceConvs = json_decode(msgCall($kernel, 'GET', '/api/conversations', null, $alice['token'])->body, true)['data'];
    expect($aliceConvs[0]['unread_count'])->toBe(0);

    // Notifications: list, unread-count, mark read
    $notifs = json_decode(msgCall($kernel, 'GET', '/api/notifications', null, $alice['token'])->body, true);
    expect($notifs['unread'])->toBe(1)
        ->and($notifs['data'][0]['type'])->toBe('message.new');
    $notifId = $notifs['data'][0]['id'];
    expect(msgCall($kernel, 'POST', "/api/notifications/{$notifId}/read", null, $alice['token'])->status)->toBe(200);
    // Bob can't read Alice's notification
    expect(msgCall($kernel, 'POST', "/api/notifications/{$notifId}/read", null, $bob['token'])->status)->toBe(404);

    // Preferences round-trip
    $prefs = msgCall($kernel, 'PUT', '/api/notification-preferences',
        '{"messages_enabled":false,"push_enabled":true}', $alice['token']);
    $p = json_decode($prefs->body, true)['preferences'];
    expect($p['messages_enabled'])->toBeFalse()
        ->and($p['push_enabled'])->toBeTrue()
        ->and($p['comments_enabled'])->toBeTrue(); // untouched keys preserved

    // Mute → Bob's next message doesn't notify Alice
    msgCall($kernel, 'POST', "/api/conversations/{$conv['id']}/messages", '{"body":"again"}', $bob['token']);
    expect($store->unreadNotificationCount((int) $alice['user']['id']))->toBe(0);
});

test('admin conversation endpoints and comment-approval notification', function () {
    [$kernel, $store] = messagingKernel();
    $admin = msgRegister($kernel, 'Root', 'root@msg.dev');
    $fan = msgRegister($kernel, 'Fan', 'fan@msg.dev');

    // Admin gates (401 unauthenticated via the observability admin gate, 403 for non-admin users)
    expect(msgCall($kernel, 'GET', '/api/admin/conversations', null, null)->status)->toBe(401);
    expect(msgCall($kernel, 'GET', '/api/admin/conversations', null, $fan['token'])->status)->toBe(403);

    // Support conversation from fan
    $support = msgCall($kernel, 'POST', '/api/conversations',
        '{"type":"support","subject":"Help"}', $fan['token']);
    $convId = json_decode($support->body, true)['conversation']['id'];

    // Admin sees it and replies (as system when env-admin; here admin has user_id)
    $list = json_decode(msgCall($kernel, 'GET', '/api/admin/conversations', null, $admin['token'])->body, true);
    expect($list['total'])->toBe(1);
    $reply = msgCall($kernel, 'POST', "/api/admin/conversations/{$convId}/messages",
        '{"body":"How can we help?"}', $admin['token']);
    expect($reply->status)->toBe(201);

    // Fan sees the admin reply in the thread
    $detail = json_decode(msgCall($kernel, 'GET', "/api/conversations/{$convId}", null, $fan['token'])->body, true);
    expect($detail['messages'])->toHaveCount(1)
        ->and($detail['messages'][0]['body'])->toBe('How can we help?');

    // Comment approval notifies the logged-in commenter
    $comment = msgCall($kernel, 'POST', '/api/comments',
        json_encode(['collection' => 'blog', 'slug' => 'x', 'author_name' => 'Fan', 'body' => 'Nice']),
        $fan['token']);
    $commentId = json_decode($comment->body, true)['id'];
    expect(msgCall($kernel, 'PUT', "/api/admin/comments/{$commentId}/status",
        '{"status":"approved"}', $admin['token'])->status)->toBe(200);
    $fanNotifs = json_decode(msgCall($kernel, 'GET', '/api/notifications', null, $fan['token'])->body, true);
    $types = array_column($fanNotifs['data'], 'type');
    expect($types)->toContain('comment.approved')
        ->and($types)->toContain('message.new');
});

test('member directory lists id name role without email', function () {
    [$kernel] = messagingKernel();
    $alice = msgRegister($kernel, 'Alice', 'alice@members.dev');
    msgRegister($kernel, 'Bob', 'bob@members.dev');

    expect(msgCall($kernel, 'GET', '/api/members', null, null)->status)->toBe(401);

    $res = msgCall($kernel, 'GET', '/api/members', null, $alice['token']);
    expect($res->status)->toBe(200);
    $members = json_decode($res->body, true)['data'];
    expect($members)->toHaveCount(2);
    expect($members[0])->toHaveKeys(['id', 'name', 'role'])
        ->and($members[0])->not->toHaveKey('email');
});

test('message replies quote the original in the same conversation', function () {
    [$kernel] = messagingKernel();
    $alice = msgRegister($kernel, 'Alice', 'alice@reply.dev');
    $bob = msgRegister($kernel, 'Bob', 'bob@reply.dev');

    $conv = json_decode(msgCall($kernel, 'POST', '/api/conversations',
        json_encode(['type' => 'direct', 'participant_ids' => [$alice['user']['id']]]),
        $bob['token'])->body, true)['conversation'];

    $m1 = json_decode(msgCall($kernel, 'POST', "/api/conversations/{$conv['id']}/messages",
        '{"body":"first"}', $bob['token'])->body, true)['message'];

    // Reply to it
    $m2 = json_decode(msgCall($kernel, 'POST', "/api/conversations/{$conv['id']}/messages",
        json_encode(['body' => 'reply!', 'reply_to_id' => $m1['id']]), $bob['token'])->body, true)['message'];
    expect($m2['reply_to']['id'])->toBe($m1['id'])
        ->and($m2['reply_to']['body'])->toBe('first')
        ->and($m2['reply_to']['sender_name'])->toBe('Bob');

    // Cross-conversation reply rejected
    $other = json_decode(msgCall($kernel, 'POST', '/api/conversations',
        json_encode(['type' => 'direct', 'participant_ids' => [$alice['user']['id']]]),
        $bob['token'])->body, true)['conversation'];
    expect(msgCall($kernel, 'POST', "/api/conversations/{$other['id']}/messages",
        json_encode(['body' => 'x', 'reply_to_id' => $m1['id']]), $bob['token'])->status)->toBe(422);
});

test('image attachment validation and serialization', function () {
    [$kernel] = messagingKernel();
    $alice = msgRegister($kernel, 'Alice', 'alice@img.dev');
    $bob = msgRegister($kernel, 'Bob', 'bob@img.dev');

    $conv = json_decode(msgCall($kernel, 'POST', '/api/conversations',
        json_encode(['type' => 'direct', 'participant_ids' => [$alice['user']['id']]]),
        $bob['token'])->body, true)['conversation'];

    // Arbitrary URL rejected
    expect(msgCall($kernel, 'POST', "/api/conversations/{$conv['id']}/messages",
        '{"message_type":"image","attachment_url":"https://evil.example/x.png"}', $bob['token'])->status)->toBe(422);

    // Uploaded-asset path accepted, caption optional
    $msg = json_decode(msgCall($kernel, 'POST', "/api/conversations/{$conv['id']}/messages",
        '{"message_type":"image","attachment_url":"/wasm/user-assets/u2-abc123.png","body":"look at this"}',
        $bob['token'])->body, true)['message'];
    expect($msg['attachment_url'])->toBe('/wasm/user-assets/u2-abc123.png')
        ->and($msg['attachment_type'])->toBe('image')
        ->and($msg['body'])->toBe('look at this');

    // Image without attachment rejected
    expect(msgCall($kernel, 'POST', "/api/conversations/{$conv['id']}/messages",
        '{"message_type":"image"}', $bob['token'])->status)->toBe(422);
});

test('polls: create, vote, change, retract, results', function () {
    [$kernel] = messagingKernel();
    $alice = msgRegister($kernel, 'Alice', 'alice@poll.dev');
    $bob = msgRegister($kernel, 'Bob', 'bob@poll.dev');
    $carol = msgRegister($kernel, 'Carol', 'carol@poll.dev');

    $conv = json_decode(msgCall($kernel, 'POST', '/api/conversations',
        json_encode(['type' => 'group', 'subject' => 'Board', 'participant_ids' => [$alice['user']['id'], $carol['user']['id']]]),
        $bob['token'])->body, true)['conversation'];

    // Needs 2+ options
    expect(msgCall($kernel, 'POST', "/api/conversations/{$conv['id']}/messages",
        '{"message_type":"poll","body":"When?","poll_options":["Fri"]}', $bob['token'])->status)->toBe(422);

    $poll = json_decode(msgCall($kernel, 'POST', "/api/conversations/{$conv['id']}/messages",
        '{"message_type":"poll","body":"When is the meeting?","poll_options":["Sat 2pm","Sun 2pm","Sun 4pm"]}',
        $bob['token'])->body, true)['message'];
    expect($poll['poll']['options'])->toHaveCount(3)
        ->and($poll['poll']['options'][0]['votes'])->toBe(0);

    $optA = $poll['poll']['options'][0]['id'];
    $optB = $poll['poll']['options'][1]['id'];

    // Bob votes A; Alice votes B; Carol changes A→B
    msgCall($kernel, 'POST', "/api/conversations/{$conv['id']}/messages/{$poll['id']}/vote",
        json_encode(['option_id' => $optA]), $bob['token']);
    msgCall($kernel, 'POST', "/api/conversations/{$conv['id']}/messages/{$poll['id']}/vote",
        json_encode(['option_id' => $optB]), $alice['token']);
    msgCall($kernel, 'POST', "/api/conversations/{$conv['id']}/messages/{$poll['id']}/vote",
        json_encode(['option_id' => $optA]), $carol['token']);
    msgCall($kernel, 'POST', "/api/conversations/{$conv['id']}/messages/{$poll['id']}/vote",
        json_encode(['option_id' => $optB]), $carol['token']);

    // Carol's view: B has 2 votes and is hers; A has 1
    $detail = json_decode(msgCall($kernel, 'GET', "/api/conversations/{$conv['id']}", null, $carol['token'])->body, true);
    $pollMsg = collect($detail['messages'])->firstWhere('id', $poll['id']);
    expect($pollMsg['poll']['options'][0]['votes'])->toBe(1)
        ->and($pollMsg['poll']['options'][0]['voted_by_me'])->toBeFalse()
        ->and($pollMsg['poll']['options'][1]['votes'])->toBe(2)
        ->and($pollMsg['poll']['options'][1]['voted_by_me'])->toBeTrue();

    // Retract Bob's vote
    msgCall($kernel, 'POST', "/api/conversations/{$conv['id']}/messages/{$poll['id']}/vote",
        '{"option_id":null}', $bob['token']);
    $detail2 = json_decode(msgCall($kernel, 'GET', "/api/conversations/{$conv['id']}", null, $alice['token'])->body, true);
    $pollMsg2 = collect($detail2['messages'])->firstWhere('id', $poll['id']);
    expect($pollMsg2['poll']['options'][1]['votes'])->toBe(2);

    // Non-participant can't vote; bad option rejected
    $outsider = msgRegister($kernel, 'Outsider', 'out@poll.dev');
    expect(msgCall($kernel, 'POST', "/api/conversations/{$conv['id']}/messages/{$poll['id']}/vote",
        json_encode(['option_id' => $optA]), $outsider['token'])->status)->toBe(404);
    expect(msgCall($kernel, 'POST', "/api/conversations/{$conv['id']}/messages/{$poll['id']}/vote",
        '{"option_id":99999}', $alice['token'])->status)->toBe(422);
});

test('presence ping marks user online in member directory', function () {
    [$kernel] = messagingKernel();
    $alice = msgRegister($kernel, 'Alice', 'alice@presence.dev');
    msgRegister($kernel, 'Bob', 'bob@presence.dev');

    // Before ping: nobody online (last_activity null)
    $before = json_decode(msgCall($kernel, 'GET', '/api/members', null, $alice['token'])->body, true)['data'];
    expect(collect($before)->every(fn ($m) => $m['is_online'] === false))->toBeTrue();

    // Ping requires auth
    expect(msgCall($kernel, 'POST', '/api/presence/ping', null, null)->status)->toBe(401);

    // Alice pings → she's online
    expect(msgCall($kernel, 'POST', '/api/presence/ping', null, $alice['token'])->status)->toBe(200);
    $after = json_decode(msgCall($kernel, 'GET', '/api/members', null, $alice['token'])->body, true)['data'];
    $aliceRow = collect($after)->firstWhere('id', $alice['user']['id']);
    expect($aliceRow['is_online'])->toBeTrue()
        ->and($aliceRow)->toHaveKeys(['avatar_url', 'last_seen']);
});

test('chat_name preference overrides display name in chat', function () {
    [$kernel] = messagingKernel();
    $alice = msgRegister($kernel, 'Alice Anderson', 'alice@nick.dev');
    $bob = msgRegister($kernel, 'Bob', 'bob@nick.dev');

    // Alice sets a chat nickname via profile preferences
    $put = msgCall($kernel, 'PUT', '/api/auth/profile',
        '{"preferences":{"chat_name":"Al"}}', $alice['token']);
    expect($put->status)->toBe(200);

    $conv = json_decode(msgCall($kernel, 'POST', '/api/conversations',
        json_encode(['type' => 'direct', 'participant_ids' => [$bob['user']['id']]]),
        $alice['token'])->body, true)['conversation'];

    msgCall($kernel, 'POST', "/api/conversations/{$conv['id']}/messages", '{"body":"hi"}', $alice['token']);

    $detail = json_decode(msgCall($kernel, 'GET', "/api/conversations/{$conv['id']}", null, $bob['token'])->body, true);
    expect($detail['messages'][0]['sender_name'])->toBe('Al');

    $participants = collect($detail['participants'])->keyBy('user_id');
    expect($participants[$alice['user']['id']]['name'])->toBe('Al')
        ->and($participants[$alice['user']['id']]['real_name'])->toBe('Alice Anderson');
});

test('emoji reactions toggle and serialize per message', function () {
    [$kernel] = messagingKernel();
    $alice = msgRegister($kernel, 'Alice', 'alice@react.dev');
    $bob = msgRegister($kernel, 'Bob', 'bob@react.dev');
    $carol = msgRegister($kernel, 'Carol', 'carol@react.dev');

    $conv = json_decode(msgCall($kernel, 'POST', '/api/conversations',
        json_encode(['type' => 'group', 'participant_ids' => [$alice['user']['id'], $carol['user']['id']]]),
        $bob['token'])->body, true)['conversation'];

    $msg = json_decode(msgCall($kernel, 'POST', "/api/conversations/{$conv['id']}/messages",
        '{"body":"ship it"}', $bob['token'])->body, true)['message'];
    expect($msg['reactions'])->toBe([]);

    // Unknown emoji rejected; outsider gets 404
    expect(msgCall($kernel, 'POST', "/api/conversations/{$conv['id']}/messages/{$msg['id']}/react",
        '{"emoji":"🦄"}', $alice['token'])->status)->toBe(422);
    expect(msgCall($kernel, 'POST', "/api/conversations/{$conv['id']}/messages/{$msg['id']}/react",
        '{"emoji":"👍"}', $carol['token'])->status)->toBe(200); // carol IS a participant
    $outsider = msgRegister($kernel, 'Outsider', 'out@react.dev');
    expect(msgCall($kernel, 'POST', "/api/conversations/{$conv['id']}/messages/{$msg['id']}/react",
        '{"emoji":"👍"}', $outsider['token'])->status)->toBe(404);

    // Alice adds 👍 then 🎉 — one reaction per user, so 🎉 replaces 👍;
    // Bob adds 👍 too
    $r1 = json_decode(msgCall($kernel, 'POST', "/api/conversations/{$conv['id']}/messages/{$msg['id']}/react",
        '{"emoji":"👍"}', $alice['token'])->body, true);
    expect($r1['reacted'])->toBeTrue();
    $r2 = json_decode(msgCall($kernel, 'POST', "/api/conversations/{$conv['id']}/messages/{$msg['id']}/react",
        '{"emoji":"🎉"}', $alice['token'])->body, true);
    expect($r2['reacted'])->toBeTrue()
        ->and(collect($r2['message']['reactions'])->keyBy('emoji')->keys()->all())->toBe(['👍', '🎉']);
    msgCall($kernel, 'POST', "/api/conversations/{$conv['id']}/messages/{$msg['id']}/react",
        '{"emoji":"👍"}', $bob['token']);

    // Carol's view: 👍 count 2 (carol+bob — alice moved to 🎉),
    // 🎉 count 1 (alice), neither hers beyond 👍.
    $detail = json_decode(msgCall($kernel, 'GET', "/api/conversations/{$conv['id']}", null, $carol['token'])->body, true);
    $m = collect($detail['messages'])->firstWhere('id', $msg['id']);
    $rx = collect($m['reactions'])->keyBy('emoji');
    expect($rx['👍']['count'])->toBe(2)
        ->and($rx['👍']['reacted_by_me'])->toBeTrue()
        ->and($rx['🎉']['count'])->toBe(1)
        ->and($rx['🎉']['reacted_by_me'])->toBeFalse();

    // Alice's own view confirms she holds only 🎉 now
    $aliceDetail = json_decode(msgCall($kernel, 'GET', "/api/conversations/{$conv['id']}", null, $alice['token'])->body, true);
    $aliceRx = collect(collect($aliceDetail['messages'])->firstWhere('id', $msg['id'])['reactions'])->keyBy('emoji');
    expect($aliceRx['🎉']['reacted_by_me'])->toBeTrue()
        ->and($aliceRx->has('👍') ? $aliceRx['👍']['reacted_by_me'] : false)->toBeFalse();

    // Alice toggles 🎉 off → reacted false, 🎉 row gone
    $off = json_decode(msgCall($kernel, 'POST', "/api/conversations/{$conv['id']}/messages/{$msg['id']}/react",
        '{"emoji":"🎉"}', $alice['token'])->body, true);
    expect($off['reacted'])->toBeFalse()
        ->and(collect($off['message']['reactions'])->firstWhere('emoji', '👍')['count'])->toBe(2)
        ->and(collect($off['message']['reactions'])->firstWhere('emoji', '🎉'))->toBeNull();

    // Reactions don't leak across conversations — message id from another conv 404s
    $other = json_decode(msgCall($kernel, 'POST', '/api/conversations',
        json_encode(['type' => 'direct', 'participant_ids' => [$alice['user']['id']]]),
        $bob['token'])->body, true)['conversation'];
    expect(msgCall($kernel, 'POST', "/api/conversations/{$other['id']}/messages/{$msg['id']}/react",
        '{"emoji":"👍"}', $bob['token'])->status)->toBe(404);
});

test('group list payload carries members; participants can rename', function () {
    [$kernel] = messagingKernel();
    $alice = msgRegister($kernel, 'Alice', 'alice@grp.dev');
    $bob = msgRegister($kernel, 'Bob', 'bob@grp.dev');
    $carol = msgRegister($kernel, 'Carol', 'carol@grp.dev');

    $group = json_decode(msgCall($kernel, 'POST', '/api/conversations',
        json_encode(['type' => 'group', 'subject' => 'Group chat',
            'participant_ids' => [$alice['user']['id'], $carol['user']['id']]]),
        $bob['token'])->body, true)['conversation'];
    $direct = json_decode(msgCall($kernel, 'POST', '/api/conversations',
        json_encode(['type' => 'direct', 'participant_ids' => [$alice['user']['id']]]),
        $bob['token'])->body, true)['conversation'];

    // Group rows carry a member roster; direct rows don't need one.
    $list = json_decode(msgCall($kernel, 'GET', '/api/conversations', null, $bob['token'], ['status' => 'all'])->body, true)['data'];
    $g = collect($list)->firstWhere('id', $group['id']);
    $d = collect($list)->firstWhere('id', $direct['id']);
    expect($g['members'])->toHaveCount(3)
        ->and($g['members'][0])->toHaveKeys(['user_id', 'name', 'avatar_url', 'is_online'])
        ->and($d)->not->toHaveKey('members');

    // Rename: participant only, subject required, empty clears.
    $outsider = msgRegister($kernel, 'Outsider', 'out@grp.dev');
    expect(msgCall($kernel, 'PUT', "/api/conversations/{$group['id']}",
        '{"subject":"Board meeting"}', $outsider['token'])->status)->toBe(404);
    expect(msgCall($kernel, 'PUT', "/api/conversations/{$group['id']}", '{}', $alice['token'])->status)->toBe(422);

    $renamed = msgCall($kernel, 'PUT', "/api/conversations/{$group['id']}",
        '{"subject":"Board meeting"}', $carol['token']);
    expect($renamed->status)->toBe(200)
        ->and(json_decode($renamed->body, true)['conversation']['subject'])->toBe('Board meeting');

    // List reflects the new subject for every participant.
    $aliceList = json_decode(msgCall($kernel, 'GET', '/api/conversations', null, $alice['token'], ['status' => 'all'])->body, true)['data'];
    expect(collect($aliceList)->firstWhere('id', $group['id'])['subject'])->toBe('Board meeting');

    // Empty subject clears back to null.
    $cleared = msgCall($kernel, 'PUT', "/api/conversations/{$group['id']}",
        '{"subject":"  "}', $bob['token']);
    expect(json_decode($cleared->body, true)['conversation']['subject'])->toBeNull();
});
