<?php

declare(strict_types=1);

use Trellis\Node\Http\Kernel;
use Trellis\Node\Tests\Support\KernelFactory;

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
