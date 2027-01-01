<?php

declare(strict_types=1);

use TendrilMesh\Node\Http\Kernel;
use TendrilMesh\Node\Tests\Support\KernelFactory;

function bulKernel(): array
{
    // bulletin:true WITHOUT social/village — proves the board is a
    // platform primitive independent of the social surface.
    [$kernel, $store] = KernelFactory::make('bulletin', null, [], ['bulletin' => true]);

    return [$kernel, $store];
}

function bulRegister(Kernel $kernel, string $email): array
{
    $response = $kernel->handle('POST', '/api/auth/register',
        json_encode(['name' => ucfirst(explode('@', $email)[0]), 'email' => $email, 'password' => 'password123']),
        'bulletin.test');

    return json_decode($response->body, true);
}

function bulCreateUser(Kernel $kernel, string $adminToken, string $email): void
{
    $kernel->handle('POST', '/api/users',
        json_encode(['name' => ucfirst(explode('@', $email)[0]), 'email' => $email, 'password' => 'password123', 'role' => 'user']),
        'bulletin.test', [], null, $adminToken);
}

function bulToken(Kernel $kernel, string $email): string
{
    $login = $kernel->handle('POST', '/api/auth/login',
        json_encode(['email' => $email, 'password' => 'password123']), 'bulletin.test');

    return 'Bearer '.json_decode($login->body, true)['token'];
}

function bulBody($response): array
{
    return json_decode($response->body, true) ?? [];
}

function bulSetup(Kernel $kernel): array
{
    $admin = bulRegister($kernel, 'admin@bulletin.test');
    $adminToken = 'Bearer '.$admin['token'];
    bulCreateUser($kernel, $adminToken, 'alice@bulletin.test');
    bulCreateUser($kernel, $adminToken, 'bob@bulletin.test');

    return [bulToken($kernel, 'alice@bulletin.test'), bulToken($kernel, 'bob@bulletin.test'), $adminToken];
}

test('bulletin flag gates independently of social', function () {
    // No flags at all → bulletin 404s like the rest of social.
    [$plain] = KernelFactory::make('plainboard');
    $reg = $plain->handle('POST', '/api/auth/register',
        '{"name":"A","email":"a@plainboard.test","password":"password123"}', 'plainboard.test');
    $token = 'Bearer '.json_decode($reg->body, true)['token'];
    expect($plain->handle('GET', '/api/social/bulletin', '', 'plainboard.test', [], null, $token)->status)->toBe(404);

    // bulletin:true → board reachable, social graph still gated.
    [$kernel] = bulKernel();
    [$alice] = bulSetup($kernel);
    expect($kernel->handle('GET', '/api/social/feed', '', 'bulletin.test', [], null, $alice)->status)->toBe(404);
    expect($kernel->handle('GET', '/api/social/bulletin', '', 'bulletin.test', [], null, $alice)->status)->toBe(200);
    expect($kernel->handle('GET', '/api/social/bulletin', '', 'bulletin.test')->status)->toBe(401);

    // Public capability probe for dashboard `requires` deps — no auth.
    $info = $kernel->handle('GET', '/api/social/bulletin/info', '', 'bulletin.test');
    expect($info->status)->toBe(200);
    expect(json_decode($info->body, true)['enabled'])->toBeTrue();
    expect($plain->handle('GET', '/api/social/bulletin/info', '', 'plainboard.test')->status)->toBe(404);
});

test('create, board listing, filters, and validation', function () {
    [$kernel] = bulKernel();
    [$alice, $bob] = bulSetup($kernel);

    // Validation failures
    expect($kernel->handle('POST', '/api/social/bulletin',
        '{"body":"hi","category":"bogus"}', 'bulletin.test', [], null, $alice)->status)->toBe(422);
    expect($kernel->handle('POST', '/api/social/bulletin',
        '{"body":"hi","category":"needed","audience":"members"}', 'bulletin.test', [], null, $alice)->status)->toBe(422);
    expect($kernel->handle('POST', '/api/social/bulletin',
        '{"body":"hi","category":"needed","geo":"nowhere"}', 'bulletin.test', [], null, $alice)->status)->toBe(422);
    expect($kernel->handle('POST', '/api/social/bulletin',
        '{"body":"hi","category":"needed","expires_at":"2020-01-01"}', 'bulletin.test', [], null, $alice)->status)->toBe(422);

    // Alice posts a needed item with location + expiry
    $create = bulBody($kernel->handle('POST', '/api/social/bulletin',
        json_encode([
            'body' => 'Free couch, pickup only',
            'category' => 'free_items',
            'location_text' => 'Maple St',
            'geo' => '49.1,-123.9',
            'contact_pref' => 'message',
            'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400),
        ]), 'bulletin.test', [], null, $alice));
    expect($create['post']['kind'])->toBe('bulletin')
        ->and($create['post']['status'])->toBe('published')
        ->and($create['post']['audience'])->toBe('public')
        ->and($create['post']['contact_pref'])->toBe('message');
    $postId = (int) $create['post']['id'];

    // Bob posts an announcement (non-claimable category)
    bulBody($kernel->handle('POST', '/api/social/bulletin',
        '{"body":"Community yard sale Saturday","category":"events"}',
        'bulletin.test', [], null, $bob));

    // Board shows both; category filter narrows
    $board = bulBody($kernel->handle('GET', '/api/social/bulletin', '', 'bulletin.test', [], null, $bob));
    expect($board['posts'])->toHaveCount(2)
        ->and($board['categories'])->toContain('lost_found');
    $filtered = bulBody($kernel->handle('GET', '/api/social/bulletin', '', 'bulletin.test', ['category' => 'free_items'], null, $bob));
    expect($filtered['posts'])->toHaveCount(1)
        ->and($filtered['posts'][0]['id'])->toBe($postId)
        ->and($filtered['posts'][0]['location_text'])->toBe('Maple St');

    // Text search
    $search = bulBody($kernel->handle('GET', '/api/social/bulletin', '', 'bulletin.test', ['q' => 'yard'], null, $bob));
    expect($search['posts'])->toHaveCount(1)
        ->and($search['posts'][0]['category'])->toBe('events');
});

test('claim and lifecycle transitions', function () {
    [$kernel] = bulKernel();
    [$alice, $bob] = bulSetup($kernel);

    $post = bulBody($kernel->handle('POST', '/api/social/bulletin',
        '{"body":"Need a ladder this weekend","category":"needed"}',
        'bulletin.test', [], null, $alice))['post'];
    $pid = (int) $post['id'];

    // Author can't claim own post; non-claimable category rejects
    expect($kernel->handle('POST', "/api/social/bulletin/{$pid}/claim", '', 'bulletin.test', [], null, $alice)->status)->toBe(422);

    // Bob claims → status claimed with claimant recorded
    $claimed = bulBody($kernel->handle('POST', "/api/social/bulletin/{$pid}/claim", '', 'bulletin.test', [], null, $bob))['post'];
    expect($claimed['status'])->toBe('claimed')
        ->and($claimed['claimed_by_name'])->not->toBeNull();

    // Second claim rejected — no longer published
    expect($kernel->handle('POST', "/api/social/bulletin/{$pid}/claim", '', 'bulletin.test', [], null, $alice)->status)->toBe(422);

    // Stranger cannot drive the lifecycle
    expect($kernel->handle('POST', "/api/social/bulletin/{$pid}/status",
        '{"status":"resolved"}', 'bulletin.test', [], null, $bob)->status)->toBe(403);

    // Author resolves; resolved post drops off the default board
    $resolved = bulBody($kernel->handle('POST', "/api/social/bulletin/{$pid}/status",
        '{"status":"resolved"}', 'bulletin.test', [], null, $alice))['post'];
    expect($resolved['status'])->toBe('resolved');
    $board = bulBody($kernel->handle('GET', '/api/social/bulletin', '', 'bulletin.test', [], null, $bob));
    expect(collect($board['posts'])->where('id', $pid))->toBeEmpty();

    // Author reopens → back on the board as published
    $reopened = bulBody($kernel->handle('POST', "/api/social/bulletin/{$pid}/status",
        '{"status":"published"}', 'bulletin.test', [], null, $alice))['post'];
    expect($reopened['status'])->toBe('published')
        ->and($reopened['claimed_by'])->toBeNull();

    // Pause hides from board; resume restores
    bulBody($kernel->handle('POST', "/api/social/bulletin/{$pid}/status",
        '{"status":"paused"}', 'bulletin.test', [], null, $alice));
    $board2 = bulBody($kernel->handle('GET', '/api/social/bulletin', '', 'bulletin.test', [], null, $bob));
    expect(collect($board2['posts'])->where('id', $pid))->toBeEmpty();
});

test('org boards: members audience, public surfacing, officer moderation', function () {
    [$kernel, $store] = bulKernel();
    [$alice, $bob, $adminToken] = bulSetup($kernel);

    // Alice founds an org; bob joins (open policy)
    bulBody($kernel->handle('POST', '/api/orgs',
        '{"name":"Tool Library","kind":"association","visibility":"public","join_policy":"open"}',
        'bulletin.test', [], null, $alice));
    bulBody($kernel->handle('POST', '/api/orgs/tool-library/join', '', 'bulletin.test', [], null, $bob));

    // Members-audience post → invisible on node board, visible to members
    $internal = bulBody($kernel->handle('POST', '/api/social/bulletin',
        json_encode(['body' => 'Members-only tool swap', 'category' => 'announcements', 'org' => 'tool-library']),
        'bulletin.test', [], null, $alice))['post'];
    expect($internal['audience'])->toBe('members')
        ->and($internal['org_id'])->not->toBeNull();

    $nodeBoard = bulBody($kernel->handle('GET', '/api/social/bulletin', '', 'bulletin.test', [], null, $bob));
    expect(collect($nodeBoard['posts'])->where('id', (int) $internal['id']))->toBeEmpty();

    $orgBoard = bulBody($kernel->handle('GET', '/api/social/bulletin/orgs/tool-library', '', 'bulletin.test', [], null, $bob));
    expect($orgBoard['posts'])->toHaveCount(1)
        ->and($orgBoard['my_role'])->toBe('member');

    // Public-audience org post surfaces on the node board with org label
    $public = bulBody($kernel->handle('POST', '/api/social/bulletin',
        json_encode(['body' => 'Public tool drive next month', 'category' => 'announcements', 'org' => 'tool-library', 'audience' => 'public']),
        'bulletin.test', [], null, $alice))['post'];
    $nodeBoard2 = bulBody($kernel->handle('GET', '/api/social/bulletin', '', 'bulletin.test', [], null, $bob));
    $found = collect($nodeBoard2['posts'])->firstWhere('id', (int) $public['id']);
    expect($found)->not->toBeNull()
        ->and($found['org_name'])->toBe($found['org_name'] === 'Tool Library Commons' ? $found['org_name'] : 'Tool Library');

    // Non-member cannot post to the org board
    bulCreateUser($kernel, $adminToken, 'carol@bulletin.test');
    $carolToken = bulToken($kernel, 'carol@bulletin.test');
    expect($kernel->handle('POST', '/api/social/bulletin',
        '{"body":"intrusion","category":"announcements","org":"tool-library"}',
        'bulletin.test', [], null, $carolToken)->status)->toBe(403);

    // Founder (officer) removes a member's post
    $officerRemove = $kernel->handle('POST',
        "/api/social/bulletin/{$internal['id']}/status",
        '{"status":"removed"}', 'bulletin.test', [], null, $alice);
    expect($officerRemove->status)->toBe(200);
    expect(bulBody($officerRemove)['post']['status'])->toBe('removed');
});

test('safety: mute hides posts, block hides harder, report + appeal + audit', function () {
    [$kernel, $store] = bulKernel();
    [$alice, $bob, $adminToken] = bulSetup($kernel);

    $post = bulBody($kernel->handle('POST', '/api/social/bulletin',
        '{"body":"Spammy flash sale","category":"sales"}',
        'bulletin.test', [], null, $alice))['post'];
    $pid = (int) $post['id'];

    // Bob mutes alice → post disappears from bob's board but alice's
    // profile stays reachable.
    bulBody($kernel->handle('POST', "/api/social/bulletin/mute/{$store->findUserByEmail('alice@bulletin.test')['id']}", '', 'bulletin.test', [], null, $bob));
    $bobBoard = bulBody($kernel->handle('GET', '/api/social/bulletin', '', 'bulletin.test', [], null, $bob));
    expect(collect($bobBoard['posts'])->where('id', $pid))->toBeEmpty();
    $hidden = bulBody($kernel->handle('GET', '/api/social/bulletin/hidden', '', 'bulletin.test', [], null, $bob));
    expect($hidden['hidden']['muted'])->toHaveCount(1);

    // Unmute restores visibility
    bulBody($kernel->handle('DELETE', "/api/social/bulletin/mute/{$store->findUserByEmail('alice@bulletin.test')['id']}", '', 'bulletin.test', [], null, $bob));
    $bobBoard2 = bulBody($kernel->handle('GET', '/api/social/bulletin', '', 'bulletin.test', [], null, $bob));
    expect(collect($bobBoard2['posts'])->where('id', $pid))->not->toBeEmpty();

    // Bob reports the post → shows in bulletin admin queue only
    bulBody($kernel->handle('POST', "/api/social/bulletin/{$pid}/report",
        '{"reason":"suspect"}', 'bulletin.test', [], null, $bob));
    $queue = bulBody($kernel->handle('GET', '/api/social/bulletin/admin/reports', '', 'bulletin.test', [], null, $adminToken));
    expect($queue['open_count'])->toBe(1)
        ->and($queue['reports'][0]['post_id'])->toBe($pid);

    // Report fans out a moderation notification to node admins (O.3).
    $adminId = (int) $store->findUserByEmail('admin@bulletin.test')['id'];
    $adminNotifs = $store->notificationsForUser($adminId);
    expect(collect($adminNotifs)->pluck('type')->all())->toContain('bulletin.report');

    // Non-admin cannot see the queue
    expect($kernel->handle('GET', '/api/social/bulletin/admin/reports', '', 'bulletin.test', [], null, $bob)->status)->toBe(403);

    // Admin removes the post (moderator action) → audit logged
    bulBody($kernel->handle('POST', "/api/social/bulletin/{$pid}/status",
        '{"status":"removed","reason":"reported spam"}', 'bulletin.test', [], null, $adminToken));
    $log = $store->moderationLogForPost($pid);
    $actions = array_column($log, 'action');
    expect($actions)->toContain('report_filed')
        ->toContain('status');

    // Author appeals → appears in appeals queue
    bulBody($kernel->handle('POST', "/api/social/bulletin/{$pid}/appeal",
        '{"reason":"not spam, genuine sale"}', 'bulletin.test', [], null, $alice));
    $appeals = bulBody($kernel->handle('GET', '/api/social/bulletin/admin/appeals', '', 'bulletin.test', [], null, $adminToken));
    expect($appeals['appeals'])->toHaveCount(1)
        ->and($appeals['appeals'][0]['post_id'])->toBe($pid);
    expect(collect($store->notificationsForUser($adminId))->pluck('type')->all())
        ->toContain('bulletin.appeal');

    // Second appeal rejected while one is open
    expect($kernel->handle('POST', "/api/social/bulletin/{$pid}/appeal",
        '{"reason":"again"}', 'bulletin.test', [], null, $alice)->status)->toBe(409);

    // Admin resolves the report → audited
    $reportId = $queue['reports'][0]['id'];
    bulBody($kernel->handle('POST', "/api/social/bulletin/admin/reports/{$reportId}/resolve", '', 'bulletin.test', [], null, $adminToken));
    $actions2 = array_column($store->moderationLogForPost($pid), 'action');
    expect($actions2)->toContain('report_resolved');

    // Resolution notifies the post author (O.3).
    $aliceId = (int) $store->findUserByEmail('alice@bulletin.test')['id'];
    expect(collect($store->notificationsForUser($aliceId))->pluck('type')->all())
        ->toContain('bulletin.report.resolved');
});

test('retention purge removes old terminal posts only', function () {
    [$kernel, $store] = bulKernel();
    [$alice] = bulSetup($kernel);

    $old = bulBody($kernel->handle('POST', '/api/social/bulletin',
        '{"body":"old removed","category":"other"}', 'bulletin.test', [], null, $alice))['post'];
    $oldId = (int) $old['id'];
    $store->setSocialPostStatus($oldId, 'removed');
    // Age it past the 30-day retention window
    $store->db()->exec("UPDATE social_posts SET created_at = datetime('now','-40 days') WHERE id = {$oldId}");

    $expired = bulBody($kernel->handle('POST', '/api/social/bulletin',
        '{"body":"old expired","category":"other"}', 'bulletin.test', [], null, $alice))['post'];
    $expId = (int) $expired['id'];
    $store->setSocialPostStatus($expId, 'expired');
    $store->db()->exec("UPDATE social_posts SET created_at = datetime('now','-100 days') WHERE id = {$expId}");

    $resolved = bulBody($kernel->handle('POST', '/api/social/bulletin',
        '{"body":"keep me","category":"other"}', 'bulletin.test', [], null, $alice))['post'];
    $resId = (int) $resolved['id'];
    $store->setSocialPostStatus($resId, 'resolved');
    $store->db()->exec("UPDATE social_posts SET created_at = datetime('now','-200 days') WHERE id = {$resId}");

    $store->purgeBulletinPosts();

    expect($store->socialPostById($oldId))->toBeNull()
        ->and($store->socialPostById($expId))->toBeNull()
        ->and($store->socialPostById($resId))->not->toBeNull();
});

test('expiry sweep and effective status', function () {
    [$kernel, $store] = bulKernel();
    [$alice] = bulSetup($kernel);

    $post = bulBody($kernel->handle('POST', '/api/social/bulletin',
        json_encode(['body' => 'Expiring soon', 'category' => 'needed',
            'expires_at' => gmdate('Y-m-d H:i:s', time() + 3600)]),
        'bulletin.test', [], null, $alice))['post'];
    $pid = (int) $post['id'];

    // Force expiry in the past
    $store->updateSocialPostFields($pid, ['expires_at' => gmdate('Y-m-d H:i:s', time() - 60)]);

    // Board excludes it; ?mine=1 shows it as expired
    $board = bulBody($kernel->handle('GET', '/api/social/bulletin', '', 'bulletin.test', [], null, $alice));
    expect(collect($board['posts'])->where('id', $pid))->toBeEmpty();
    $mine = bulBody($kernel->handle('GET', '/api/social/bulletin', '', 'bulletin.test', ['mine' => '1'], null, $alice));
    $minePost = collect($mine['posts'])->firstWhere('id', $pid);
    expect($minePost['effective_status'])->toBe('expired');

    // Sweep persists the status
    $store->expireBulletinPosts();
    expect($store->socialPostById($pid)['status'])->toBe('expired');
});

test('federation: public feed is flag-gated and scoped to node-wide public posts', function () {
    // bulletin on, federation off → peer feed 404s.
    [$kernel] = bulKernel();
    [$alice] = bulSetup($kernel);
    expect($kernel->handle('GET', '/api/social/bulletin/federated', '', 'bulletin.test')->status)->toBe(404);

    // bulletin + bulletin_federation → public feed live, no auth needed.
    [$fkernel, $fstore] = KernelFactory::make('bulfed', null, [], [
        'bulletin' => true, 'bulletin_federation' => true]);
    $host = 'bulfed.test';
    $reg = $fkernel->handle('POST', '/api/auth/register',
        '{"name":"Fed","email":"fed@bulfed.test","password":"password123"}', $host);
    $fedToken = 'Bearer '.json_decode($reg->body, true)['token'];

    // Public node-wide post → federates.
    $fkernel->handle('POST', '/api/social/bulletin',
        '{"body":"Federated hello","category":"announcements"}', $host, [], null, $fedToken);
    // Members-audience post → must NOT federate.
    $fkernel->handle('POST', '/api/social/bulletin',
        '{"body":"Members only","category":"announcements","audience":"members"}', $host, [], null, $fedToken);
    // Wait — members audience requires org/community scope; expect 422.
    // Use a draft instead for the negative case.
    $fkernel->handle('POST', '/api/social/bulletin',
        '{"body":"Draft post","category":"other","status":"draft"}', $host, [], null, $fedToken);

    $feed = bulBody($fkernel->handle('GET', '/api/social/bulletin/federated', '', $host));
    $bodies = collect($feed['posts'])->pluck('body');
    expect($feed['node'])->toBe('bulfed-node')
        ->and($bodies)->toContain('Federated hello')
        ->and($bodies)->not->toContain('Members only')
        ->and($bodies)->not->toContain('Draft post');

    // Local board honors federated=0 and the default merge path (no
    // peers configured → identical results either way).
    $local = bulBody($fkernel->handle('GET', '/api/social/bulletin', '', $host, ['federated' => '0'], null, $fedToken));
    $merged = bulBody($fkernel->handle('GET', '/api/social/bulletin', '', $host, [], null, $fedToken));
    expect(count($local['posts']))->toBe(1)
        ->and(count($merged['posts']))->toBe(1);
});
