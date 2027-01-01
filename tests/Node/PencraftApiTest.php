<?php

declare(strict_types=1);

use TendrilMesh\Node\Http\Kernel;
use TendrilMesh\Node\Tests\Support\KernelFactory;

function pcKernel(): Kernel
{
    [$kernel] = KernelFactory::make('pencraft');

    return $kernel;
}

function pcUser(Kernel $kernel, string $email, string $name = 'Editor'): string
{
    $reg = json_decode($kernel->handle('POST', '/api/auth/register',
        json_encode(['name' => $name, 'email' => $email, 'password' => 'password123']),
        'pc.test')->body, true);

    return 'Bearer '.$reg['token'];
}

// The first registered user on a node is auto-admin — call pcAdmin
// BEFORE pcUser so the admin exists first.
function pcAdmin(Kernel $kernel, string $email): string
{
    return pcUser($kernel, $email, 'Admin');
}

function pcJson($response): array
{
    return json_decode($response->body, true) ?? [];
}

/** Set a user's org tier via the admin users API. */
function pcTier(Kernel $kernel, string $adminToken, string $email, int $tier): void
{
    $users = pcJson($kernel->handle('GET', '/api/users',
        '', 'pc.test', ['per_page' => 100], null, $adminToken));
    foreach (($users['data'] ?? []) as $u) {
        if (($u['email'] ?? '') === $email) {
            $kernel->handle('PUT', '/api/users/'.((int) $u['id']).'/tier',
                json_encode(['org_tier' => $tier]), 'pc.test', [], null, $adminToken);

            return;
        }
    }
    throw new RuntimeException("User {$email} not found");
}

test('pencraft requires authentication', function () {
    $kernel = pcKernel();

    expect($kernel->handle('GET', '/api/pencraft/board', '', 'pc.test')->status)->toBe(401)
        ->and($kernel->handle('POST', '/api/pencraft/docs', '{}', 'pc.test')->status)->toBe(401);
});

test('document workflow: draft → review → approved, publish gated on issue lock', function () {
    $kernel = pcKernel();
    $admin = pcAdmin($kernel, 'admin@pc.test');
    $author = pcUser($kernel, 'writer@pc.test', 'Writer');

    // Create draft
    $created = pcJson($kernel->handle('POST', '/api/pencraft/docs',
        json_encode(['title' => 'First Article', 'kind' => 'article', 'body' => 'Hello world']),
        'pc.test', [], null, $author));
    $slug = $created['doc']['slug'];
    expect($created['doc']['status'])->toBe('draft')
        ->and($created['doc']['word_count'])->toBe(2);

    // Author submits for review
    $submitted = pcJson($kernel->handle('POST', "/api/pencraft/docs/{$slug}/submit", '{}', 'pc.test', [], null, $author));
    expect($submitted['doc']['status'])->toBe('in_review');

    // Wrong transition rejected
    expect($kernel->handle('POST', "/api/pencraft/docs/{$slug}/publish", '{}', 'pc.test', [], null, $admin)->status)->toBe(409);

    // Non-admin cannot approve
    expect($kernel->handle('POST', "/api/pencraft/docs/{$slug}/approve", '{}', 'pc.test', [], null, $author)->status)->toBe(403);

    // Admin approves — still not published: no locked issue contains it
    $approved = pcJson($kernel->handle('POST', "/api/pencraft/docs/{$slug}/approve", '{}', 'pc.test', [], null, $admin));
    expect($approved['doc']['status'])->toBe('approved')
        ->and($approved['doc']['reviewed_by'])->not->toBeEmpty();

    expect($kernel->handle('POST', "/api/pencraft/docs/{$slug}/publish", '{}', 'pc.test', [], null, $admin)->status)->toBe(409);

    // Slot the doc into an issue and lock it — publish happens there
    $issueSlug = pcJson($kernel->handle('POST', '/api/pencraft/issues',
        json_encode(['title' => 'Issue One']), 'pc.test', [], null, $admin))['issue']['slug'];
    pcJson($kernel->handle('PUT', "/api/pencraft/issues/{$issueSlug}",
        json_encode(['items' => [$slug]]), 'pc.test', [], null, $admin));
    pcJson($kernel->handle('PUT', "/api/pencraft/issues/{$issueSlug}",
        json_encode(['status' => 'locked']), 'pc.test', [], null, $admin));

    $doc = pcJson($kernel->handle('GET', "/api/pencraft/docs/{$slug}", '', 'pc.test', [], null, $author));
    expect($doc['doc']['status'])->toBe('published');

    // Published docs are immutable — corrections are retractions
    expect($kernel->handle('PUT', "/api/pencraft/docs/{$slug}",
        json_encode(['title' => 'Changed']), 'pc.test', [], null, $author)->status)->toBe(409);
});

test('docs placed on the flatplan publish when the issue locks', function () {
    $kernel = pcKernel();
    $admin = pcAdmin($kernel, 'admin-fp@pc.test');
    $author = pcUser($kernel, 'w-fp@pc.test', 'Writer');

    $slug = pcJson($kernel->handle('POST', '/api/pencraft/docs',
        json_encode(['title' => 'Flatplan Piece']), 'pc.test', [], null, $author))['doc']['slug'];
    $kernel->handle('POST', "/api/pencraft/docs/{$slug}/submit", '{}', 'pc.test', [], null, $author);
    $kernel->handle('POST', "/api/pencraft/docs/{$slug}/approve", '{}', 'pc.test', [], null, $admin);

    // Issue with NO items — the doc only exists as a flatplan frame
    $issueSlug = pcJson($kernel->handle('POST', '/api/pencraft/issues',
        json_encode(['title' => 'FP Issue']), 'pc.test', [], null, $admin))['issue']['slug'];
    pcJson($kernel->handle('PUT', "/api/pencraft/issues/{$issueSlug}/flatplan",
        json_encode(['pages' => [['frames' => [
            ['type' => 'doc', 'ref' => $slug, 'x' => 10, 'y' => 10, 'w' => 50, 'h' => 30],
        ]]]]), 'pc.test', [], null, $admin));

    // Locking publishes it even though it was never in items
    pcJson($kernel->handle('PUT', "/api/pencraft/issues/{$issueSlug}",
        json_encode(['status' => 'locked']), 'pc.test', [], null, $admin));

    $doc = pcJson($kernel->handle('GET', "/api/pencraft/docs/{$slug}", '', 'pc.test', [], null, $author));
    expect($doc['doc']['status'])->toBe('published');
});

test('unapprove returns an approved doc to draft with an optional note', function () {
    $kernel = pcKernel();
    $admin = pcAdmin($kernel, 'admin-un@pc.test');
    $author = pcUser($kernel, 'w-un@pc.test', 'Writer');
    $other = pcUser($kernel, 'other-un@pc.test', 'Other');

    $slug = pcJson($kernel->handle('POST', '/api/pencraft/docs',
        json_encode(['title' => 'Approved Piece']), 'pc.test', [], null, $author))['doc']['slug'];
    $kernel->handle('POST', "/api/pencraft/docs/{$slug}/submit", '{}', 'pc.test', [], null, $author);
    $kernel->handle('POST', "/api/pencraft/docs/{$slug}/approve", '{}', 'pc.test', [], null, $admin);

    // Unrelated non-admin cannot send it back
    expect($kernel->handle('POST', "/api/pencraft/docs/{$slug}/unapprove",
        '{}', 'pc.test', [], null, $other)->status)->toBe(403);

    // Author can — editors do make mistakes
    $back = pcJson($kernel->handle('POST', "/api/pencraft/docs/{$slug}/unapprove",
        json_encode(['note' => 'Approved the wrong piece']), 'pc.test', [], null, $author));
    expect($back['doc']['status'])->toBe('draft')
        ->and($back['doc']['revision_notes'][0]['kind'])->toBe('changes')
        ->and($back['doc']['revision_notes'][0]['note'])->toBe('Approved the wrong piece');
});

test('retraction is a valid document kind', function () {
    $kernel = pcKernel();
    $author = pcUser($kernel, 'w-retract@pc.test');

    $created = pcJson($kernel->handle('POST', '/api/pencraft/docs',
        json_encode(['title' => 'Correction', 'kind' => 'retraction']),
        'pc.test', [], null, $author));

    expect($created['doc']['kind'])->toBe('retraction');
});

test('request-changes returns doc to draft with a revision note', function () {
    $kernel = pcKernel();
    $admin = pcAdmin($kernel, 'admin2@pc.test');
    $author = pcUser($kernel, 'w2@pc.test');

    $slug = pcJson($kernel->handle('POST', '/api/pencraft/docs',
        json_encode(['title' => 'Draft Piece']), 'pc.test', [], null, $author))['doc']['slug'];
    $kernel->handle('POST', "/api/pencraft/docs/{$slug}/submit", '{}', 'pc.test', [], null, $author);

    $back = pcJson($kernel->handle('POST', "/api/pencraft/docs/{$slug}/request-changes",
        json_encode(['note' => 'Tighten the ending']), 'pc.test', [], null, $admin));

    expect($back['doc']['status'])->toBe('draft')
        ->and($back['doc']['revision_notes'][0]['note'])->toBe('Tighten the ending');
});

test('review notes: comments accumulate without moving the pipeline', function () {
    $kernel = pcKernel();
    $admin = pcAdmin($kernel, 'admin-notes@pc.test');
    $author = pcUser($kernel, 'w-notes@pc.test', 'Writer');
    $other = pcUser($kernel, 'other-notes@pc.test', 'Other');

    $slug = pcJson($kernel->handle('POST', '/api/pencraft/docs',
        json_encode(['title' => 'Discussed Piece']), 'pc.test', [], null, $author))['doc']['slug'];

    // Neither author nor a random editor... wait — author CAN comment.
    $c1 = pcJson($kernel->handle('POST', "/api/pencraft/docs/{$slug}/notes",
        json_encode(['note' => 'Love the lede']), 'pc.test', [], null, $admin));
    expect($c1['doc']['revision_notes'][0]['kind'])->toBe('comment')
        ->and($c1['doc']['revision_notes'][0]['note'])->toBe('Love the lede')
        ->and($c1['doc']['status'])->toBe('draft');

    // Author can reply — discussion goes both ways
    $c2 = pcJson($kernel->handle('POST', "/api/pencraft/docs/{$slug}/notes",
        json_encode(['note' => 'Thanks! Working on graf 2']), 'pc.test', [], null, $author));
    expect($c2['doc']['revision_notes'])->toHaveCount(2)
        ->and($c2['doc']['revision_notes'][1]['by'])->toBe('Writer');

    // Unrelated non-admin user cannot comment
    expect($kernel->handle('POST', "/api/pencraft/docs/{$slug}/notes",
        json_encode(['note' => 'hi']), 'pc.test', [], null, $other)->status)->toBe(403);

    // Empty note rejected
    expect($kernel->handle('POST', "/api/pencraft/docs/{$slug}/notes",
        json_encode(['note' => '  ']), 'pc.test', [], null, $admin)->status)->toBe(400);

    // request-changes still appends, tagged as 'changes'
    $kernel->handle('POST', "/api/pencraft/docs/{$slug}/submit", '{}', 'pc.test', [], null, $author);
    $back = pcJson($kernel->handle('POST', "/api/pencraft/docs/{$slug}/request-changes",
        json_encode(['note' => 'Fix graf 3']), 'pc.test', [], null, $admin));
    expect($back['doc']['revision_notes'])->toHaveCount(3)
        ->and($back['doc']['revision_notes'][2]['kind'])->toBe('changes');
});

test('edits never change workflow status', function () {
    $kernel = pcKernel();
    $admin = pcAdmin($kernel, 'admin3@pc.test');
    $author = pcUser($kernel, 'w3@pc.test');

    $slug = pcJson($kernel->handle('POST', '/api/pencraft/docs',
        json_encode(['title' => 'Editable']), 'pc.test', [], null, $author))['doc']['slug'];
    $kernel->handle('POST', "/api/pencraft/docs/{$slug}/submit", '{}', 'pc.test', [], null, $author);

    $edited = pcJson($kernel->handle('PUT', "/api/pencraft/docs/{$slug}",
        json_encode(['title' => 'Renamed', 'status' => 'published']), 'pc.test', [], null, $author));

    expect($edited['doc']['title'])->toBe('Renamed')
        ->and($edited['doc']['status'])->toBe('in_review');
});

test('board groups documents by status', function () {
    $kernel = pcKernel();
    $author = pcUser($kernel, 'w4@pc.test');

    pcJson($kernel->handle('POST', '/api/pencraft/docs',
        json_encode(['title' => 'D1']), 'pc.test', [], null, $author));
    $slug2 = pcJson($kernel->handle('POST', '/api/pencraft/docs',
        json_encode(['title' => 'D2']), 'pc.test', [], null, $author))['doc']['slug'];
    $kernel->handle('POST', "/api/pencraft/docs/{$slug2}/submit", '{}', 'pc.test', [], null, $author);

    $board = pcJson($kernel->handle('GET', '/api/pencraft/board', '', 'pc.test', [], null, $author));

    expect($board['draft'])->toHaveCount(1)
        ->and($board['in_review'])->toHaveCount(1)
        ->and($board['approved'])->toBeEmpty()
        ->and($board['published'])->toBeEmpty();
});

test('issues hold an ordered slug list and resolve documents', function () {
    $kernel = pcKernel();
    $admin = pcAdmin($kernel, 'admin5@pc.test');
    $author = pcUser($kernel, 'w5@pc.test');

    $slug = pcJson($kernel->handle('POST', '/api/pencraft/docs',
        json_encode(['title' => 'Issue Piece']), 'pc.test', [], null, $author))['doc']['slug'];

    $issue = pcJson($kernel->handle('POST', '/api/pencraft/issues',
        json_encode(['title' => 'Issue 1', 'release_date' => '2027-03-01', 'edition' => 'b&w']),
        'pc.test', [], null, $admin));
    $issueSlug = $issue['issue']['slug'];

    // Comma-string items (dashboard template path)
    $updated = pcJson($kernel->handle('PUT', "/api/pencraft/issues/{$issueSlug}",
        json_encode(['items' => "{$slug}, , other-doc"]), 'pc.test', [], null, $admin));
    expect($updated['issue']['items'])->toBe([$slug, 'other-doc']);

    $detail = pcJson($kernel->handle('GET', "/api/pencraft/issues/{$issueSlug}", '', 'pc.test', [], null, $admin));
    expect($detail['issue']['resolved'])->toHaveCount(1)
        ->and($detail['issue']['resolved'][0]['slug'])->toBe($slug);
});

test('delete rules: author draft only, admin anything', function () {
    $kernel = pcKernel();
    $admin = pcAdmin($kernel, 'admin7@pc.test');
    $author = pcUser($kernel, 'w6@pc.test');
    $other = pcUser($kernel, 'w7@pc.test');

    $slug = pcJson($kernel->handle('POST', '/api/pencraft/docs',
        json_encode(['title' => 'Deletable']), 'pc.test', [], null, $author))['doc']['slug'];

    // Other user cannot delete author's draft
    expect($kernel->handle('DELETE', "/api/pencraft/docs/{$slug}", '', 'pc.test', [], null, $other)->status)->toBe(403);

    // Author can delete own draft
    expect($kernel->handle('DELETE', "/api/pencraft/docs/{$slug}", '', 'pc.test', [], null, $author)->status)->toBe(200);

    // Admin can delete anyone's
    $slug2 = pcJson($kernel->handle('POST', '/api/pencraft/docs',
        json_encode(['title' => 'AdminDelete']), 'pc.test', [], null, $author))['doc']['slug'];
    expect($kernel->handle('DELETE', "/api/pencraft/docs/{$slug2}", '', 'pc.test', [], null, $admin)->status)->toBe(200);
});

test('issue items can be added and removed individually', function () {
    $kernel = pcKernel();
    $admin = pcAdmin($kernel, 'admin9@pc.test');
    $author = pcUser($kernel, 'w9@pc.test');

    $docA = pcJson($kernel->handle('POST', '/api/pencraft/docs',
        json_encode(['title' => 'Piece A']), 'pc.test', [], null, $author))['doc']['slug'];
    $docB = pcJson($kernel->handle('POST', '/api/pencraft/docs',
        json_encode(['title' => 'Piece B']), 'pc.test', [], null, $author))['doc']['slug'];

    $issueSlug = pcJson($kernel->handle('POST', '/api/pencraft/issues',
        json_encode(['title' => 'Issue X']), 'pc.test', [], null, $admin))['issue']['slug'];

    // Add both docs
    $kernel->handle('POST', "/api/pencraft/issues/{$issueSlug}/items",
        json_encode(['doc' => $docA]), 'pc.test', [], null, $admin);
    $kernel->handle('POST', "/api/pencraft/issues/{$issueSlug}/items",
        json_encode(['doc' => $docB]), 'pc.test', [], null, $admin);

    // Adding a missing doc 422s; re-adding is idempotent
    expect($kernel->handle('POST', "/api/pencraft/issues/{$issueSlug}/items",
        json_encode(['doc' => 'nope']), 'pc.test', [], null, $admin)->status)->toBe(422);
    $kernel->handle('POST', "/api/pencraft/issues/{$issueSlug}/items",
        json_encode(['doc' => $docA]), 'pc.test', [], null, $admin);

    $list = pcJson($kernel->handle('GET', '/api/pencraft/issues', '', 'pc.test', [], null, $admin));
    $issue = $list['issues'][0];
    expect($issue['items'])->toBe([$docA, $docB])
        ->and($issue['resolved'])->toHaveCount(2)
        ->and($issue['resolved'][0]['issue_slug'])->toBe($issueSlug)
        ->and($issue['available'])->toBeEmpty(); // drafts aren't candidates

    // Remove one
    $kernel->handle('DELETE', "/api/pencraft/issues/{$issueSlug}/items/{$docA}", '', 'pc.test', [], null, $admin);
    $after = pcJson($kernel->handle('GET', "/api/pencraft/issues/{$issueSlug}", '', 'pc.test', [], null, $admin));
    expect($after['issue']['items'])->toBe([$docB]);
});

test('available picker lists approved docs not in the issue', function () {
    $kernel = pcKernel();
    $admin = pcAdmin($kernel, 'admin10@pc.test');
    $author = pcUser($kernel, 'w10@pc.test');

    // One draft (not a candidate), one approved (candidate), one
    // published (already live — not a candidate either)
    $draft = pcJson($kernel->handle('POST', '/api/pencraft/docs',
        json_encode(['title' => 'Still Drafting']), 'pc.test', [], null, $author))['doc']['slug'];
    $approved = pcJson($kernel->handle('POST', '/api/pencraft/docs',
        json_encode(['title' => 'Ready Piece']), 'pc.test', [], null, $author))['doc']['slug'];
    $kernel->handle('POST', "/api/pencraft/docs/{$approved}/submit", '{}', 'pc.test', [], null, $author);
    $kernel->handle('POST', "/api/pencraft/docs/{$approved}/approve", '{}', 'pc.test', [], null, $admin);

    $liveIssue = pcJson($kernel->handle('POST', '/api/pencraft/issues',
        json_encode(['title' => 'Live Issue']), 'pc.test', [], null, $admin))['issue']['slug'];
    $published = pcJson($kernel->handle('POST', '/api/pencraft/docs',
        json_encode(['title' => 'Already Live']), 'pc.test', [], null, $author))['doc']['slug'];
    $kernel->handle('POST', "/api/pencraft/docs/{$published}/submit", '{}', 'pc.test', [], null, $author);
    $kernel->handle('POST', "/api/pencraft/docs/{$published}/approve", '{}', 'pc.test', [], null, $admin);
    $kernel->handle('POST', "/api/pencraft/issues/{$liveIssue}/items",
        json_encode(['doc' => $published]), 'pc.test', [], null, $admin);
    $kernel->handle('PUT', "/api/pencraft/issues/{$liveIssue}",
        json_encode(['status' => 'locked']), 'pc.test', [], null, $admin);
    expect(pcJson($kernel->handle('GET', "/api/pencraft/docs/{$published}", '', 'pc.test', [], null, $admin))['doc']['status'])->toBe('published');

    $issueSlug = pcJson($kernel->handle('POST', '/api/pencraft/issues',
        json_encode(['title' => 'Issue Y']), 'pc.test', [], null, $admin))['issue']['slug'];

    $list = pcJson($kernel->handle('GET', '/api/pencraft/issues', '', 'pc.test', [], null, $admin));
    $issueY = collect($list['issues'])->firstWhere('slug', $issueSlug);
    $slugs = array_map(fn ($d) => $d->slug ?? $d['slug'] ?? '', $issueY['available']);

    expect($slugs)->toContain($approved)->not->toContain($draft)->not->toContain($published);

    // Single-issue detail must expose the same picker list — the
    // Office assembly tab reads this endpoint.
    $detail = pcJson($kernel->handle('GET', "/api/pencraft/issues/{$issueSlug}", '', 'pc.test', [], null, $admin));
    $dSlugs = array_map(fn ($d) => $d->slug ?? $d['slug'] ?? '', $detail['issue']['available']);
    expect($dSlugs)->toContain($approved)->not->toContain($draft)->not->toContain($published);
});

test('published docs cannot be added to an issue', function () {
    $kernel = pcKernel();
    $admin = pcAdmin($kernel, 'admin11@pc.test');
    $author = pcUser($kernel, 'w11@pc.test');

    $liveIssue = pcJson($kernel->handle('POST', '/api/pencraft/issues',
        json_encode(['title' => 'Live Issue']), 'pc.test', [], null, $admin))['issue']['slug'];
    $published = pcJson($kernel->handle('POST', '/api/pencraft/docs',
        json_encode(['title' => 'Already Live']), 'pc.test', [], null, $author))['doc']['slug'];
    $kernel->handle('POST', "/api/pencraft/docs/{$published}/submit", '{}', 'pc.test', [], null, $author);
    $kernel->handle('POST', "/api/pencraft/docs/{$published}/approve", '{}', 'pc.test', [], null, $admin);
    $kernel->handle('POST', "/api/pencraft/issues/{$liveIssue}/items",
        json_encode(['doc' => $published]), 'pc.test', [], null, $admin);
    $kernel->handle('PUT', "/api/pencraft/issues/{$liveIssue}",
        json_encode(['status' => 'locked']), 'pc.test', [], null, $admin);

    $issueSlug = pcJson($kernel->handle('POST', '/api/pencraft/issues',
        json_encode(['title' => 'Issue Z']), 'pc.test', [], null, $admin))['issue']['slug'];

    // Single-add path
    expect($kernel->handle('POST', "/api/pencraft/issues/{$issueSlug}/items",
        json_encode(['doc' => $published]), 'pc.test', [], null, $admin)->status)->toBe(409);

    // Bulk items path (dashboard template / reorder save)
    expect($kernel->handle('PUT', "/api/pencraft/issues/{$issueSlug}",
        json_encode(['items' => [$published]]), 'pc.test', [], null, $admin)->status)->toBe(409);

    // And the issue is untouched
    $issue = pcJson($kernel->handle('GET', "/api/pencraft/issues/{$issueSlug}", '', 'pc.test', [], null, $admin));
    expect($issue['issue']['items'])->toBe([]);
});

test('flatplan round-trips on an issue and validates frames', function () {
    $kernel = pcKernel();
    $admin = pcAdmin($kernel, 'adminfp@pc.test');

    $doc = pcJson($kernel->handle('POST', '/api/pencraft/docs',
        json_encode(['title' => 'Layout Piece']), 'pc.test', [], null, $admin))['doc']['slug'];
    $issueSlug = pcJson($kernel->handle('POST', '/api/pencraft/issues',
        json_encode(['title' => 'Issue FP']), 'pc.test', [], null, $admin))['issue']['slug'];

    // Default before any save
    $empty = pcJson($kernel->handle('GET', "/api/pencraft/issues/{$issueSlug}/flatplan", '', 'pc.test', [], null, $admin));
    expect($empty['flatplan']['size'])->toBe('bmh_fold')
        ->and($empty['flatplan']['sheet']['w'])->toBe(17)
        ->and($empty['flatplan']['pages'])->toBe([]);

    $plan = [
        'size' => 'tabloid',
        'pages' => [[
            'id' => 'p1',
            'frames' => [
                ['type' => 'doc', 'ref' => $doc, 'x' => 0, 'y' => 0, 'w' => 55, 'h' => 100, 'caption' => 'main', 'headline' => true, 'columns' => 2],
                ['type' => 'asset', 'ref' => '/media/photo.jpg', 'x' => 55, 'y' => 0, 'w' => 45, 'h' => 40],
                ['type' => 'text', 'text' => 'Continued on page 2', 'x' => 55, 'y' => 80, 'w' => 45, 'h' => 20],
            ],
        ]],
    ];
    $saved = pcJson($kernel->handle('PUT', "/api/pencraft/issues/{$issueSlug}/flatplan",
        json_encode($plan), 'pc.test', [], null, $admin));
    expect($saved['flatplan']['pages'])->toHaveCount(1)
        ->and($saved['flatplan']['pages'][0]['frames'])->toHaveCount(3);

    $got = pcJson($kernel->handle('GET', "/api/pencraft/issues/{$issueSlug}/flatplan", '', 'pc.test', [], null, $admin));
    expect($got['flatplan']['size'])->toBe('tabloid')
        ->and($got['flatplan']['pages'][0]['frames'][0]['ref'])->toBe($doc)
        ->and($got['flatplan']['pages'][0]['frames'][0]['headline'])->toBeTrue()
        ->and($got['flatplan']['pages'][0]['frames'][0]['columns'])->toBe(2);

    // Sheet descriptor round-trips; bogus sheet rejected
    $withSheet = pcJson($kernel->handle('PUT', "/api/pencraft/issues/{$issueSlug}/flatplan",
        json_encode(['size' => 'custom',
            'sheet' => ['w' => 420, 'h' => 594, 'unit' => 'mm', 'label' => 'A2-ish'],
            'pages' => [['id' => 'p1', 'frames' => []]]]), 'pc.test', [], null, $admin));
    expect($withSheet['flatplan']['sheet']['unit'])->toBe('mm')
        ->and($withSheet['flatplan']['sheet']['label'])->toBe('A2-ish');
    expect($kernel->handle('PUT', "/api/pencraft/issues/{$issueSlug}/flatplan",
        json_encode(['sheet' => ['w' => -1, 'h' => 5], 'pages' => []]),
        'pc.test', [], null, $admin)->status)->toBe(422);

    // Issue detail carries the flatplan too
    $detail = pcJson($kernel->handle('GET', "/api/pencraft/issues/{$issueSlug}", '', 'pc.test', [], null, $admin));
    expect($detail['issue']['flatplan']['pages'])->toHaveCount(1);

    // Validation: bogus type, missing ref, bad geometry
    expect($kernel->handle('PUT', "/api/pencraft/issues/{$issueSlug}/flatplan",
        json_encode(['pages' => [['frames' => [['type' => 'video', 'x' => 0, 'y' => 0, 'w' => 10, 'h' => 10]]]]]),
        'pc.test', [], null, $admin)->status)->toBe(422);
    expect($kernel->handle('PUT', "/api/pencraft/issues/{$issueSlug}/flatplan",
        json_encode(['pages' => [['frames' => [['type' => 'doc', 'x' => 0, 'y' => 0, 'w' => 10, 'h' => 10]]]]]),
        'pc.test', [], null, $admin)->status)->toBe(422);
    expect($kernel->handle('PUT', "/api/pencraft/issues/{$issueSlug}/flatplan",
        json_encode(['pages' => [['frames' => [['type' => 'text', 'x' => -30, 'y' => 0, 'w' => 10, 'h' => 10]]]]]),
        'pc.test', [], null, $admin)->status)->toBe(422);
});

test('document tags normalize from strings or arrays and round-trip', function () {
    $kernel = pcKernel();
    $author = pcUser($kernel, 'tagger@pc.test', 'Tagger');

    // Comma-separated string on create → array, trimmed, deduped, capped
    $created = pcJson($kernel->handle('POST', '/api/pencraft/docs',
        json_encode(['title' => 'Song One', 'kind' => 'column',
            'tags' => 'song, folk , song,  ', 'body' => 'La la la']),
        'pc.test', [], null, $author));
    $slug = $created['doc']['slug'];
    expect($created['doc']['tags'])->toBe(['song', 'folk']);

    // Array form on update, junk entries dropped
    $updated = pcJson($kernel->handle('PUT', "/api/pencraft/docs/{$slug}",
        json_encode(['tags' => ['recipe', '', str_repeat('x', 50), 'recipe', 'poem']]),
        'pc.test', [], null, $author));
    expect($updated['doc']['tags'])->toBe(['recipe', 'poem']);

    // Detail returns them too
    $doc = pcJson($kernel->handle('GET', "/api/pencraft/docs/{$slug}", '', 'pc.test', [], null, $author));
    expect($doc['doc']['tags'])->toBe(['recipe', 'poem']);
});

test('document media list normalizes and round-trips', function () {
    $kernel = pcKernel();
    $author = pcUser($kernel, 'media@pc.test', 'Media');

    $created = pcJson($kernel->handle('POST', '/api/pencraft/docs',
        json_encode(['title' => 'Photo Essay', 'kind' => 'article',
            'media' => ['/wasm/user-assets/u1-a.png', ' /wasm/user-assets/u1-a.png ', ''],
            'body' => 'Words']),
        'pc.test', [], null, $author));
    $slug = $created['doc']['slug'];
    expect($created['doc']['media'])->toBe(['/wasm/user-assets/u1-a.png']);

    // Update replaces the list
    $updated = pcJson($kernel->handle('PUT', "/api/pencraft/docs/{$slug}",
        json_encode(['media' => ['/wasm/user-assets/u1-b.jpg']]),
        'pc.test', [], null, $author));
    expect($updated['doc']['media'])->toBe(['/wasm/user-assets/u1-b.jpg']);

    // Over-cap list truncates at 20
    $many = array_map(fn ($i) => "/wasm/u{$i}.png", range(1, 25));
    $capped = pcJson($kernel->handle('PUT', "/api/pencraft/docs/{$slug}",
        json_encode(['media' => $many]),
        'pc.test', [], null, $author));
    expect($capped['doc']['media'])->toHaveCount(20);
});

test('flatplan templates save, list, update, and delete', function () {
    $kernel = pcKernel();
    $admin = pcAdmin($kernel, 'admintpl@pc.test');
    $editor = pcUser($kernel, 'tpleditor@pc.test', 'Editor');

    expect($kernel->handle('GET', '/api/pencraft/flatplan-templates', '', 'pc.test')->status)->toBe(401);

    $plan = ['size' => 'bmh_fold', 'pages' => [['id' => 'p1', 'frames' => [
        ['type' => 'text', 'text' => 'Template frame', 'x' => 10, 'y' => 10, 'w' => 80, 'h' => 20],
    ]]]];

    // name required; flatplan validated like an issue save
    expect($kernel->handle('POST', '/api/pencraft/flatplan-templates',
        json_encode(['flatplan' => $plan]), 'pc.test', [], null, $admin)->status)->toBe(400);
    expect($kernel->handle('POST', '/api/pencraft/flatplan-templates',
        json_encode(['name' => 'Bad', 'flatplan' => ['pages' => [['frames' => [
            ['type' => 'nope', 'x' => 0, 'y' => 0, 'w' => 1, 'h' => 1],
        ]]]]]), 'pc.test', [], null, $admin)->status)->toBe(422);

    $created = pcJson($kernel->handle('POST', '/api/pencraft/flatplan-templates',
        json_encode(['name' => 'News Digest', 'flatplan' => $plan]), 'pc.test', [], null, $admin));
    expect($created['template']['name'])->toBe('News Digest')
        ->and($created['template']['flatplan']['pages'])->toHaveCount(1);
    $slug = $created['template']['slug'];

    $list = pcJson($kernel->handle('GET', '/api/pencraft/flatplan-templates', '', 'pc.test', [], null, $admin));
    expect($list['templates'])->toHaveCount(1)
        ->and($list['templates'][0]['slug'])->toBe($slug);

    $upd = pcJson($kernel->handle('PUT', "/api/pencraft/flatplan-templates/{$slug}",
        json_encode(['name' => 'Digest v2']), 'pc.test', [], null, $admin));
    expect($upd['template']['name'])->toBe('Digest v2')
        ->and($upd['template']['flatplan']['pages'])->toHaveCount(1);

    // delete is admin-only
    expect($kernel->handle('DELETE', "/api/pencraft/flatplan-templates/{$slug}", '', 'pc.test', [], null, $editor)->status)->toBe(403);
    expect($kernel->handle('DELETE', "/api/pencraft/flatplan-templates/{$slug}", '', 'pc.test', [], null, $admin)->status)->toBe(200);
    expect($kernel->handle('GET', "/api/pencraft/flatplan-templates/{$slug}", '', 'pc.test', [], null, $admin)->status)->toBe(404);
});

test('flatplan frame styling fields validate and round-trip', function () {
    $kernel = pcKernel();
    $admin = pcAdmin($kernel, 'adminstyle@pc.test');
    $issueSlug = pcJson($kernel->handle('POST', '/api/pencraft/issues',
        json_encode(['title' => 'Issue Style']), 'pc.test', [], null, $admin))['issue']['slug'];

    $plan = ['pages' => [['id' => 'p1', 'frames' => [
        ['type' => 'text', 'text' => 'Masthead', 'x' => 5, 'y' => 5, 'w' => 90, 'h' => 10,
            'color' => '#1a1a1a', 'bg' => 'rgb(250, 245, 235)', 'font' => 'Georgia, serif',
            'size' => 18, 'align' => 'center'],
        ['type' => 'doc', 'ref' => 'some-doc', 'x' => 5, 'y' => 20, 'w' => 45, 'h' => 60,
            'size' => 9.5, 'font' => 'Arial, sans-serif'],
        ['type' => 'shape', 'shape' => 'ellipse', 'text' => 'Events', 'x' => 60, 'y' => 5, 'w' => 30, 'h' => 12,
            'bg' => '#ffcc00', 'color' => '#222222'],
    ]]]];
    $saved = pcJson($kernel->handle('PUT', "/api/pencraft/issues/{$issueSlug}/flatplan",
        json_encode($plan), 'pc.test', [], null, $admin));
    $frames = $saved['flatplan']['pages'][0]['frames'];
    expect($frames[0]['color'])->toBe('#1a1a1a')
        ->and($frames[0]['bg'])->toBe('rgb(250, 245, 235)')
        ->and($frames[0]['font'])->toBe('Georgia, serif')
        ->and($frames[0]['size'])->toEqual(18)
        ->and($frames[0]['align'])->toBe('center')
        ->and($frames[1]['size'])->toBe(9.5)
        ->and($frames[2]['shape'])->toBe('ellipse')
        ->and($frames[2]['bg'])->toBe('#ffcc00');

    // bogus shape kind rejected; shape needs no ref
    expect($kernel->handle('PUT', "/api/pencraft/issues/{$issueSlug}/flatplan",
        json_encode(['pages' => [['frames' => [
            ['type' => 'shape', 'shape' => 'star', 'x' => 0, 'y' => 0, 'w' => 10, 'h' => 10],
        ]]]]), 'pc.test', [], null, $admin)->status)->toBe(422);

    // bogus color and bogus align rejected
    expect($kernel->handle('PUT', "/api/pencraft/issues/{$issueSlug}/flatplan",
        json_encode(['pages' => [['frames' => [
            ['type' => 'text', 'text' => 'x', 'x' => 0, 'y' => 0, 'w' => 10, 'h' => 10,
                'color' => 'url(javascript:alert(1))'],
        ]]]]), 'pc.test', [], null, $admin)->status)->toBe(422);
    expect($kernel->handle('PUT', "/api/pencraft/issues/{$issueSlug}/flatplan",
        json_encode(['pages' => [['frames' => [
            ['type' => 'text', 'text' => 'x', 'x' => 0, 'y' => 0, 'w' => 10, 'h' => 10,
                'align' => 'middle'],
        ]]]]), 'pc.test', [], null, $admin)->status)->toBe(422);
});

test('brand kits CRUD with style validation', function () {
    $kernel = pcKernel();
    $admin = pcAdmin($kernel, 'adminkit@pc.test');
    $editor = pcUser($kernel, 'kiteditor@pc.test', 'Editor');

    expect($kernel->handle('GET', '/api/pencraft/brand-kits', '', 'pc.test')->status)->toBe(401);

    $bad = $kernel->handle('POST', '/api/pencraft/brand-kits',
        json_encode(['name' => 'Bad', 'style' => ['color' => 'not-a-color!']]),
        'pc.test', [], null, $admin);
    expect($bad->status)->toBe(422);

    $created = pcJson($kernel->handle('POST', '/api/pencraft/brand-kits',
        json_encode(['name' => 'Newsprint', 'style' => [
            'color' => '#111111', 'bg' => '#f7f2e7', 'font' => 'Georgia, serif',
            'size' => 11, 'align' => 'left',
        ]]), 'pc.test', [], null, $admin));
    expect($created['brand_kit']['name'])->toBe('Newsprint')
        ->and($created['brand_kit']['style']['font'])->toBe('Georgia, serif')
        ->and($created['brand_kit']['style']['align'])->toBe('left');
    $slug = $created['brand_kit']['slug'];

    // empty style round-trips as an empty object on the wire
    $plain = pcJson($kernel->handle('POST', '/api/pencraft/brand-kits',
        json_encode(['name' => 'Plain']), 'pc.test', [], null, $admin));
    expect($plain['brand_kit']['style'])->toBe([]);

    $list = pcJson($kernel->handle('GET', '/api/pencraft/brand-kits', '', 'pc.test', [], null, $admin));
    expect($list['brand_kits'])->toHaveCount(2);

    $upd = pcJson($kernel->handle('PUT', "/api/pencraft/brand-kits/{$slug}",
        json_encode(['style' => ['color' => '#222222']]), 'pc.test', [], null, $admin));
    expect($upd['brand_kit']['style']['color'])->toBe('#222222')
        ->and($upd['brand_kit']['name'])->toBe('Newsprint');

    expect($kernel->handle('DELETE', "/api/pencraft/brand-kits/{$slug}", '', 'pc.test', [], null, $editor)->status)->toBe(403);
    expect($kernel->handle('DELETE', "/api/pencraft/brand-kits/{$slug}", '', 'pc.test', [], null, $admin)->status)->toBe(200);
});

test('org tiers gate editorial transitions and issue lock', function () {
    $kernel = pcKernel();
    $admin = pcAdmin($kernel, 'tier-admin@pc.test');
    $manager = pcUser($kernel, 'mgr@pc.test', 'Manager');
    $staff = pcUser($kernel, 'staff@pc.test', 'Staff');

    // Manager at Management (200); staff stays default Staff (100).
    pcTier($kernel, $admin, 'mgr@pc.test', 200);

    $doc = pcJson($kernel->handle('POST', '/api/pencraft/docs',
        json_encode(['title' => 'Gated Piece', 'kind' => 'article', 'body' => 'text']),
        'pc.test', [], null, $manager));
    $slug = $doc['doc']['slug'];
    $kernel->handle('POST', "/api/pencraft/docs/{$slug}/submit", '{}', 'pc.test', [], null, $manager);

    // Staff cannot approve; Management-tier manager can.
    expect($kernel->handle('POST', "/api/pencraft/docs/{$slug}/approve",
        '{}', 'pc.test', [], null, $staff)->status)->toBe(403);
    expect($kernel->handle('POST', "/api/pencraft/docs/{$slug}/approve",
        '{}', 'pc.test', [], null, $manager)->status)->toBe(200);

    // Issue lock (the print/publish moment) is tier-gated too.
    $issue = pcJson($kernel->handle('POST', '/api/pencraft/issues',
        json_encode(['title' => 'Issue X']), 'pc.test', [], null, $manager));
    $islug = $issue['issue']['slug'];
    $kernel->handle('PUT', "/api/pencraft/issues/{$islug}",
        json_encode(['items' => [$slug]]), 'pc.test', [], null, $manager);
    expect($kernel->handle('PUT', "/api/pencraft/issues/{$islug}",
        json_encode(['status' => 'locked']), 'pc.test', [], null, $staff)->status)->toBe(403);
    expect($kernel->handle('PUT', "/api/pencraft/issues/{$islug}",
        json_encode(['status' => 'locked']), 'pc.test', [], null, $manager)->status)->toBe(200);
});
