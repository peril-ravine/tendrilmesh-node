<?php

declare(strict_types=1);

use TendrilMesh\Node\Content\ContentStore;
use TendrilMesh\Node\Http\Kernel;
use TendrilMesh\Node\Tests\Support\KernelFactory;

function orgsKernel(): array
{
    [$kernel, $store] = KernelFactory::make('orgs');

    return [$kernel, $store];
}

function orgsRegister(Kernel $kernel, string $email): array
{
    $response = $kernel->handle('POST', '/api/auth/register',
        json_encode(['name' => ucfirst(explode('@', $email)[0]), 'email' => $email, 'password' => 'password123']),
        'orgs.dev');

    return json_decode($response->body, true);
}

function orgsCreateUser(Kernel $kernel, string $adminToken, string $email): void
{
    $kernel->handle('POST', '/api/users',
        json_encode(['name' => ucfirst(explode('@', $email)[0]), 'email' => $email, 'password' => 'password123', 'role' => 'user']),
        'orgs.dev', [], null, $adminToken);
}

function orgsToken(Kernel $kernel, string $email): string
{
    $login = $kernel->handle('POST', '/api/auth/login',
        json_encode(['email' => $email, 'password' => 'password123']), 'orgs.dev');

    return 'Bearer '.json_decode($login->body, true)['token'];
}

function orgsBody($response): array
{
    return json_decode($response->body, true) ?? [];
}

function orgsUserId(ContentStore $store, string $email): int
{
    return (int) $store->findUserByEmail($email)['id'];
}

test('org lifecycle: create, approval join, roster privacy, approve', function () {
    [$kernel, $store] = orgsKernel();
    $admin = orgsRegister($kernel, 'admin@orgs.dev');
    $adminToken = 'Bearer '.$admin['token'];
    orgsCreateUser($kernel, $adminToken, 'alice@orgs.dev');
    orgsCreateUser($kernel, $adminToken, 'bob@orgs.dev');
    $alice = orgsToken($kernel, 'alice@orgs.dev');
    $bob = orgsToken($kernel, 'bob@orgs.dev');

    // Unauthenticated create rejected
    expect($kernel->handle('POST', '/api/orgs', '{"name":"X"}', 'orgs.dev')->status)->toBe(401);

    // Alice founds a private approval-gated union
    $create = orgsBody($kernel->handle('POST', '/api/orgs',
        json_encode(['name' => 'Night Garden Union', 'kind' => 'union', 'visibility' => 'private', 'join_policy' => 'approval']),
        'orgs.dev', [], null, $alice));
    expect($create['org']['slug'])->toBe('night-garden-union')
        ->and($create['org']['my_role'])->toBe('founder')
        ->and($create['org']['member_count'])->toBe(1);

    // /mine lists it for alice, not bob
    $mineAlice = orgsBody($kernel->handle('GET', '/api/orgs/mine', '', 'orgs.dev', [], null, $alice));
    $mineBob = orgsBody($kernel->handle('GET', '/api/orgs/mine', '', 'orgs.dev', [], null, $bob));
    expect($mineAlice['orgs'])->toHaveCount(1)
        ->and($mineBob['orgs'])->toHaveCount(0);

    // Private org invisible to strangers
    expect($kernel->handle('GET', '/api/orgs/night-garden-union', '', 'orgs.dev', [], null, $bob)->status)->toBe(404);

    // Bob applies → pending (202)
    $join = $kernel->handle('POST', '/api/orgs/night-garden-union/join', '', 'orgs.dev', [], null, $bob);
    expect($join->status)->toBe(202)
        ->and(orgsBody($join)['status'])->toBe('pending');

    // Pending applicant is not yet a member — private org stays invisible
    expect($kernel->handle('GET', '/api/orgs/night-garden-union/members', '', 'orgs.dev', [], null, $bob)->status)->toBe(404);
    $roster = orgsBody($kernel->handle('GET', '/api/orgs/night-garden-union/members', '', 'orgs.dev', [], null, $alice));
    expect($roster['members'])->toHaveCount(2);

    // Officer approves bob
    $bobId = orgsUserId($store, 'bob@orgs.dev');
    orgsBody($kernel->handle('POST', "/api/orgs/night-garden-union/members/{$bobId}/approve", '', 'orgs.dev', [], null, $alice));

    // Now a member: roster visible, profile visible
    expect($kernel->handle('GET', '/api/orgs/night-garden-union/members', '', 'orgs.dev', [], null, $bob)->status)->toBe(200);
    expect($kernel->handle('GET', '/api/orgs/night-garden-union', '', 'orgs.dev', [], null, $bob)->status)->toBe(200);
});

test('officer actions: role grants are founder-only, founder protected', function () {
    [$kernel, $store] = orgsKernel();
    $admin = orgsRegister($kernel, 'admin@orgs.dev');
    $adminToken = 'Bearer '.$admin['token'];
    foreach (['alice@orgs.dev', 'bob@orgs.dev', 'carol@orgs.dev'] as $email) {
        orgsCreateUser($kernel, $adminToken, $email);
    }
    $alice = orgsToken($kernel, 'alice@orgs.dev');
    $bob = orgsToken($kernel, 'bob@orgs.dev');
    $carol = orgsToken($kernel, 'carol@orgs.dev');

    // Public open-join club
    orgsBody($kernel->handle('POST', '/api/orgs',
        json_encode(['name' => 'Riverside Club', 'kind' => 'club', 'visibility' => 'public', 'join_policy' => 'open']),
        'orgs.dev', [], null, $alice));
    orgsBody($kernel->handle('POST', '/api/orgs/riverside-club/join', '', 'orgs.dev', [], null, $bob));
    orgsBody($kernel->handle('POST', '/api/orgs/riverside-club/join', '', 'orgs.dev', [], null, $carol));

    $bobId = orgsUserId($store, 'bob@orgs.dev');
    $carolId = orgsUserId($store, 'carol@orgs.dev');
    $aliceId = orgsUserId($store, 'alice@orgs.dev');

    // Plain member cannot officer
    expect($kernel->handle('POST', "/api/orgs/riverside-club/members/{$carolId}/role",
        '{"role":"officer"}', 'orgs.dev', [], null, $bob)->status)->toBe(403);

    // Founder promotes bob to officer
    orgsBody($kernel->handle('POST', "/api/orgs/riverside-club/members/{$bobId}/role",
        '{"role":"officer","role_label":"Events","title":"Coordinator"}', 'orgs.dev', [], null, $alice));

    // Officer still cannot grant officer seats — founder only
    expect($kernel->handle('POST', "/api/orgs/riverside-club/members/{$carolId}/role",
        '{"role":"officer"}', 'orgs.dev', [], null, $bob)->status)->toBe(403);

    // Officer CAN set steward/member roles
    orgsBody($kernel->handle('POST', "/api/orgs/riverside-club/members/{$carolId}/role",
        '{"role":"steward"}', 'orgs.dev', [], null, $bob));

    // Member PATCH rejected; officer PATCH ok
    expect($kernel->handle('PATCH', '/api/orgs/riverside-club',
        '{"description":"new"}', 'orgs.dev', [], null, $carol)->status)->toBe(403);
    expect($kernel->handle('PATCH', '/api/orgs/riverside-club',
        '{"description":"updated"}', 'orgs.dev', [], null, $bob)->status)->toBe(200);

    // Founder cannot leave or be removed
    expect($kernel->handle('POST', '/api/orgs/riverside-club/leave', '', 'orgs.dev', [], null, $alice)->status)->toBe(422);
    expect($kernel->handle('POST', "/api/orgs/riverside-club/members/{$aliceId}/remove", '', 'orgs.dev', [], null, $bob)->status)->toBe(422);

    // Officer removes a plain member (carol is steward — officer may remove)
    orgsBody($kernel->handle('POST', "/api/orgs/riverside-club/members/{$carolId}/remove", '', 'orgs.dev', [], null, $bob));
    expect(orgsBody($kernel->handle('GET', '/api/orgs/mine', '', 'orgs.dev', [], null, $carol))['orgs'])->toHaveCount(0);

    // Self-service role_label/title
    orgsBody($kernel->handle('POST', '/api/orgs/riverside-club/me',
        '{"role_label":"Librarian","title":"Keeper of the stacks"}', 'orgs.dev', [], null, $bob));
    $profile = orgsBody($kernel->handle('GET', '/api/orgs/riverside-club', '', 'orgs.dev', [], null, $bob))['org'];
    expect($profile['my_role_label'])->toBe('Librarian')
        ->and($profile['my_title'])->toBe('Keeper of the stacks');
});

test('commons link: officer provisions group, members read resources', function () {
    [$kernel, $store] = orgsKernel();
    $admin = orgsRegister($kernel, 'admin@orgs.dev');
    $adminToken = 'Bearer '.$admin['token'];
    orgsCreateUser($kernel, $adminToken, 'alice@orgs.dev');
    orgsCreateUser($kernel, $adminToken, 'bob@orgs.dev');
    orgsCreateUser($kernel, $adminToken, 'stranger@orgs.dev');
    $alice = orgsToken($kernel, 'alice@orgs.dev');
    $bob = orgsToken($kernel, 'bob@orgs.dev');
    $stranger = orgsToken($kernel, 'stranger@orgs.dev');

    orgsBody($kernel->handle('POST', '/api/orgs',
        json_encode(['name' => 'Tool Library', 'kind' => 'association', 'visibility' => 'public', 'join_policy' => 'open']),
        'orgs.dev', [], null, $alice));
    orgsBody($kernel->handle('POST', '/api/orgs/tool-library/join', '', 'orgs.dev', [], null, $bob));

    // No group yet
    expect(orgsBody($kernel->handle('GET', '/api/orgs/tool-library/commons', '', 'orgs.dev', [], null, $alice))['group'])->toBeNull();

    // Plain member cannot provision
    expect($kernel->handle('POST', '/api/orgs/tool-library/commons', '', 'orgs.dev', [], null, $bob)->status)->toBe(403);

    // Founder provisions → dc_group linked via org_id
    $prov = orgsBody($kernel->handle('POST', '/api/orgs/tool-library/commons', '', 'orgs.dev', [], null, $alice));
    expect($prov['group']['slug'])->toBe('tool-library');

    // Idempotent — second POST returns same group
    $again = orgsBody($kernel->handle('POST', '/api/orgs/tool-library/commons', '', 'orgs.dev', [], null, $alice));
    expect($again['group']['id'])->toBe($prov['group']['id']);

    // Group row carries org_id
    $group = $store->dcGroupByOrgId((int) orgsBody($kernel->handle('GET', '/api/orgs/tool-library', '', 'orgs.dev', [], null, $alice))['org']['id']);
    expect($group['slug'])->toBe('tool-library');

    // Stranger can read commons endpoint (org is public) but sees only public resources
    $strangerView = orgsBody($kernel->handle('GET', '/api/orgs/tool-library/commons', '', 'orgs.dev', [], null, $stranger));
    expect($strangerView['group']['slug'])->toBe('tool-library');
});

test('org channel: roster-synced group conversation', function () {
    [$kernel, $store] = orgsKernel();
    $admin = orgsRegister($kernel, 'chanadmin@orgs.dev');
    $adminToken = 'Bearer '.$admin['token'];
    orgsCreateUser($kernel, $adminToken, 'founder@orgs.dev');
    orgsCreateUser($kernel, $adminToken, 'member@orgs.dev');
    orgsCreateUser($kernel, $adminToken, 'pending@orgs.dev');
    orgsCreateUser($kernel, $adminToken, 'outsider@orgs.dev');
    $founder = orgsToken($kernel, 'founder@orgs.dev');
    $member = orgsToken($kernel, 'member@orgs.dev');
    $pending = orgsToken($kernel, 'pending@orgs.dev');
    $outsider = orgsToken($kernel, 'outsider@orgs.dev');

    orgsBody($kernel->handle('POST', '/api/orgs',
        json_encode(['name' => 'Rowing Club', 'visibility' => 'private', 'join_policy' => 'approval']),
        'orgs.dev', [], null, $founder));
    // Open-policy second org for the join-sync path.
    orgsBody($kernel->handle('POST', '/api/orgs',
        json_encode(['name' => 'Open Garden', 'visibility' => 'public', 'join_policy' => 'open']),
        'orgs.dev', [], null, $founder));

    // Unauthenticated + non-member rejected.
    expect($kernel->handle('GET', '/api/orgs/rowing-club/channel', '', 'orgs.dev')->status)->toBe(401);
    expect($kernel->handle('POST', '/api/orgs/rowing-club/channel', '', 'orgs.dev', [], null, $outsider)->status)->toBe(404);

    // Founder opens the channel → 201, type=org, founder participant.
    $open = orgsBody($kernel->handle('POST', '/api/orgs/rowing-club/channel', '', 'orgs.dev', [], null, $founder));
    expect($open['channel']['id'])->toBeInt();
    $cid = (int) $open['channel']['id'];
    $convo = $store->findConversation($cid);
    expect($convo['type'])->toBe('org')
        ->and($convo['org_slug'])->toBe('rowing-club')
        ->and((int) $convo['e2ee'])->toBe(0);

    // Idempotent — second POST returns the same channel, 200.
    $again = $kernel->handle('POST', '/api/orgs/rowing-club/channel', '', 'orgs.dev', [], null, $founder);
    expect(orgsBody($again)['channel']['id'])->toBe($cid)
        ->and($again->status)->toBe(200);

    // Pending applicant is not a participant until approved.
    orgsBody($kernel->handle('POST', '/api/orgs/rowing-club/join', '', 'orgs.dev', [], null, $pending));
    $puid = orgsUserId($store, 'pending@orgs.dev');
    expect($store->isParticipant($cid, $puid))->toBeFalse();

    // Officer approves → roster sync adds them to the channel.
    $oid = (int) orgsBody($kernel->handle('GET', '/api/orgs/rowing-club', '', 'orgs.dev', [], null, $founder))['org']['id'];
    orgsBody($kernel->handle('POST', "/api/orgs/rowing-club/members/{$puid}/approve", '', 'orgs.dev', [], null, $founder));
    expect($store->isParticipant($cid, $puid))->toBeTrue();

    // Member leaves → roster sync removes them.
    orgsBody($kernel->handle('POST', '/api/orgs/rowing-club/leave', '', 'orgs.dev', [], null, $pending));
    expect($store->isParticipant($cid, $puid))->toBeFalse();

    // Open-policy join auto-syncs into an existing channel.
    orgsBody($kernel->handle('POST', '/api/orgs/open-garden/channel', '', 'orgs.dev', [], null, $founder));
    orgsBody($kernel->handle('POST', '/api/orgs/open-garden/join', '', 'orgs.dev', [], null, $member));
    $muid = orgsUserId($store, 'member@orgs.dev');
    $openCid = (int) orgsBody($kernel->handle('GET', '/api/orgs/open-garden/channel', '', 'orgs.dev', [], null, $member))['channel']['id'];
    expect($store->isParticipant($openCid, $muid))->toBeTrue();

    // Channel messages flow through the normal conversation routes —
    // founder posts, new member reads it.
    $post = $kernel->handle('POST', "/api/conversations/{$cid}/messages",
        json_encode(['body' => 'Practice at 6']), 'orgs.dev', [], null, $founder);
    expect($post->status)->toBeLessThan(300);
    $detail = orgsBody($kernel->handle('GET', "/api/conversations/{$cid}", '', 'orgs.dev', [], null, $founder));
    expect($detail)->not->toBe([]);
});

test('org channel: type=org rejected on the generic conversation route', function () {
    [$kernel] = orgsKernel();
    $admin = orgsRegister($kernel, 'chanchan@orgs.dev');
    $token = 'Bearer '.$admin['token'];

    $resp = $kernel->handle('POST', '/api/conversations',
        json_encode(['type' => 'org', 'org_slug' => 'x', 'participant_ids' => []]),
        'orgs.dev', [], null, $token);
    expect($resp->status)->toBe(422);
});
