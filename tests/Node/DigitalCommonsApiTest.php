<?php

declare(strict_types=1);

use TendrilMesh\Node\Content\ContentStore;
use TendrilMesh\Node\Http\Kernel;
use TendrilMesh\Node\Tests\Support\KernelFactory;

function commonsKernel(): array
{
    [$kernel, $store] = KernelFactory::make('digitalcommons');

    return [$kernel, $store];
}
/** Register a user, bump reputation, return [userId, bearerToken]. */
function commonsUser(Kernel $kernel, ContentStore $store, string $name, string $email, float $score = 15.0): array
{
    $response = $kernel->handle('POST', '/api/auth/register',
        json_encode(['name' => $name, 'email' => $email, 'password' => 'password123']), 'test.dev');
    $body = json_decode($response->body, true);
    $id = (int) $body['user']['id'];
    if ($score > 0) {
        $store->applyReputationDelta($id, $score, 'admin_adjustment', null, []);
    }

    return [$id, 'Bearer '.$body['token']];
}

test('digital commons requires authentication', function () {
    [$kernel] = commonsKernel();

    expect($kernel->handle('GET', '/api/digital-commons/resources', '', 'test.dev')->status)->toBe(401)
        ->and($kernel->handle('GET', '/api/digital-commons/trending', '', 'test.dev')->status)->toBe(401);
});

test('digital commons rejects users below reputation threshold', function () {
    [$kernel, $store] = commonsKernel();
    commonsUser($kernel, $store, 'Admin', 'admin-commons@test.dev'); // first user = admin
    [, $token] = commonsUser($kernel, $store, 'New', 'new@test.dev', 0.0);

    $response = $kernel->handle('GET', '/api/digital-commons/resources', '', 'test.dev', [], null, $token);
    expect($response->status)->toBe(403);
});

test('resource CRUD browse search rate and share', function () {
    [$kernel, $store] = commonsKernel();
    [$userId, $token] = commonsUser($kernel, $store, 'Member', 'member@test.dev');

    // Create
    $create = $kernel->handle('POST', '/api/digital-commons/resources',
        json_encode(['name' => 'Mixtape', 'type' => 'audio', 'category' => 'music',
            'description' => 'First tape', 'license' => 'CC-BY', 'tags' => ['music', 'tape']]),
        'test.dev', [], null, $token);
    $created = json_decode($create->body, true);
    expect($create->status)->toBe(201)
        ->and($created['name'])->toBe('Mixtape')
        ->and($created['owner_id'])->toBe($userId)
        ->and($created['tags'])->toBe(['music', 'tape']);

    $id = $created['id'];

    // List + filters
    $list = $kernel->handle('GET', '/api/digital-commons/resources', '', 'test.dev',
        ['type' => 'audio'], null, $token);
    $listBody = json_decode($list->body, true);
    expect($listBody['total'])->toBe(1);

    // Search
    $search = $kernel->handle('GET', '/api/digital-commons/search', '', 'test.dev',
        ['q' => 'Mixtape'], null, $token);
    expect(json_decode($search->body, true)['results'])->toHaveCount(1);

    // Tags + categories + trending
    $tags = $kernel->handle('GET', '/api/digital-commons/tags', '', 'test.dev', [], null, $token);
    expect(json_decode($tags->body, true)['tags'])->toContain(['tag' => 'music', 'count' => 1]);
    $cats = $kernel->handle('GET', '/api/digital-commons/categories', '', 'test.dev', [], null, $token);
    expect(json_decode($cats->body, true)['categories'])->toContain('music');
    $trending = $kernel->handle('GET', '/api/digital-commons/trending', '', 'test.dev', [], null, $token);
    expect(json_decode($trending->body, true)['trending'])->toHaveCount(1);

    // Rate twice (upsert) then check average
    $kernel->handle('POST', "/api/digital-commons/resources/{$id}/rate", '{"rating":5}', 'test.dev', [], null, $token);
    $kernel->handle('POST', "/api/digital-commons/resources/{$id}/rate", '{"rating":3}', 'test.dev', [], null, $token);
    $resource = $kernel->handle('GET', "/api/digital-commons/resources/{$id}", '', 'test.dev', [], null, $token);
    $resourceBody = json_decode($resource->body, true);
    expect($resourceBody['rating_avg'])->toEqual(3.0)
        ->and($resourceBody['rating_count'])->toBe(1);

    // Share
    $share = $kernel->handle('POST', "/api/digital-commons/resources/{$id}/share", '{}', 'test.dev', [], null, $token);
    expect(json_decode($share->body, true)['share_url'])->toBe("/api/digital-commons/resources/{$id}");

    // Another user cannot delete it; owner can
    [, $otherToken] = commonsUser($kernel, $store, 'Other', 'other@test.dev');
    $denied = $kernel->handle('DELETE', "/api/digital-commons/resources/{$id}", '', 'test.dev', [], null, $otherToken);
    expect($denied->status)->toBe(403);

    $deleted = $kernel->handle('DELETE', "/api/digital-commons/resources/{$id}", '', 'test.dev', [], null, $token);
    expect($deleted->status)->toBe(200);
});

test('file upload stores the resource file and download serves it', function () {
    [$kernel, $store] = commonsKernel();
    [$userId, $token] = commonsUser($kernel, $store, 'Member', 'member2@test.dev');

    $create = $kernel->handle('POST', '/api/digital-commons/resources',
        json_encode(['name' => 'Demo', 'type' => 'document']), 'test.dev', [], null, $token);
    $id = json_decode($create->body, true)['id'];

    // Simulate an uploaded file: php -S tests can't use move_uploaded_file, so
    // write the tmp file ourselves and pass a files array.
    $tmp = tempnam(sys_get_temp_dir(), 'dc-upload');
    file_put_contents($tmp, 'hello commons');
    $files = ['file' => ['name' => 'demo.txt', 'type' => 'text/plain', 'tmp_name' => $tmp, 'size' => 13, 'error' => UPLOAD_ERR_OK]];

    $response = $kernel->handle('POST', "/api/digital-commons/resources/{$id}/upload", '',
        'test.dev', [], null, $token, $files);
    $uploaded = json_decode($response->body, true);
    expect($response->status)->toBe(200)
        ->and($uploaded['original_name'])->toBe('demo.txt')
        ->and($uploaded['file_size'])->toBe(13);

    // Download requires auth; ?token= works for browser navigations
    $denied = $kernel->handle('GET', "/api/digital-commons/resources/{$id}/download", '', 'test.dev');
    expect($denied->status)->toBe(401);

    $download = $kernel->handle('GET', "/api/digital-commons/resources/{$id}/download", '',
        'test.dev', ['token' => substr($token, 7)]);
    expect($download->status)->toBe(200);

    // Downloads counter incremented
    $resource = $store->findDcResource($id);
    expect($resource['downloads'])->toBe(1);
});

test('resource rows expose template-friendly labels and comma-string tags', function () {
    [$kernel, $store] = commonsKernel();
    [, $token] = commonsUser($kernel, $store, 'Member', 'labels@test.dev');

    $create = $kernel->handle('POST', '/api/digital-commons/resources',
        '{"name":"Zine","type":"document","tags":"music, tape"}',
        'test.dev', [], null, $token);
    $created = json_decode($create->body, true);
    expect($created['tags'])->toBe(['music', 'tape']);
    expect($created['tags_label'])->toBe('music, tape');
    expect($created['download_count'])->toBe(0);
    expect($created['rating'])->toEqual(0.0);
    expect($created['created_label'])->toBe(substr((string) $created['created_at'], 0, 10));
    expect($created['has_file'])->toBeFalse();

    $list = $kernel->handle('GET', '/api/digital-commons/resources', '', 'test.dev', [], null, $token);
    $row = json_decode($list->body, true)['data'][0];
    expect($row['tags_label'])->toBe('music, tape')
        ->and($row)->toHaveKey('size_label');
});

test('edit proposals: create, list, merge applies changes, decline works', function () {
    [$kernel, $store] = commonsKernel();
    [, $adminToken] = commonsUser($kernel, $store, 'Root', 'root-commons@test.dev'); // first user = admin
    [$ownerId, $ownerToken] = commonsUser($kernel, $store, 'Owner', 'owner@test.dev');
    [$editorId, $editorToken] = commonsUser($kernel, $store, 'Editor', 'editor@test.dev');

    // Owner publishes a dataset resource
    $create = $kernel->handle('POST', '/api/digital-commons/resources',
        json_encode(['name' => 'Species Counts', 'type' => 'dataset', 'category' => 'field-data',
            'payload' => ['columns' => ['species', 'count'], 'rows' => [['owl', 3]]]]),
        'test.dev', [], null, $ownerToken);
    $resource = json_decode($create->body, true);
    expect($create->status)->toBe(201)
        ->and($resource['payload']['rows'])->toBe([['owl', 3]]);
    $rid = (int) $resource['id'];

    // Editor proposes a metadata fix + a dataset row append
    $p1 = $kernel->handle('POST', "/api/digital-commons/resources/{$rid}/proposals",
        json_encode(['kind' => 'metadata', 'payload' => ['description' => 'Updated counts', 'license' => 'CC0']]),
        'test.dev', [], null, $editorToken);
    expect($p1->status)->toBe(201);
    $prop1 = json_decode($p1->body, true);

    $p2 = $kernel->handle('POST', "/api/digital-commons/resources/{$rid}/proposals",
        json_encode(['kind' => 'dataset', 'payload' => ['ops' => [['op' => 'append', 'row' => ['heron', 7]]]]]),
        'test.dev', [], null, $editorToken);
    expect($p2->status)->toBe(201);
    $prop2 = json_decode($p2->body, true);

    // Proposals listed on the resource
    $list = $kernel->handle('GET', "/api/digital-commons/resources/{$rid}/proposals", '', 'test.dev', [], null, $ownerToken);
    expect(json_decode($list->body, true)['proposals'])->toHaveCount(2);

    // Editor cannot merge own proposals (not owner/admin)
    expect($kernel->handle('POST', "/api/digital-commons/proposals/{$prop1['id']}/merge", '', 'test.dev', [], null, $editorToken)->status)->toBe(403);

    // Owner merges metadata proposal → resource updated
    $merge = $kernel->handle('POST', "/api/digital-commons/proposals/{$prop1['id']}/merge", '', 'test.dev', [], null, $ownerToken);
    expect($merge->status)->toBe(200)
        ->and(json_decode($merge->body, true)['status'])->toBe('merged');
    $after = $store->findDcResource($rid);
    expect($after['description'])->toBe('Updated counts')
        ->and($after['license'])->toBe('CC0');

    // Admin merges dataset proposal → row appended
    $merge2 = $kernel->handle('POST', "/api/digital-commons/proposals/{$prop2['id']}/merge", '', 'test.dev', [], null, $adminToken);
    expect($merge2->status)->toBe(200);
    $after2 = $store->findDcResource($rid);
    expect($after2['payload']['rows'])->toBe([['owl', 3], ['heron', 7]]);

    // Resolved proposals can't merge again; decline path works
    expect($kernel->handle('POST', "/api/digital-commons/proposals/{$prop1['id']}/merge", '', 'test.dev', [], null, $ownerToken)->status)->toBe(409);

    $p3 = $kernel->handle('POST', "/api/digital-commons/resources/{$rid}/proposals",
        json_encode(['kind' => 'metadata', 'payload' => ['name' => 'Bad rename']]),
        'test.dev', [], null, $editorToken);
    $prop3 = json_decode($p3->body, true);
    $dec = $kernel->handle('POST', "/api/digital-commons/proposals/{$prop3['id']}/decline", '', 'test.dev', [], null, $ownerToken);
    expect(json_decode($dec->body, true)['status'])->toBe('declined')
        ->and($store->findDcResource($rid)['name'])->toBe('Species Counts');
});

test('content-addressed attestation: verify detects tampering', function () {
    [$kernel, $store] = commonsKernel();
    [, $token] = commonsUser($kernel, $store, 'Pub', 'pub@test.dev');

    $create = $kernel->handle('POST', '/api/digital-commons/resources',
        json_encode(['name' => 'Fee Guide 2026', 'type' => 'dataset', 'category' => 'reference',
            'payload' => ['columns' => ['code', 'fee'], 'rows' => [['D0120', 10500]]]]),
        'test.dev', [], null, $token);
    $id = json_decode($create->body, true)['id'];

    $v = json_decode($kernel->handle('GET', "/api/digital-commons/resources/{$id}/verify",
        '', 'test.dev', [], null, $token)->body, true);
    expect($v['verified'])->toBeTrue()
        ->and($v['content_hash'])->toHaveLength(64);

    // Tamper directly in DB → verify must fail
    $store->db()->prepare('UPDATE dc_resources SET payload = ? WHERE id = ?')
        ->execute([json_encode(['columns' => ['code'], 'rows' => [['X']]]), $id]);
    $v2 = json_decode($kernel->handle('GET', "/api/digital-commons/resources/{$id}/verify",
        '', 'test.dev', [], null, $token)->body, true);
    expect($v2['verified'])->toBeFalse();
});

test('commons participation flag gates the api', function () {
    [$kernel, $store] = commonsKernel();

    // Admin + member actors.
    $adminReg = $kernel->handle('POST', '/api/auth/register',
        json_encode(['name' => 'Root', 'email' => 'root@test.dev', 'password' => 'password123']), 'test.dev');
    $admin = json_decode($adminReg->body, true);
    $store->setUserRole((int) $admin['user']['id'], 'admin');
    $adminToken = 'Bearer '.$admin['token'];
    [, $memberToken] = commonsUser($kernel, $store, 'Member', 'member2@test.dev');

    // Default: participating.
    $en = json_decode($kernel->handle('GET', '/api/digital-commons/enabled', '', 'test.dev')->body, true);
    expect($en['enabled'])->toBeTrue();

    // Members can't toggle participation.
    $deny = $kernel->handle('POST', '/api/digital-commons/enabled',
        json_encode(['enabled' => false]), 'test.dev', [], null, $memberToken);
    expect($deny->status)->toBe(403);

    // Admin opts out → flag reports false and every other route 404s.
    $off = $kernel->handle('POST', '/api/digital-commons/enabled',
        json_encode(['enabled' => false]), 'test.dev', [], null, $adminToken);
    expect(json_decode($off->body, true)['enabled'])->toBeFalse();
    $en2 = json_decode($kernel->handle('GET', '/api/digital-commons/enabled', '', 'test.dev')->body, true);
    expect($en2['enabled'])->toBeFalse();
    expect($kernel->handle('GET', '/api/digital-commons/resources', '', 'test.dev', [], null, $adminToken)->status)
        ->toBe(404)
        ->and($kernel->handle('GET', '/api/digital-commons/trending', '', 'test.dev')->status)
        ->toBe(404);

    // Opt back in → routes serve again.
    $kernel->handle('POST', '/api/digital-commons/enabled',
        json_encode(['enabled' => true]), 'test.dev', [], null, $adminToken);
    expect($kernel->handle('GET', '/api/digital-commons/resources', '', 'test.dev', [], null, $adminToken)->status)
        ->toBe(200);
});

test('commons groups: create, join, file resources, site-declared groups', function () {
    [$kernel, $store, , $config] = KernelFactory::make('digitalcommons');
    [, $token] = commonsUser($kernel, $store, 'Member', 'groups@test.dev');

    // Site-declared group is provisioned on first listing.
    $declFile = $config->storagePath.'/site-definitions/digitalcommons.test.json';
    $decl = json_decode((string) file_get_contents($declFile), true);
    $decl['site']['commons'] = ['groups' => [
        ['name' => 'Health Professionals', 'slug' => 'health-professionals',
            'description' => 'Practitioners sharing resources.'],
    ]];
    file_put_contents($declFile, json_encode($decl));

    $list = $kernel->handle('GET', '/api/digital-commons/groups', '', 'digitalcommons.test', [], null, $token);
    $groups = json_decode($list->body, true)['groups'];
    expect($groups)->toHaveCount(1)
        ->and($groups[0]['slug'])->toBe('health-professionals')
        ->and($groups[0]['member_count'])->toBe(0);

    // Idempotent — second listing does not duplicate.
    $again = json_decode($kernel->handle('GET', '/api/digital-commons/groups', '', 'digitalcommons.test', [], null, $token)->body, true);
    expect($again['groups'])->toHaveCount(1);

    // API-created group.
    $created = $kernel->handle('POST', '/api/digital-commons/groups',
        json_encode(['name' => 'Study Circle']), 'digitalcommons.test', [], null, $token);
    expect($created->status)->toBe(201);
    $dup = $kernel->handle('POST', '/api/digital-commons/groups',
        json_encode(['name' => 'Study Circle']), 'digitalcommons.test', [], null, $token);
    expect($dup->status)->toBe(422);

    // Group detail + membership toggle.
    $detail = json_decode($kernel->handle('GET', '/api/digital-commons/groups/study-circle', '', 'digitalcommons.test', [], null, $token)->body, true);
    expect($detail['name'])->toBe('Study Circle')
        ->and($detail['viewer_is_member'])->toBeFalse();

    $join = json_decode($kernel->handle('POST', '/api/digital-commons/groups/study-circle/join', '{}', 'digitalcommons.test', [], null, $token)->body, true);
    expect($join['viewer_is_member'])->toBeTrue()
        ->and($join['member_count'])->toBe(1);
    $leave = json_decode($kernel->handle('POST', '/api/digital-commons/groups/study-circle/leave', '{}', 'digitalcommons.test', [], null, $token)->body, true);
    expect($leave['viewer_is_member'])->toBeFalse()
        ->and($leave['member_count'])->toBe(0);

    // File a resource into the declared group; filters and detail agree.
    $bad = $kernel->handle('POST', '/api/digital-commons/resources',
        json_encode(['name' => 'X', 'type' => 'document', 'group' => 'nope']), 'digitalcommons.test', [], null, $token);
    expect($bad->status)->toBe(422);

    $res = $kernel->handle('POST', '/api/digital-commons/resources',
        json_encode(['name' => 'Intake checklist', 'type' => 'document',
            'group' => 'health-professionals']), 'digitalcommons.test', [], null, $token);
    expect($res->status)->toBe(201)
        ->and(json_decode($res->body, true)['group_slug'])->toBe('health-professionals');

    $filtered = json_decode($kernel->handle('GET', '/api/digital-commons/resources', '', 'digitalcommons.test',
        ['group' => 'health-professionals'], null, $token)->body, true);
    expect($filtered['total'])->toBe(1)
        ->and($filtered['data'][0]['name'])->toBe('Intake checklist');

    $hp = json_decode($kernel->handle('GET', '/api/digital-commons/groups/health-professionals', '', 'digitalcommons.test', [], null, $token)->body, true);
    expect($hp['resource_count'])->toBe(1)
        ->and($hp['resources'])->toHaveCount(1);

    // Unknown group detail 404s.
    expect($kernel->handle('GET', '/api/digital-commons/groups/missing', '', 'digitalcommons.test', [], null, $token)->status)->toBe(404);
});
