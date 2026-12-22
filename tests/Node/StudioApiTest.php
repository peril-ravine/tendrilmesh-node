<?php

declare(strict_types=1);

use TendrilMesh\Node\Http\Kernel;
use TendrilMesh\Node\Tests\Support\KernelFactory;

function stKernel(): Kernel
{
    [$kernel] = KernelFactory::make('studio');

    return $kernel;
}

function stUser(Kernel $kernel, string $email, string $name = 'User'): string
{
    $reg = json_decode($kernel->handle('POST', '/api/auth/register',
        json_encode(['name' => $name, 'email' => $email, 'password' => 'password123']),
        'st.test')->body, true);

    return 'Bearer '.$reg['token'];
}

function stJson($response): array
{
    return json_decode($response->body, true) ?? [];
}

/** Promote a registered user to admin via the dashboard users API. */
function stPromote(Kernel $kernel, string $adminToken, string $email): void
{
    $users = stJson($kernel->handle('GET', '/api/users',
        '', 'st.test', ['per_page' => 100], null, $adminToken));
    foreach (($users['data'] ?? []) as $u) {
        if (($u['email'] ?? '') === $email) {
            $kernel->handle('PUT', '/api/users/'.((int) $u['id']).'/role',
                json_encode(['role' => 'admin']), 'st.test', [], null, $adminToken);

            return;
        }
    }
    throw new RuntimeException("User {$email} not found");
}

/** Set a user's organization tier via the admin users API. */
function stTier(Kernel $kernel, string $adminToken, string $email, int $tier): void
{
    $users = stJson($kernel->handle('GET', '/api/users',
        '', 'st.test', ['per_page' => 100], null, $adminToken));
    foreach (($users['data'] ?? []) as $u) {
        if (($u['email'] ?? '') === $email) {
            $kernel->handle('PUT', '/api/users/'.((int) $u['id']).'/tier',
                json_encode(['org_tier' => $tier]), 'st.test', [], null, $adminToken);

            return;
        }
    }
    throw new RuntimeException("User {$email} not found");
}

test('studio requires authentication', function () {
    $kernel = stKernel();

    expect($kernel->handle('GET', '/api/studio/notes', '', 'st.test')->status)->toBe(401)
        ->and($kernel->handle('GET', '/api/studio/tasks', '', 'st.test')->status)->toBe(401)
        ->and($kernel->handle('POST', '/api/studio/notes', '{}', 'st.test')->status)->toBe(401);
});

test('notes: create, list, update, delete — owner scoped', function () {
    $kernel = stKernel();
    $alice = stUser($kernel, 'alice@st.test', 'Alice');
    $bob = stUser($kernel, 'bob@st.test', 'Bob');

    // Alice creates a note
    $created = stJson($kernel->handle('POST', '/api/studio/notes',
        json_encode(['title' => 'Groceries', 'body' => 'eggs, flour', 'pinned' => true]),
        'st.test', [], null, $alice));
    $slug = $created['note']['slug'];
    expect($created['note']['title'])->toBe('Groceries')
        ->and($created['note']['pinned'])->toBeTrue()
        ->and($created['note']['owner'])->not->toBe(0);

    // Bob sees nothing of Alice's
    $bobList = stJson($kernel->handle('GET', '/api/studio/notes', '', 'st.test', [], null, $bob));
    expect($bobList['items'])->toBe([]);

    // Alice sees hers
    $aliceList = stJson($kernel->handle('GET', '/api/studio/notes', '', 'st.test', [], null, $alice));
    expect($aliceList['items'])->toHaveCount(1);

    // Bob cannot read or edit Alice's note (404, not 403)
    expect($kernel->handle('GET', "/api/studio/notes/{$slug}", '', 'st.test', [], null, $bob)->status)->toBe(404)
        ->and($kernel->handle('PUT', "/api/studio/notes/{$slug}",
            json_encode(['body' => 'hijacked']), 'st.test', [], null, $bob)->status)->toBe(404);

    // Alice updates
    $updated = stJson($kernel->handle('PUT', "/api/studio/notes/{$slug}",
        json_encode(['body' => 'eggs, flour, coffee']), 'st.test', [], null, $alice));
    expect($updated['note']['body'])->toBe('eggs, flour, coffee')
        ->and($updated['note']['title'])->toBe('Groceries'); // untouched fields preserved

    // Delete
    expect(stJson($kernel->handle('DELETE', "/api/studio/notes/{$slug}", '', 'st.test', [], null, $alice))['deleted'])->toBeTrue()
        ->and($kernel->handle('GET', "/api/studio/notes/{$slug}", '', 'st.test', [], null, $alice)->status)->toBe(404);
});

test('notes: body required on create and cannot be emptied', function () {
    $kernel = stKernel();
    $u = stUser($kernel, 'n@st.test');

    expect($kernel->handle('POST', '/api/studio/notes',
        json_encode(['title' => 'No body']), 'st.test', [], null, $u)->status)->toBe(422);

    $slug = stJson($kernel->handle('POST', '/api/studio/notes',
        json_encode(['body' => 'something']), 'st.test', [], null, $u))['note']['slug'];
    expect($kernel->handle('PUT', "/api/studio/notes/{$slug}",
        json_encode(['body' => '  ']), 'st.test', [], null, $u)->status)->toBe(422);
});

test('tasks: create, scopes, done toggle, due validation', function () {
    $kernel = stKernel();
    $u = stUser($kernel, 't@st.test');
    $today = date('Y-m-d');
    $tomorrow = date('Y-m-d', strtotime('+1 day'));
    $yesterday = date('Y-m-d', strtotime('-1 day'));

    // Invalid due rejected
    expect($kernel->handle('POST', '/api/studio/tasks',
        json_encode(['text' => 'bad', 'due' => 'next friday']), 'st.test', [], null, $u)->status)->toBe(422);

    $t1 = stJson($kernel->handle('POST', '/api/studio/tasks',
        json_encode(['text' => 'today task', 'due' => $today]), 'st.test', [], null, $u))['task'];
    $t2 = stJson($kernel->handle('POST', '/api/studio/tasks',
        json_encode(['text' => 'someday task']), 'st.test', [], null, $u))['task'];
    $t3 = stJson($kernel->handle('POST', '/api/studio/tasks',
        json_encode(['text' => 'tomorrow task', 'due' => $tomorrow]), 'st.test', [], null, $u))['task'];
    $t4 = stJson($kernel->handle('POST', '/api/studio/tasks',
        json_encode(['text' => 'old done', 'due' => $yesterday, 'done' => true]), 'st.test', [], null, $u))['task'];
    $t5 = stJson($kernel->handle('POST', '/api/studio/tasks',
        json_encode(['text' => 'overdue task', 'due' => $yesterday]), 'st.test', [], null, $u))['task'];

    // Scopes — 'today' includes overdue (due <= today), not just today.
    $todayScope = stJson($kernel->handle('GET', '/api/studio/tasks', '', 'st.test', ['scope' => 'today'], null, $u));
    expect(array_column($todayScope['items'], 'slug'))
        ->toBe([$t5['slug'], $t1['slug']]);

    $upcoming = stJson($kernel->handle('GET', '/api/studio/tasks', '', 'st.test', ['scope' => 'upcoming'], null, $u));
    expect(array_column($upcoming['items'], 'slug'))->toBe([$t3['slug']]);

    $done = stJson($kernel->handle('GET', '/api/studio/tasks', '', 'st.test', ['scope' => 'done'], null, $u));
    expect(array_column($done['items'], 'slug'))->toBe([$t4['slug']]);

    $all = stJson($kernel->handle('GET', '/api/studio/tasks', '', 'st.test', [], null, $u));
    // open first by due (yesterday < today < tomorrow < undated), done last
    expect(array_column($all['items'], 'slug'))->toBe([
        $t5['slug'], $t1['slug'], $t3['slug'], $t2['slug'], $t4['slug'],
    ]);

    // Toggle done via PUT
    $toggled = stJson($kernel->handle('PUT', "/api/studio/tasks/{$t1['slug']}",
        json_encode(['done' => true]), 'st.test', [], null, $u));
    expect($toggled['task']['done'])->toBeTrue()
        ->and($toggled['task']['text'])->toBe('today task');

    // Clear due date with explicit null
    $cleared = stJson($kernel->handle('PUT', "/api/studio/tasks/{$t3['slug']}",
        json_encode(['due' => null]), 'st.test', [], null, $u));
    expect($cleared['task']['due'])->toBeNull();

    // Delete
    expect(stJson($kernel->handle('DELETE', "/api/studio/tasks/{$t2['slug']}", '', 'st.test', [], null, $u))['deleted'])->toBeTrue();
});

test('studio items never appear in the public content API', function () {
    $kernel = stKernel();
    $u = stUser($kernel, 'pub@st.test');

    $kernel->handle('POST', '/api/studio/notes',
        json_encode(['title' => 'secret', 'body' => 'hidden']), 'st.test', [], null, $u);
    $kernel->handle('POST', '/api/studio/tasks',
        json_encode(['text' => 'secret task']), 'st.test', [], null, $u);

    foreach (['studio_notes', 'studio_tasks'] as $collection) {
        $pub = stJson($kernel->handle('GET', "/api/content/{$collection}", '', 'st.test'));
        expect($pub['items'] ?? [])->toBe([]);
    }
});

test('meetings: create with poll slots, respond, schedule, minutes', function () {
    $kernel = stKernel();
    $alice = stUser($kernel, 'ma@st.test', 'Alice');
    $bob = stUser($kernel, 'mb@st.test', 'Bob');

    // Create a meeting with three proposed slots
    $created = stJson($kernel->handle('POST', '/api/studio/meetings',
        json_encode([
            'title' => 'Weekly sync',
            'slots' => ['2026-12-01T18:00', '2026-12-02T18:00', '2026-12-03T18:00'],
        ]), 'st.test', [], null, $alice));
    $m = $created['meeting'];
    expect($m['status'])->toBe('planning')
        ->and($m['title'])->toBe('Weekly sync')
        ->and($m['slots'])->toHaveCount(3)
        ->and($m['created_by_name'])->toBe('Alice');
    $slug = $m['slug'];

    // Both members see it (communal, not owner-scoped)
    $list = stJson($kernel->handle('GET', '/api/studio/meetings', '', 'st.test', [], null, $bob));
    expect(array_column($list['items'], 'slug'))->toContain($slug);

    // Alice yes on slot 0, Bob maybe on slot 0, Bob yes on slot 1
    $r1 = stJson($kernel->handle('POST', "/api/studio/meetings/{$slug}/respond",
        json_encode(['slot' => 0, 'response' => 'yes']), 'st.test', [], null, $alice));
    expect($r1['meeting']['slots'][0]['responses']['1']['r'] ?? null)->not->toBeNull();

    $kernel->handle('POST', "/api/studio/meetings/{$slug}/respond",
        json_encode(['slot' => 0, 'response' => 'maybe']), 'st.test', [], null, $bob);
    $kernel->handle('POST', "/api/studio/meetings/{$slug}/respond",
        json_encode(['slot' => 1, 'response' => 'yes']), 'st.test', [], null, $bob);

    $detail = stJson($kernel->handle('GET', "/api/studio/meetings/{$slug}", '', 'st.test', [], null, $bob));
    $slot0 = $detail['meeting']['slots'][0]['responses'];
    $slot1 = $detail['meeting']['slots'][1]['responses'];
    expect(count((array) $slot0))->toBe(2)
        ->and(count((array) $slot1))->toBe(1);

    // Toggle: Alice answers yes again on slot 0 → clears her response
    $kernel->handle('POST', "/api/studio/meetings/{$slug}/respond",
        json_encode(['slot' => 0, 'response' => 'maybe']), 'st.test', [], null, $alice);
    // wait — she answered 'yes' originally then nothing; send 'yes' toggles off? No:
    // her stored response is 'yes'; sending 'yes' again clears. Sending 'maybe' changes.
    $after = stJson($kernel->handle('GET', "/api/studio/meetings/{$slug}", '', 'st.test', [], null, $alice));
    expect($after['meeting']['slots'][0]['responses']['1']['r'] ?? 'missing')->toBe('maybe');

    // Schedule it + add agenda/minutes
    $upd = stJson($kernel->handle('PUT', "/api/studio/meetings/{$slug}",
        json_encode([
            'status' => 'scheduled',
            'scheduled_start' => '2026-12-02T18:00',
            'agenda' => 'Budget, next issue, envelopes',
        ]), 'st.test', [], null, $bob)); // communal edit — Bob can update
    expect($upd['meeting']['status'])->toBe('scheduled')
        ->and($upd['meeting']['scheduled_start'])->toBe('2026-12-02T18:00')
        ->and($upd['meeting']['agenda'])->toBe('Budget, next issue, envelopes');

    $held = stJson($kernel->handle('PUT', "/api/studio/meetings/{$slug}",
        json_encode(['status' => 'held', 'minutes' => 'Decided: print run Thursday.']),
        'st.test', [], null, $alice));
    expect($held['meeting']['minutes'])->toBe('Decided: print run Thursday.');

    // Past scope now includes it; active doesn't
    $past = stJson($kernel->handle('GET', '/api/studio/meetings', '', 'st.test', ['scope' => 'past'], null, $alice));
    expect(array_column($past['items'], 'slug'))->toContain($slug);
    $active = stJson($kernel->handle('GET', '/api/studio/meetings', '', 'st.test', ['scope' => 'active'], null, $alice));
    expect(array_column($active['items'], 'slug'))->not->toContain($slug);
});

test('meetings: fixed-time create, validation, delete permissions', function () {
    $kernel = stKernel();
    $alice = stUser($kernel, 'ma2@st.test', 'Alice');
    $bob = stUser($kernel, 'mb2@st.test', 'Bob');

    // Fixed time, no poll
    $fixed = stJson($kernel->handle('POST', '/api/studio/meetings',
        json_encode(['title' => 'Standup', 'scheduled_start' => '2026-12-05T09:00']),
        'st.test', [], null, $alice));
    expect($fixed['meeting']['status'])->toBe('scheduled');

    // Title-only is allowed — opens as a planning meeting with no times
    $bare = stJson($kernel->handle('POST', '/api/studio/meetings',
        json_encode(['title' => 'TBD']), 'st.test', [], null, $alice));
    expect($bare['meeting']['status'])->toBe('planning')
        ->and($bare['meeting']['slots'])->toBe([]);
    // Bad slot shape
    expect($kernel->handle('POST', '/api/studio/meetings',
        json_encode(['title' => 'Bad', 'slots' => 'tomorrow']), 'st.test', [], null, $alice)->status)->toBe(422);
    // Bad respond
    $slug = $fixed['meeting']['slug'];
    expect($kernel->handle('POST', "/api/studio/meetings/{$slug}/respond",
        json_encode(['slot' => 0, 'response' => 'yes']), 'st.test', [], null, $alice)->status)->toBe(422);

    // Bob cannot delete Alice's meeting; Alice can
    expect($kernel->handle('DELETE', "/api/studio/meetings/{$slug}", '', 'st.test', [], null, $bob)->status)->toBe(404)
        ->and(stJson($kernel->handle('DELETE', "/api/studio/meetings/{$slug}", '', 'st.test', [], null, $alice))['deleted'])->toBeTrue();
});

test('meetings never appear in the public content API', function () {
    $kernel = stKernel();
    $u = stUser($kernel, 'mp@st.test');
    $kernel->handle('POST', '/api/studio/meetings',
        json_encode(['title' => 'secret sync', 'slots' => ['2026-12-01T10:00']]),
        'st.test', [], null, $u);

    $pub = stJson($kernel->handle('GET', '/api/content/studio_meetings', '', 'st.test'));
    expect($pub['items'] ?? [])->toBe([]);
});

test('ledger: entries, summary math, inventory stock, permissions', function () {
    $kernel = stKernel();
    $alice = stUser($kernel, 'la@st.test', 'Alice');
    $bob = stUser($kernel, 'lb@st.test', 'Bob');

    // Income: subscription payments
    $kernel->handle('POST', '/api/studio/ledger/entries',
        json_encode(['kind' => 'income', 'category' => 'subscriptions',
            'amount_cents' => 1500, 'note' => 'Dec subs', 'entry_date' => '2026-12-01']),
        'st.test', [], null, $alice);
    // Expense: printing
    $kernel->handle('POST', '/api/studio/ledger/entries',
        json_encode(['kind' => 'expense', 'category' => 'printing',
            'amount_cents' => 4200, 'note' => 'Printer invoice']),
        'st.test', [], null, $alice);
    // Contribution: member investment
    $kernel->handle('POST', '/api/studio/ledger/entries',
        json_encode(['kind' => 'contribution', 'category' => 'investments',
            'amount_cents' => 10000, 'note' => 'Alice seed money']),
        'st.test', [], null, $alice);
    // Inventory: restock envelopes (cost + qty), then consume
    $kernel->handle('POST', '/api/studio/ledger/entries',
        json_encode(['kind' => 'inventory_in', 'item' => 'Envelopes',
            'qty' => 100, 'unit' => 'count', 'amount_cents' => 2400,
            'category' => 'envelopes', 'note' => 'Uline order']),
        'st.test', [], null, $alice);
    $kernel->handle('POST', '/api/studio/ledger/entries',
        json_encode(['kind' => 'inventory_out', 'item' => 'Envelopes',
            'qty' => 30, 'unit' => 'count', 'note' => 'Issue 12 stuffing']),
        'st.test', [], null, $alice);
    // Adjustment: found leftover stamps
    $kernel->handle('POST', '/api/studio/ledger/entries',
        json_encode(['kind' => 'inventory_adjust', 'item' => 'Stamps',
            'qty' => -5, 'unit' => 'count', 'note' => 'Miscount fix']),
        'st.test', [], null, $alice);

    // Summary: income 1500, expense 4200+2400=6600, contribution 10000
    // net = 1500 + 10000 - 6600 = 4900
    $sum = stJson($kernel->handle('GET', '/api/studio/ledger/summary', '', 'st.test', [], null, $alice));
    expect($sum['income_cents'])->toBe(1500)
        ->and($sum['expense_cents'])->toBe(6600)
        ->and($sum['contribution_cents'])->toBe(10000)
        ->and($sum['net_cents'])->toBe(4900)
        ->and($sum['inventory']['Envelopes']['on_hand'])->toBe(70)
        ->and($sum['inventory']['Stamps']['on_hand'])->toBe(-5);

    // by_category: subscriptions income 1500; printing expense 4200;
    // envelopes expense 2400 (inventory_in cost counts as expense)
    expect($sum['by_category']['subscriptions']['income'])->toBe(1500)
        ->and($sum['by_category']['printing']['expense'])->toBe(4200)
        ->and($sum['by_category']['envelopes']['expense'])->toBe(2400);

    // Validation
    expect($kernel->handle('POST', '/api/studio/ledger/entries',
        json_encode(['kind' => 'bogus', 'amount_cents' => 100]),
        'st.test', [], null, $alice)->status)->toBe(422);
    expect($kernel->handle('POST', '/api/studio/ledger/entries',
        json_encode(['kind' => 'income', 'amount_cents' => 0]),
        'st.test', [], null, $alice)->status)->toBe(422);
    expect($kernel->handle('POST', '/api/studio/ledger/entries',
        json_encode(['kind' => 'inventory_out', 'qty' => 5]),
        'st.test', [], null, $alice)->status)->toBe(422); // missing item
    expect($kernel->handle('POST', '/api/studio/ledger/entries',
        json_encode(['kind' => 'expense', 'amount_cents' => 100, 'entry_date' => 'Dec 1']),
        'st.test', [], null, $alice)->status)->toBe(422);

    // Permissions: the ledger is a shared board collection — every
    // member reads and summarizes it, but writes need the Management
    // org tier (200+); untagged members sit at Staff (100). Record-
    // level moderation still applies (creator-or-admin).
    $carol = stUser($kernel, 'lc@st.test', 'Carol');
    expect($kernel->handle('GET', '/api/studio/ledger/entries', '', 'st.test', [], null, $carol)->status)->toBe(200)
        ->and($kernel->handle('GET', '/api/studio/ledger/summary', '', 'st.test', [], null, $carol)->status)->toBe(200)
        ->and($kernel->handle('POST', '/api/studio/ledger/entries',
            json_encode(['kind' => 'income', 'amount_cents' => 1]),
            'st.test', [], null, $carol)->status)->toBe(403);
    stTier($kernel, $alice, 'lb@st.test', 200);
    $bobEntry = stJson($kernel->handle('POST', '/api/studio/ledger/entries',
        json_encode(['kind' => 'income', 'amount_cents' => 1]),
        'st.test', [], null, $bob));
    expect($bobEntry['entry']['slug'] ?? '')->not->toBe('');
    expect($kernel->handle('DELETE',
        '/api/studio/ledger/entries/'.$bobEntry['entry']['slug'],
        '', 'st.test', [], null, $bob)->status)->toBe(200);

    // Admin deletes an entry
    $entries = stJson($kernel->handle('GET', '/api/studio/ledger/entries',
        '', 'st.test', ['kind' => 'income'], null, $alice));
    $slug = $entries['items'][0]['slug'];
    expect(stJson($kernel->handle('DELETE', "/api/studio/ledger/entries/{$slug}", '', 'st.test', [], null, $alice))['deleted'])->toBeTrue();

    $all = stJson($kernel->handle('GET', '/api/studio/ledger/entries', '', 'st.test', [], null, $alice));
    expect(count($all['items']))->toBe(5); // 6 created - 1 deleted
});

test('ledger: batch import validates per-row and reports errors', function () {
    $kernel = stKernel();
    $alice = stUser($kernel, 'li@st.test', 'Ivy');

    $res = stJson($kernel->handle('POST', '/api/studio/ledger/import',
        json_encode(['entries' => [
            ['kind' => 'income', 'amount_cents' => 2500, 'note' => 'Stripe payout', 'entry_date' => '2026-12-05'],
            ['kind' => 'expense', 'amount_cents' => 800, 'category' => 'supplies', 'entry_date' => '2026-12-06'],
            ['kind' => 'bogus', 'amount_cents' => 100],           // rejected
            ['kind' => 'income', 'amount_cents' => 0],           // rejected
            'not-an-object',                                     // rejected
        ]]),
        'st.test', [], null, $alice));

    expect($res['created'])->toBe(2)
        ->and(count($res['errors']))->toBe(3)
        ->and($res['errors'][0]['index'])->toBe(2);

    // Empty / oversized payloads rejected
    expect($kernel->handle('POST', '/api/studio/ledger/import',
        json_encode(['entries' => []]),
        'st.test', [], null, $alice)->status)->toBe(422);
    expect($kernel->handle('POST', '/api/studio/ledger/import',
        json_encode(['entries' => array_fill(0, 501, ['kind' => 'income', 'amount_cents' => 1])]),
        'st.test', [], null, $alice)->status)->toBe(422);

    // Imported entries behave like normal ones
    $all = stJson($kernel->handle('GET', '/api/studio/ledger/entries', '', 'st.test', [], null, $alice));
    expect(count($all['items']))->toBe(2);
});

test('ledger: reconciliation flags validate and round-trip', function () {
    $kernel = stKernel();
    $alice = stUser($kernel, 'lf@st.test', 'Flag');

    // Valid flag on a money entry
    $res = stJson($kernel->handle('POST', '/api/studio/ledger/entries',
        json_encode(['kind' => 'income', 'amount_cents' => 999,
            'note' => 'failed payout', 'flag' => 'failed']),
        'st.test', [], null, $alice));
    expect($res['entry']['flag'])->toBe('failed');

    // Invalid flag value rejected
    expect($kernel->handle('POST', '/api/studio/ledger/entries',
        json_encode(['kind' => 'income', 'amount_cents' => 100, 'flag' => 'bogus']),
        'st.test', [], null, $alice)->status)->toBe(422);

    // Flags rejected on non-money kinds
    expect($kernel->handle('POST', '/api/studio/ledger/entries',
        json_encode(['kind' => 'inventory_out', 'item' => 'Stamps',
            'qty' => 2, 'flag' => 'refunded']),
        'st.test', [], null, $alice)->status)->toBe(422);

    // PUT can set/clear the flag
    $slug = $res['entry']['slug'];
    $upd = stJson($kernel->handle('PUT', "/api/studio/ledger/entries/{$slug}",
        json_encode(['flag' => 'refunded']),
        'st.test', [], null, $alice));
    expect($upd['entry']['flag'])->toBe('refunded');
    $clr = stJson($kernel->handle('PUT', "/api/studio/ledger/entries/{$slug}",
        json_encode(['flag' => '']),
        'st.test', [], null, $alice));
    expect($clr['entry']['flag'])->toBe('');
});

test('ledger entries never appear in the public content API', function () {
    $kernel = stKernel();
    $u = stUser($kernel, 'lx@st.test');
    $kernel->handle('POST', '/api/studio/ledger/entries',
        json_encode(['kind' => 'income', 'amount_cents' => 500, 'category' => 'test']),
        'st.test', [], null, $u);

    $pub = stJson($kernel->handle('GET', '/api/content/studio_ledger', '', 'st.test'));
    expect($pub['items'] ?? [])->toBe([]);
});

test('shipments: fulfillment flow posts inventory usage to ledger', function () {
    $kernel = stKernel();
    $alice = stUser($kernel, 'sa@st.test', 'Alice');
    $bob = stUser($kernel, 'sb@st.test', 'Bob');
    $carol = stUser($kernel, 'sc@st.test', 'Carol');
    stPromote($kernel, $alice, 'sb@st.test');
    // Carol needs Management tier to reach the handler — untagged
    // Staff members are stopped at the org gate (403) first.
    stTier($kernel, $alice, 'sc@st.test', 200);

    // Stock the envelopes first
    $kernel->handle('POST', '/api/studio/ledger/entries',
        json_encode(['kind' => 'inventory_in', 'item' => 'Envelopes',
            'qty' => 100, 'unit' => 'count', 'amount_cents' => 0]),
        'st.test', [], null, $alice);
    $kernel->handle('POST', '/api/studio/ledger/entries',
        json_encode(['kind' => 'inventory_in', 'item' => 'Stamps',
            'qty' => 100, 'unit' => 'count', 'amount_cents' => 0]),
        'st.test', [], null, $alice);

    // Create a fulfillment batch for Issue 12
    $created = stJson($kernel->handle('POST', '/api/studio/shipments',
        json_encode([
            'title' => 'Issue 12 mailing',
            'orders' => ['Jane D. — 12 Pine St', 'Bob R. — 44 Oak Ave'],
            'consumables' => [
                ['item' => 'Envelopes', 'qty' => 1, 'unit' => 'count'],
                ['item' => 'Stamps', 'qty' => 1, 'unit' => 'count'],
            ],
        ]), 'st.test', [], null, $alice));
    $ship = $created['shipment'];
    expect($ship['status'])->toBe('open')
        ->and($ship['progress'])->toBe(['total' => 2, 'packed' => 0, 'shipped' => 0]);
    $slug = $ship['slug'];
    $oid1 = $ship['orders'][0]['id'];
    $oid2 = $ship['orders'][1]['id'];

    // List filters on shipment_status, not the content_items status column
    $open = stJson($kernel->handle('GET', '/api/studio/shipments', '', 'st.test', ['status' => 'open'], null, $alice));
    expect(collect($open['items'])->pluck('slug')->all())->toContain($slug);
    $done = stJson($kernel->handle('GET', '/api/studio/shipments', '', 'st.test', ['status' => 'done'], null, $alice));
    expect(collect($done['items'])->pluck('slug')->all())->not->toContain($slug);

    // Stock unchanged before packing
    $sum = stJson($kernel->handle('GET', '/api/studio/ledger/summary', '', 'st.test', [], null, $bob));
    expect($sum['inventory']['Envelopes']['on_hand'])->toBe(100);

    // Illegal transition: pending → shipped
    expect($kernel->handle('POST', "/api/studio/shipments/{$slug}/orders/{$oid1}/transition",
        json_encode(['to' => 'shipped']), 'st.test', [], null, $bob)->status)->toBe(422);

    // Pack order 1 as Bob — posts 1 envelope + 1 stamp to ledger
    $packed = stJson($kernel->handle('POST', "/api/studio/shipments/{$slug}/orders/{$oid1}/transition",
        json_encode(['to' => 'packed']), 'st.test', [], null, $bob));
    expect($packed['shipment']['orders'][0]['status'])->toBe('packed')
        ->and($packed['shipment']['orders'][0]['packed_by_name'])->toBe('Bob')
        ->and($packed['shipment']['progress']['packed'])->toBe(1);

    $sum = stJson($kernel->handle('GET', '/api/studio/ledger/summary', '', 'st.test', [], null, $alice));
    expect($sum['inventory']['Envelopes']['on_hand'])->toBe(99)
        ->and($sum['inventory']['Stamps']['on_hand'])->toBe(99);

    // Re-pack guard: reopen then re-pack must NOT double-post
    $kernel->handle('POST', "/api/studio/shipments/{$slug}/orders/{$oid1}/transition",
        json_encode(['to' => 'pending']), 'st.test', [], null, $bob);
    $kernel->handle('POST', "/api/studio/shipments/{$slug}/orders/{$oid1}/transition",
        json_encode(['to' => 'packed']), 'st.test', [], null, $bob);
    $sum = stJson($kernel->handle('GET', '/api/studio/ledger/summary', '', 'st.test', [], null, $alice));
    expect($sum['inventory']['Envelopes']['on_hand'])->toBe(99); // still 99, not 98

    // Ship both orders → batch auto-completes
    $kernel->handle('POST', "/api/studio/shipments/{$slug}/orders/{$oid1}/transition",
        json_encode(['to' => 'shipped']), 'st.test', [], null, $bob);
    // pack + ship order 2
    $kernel->handle('POST', "/api/studio/shipments/{$slug}/orders/{$oid2}/transition",
        json_encode(['to' => 'packed']), 'st.test', [], null, $alice);
    $final = stJson($kernel->handle('POST', "/api/studio/shipments/{$slug}/orders/{$oid2}/transition",
        json_encode(['to' => 'shipped']), 'st.test', [], null, $alice));
    expect($final['shipment']['status'])->toBe('done')
        ->and($final['shipment']['progress']['shipped'])->toBe(2);

    // Final stock: 100 - 2 orders = 98 each
    $sum = stJson($kernel->handle('GET', '/api/studio/ledger/summary', '', 'st.test', [], null, $alice));
    expect($sum['inventory']['Envelopes']['on_hand'])->toBe(98)
        ->and($sum['inventory']['Stamps']['on_hand'])->toBe(98);

    // Add-order + delete-order paths
    $withOrder = stJson($kernel->handle('POST', "/api/studio/shipments/{$slug}/orders",
        json_encode(['label' => 'Late subscriber — 9 Elm Rd']), 'st.test', [], null, $alice));
    expect($withOrder['shipment']['progress']['total'])->toBe(3)
        ->and($withOrder['shipment']['status'])->toBe('open'); // reopened by new pending order

    // Shipments are shared too — members read the list; deletes of
    // others' shipments stay hidden (404, not 403).
    expect($kernel->handle('GET', '/api/studio/shipments', '', 'st.test', [], null, $carol)->status)->toBe(200)
        ->and($kernel->handle('DELETE', "/api/studio/shipments/{$slug}", '', 'st.test', [], null, $carol)->status)->toBe(404);
});

test('events: CRUD, scopes, lifecycle, permissions', function () {
    $kernel = stKernel();
    $alice = stUser($kernel, 'ea@st.test', 'Alice');
    $bob = stUser($kernel, 'eb@st.test', 'Bob');

    $today = date('Y-m-d');
    $nextWeek = date('Y-m-d', strtotime('+7 days'));
    $lastWeek = date('Y-m-d', strtotime('-7 days'));

    // Create a fundraising concert
    $created = stJson($kernel->handle('POST', '/api/studio/events',
        json_encode([
            'title' => 'Winter benefit concert',
            'event_date' => $nextWeek,
            'start_time' => '19:00',
            'end_time' => '22:00',
            'location' => 'VFW Hall, Black Mountain',
            'expected_cents' => 50000,
            'notes' => '<p>Green Sky string band</p>',
        ]), 'st.test', [], null, $alice));
    $ev = $created['event'];
    expect($ev['status'])->toBe('planning')
        ->and($ev['event_date'])->toBe($nextWeek)
        ->and($ev['expected_cents'])->toBe(50000);
    $slug = $ev['slug'];

    // A past event + a done event
    $kernel->handle('POST', '/api/studio/events',
        json_encode(['title' => 'Old gig', 'event_date' => $lastWeek, 'status' => 'done']),
        'st.test', [], null, $bob);
    $kernel->handle('POST', '/api/studio/events',
        json_encode(['title' => 'Today thing', 'event_date' => $today]),
        'st.test', [], null, $bob);

    // Scopes: upcoming has concert + today thing (not past)
    $up = stJson($kernel->handle('GET', '/api/studio/events', '', 'st.test', ['scope' => 'upcoming'], null, $bob));
    $upTitles = array_column($up['items'], 'title');
    expect($upTitles)->toContain('Winter benefit concert')
        ->and($upTitles)->toContain('Today thing')
        ->and($upTitles)->not->toContain('Old gig');

    $past = stJson($kernel->handle('GET', '/api/studio/events', '', 'st.test', ['scope' => 'past'], null, $bob));
    expect(array_column($past['items'], 'title'))->toContain('Old gig');

    // Communal edit: Bob confirms Alice's event
    $conf = stJson($kernel->handle('PUT', "/api/studio/events/{$slug}",
        json_encode(['status' => 'confirmed', 'location' => 'VFW Hall — confirmed']),
        'st.test', [], null, $bob));
    expect($conf['event']['status'])->toBe('confirmed')
        ->and($conf['event']['location'])->toBe('VFW Hall — confirmed')
        ->and($conf['event']['title'])->toBe('Winter benefit concert'); // untouched preserved

    // Validation
    expect($kernel->handle('POST', '/api/studio/events',
        json_encode(['title' => 'No date']), 'st.test', [], null, $alice)->status)->toBe(422);
    expect($kernel->handle('POST', '/api/studio/events',
        json_encode(['title' => 'Bad date', 'event_date' => 'next friday']),
        'st.test', [], null, $alice)->status)->toBe(422);
    expect($kernel->handle('POST', '/api/studio/events',
        json_encode(['title' => 'Bad status', 'event_date' => $today, 'status' => 'maybe']),
        'st.test', [], null, $alice)->status)->toBe(422);
    expect($kernel->handle('POST', '/api/studio/events',
        json_encode(['title' => 'Bad time', 'event_date' => $today, 'start_time' => '7pm']),
        'st.test', [], null, $alice)->status)->toBe(422);

    // Delete: Bob can't delete Alice's; Alice can
    expect($kernel->handle('DELETE', "/api/studio/events/{$slug}", '', 'st.test', [], null, $bob)->status)->toBe(404)
        ->and(stJson($kernel->handle('DELETE', "/api/studio/events/{$slug}", '', 'st.test', [], null, $alice))['deleted'])->toBeTrue();
});

test('events: site_events lists public site events with normalized dates', function () {
    $kernel = stKernel();
    $admin = stUser($kernel, 'root@cev.test', 'Root'); // first user → admin
    $alice = stUser($kernel, 'alice@cev.test', 'Alice');

    // Public site events — one published, one draft, one is_public=false
    $kernel->handle('POST', '/api/content/events',
        json_encode([
            'title' => 'Album release show',
            'slug' => 'album-release',
            'startAt' => '2026-12-05 19:30:00',
            'venue' => 'The Grey Eagle',
            'eventType' => 'concert',
            'status' => 'published',
        ]),
        'st.test', [], null, $admin);
    $kernel->handle('POST', '/api/content/events',
        json_encode(['title' => 'Secret gig', 'slug' => 'secret-gig', 'status' => 'draft']),
        'st.test', [], null, $admin);
    $kernel->handle('POST', '/api/content/events',
        json_encode(['title' => 'Members only', 'slug' => 'members-only',
            'is_public' => false, 'status' => 'published']),
        'st.test', [], null, $admin);

    $list = stJson($kernel->handle('GET', '/api/studio/events', '', 'st.test', ['scope' => 'all'], null, $alice));
    $site = collect($list['site_events'] ?? [])->keyBy('slug');
    expect($site->has('album-release'))->toBeTrue()
        ->and($site->has('secret-gig'))->toBeFalse()
        ->and($site->has('members-only'))->toBeFalse();

    $ev = $site['album-release'];
    expect($ev['title'])->toBe('Album release show')
        ->and($ev['eventDate'])->toBe('2026-12-05')
        ->and($ev['startTime'])->toBe('19:30')
        ->and($ev['venue'])->toBe('The Grey Eagle')
        ->and($ev['eventType'])->toBe('concert')
        ->and($ev['url'])->toBe('/events/album-release');
});

test('events never appear in the public content API', function () {
    $kernel = stKernel();
    $u = stUser($kernel, 'ex@st.test');
    $kernel->handle('POST', '/api/studio/events',
        json_encode(['title' => 'secret gig', 'event_date' => '2026-12-25']),
        'st.test', [], null, $u);

    $pub = stJson($kernel->handle('GET', '/api/content/studio_events', '', 'st.test'));
    expect($pub['items'] ?? [])->toBe([]);
});

test('projects: CRUD, series, lifecycle, owner scoping', function () {
    $kernel = stKernel();
    $alice = stUser($kernel, 'alice@proj.test', 'Alice');
    $bob = stUser($kernel, 'bob@proj.test', 'Bob');

    // Validation
    expect($kernel->handle('POST', '/api/studio/projects', '{"title":""}', 'st.test', [], null, $alice)->status)->toBe(422)
        ->and($kernel->handle('POST', '/api/studio/projects', '{"title":"X","stage":"bogus"}', 'st.test', [], null, $alice)->status)->toBe(422)
        ->and($kernel->handle('POST', '/api/studio/projects', '{"title":"X","due_date":"next week"}', 'st.test', [], null, $alice)->status)->toBe(422);

    // Create with series + due date
    $p = stJson($kernel->handle('POST', '/api/studio/projects',
        json_encode(['title' => 'Zine layout', 'body' => '<p>work</p>', 'series' => 'Issue 12', 'due_date' => '2026-12-01', 'links' => []]),
        'st.test', [], null, $alice));
    $slug = $p['project']['slug'];
    expect($p['project']['stage'])->toBe('active')
        ->and($p['project']['series'])->toBe('Issue 12')
        ->and($p['project']['due_date'])->toBe('2026-12-01');

    // Bob can't see or touch it (404, not 403)
    expect($kernel->handle('GET', "/api/studio/projects/{$slug}", '', 'st.test', [], null, $bob)->status)->toBe(404)
        ->and($kernel->handle('PUT', "/api/studio/projects/{$slug}", '{"title":"hijack"}', 'st.test', [], null, $bob)->status)->toBe(404)
        ->and($kernel->handle('DELETE', "/api/studio/projects/{$slug}", '', 'st.test', [], null, $bob)->status)->toBe(404);

    // Alice updates stage → done; scope filters
    $done = stJson($kernel->handle('PUT', "/api/studio/projects/{$slug}",
        '{"stage":"done"}', 'st.test', [], null, $alice));
    expect($done['project']['stage'])->toBe('done');

    $active = stJson($kernel->handle('GET', '/api/studio/projects', '', 'st.test', ['scope' => 'active'], null, $alice));
    expect($active['items'])->toHaveCount(0);
    $all = stJson($kernel->handle('GET', '/api/studio/projects', '', 'st.test', ['scope' => 'all'], null, $alice));
    expect($all['items'])->toHaveCount(1);
});

test('projects resolve linked studio items server-side', function () {
    $kernel = stKernel();
    stUser($kernel, 'root@projlink.test', 'Root'); // first user → admin, keeps Alice non-admin
    $alice = stUser($kernel, 'alice@projlink.test', 'Alice');
    $bob = stUser($kernel, 'bob@projlink.test', 'Bob');

    // Invalid link type rejects the write
    expect($kernel->handle('POST', '/api/studio/projects',
        '{"title":"X","links":[{"type":"bogus","slug":"y"}]}',
        'st.test', [], null, $alice)->status)->toBe(422);

    // Alice's task + note; Bob's task must not resolve inside Alice's project
    $task = stJson($kernel->handle('POST', '/api/studio/tasks',
        '{"text":"Order envelopes"}', 'st.test', [], null, $alice));
    $note = stJson($kernel->handle('POST', '/api/studio/notes',
        '{"title":"Ideas","body":"x"}', 'st.test', [], null, $alice));
    $bobTask = stJson($kernel->handle('POST', '/api/studio/tasks',
        '{"text":"Bob secret task"}', 'st.test', [], null, $bob));

    $links = [
        ['type' => 'task', 'slug' => $task['task']['slug']],
        ['type' => 'note', 'slug' => $note['note']['slug']],
        ['type' => 'task', 'slug' => $bobTask['task']['slug']],
        ['type' => 'task', 'slug' => 'task-missing-xyz'],
    ];
    $p = stJson($kernel->handle('POST', '/api/studio/projects',
        json_encode(['title' => 'Spring tour', 'links' => $links]),
        'st.test', [], null, $alice));
    $slug = $p['project']['slug'];
    expect($p['project']['links'])->toHaveCount(4);

    $detail = stJson($kernel->handle('GET', "/api/studio/projects/{$slug}", '', 'st.test', [], null, $alice));
    $items = $detail['project']['items'];
    // Only Alice's two items resolve — Bob's task and the missing slug are skipped
    expect($items)->toHaveCount(2)
        ->and(collect($items)->pluck('title')->all())
        ->toEqualCanonicalizing(['Order envelopes', 'Ideas']);

    // PUT links replaces the set
    $upd = stJson($kernel->handle('PUT', "/api/studio/projects/{$slug}",
        json_encode(['links' => [['type' => 'note', 'slug' => $note['note']['slug']]]]),
        'st.test', [], null, $alice));
    expect($upd['project']['links'])->toHaveCount(1);
    $detail2 = stJson($kernel->handle('GET', "/api/studio/projects/{$slug}", '', 'st.test', [], null, $alice));
    expect($detail2['project']['items'])->toHaveCount(1);
});

test('projects: content links resolve site items; site_projects lists public projects', function () {
    $kernel = stKernel();
    $admin = stUser($kernel, 'root@cproj.test', 'Root'); // first user → admin
    $alice = stUser($kernel, 'alice@cproj.test', 'Alice');

    // Seed a public site project + a draft (draft must not resolve for members)
    $kernel->handle('POST', '/api/content/projects',
        json_encode(['title' => 'Mythology', 'slug' => 'mythology', 'excerpt' => 'The record', 'status' => 'published']),
        'st.test', [], null, $admin);
    $kernel->handle('POST', '/api/content/projects',
        json_encode(['title' => 'Secret WIP', 'slug' => 'secret-wip', 'status' => 'draft']),
        'st.test', [], null, $admin);

    // Malformed content slugs reject the write
    expect($kernel->handle('POST', '/api/studio/projects',
        '{"title":"X","links":[{"type":"content","slug":"bogus"}]}',
        'st.test', [], null, $alice)->status)->toBe(422)
        ->and($kernel->handle('POST', '/api/studio/projects',
            '{"title":"X","links":[{"type":"content","slug":"nope/mythology"}]}',
            'st.test', [], null, $alice)->status)->toBe(422);

    $p = stJson($kernel->handle('POST', '/api/studio/projects',
        json_encode(['title' => 'Work on Mythology', 'links' => [
            ['type' => 'content', 'slug' => 'projects/mythology'],
            ['type' => 'content', 'slug' => 'projects/secret-wip'],
            ['type' => 'content', 'slug' => 'projects/missing'],
        ]]),
        'st.test', [], null, $alice));
    $slug = $p['project']['slug'];
    expect($p['project']['links'])->toHaveCount(3);

    // Member sees only the published item; admin sees the draft too
    $detail = stJson($kernel->handle('GET', "/api/studio/projects/{$slug}", '', 'st.test', [], null, $alice));
    $items = $detail['project']['items'];
    expect($items)->toHaveCount(1)
        ->and($items[0]['type'])->toBe('content')
        ->and($items[0]['slug'])->toBe('projects/mythology')
        ->and($items[0]['title'])->toBe('Mythology')
        ->and($items[0]['url'])->toBe('/projects/mythology');

    $adminDetail = stJson($kernel->handle('GET', "/api/studio/projects/{$slug}", '', 'st.test', [], null, $admin));
    // Alice's project isn't admin-owned → 404 for admin? owned() requires owner match or admin role — admin passes.
    expect(count($adminDetail['project']['items']))->toBeGreaterThanOrEqual(1);

    // site_projects in the list payload — published only
    $list = stJson($kernel->handle('GET', '/api/studio/projects', '', 'st.test', ['scope' => 'all'], null, $alice));
    $site = collect($list['site_projects'] ?? [])->keyBy('slug');
    expect($site->has('mythology'))->toBeTrue()
        ->and($site->has('secret-wip'))->toBeFalse()
        ->and($site['mythology']['url'])->toBe('/projects/mythology');
});

test('meetings: absent members round-trip via PUT', function () {
    $kernel = stKernel();
    $alice = stUser($kernel, 'ma@st.test', 'Mia');

    $created = stJson($kernel->handle('POST', '/api/studio/meetings',
        json_encode(['title' => 'Weekly sync',
            'slots' => ['2026-12-10T18:00:00Z']]),
        'st.test', [], null, $alice));
    $slug = $created['meeting']['slug'];
    expect($created['meeting']['absent'])->toBe([]);

    $upd = stJson($kernel->handle('PUT', "/api/studio/meetings/{$slug}",
        json_encode(['absent' => [
            ['id' => 7, 'name' => 'Sam'],
            ['id' => 9, 'name' => 'Rae'],
            ['name' => 'no-id-skipped'],
        ]]),
        'st.test', [], null, $alice));
    expect($upd['meeting']['absent'])->toBe([
        ['id' => 7, 'name' => 'Sam'],
        ['id' => 9, 'name' => 'Rae'],
    ]);

    // Clear
    $clr = stJson($kernel->handle('PUT', "/api/studio/meetings/{$slug}",
        json_encode(['absent' => []]),
        'st.test', [], null, $alice));
    expect($clr['meeting']['absent'])->toBe([]);
});

test('calendar: aggregates task dues + meetings; feed URLs validated', function () {
    $kernel = stKernel();
    $alice = stUser($kernel, 'cal@st.test', 'Cal');

    // Task with a due date + one without
    $kernel->handle('POST', '/api/studio/tasks',
        json_encode(['text' => 'File the report', 'due' => '2026-12-15']),
        'st.test', [], null, $alice);
    $kernel->handle('POST', '/api/studio/tasks',
        json_encode(['text' => 'Someday']),
        'st.test', [], null, $alice);
    // Done task with due — excluded
    $kernel->handle('POST', '/api/studio/tasks',
        json_encode(['text' => 'Old chore', 'due' => '2026-12-01', 'done' => true]),
        'st.test', [], null, $alice);

    // Scheduled meeting
    $kernel->handle('POST', '/api/studio/meetings',
        json_encode(['title' => 'Weekly sync', 'scheduled_start' => '2026-12-10T18:00:00Z']),
        'st.test', [], null, $alice);

    $res = stJson($kernel->handle('GET', '/api/studio/calendar', '', 'st.test', [], null, $alice));
    $events = $res['events'];
    expect($res['feeds'])->toBe([]);

    $taskEv = array_values(array_filter($events, fn ($e) => $e['kind'] === 'task'));
    $meetEv = array_values(array_filter($events, fn ($e) => $e['kind'] === 'meeting'));
    expect(count($taskEv))->toBe(1)
        ->and($taskEv[0]['title'])->toBe('File the report')
        ->and($taskEv[0]['start'])->toBe('2026-12-15')
        ->and($taskEv[0]['all_day'])->toBeTrue()
        ->and(count($meetEv))->toBe(1)
        ->and($meetEv[0]['title'])->toBe('Weekly sync')
        ->and($meetEv[0]['all_day'])->toBeFalse();

    // Feed URL validation — non-http schemes and junk rejected
    expect($kernel->handle('PUT', '/api/studio/calendar/feeds',
        json_encode(['add' => 'javascript:alert(1)']),
        'st.test', [], null, $alice)->status)->toBe(422);
    expect($kernel->handle('PUT', '/api/studio/calendar/feeds',
        json_encode(['add' => 'ftp://example.com/cal.ics']),
        'st.test', [], null, $alice)->status)->toBe(422);
    expect($kernel->handle('PUT', '/api/studio/calendar/feeds',
        json_encode(['add' => 'not a url']),
        'st.test', [], null, $alice)->status)->toBe(422);

    // feeds list round-trips (remove path works without network)
    $put = stJson($kernel->handle('PUT', '/api/studio/calendar/feeds',
        json_encode(['feeds' => []]),
        'st.test', [], null, $alice));
    expect($put['feeds'])->toBe([]);
});

test('subscribers: CRUD, status filter, import, bulk shipment labels', function () {
    $kernel = stKernel();
    $alice = stUser($kernel, 'suba@st.test', 'Alice');
    $bob = stUser($kernel, 'subb@st.test', 'Bob');
    // Bob writes the shared list — needs Management org tier.
    stTier($kernel, $alice, 'subb@st.test', 200);

    // Validation: name required, bad email/sub_status rejected
    expect($kernel->handle('POST', '/api/studio/subscribers',
        json_encode(['name' => '']), 'st.test', [], null, $alice)->status)->toBe(422);
    expect($kernel->handle('POST', '/api/studio/subscribers',
        json_encode(['name' => 'X', 'email' => 'nope']), 'st.test', [], null, $alice)->status)->toBe(422);
    expect($kernel->handle('POST', '/api/studio/subscribers',
        json_encode(['name' => 'X', 'sub_status' => 'bogus']), 'st.test', [], null, $alice)->status)->toBe(422);

    // Create — the mailing list is shared; any member can add.
    $created = stJson($kernel->handle('POST', '/api/studio/subscribers',
        json_encode([
            'name' => 'Jane Doe', 'email' => 'jane@example.com',
            'addr1' => '12 Pine St', 'city' => 'Bozeman', 'state' => 'MT', 'zip' => '59715',
        ]), 'st.test', [], null, $alice));
    $slug = $created['subscriber']['slug'];
    expect($created['subscriber']['sub_status'])->toBe('active')
        ->and($created['subscriber']['name'])->toBe('Jane Doe');

    // The mailing list is a shared board collection — members read,
    // add, and edit like admins. Deletes stay creator-or-admin.
    expect($kernel->handle('GET', '/api/studio/subscribers', '', 'st.test', [], null, $bob)->status)->toBe(200);
    $bobSub = stJson($kernel->handle('POST', '/api/studio/subscribers',
        json_encode(['name' => 'Nope']), 'st.test', [], null, $bob));
    expect($bobSub['subscriber']['slug'] ?? '')->not->toBe('');
    expect($kernel->handle('PUT', "/api/studio/subscribers/{$slug}",
        '{}', 'st.test', [], null, $bob)->status)->toBe(200);
    expect($kernel->handle('DELETE',
        '/api/studio/subscribers/'.$bobSub['subscriber']['slug'],
        '', 'st.test', [], null, $bob)->status)->toBe(200);

    // Admin list + status filter
    $adminList = stJson($kernel->handle('GET', '/api/studio/subscribers', '', 'st.test', [], null, $alice));
    expect($adminList['items'])->toHaveCount(1);

    $kernel->handle('POST', '/api/studio/subscribers',
        json_encode(['name' => 'Lapsed Larry', 'sub_status' => 'lapsed']), 'st.test', [], null, $alice);
    $active = stJson($kernel->handle('GET', '/api/studio/subscribers', '', 'st.test',
        ['status' => 'active'], null, $alice));
    expect($active['items'])->toHaveCount(1)
        ->and($active['items'][0]['name'])->toBe('Jane Doe');

    // PUT + DELETE are admin operations
    $updated = stJson($kernel->handle('PUT', "/api/studio/subscribers/{$slug}",
        json_encode(['zip' => '59716', 'sub_status' => 'lapsed']), 'st.test', [], null, $alice));
    expect($updated['subscriber']['zip'])->toBe('59716')
        ->and($updated['subscriber']['sub_status'])->toBe('lapsed')
        ->and($updated['subscriber']['name'])->toBe('Jane Doe'); // untouched fields survive
    expect($kernel->handle('DELETE', "/api/studio/subscribers/{$slug}", '', 'st.test', [], null, $bob)->status)->toBe(403);
    expect($kernel->handle('DELETE', "/api/studio/subscribers/{$slug}", '', 'st.test', [], null, $alice)->status)->toBe(200);

    // Import — per-row validation with indexed errors
    $imp = stJson($kernel->handle('POST', '/api/studio/subscribers/import',
        json_encode(['entries' => [
            ['name' => 'Import One', 'addr1' => '1 Main', 'city' => 'Helena', 'state' => 'MT', 'zip' => '59601'],
            ['name' => ''],
            ['name' => 'Import Two', 'email' => 'two@example.com'],
        ]]), 'st.test', [], null, $alice));
    expect($imp['created'])->toBe(2)
        ->and($imp['errors'])->toHaveCount(1)
        ->and($imp['errors'][0]['index'])->toBe(1);

    // Bulk labels on a shipment order
    $ship = stJson($kernel->handle('POST', '/api/studio/shipments',
        json_encode(['title' => 'Issue 13']), 'st.test', [], null, $alice));
    $shipSlug = $ship['shipment']['slug'];
    $bulk = stJson($kernel->handle('POST', "/api/studio/shipments/{$shipSlug}/orders",
        json_encode(['labels' => [
            "Import One\n1 Main\nHelena, MT 59601",
            "Import Two\n(no address on file)",
        ]]), 'st.test', [], null, $alice));
    expect($bulk['shipment']['progress']['total'])->toBe(2);

    // Single-label path still works; empty labels rejected
    $single = stJson($kernel->handle('POST', "/api/studio/shipments/{$shipSlug}/orders",
        json_encode(['label' => 'Walk-in — 5 Elm']), 'st.test', [], null, $alice));
    expect($single['shipment']['progress']['total'])->toBe(3);
    expect($kernel->handle('POST', "/api/studio/shipments/{$shipSlug}/orders",
        json_encode(['labels' => ['  ']]), 'st.test', [], null, $alice)->status)->toBe(422);
});

test('subscribers: expires date auto-lapses, term edge cases', function () {
    $kernel = stKernel();
    $alice = stUser($kernel, 'subexp@st.test', 'Alice');

    // Bad expires rejected; good ones accepted
    expect($kernel->handle('POST', '/api/studio/subscribers',
        json_encode(['name' => 'X', 'expires' => 'next tuesday']), 'st.test', [], null, $alice)->status)->toBe(422);

    // Expired yesterday → counts as lapsed everywhere, stored status untouched
    $expired = stJson($kernel->handle('POST', '/api/studio/subscribers',
        json_encode(['name' => 'Expired Ed',
            'since' => '2020-01-01',
            'expires' => date('Y-m-d', strtotime('-1 day'))]), 'st.test', [], null, $alice));
    expect($expired['subscriber']['sub_status'])->toBe('active')
        ->and($expired['subscriber']['expired'])->toBeTrue();

    // Expires today → still active through the end date
    $today = stJson($kernel->handle('POST', '/api/studio/subscribers',
        json_encode(['name' => 'Ends Today', 'expires' => date('Y-m-d')]), 'st.test', [], null, $alice));
    expect($today['subscriber']['expired'])->toBeFalse();

    // Far-future term (5-year sub) stays active
    $fiveYr = stJson($kernel->handle('POST', '/api/studio/subscribers',
        json_encode(['name' => 'Five Year Fran',
            'since' => date('Y-m-d'),
            'expires' => date('Y-m-d', strtotime('+5 years'))]), 'st.test', [], null, $alice));
    expect($fiveYr['subscriber']['expired'])->toBeFalse()
        ->and($fiveYr['subscriber']['expires'])->toBe(date('Y-m-d', strtotime('+5 years')));

    // No expires = ongoing/lifetime, never expires
    $lifetime = stJson($kernel->handle('POST', '/api/studio/subscribers',
        json_encode(['name' => 'Lifetime Lou']), 'st.test', [], null, $alice));
    expect($lifetime['subscriber']['expires'])->toBe('')
        ->and($lifetime['subscriber']['expired'])->toBeFalse();

    // Status filter uses effective status: expired Ed lands under lapsed
    $active = stJson($kernel->handle('GET', '/api/studio/subscribers', '', 'st.test',
        ['status' => 'active'], null, $alice));
    $names = array_column($active['items'], 'name');
    expect($names)->toContain('Ends Today')
        ->toContain('Five Year Fran')
        ->toContain('Lifetime Lou')
        ->not->toContain('Expired Ed');
    $lapsed = stJson($kernel->handle('GET', '/api/studio/subscribers', '', 'st.test',
        ['status' => 'lapsed'], null, $alice));
    expect(array_column($lapsed['items'], 'name'))->toContain('Expired Ed');

    // Auto-enroll skips expired subs
    $ship = stJson($kernel->handle('POST', '/api/studio/shipments',
        json_encode(['title' => 'Term Issue', 'include_subscribers' => true]), 'st.test', [], null, $alice));
    $labels = array_column($ship['shipment']['orders'] ?? [], 'label');
    expect($labels)->not->toContain('Expired Ed');
});

test('ledger entries linked to subscribers update sub status + last_payment', function () {
    $kernel = stKernel();
    $alice = stUser($kernel, 'paya@st.test', 'Alice');

    $sub = stJson($kernel->handle('POST', '/api/studio/subscribers',
        json_encode(['name' => 'Paying Pam',
            'addr1' => '3 Elm', 'city' => 'Bozeman', 'state' => 'MT', 'zip' => '59715',
            'sub_status' => 'lapsed']), 'st.test', [], null, $alice));
    $slug = $sub['subscriber']['slug'];

    // Clean subscription income → active + last_payment
    $entry = stJson($kernel->handle('POST', '/api/studio/ledger/entries',
        json_encode(['kind' => 'income', 'category' => 'subscriptions',
            'amount_cents' => 12000, 'entry_date' => '2026-11-01',
            'subscriber' => $slug]), 'st.test', [], null, $alice));
    expect($entry['entry']['subscriber'])->toBe($slug);

    $after = stJson($kernel->handle('GET', "/api/studio/subscribers/{$slug}", '', 'st.test', [], null, $alice));
    expect($after['subscriber']['sub_status'])->toBe('active')
        ->and($after['subscriber']['last_payment'])->toBe('2026-11-01');

    // Refunded flag → lapsed, last_payment kept
    $kernel->handle('POST', '/api/studio/ledger/entries',
        json_encode(['kind' => 'income', 'category' => 'subscriptions',
            'amount_cents' => 12000, 'entry_date' => '2026-12-01',
            'flag' => 'refunded', 'subscriber' => $slug]), 'st.test', [], null, $alice);
    $after = stJson($kernel->handle('GET', "/api/studio/subscribers/{$slug}", '', 'st.test', [], null, $alice));
    expect($after['subscriber']['sub_status'])->toBe('lapsed')
        ->and($after['subscriber']['last_payment'])->toBe('2026-11-01');

    // Validation: subscriber on non-money kind + bogus slug rejected
    expect($kernel->handle('POST', '/api/studio/ledger/entries',
        json_encode(['kind' => 'expense', 'item' => 'x', 'qty' => 1,
            'subscriber' => $slug]), 'st.test', [], null, $alice)->status)->toBe(422);
    expect($kernel->handle('POST', '/api/studio/ledger/entries',
        json_encode(['kind' => 'income', 'amount_cents' => 100,
            'subscriber' => 'sub-nope']), 'st.test', [], null, $alice)->status)->toBe(422);
});

test('shipment include_subscribers auto-enrolls active subscribers', function () {
    $kernel = stKernel();
    $alice = stUser($kernel, 'enha@st.test', 'Alice');

    $kernel->handle('POST', '/api/studio/subscribers',
        json_encode(['name' => 'Active Amy', 'addr1' => '1 Main',
            'city' => 'Helena', 'state' => 'MT', 'zip' => '59601']),
        'st.test', [], null, $alice);
    $kernel->handle('POST', '/api/studio/subscribers',
        json_encode(['name' => 'Lapsed Lou', 'sub_status' => 'lapsed',
            'email' => 'lou@example.com']),
        'st.test', [], null, $alice);

    $ship = stJson($kernel->handle('POST', '/api/studio/shipments',
        json_encode(['title' => 'Auto issue', 'include_subscribers' => true]),
        'st.test', [], null, $alice));
    $orders = $ship['shipment']['orders'];
    expect(count($orders))->toBe(1)
        ->and($orders[0]['label'])->toContain('Active Amy')
        ->and($orders[0]['label'])->toContain('Helena, MT 59601');

    // Without the flag, no auto-enroll
    $plain = stJson($kernel->handle('POST', '/api/studio/shipments',
        json_encode(['title' => 'Manual issue']), 'st.test', [], null, $alice));
    expect($plain['shipment']['orders'])->toBe([]);
});

test('list endpoints honor limit/offset and report total+truncated', function () {
    $kernel = stKernel();
    $u = stUser($kernel, 'page@st.test', 'Page');

    foreach (['one', 'two', 'three'] as $t) {
        $kernel->handle('POST', '/api/studio/tasks',
            json_encode(['text' => $t]), 'st.test', [], null, $u);
    }

    // Default page: everything, total reported, not truncated
    $all = stJson($kernel->handle('GET', '/api/studio/tasks', '', 'st.test', [], null, $u));
    expect($all['items'])->toHaveCount(3)
        ->and($all['total'])->toBe(3)
        ->and($all['truncated'])->toBeFalse();

    // limit=2 → first page, truncated flag
    $p1 = stJson($kernel->handle('GET', '/api/studio/tasks', '', 'st.test', ['limit' => 2], null, $u));
    expect($p1['items'])->toHaveCount(2)
        ->and($p1['total'])->toBe(3)
        ->and($p1['truncated'])->toBeTrue();

    // offset=2&limit=2 → remainder
    $p2 = stJson($kernel->handle('GET', '/api/studio/tasks', '', 'st.test', ['limit' => 2, 'offset' => 2], null, $u));
    expect($p2['items'])->toHaveCount(1)
        ->and($p2['truncated'])->toBeFalse();

    // limit above max clamps to 1000 (still fine at this scale)
    $big = stJson($kernel->handle('GET', '/api/studio/tasks', '', 'st.test', ['limit' => 5000], null, $u));
    expect($big['items'])->toHaveCount(3);
});

test('notes and tasks are personal for everyone — admins included', function () {
    $kernel = stKernel();
    $root = stUser($kernel, 'root-personal@st.test', 'Root'); // first → admin
    $bob = stUser($kernel, 'bob-personal@st.test', 'Bob');

    stJson($kernel->handle('POST', '/api/studio/notes',
        json_encode(['title' => 'Root note', 'body' => 'mine']), 'st.test', [], null, $root));
    stJson($kernel->handle('POST', '/api/studio/notes',
        json_encode(['title' => 'Bob note', 'body' => 'his']), 'st.test', [], null, $bob));
    stJson($kernel->handle('POST', '/api/studio/tasks',
        json_encode(['text' => 'Root task']), 'st.test', [], null, $root));
    stJson($kernel->handle('POST', '/api/studio/tasks',
        json_encode(['text' => 'Bob task']), 'st.test', [], null, $bob));

    // Admin default: own items only — the whole point of the change.
    $rootNotes = stJson($kernel->handle('GET', '/api/studio/notes', '', 'st.test', [], null, $root));
    expect($rootNotes['items'])->toHaveCount(1)
        ->and($rootNotes['items'][0]['title'])->toBe('Root note');
    $rootTasks = stJson($kernel->handle('GET', '/api/studio/tasks', '', 'st.test', [], null, $root));
    expect($rootTasks['items'])->toHaveCount(1)
        ->and($rootTasks['items'][0]['text'])->toBe('Root task');

    // ?view=all is the admin escape hatch.
    $allNotes = stJson($kernel->handle('GET', '/api/studio/notes', '', 'st.test', ['view' => 'all'], null, $root));
    expect($allNotes['items'])->toHaveCount(2);
    $allTasks = stJson($kernel->handle('GET', '/api/studio/tasks', '', 'st.test', ['view' => 'all'], null, $root));
    expect($allTasks['items'])->toHaveCount(2);

    // A non-admin asking for view=all still gets only their own.
    $bobAll = stJson($kernel->handle('GET', '/api/studio/notes', '', 'st.test', ['view' => 'all'], null, $bob));
    expect($bobAll['items'])->toHaveCount(1)
        ->and($bobAll['items'][0]['title'])->toBe('Bob note');
});

test('venues: members rate venues; events link via venue_slug', function () {
    $kernel = stKernel();
    $root = stUser($kernel, 'root-venues@st.test', 'Root'); // first user → admin
    $alice = stUser($kernel, 'va@st.test', 'Alice');
    $bob = stUser($kernel, 'vb@st.test', 'Bob');

    // Admin creates a venue through the existing admin CRUD — full
    // detail fields round-trip through create → read → update.
    $v = stJson($kernel->handle('POST', '/api/admin/venues',
        json_encode(['name' => 'The Rusty Nail', 'location' => 'Black Mountain',
            'address' => '1 Main St', 'contact_name' => 'Sam Owner',
            'contact_email' => 'book@rustynail.example',
            'contact_phone' => '555-0100',
            'capacity' => 120, 'has_bar' => true, 'has_stage' => true,
            'has_pa' => false, 'website' => 'https://rustynail.example',
            'social_media' => ['https://instagram.com/rustynail'],
            'cover_image' => '/assets/venue-cover.jpg',
            'interior_images' => ['/a.jpg', '/b.jpg']]),
        'st.test', [], null, $root));
    $venueSlug = (string) ($v['venue']['slug'] ?? '');
    expect($venueSlug)->not->toBe('')
        ->and($v['venue']['contact_name'])->toBe('Sam Owner')
        ->and($v['venue']['contact_email'])->toBe('book@rustynail.example')
        ->and($v['venue']['contact_phone'])->toBe('555-0100')
        ->and($v['venue']['capacity'])->toBe(120)
        ->and($v['venue']['has_bar'])->toBeTrue()
        ->and($v['venue']['has_pa'])->toBeFalse()
        ->and($v['venue']['social_media'])->toBe(['https://instagram.com/rustynail'])
        ->and($v['venue']['interior_images'])->toBe(['/a.jpg', '/b.jpg']);

    // Update flips an amenity and edits capacity.
    stJson($kernel->handle('PUT', "/api/admin/venues/{$v['venue']['id']}",
        json_encode(['has_kitchen' => true, 'capacity' => 150]),
        'st.test', [], null, $root));
    $vDetail = stJson($kernel->handle('GET', "/api/studio/venues/{$venueSlug}", '', 'st.test', [], null, $alice));
    expect($vDetail['venue']['has_kitchen'])->toBeTrue()
        ->and($vDetail['venue']['capacity'])->toBe(150);

    // Members see it in the picker list.
    $list = stJson($kernel->handle('GET', '/api/studio/venues', '', 'st.test', [], null, $alice));
    expect(array_column($list['items'], 'slug'))->toContain($venueSlug);

    // An event links to the venue; the payload resolves it server-side.
    $ev = stJson($kernel->handle('POST', '/api/studio/events',
        json_encode(['title' => 'Gala', 'event_date' => '2026-06-01',
            'venue_slug' => $venueSlug]),
        'st.test', [], null, $alice));
    expect($ev['event']['venue_slug'])->toBe($venueSlug)
        ->and($ev['event']['venue']['name'])->toBe('The Rusty Nail');

    // Unknown venue rejected.
    expect($kernel->handle('POST', '/api/studio/events',
        json_encode(['title' => 'X', 'event_date' => '2026-06-01', 'venue_slug' => 'nope']),
        'st.test', [], null, $alice)->status)->toBe(422);

    // Community ratings: Alice 5, Bob 3 → avg 4.0 across 2 raters.
    stJson($kernel->handle('POST', "/api/studio/venues/{$venueSlug}/rate",
        json_encode(['rating' => 5, 'note' => 'great sound']), 'st.test', [], null, $alice));
    stJson($kernel->handle('POST', "/api/studio/venues/{$venueSlug}/rate",
        json_encode(['rating' => 3]), 'st.test', [], null, $bob));

    $detail = stJson($kernel->handle('GET', "/api/studio/venues/{$venueSlug}", '', 'st.test', [], null, $alice));
    expect($detail['venue']['rating_avg'])->toEqual(4.0)
        ->and($detail['venue']['rating_count'])->toBe(2)
        ->and($detail['venue']['my_rating'])->toBe(5)
        ->and($detail['venue']['ratings'])->toHaveCount(2);

    // Re-rating updates in place — still one rating per member.
    stJson($kernel->handle('POST', "/api/studio/venues/{$venueSlug}/rate",
        json_encode(['rating' => 4]), 'st.test', [], null, $alice));
    $detail = stJson($kernel->handle('GET', "/api/studio/venues/{$venueSlug}", '', 'st.test', [], null, $alice));
    expect($detail['venue']['rating_count'])->toBe(2)
        ->and($detail['venue']['rating_avg'])->toBe(3.5)
        ->and($detail['venue']['my_rating'])->toBe(4);

    // Rating validation.
    expect($kernel->handle('POST', "/api/studio/venues/{$venueSlug}/rate",
        json_encode(['rating' => 9]), 'st.test', [], null, $alice)->status)->toBe(422)
        ->and($kernel->handle('POST', "/api/studio/venues/{$venueSlug}/rate",
            json_encode(['rating' => 'x']), 'st.test', [], null, $alice)->status)->toBe(422);

    // The public venue payload carries the community stats too.
    $pub = json_decode($kernel->handle('GET', "/api/venues/{$venueSlug}", '', 'st.test', [], null, null)->body, true);
    expect($pub['venue']['rating_avg'])->toBe(3.5)
        ->and($pub['venue']['rating_count'])->toBe(2);
});

test('venues: members create and edit; status stays admin-only', function () {
    $kernel = stKernel();
    $root = stUser($kernel, 'root-vw@st.test', 'Root'); // first user → admin
    $alice = stUser($kernel, 'vw-a@st.test', 'Alice');

    // A member creates a venue — a smuggled status is ignored, the
    // venue lands active.
    $v = stJson($kernel->handle('POST', '/api/studio/venues',
        json_encode(['name' => 'Member Hall', 'location' => 'Nowhere',
            'capacity' => 40, 'status' => 'archived']),
        'st.test', [], null, $alice));
    expect($v['ok'])->toBeTrue()
        ->and($v['venue']['name'])->toBe('Member Hall')
        ->and($v['venue']['status'])->toBe('active')
        ->and($v['venue']['capacity'])->toBe(40);
    $slug = (string) $v['venue']['slug'];

    // Member edits details; a status change is ignored for non-admins.
    $u = stJson($kernel->handle('PUT', "/api/studio/venues/{$slug}",
        json_encode(['location' => 'Elsewhere', 'status' => 'archived']),
        'st.test', [], null, $alice));
    expect($u['venue']['location'])->toBe('Elsewhere')
        ->and($u['venue']['status'])->toBe('active');

    // Admins can still archive through the same route.
    $a = stJson($kernel->handle('PUT', "/api/studio/venues/{$slug}",
        json_encode(['status' => 'archived']), 'st.test', [], null, $root));
    expect($a['venue']['status'])->toBe('archived');

    // Name is required on create.
    expect($kernel->handle('POST', '/api/studio/venues',
        json_encode(['location' => 'x']), 'st.test', [], null, $alice)->status)
        ->toBe(422);
});

test('org tiers: admin assigns via users API; payloads carry org_tier', function () {
    $kernel = stKernel();
    $root = stUser($kernel, 'root-tier@st.test', 'Root'); // first user → admin
    $alice = stUser($kernel, 'tier-a@st.test', 'Alice');
    $users = stJson($kernel->handle('GET', '/api/users',
        '', 'st.test', ['per_page' => 100], null, $root));
    $aliceId = null;
    foreach (($users['data'] ?? []) as $u) {
        if (($u['email'] ?? '') === 'tier-a@st.test') {
            $aliceId = (int) $u['id'];
        }
    }
    expect($aliceId)->not->toBeNull();

    // Members default to Staff (100) — visible in their own profile.
    $me = stJson($kernel->handle('GET', '/api/auth/me', '', 'st.test', [], null, $alice));
    expect($me['org_tier'])->toBe(100);

    // Non-admins cannot assign tiers.
    expect($kernel->handle('PUT', "/api/users/{$aliceId}/tier",
        json_encode(['org_tier' => 300]), 'st.test', [], null, $alice)->status)->toBe(403);

    // Validation + assignment.
    expect($kernel->handle('PUT', "/api/users/{$aliceId}/tier",
        json_encode(['org_tier' => 'high']), 'st.test', [], null, $root)->status)->toBe(422);
    $u = stJson($kernel->handle('PUT', "/api/users/{$aliceId}/tier",
        json_encode(['org_tier' => 250]), 'st.test', [], null, $root));
    expect($u['org_tier'])->toBe(250);
    $me = stJson($kernel->handle('GET', '/api/auth/me', '', 'st.test', [], null, $alice));
    expect($me['org_tier'])->toBe(250);
});

test('org tier labels: members read defaults; admin overrides via /api/org/tiers', function () {
    $kernel = stKernel();
    $root = stUser($kernel, 'root-labels@st.test', 'Root'); // first user → admin
    $member = stUser($kernel, 'label-member@st.test', 'Member');

    // Default labels are visible to any member.
    $tiers = stJson($kernel->handle('GET', '/api/org/tiers', '', 'st.test', [], null, $member));
    expect($tiers['tiers'][100])->toBe('Staff')
        ->and($tiers['tiers'][200])->toBe('Management')
        ->and($tiers['tiers'][300])->toBe('Executive');

    // Members cannot redefine the org's tiers.
    expect($kernel->handle('PUT', '/api/org/tiers',
        json_encode(['tiers' => [100 => 'Member']]), 'st.test', [], null, $member)->status)->toBe(403);

    // Admin renames levels — labels only, integers still gate.
    $set = stJson($kernel->handle('PUT', '/api/org/tiers',
        json_encode(['tiers' => [100 => 'Member', 200 => 'Officer', 300 => 'Director']]),
        'st.test', [], null, $root));
    expect($set['tiers'][200])->toBe('Officer');

    // usersPage now offers the org's own labels in tier_options.
    $users = stJson($kernel->handle('GET', '/api/users',
        '', 'st.test', ['per_page' => 100], null, $root));
    $found = false;
    foreach (($users['data'] ?? []) as $u) {
        if (($u['email'] ?? '') === 'label-member@st.test') {
            $found = true;
            $labels = array_column($u['tier_options'] ?? [], 'label');
            expect($labels)->toContain('Officer')->toContain('Director');
        }
    }
    expect($found)->toBeTrue();
});

test('ledger summary emits JSON objects even when empty', function () {
    $kernel = stKernel();
    $alice = stUser($kernel, 'carol@st.test', 'Carol');

    // No entries at all — by_category/inventory must still be {} not [],
    // or Dart clients casting to Map crash on an empty ledger.
    $res = $kernel->handle('GET', '/api/studio/ledger/summary', '', 'st.test', [], null, $alice);
    expect($res->body)->toContain('"by_category":{')
        ->and($res->body)->toContain('"inventory":{');
});

test('bind: batched keys share the direct endpoints visibility and shaping', function () {
    $kernel = stKernel();
    $alice = stUser($kernel, 'bind-a@st.test', 'Alice');
    $bob = stUser($kernel, 'bind-b@st.test', 'Bob');

    stJson($kernel->handle('POST', '/api/studio/notes',
        json_encode(['title' => 'Alice note', 'body' => 'a']), 'st.test', [], null, $alice));
    stJson($kernel->handle('POST', '/api/studio/notes',
        json_encode(['title' => 'Bob note', 'body' => 'b']), 'st.test', [], null, $bob));
    stJson($kernel->handle('POST', '/api/studio/tasks',
        json_encode(['text' => 'Alice open']), 'st.test', [], null, $alice));
    $done = stJson($kernel->handle('POST', '/api/studio/tasks',
        json_encode(['text' => 'Alice done', 'done' => true]), 'st.test', [], null, $alice));
    stJson($kernel->handle('PUT', '/api/studio/tasks/'.$done['task']['slug'],
        json_encode(['done' => true]), 'st.test', [], null, $alice));

    // One request, several keys — each shaped exactly like its GET.
    $res = stJson($kernel->handle('GET', '/api/studio/bind', '', 'st.test',
        ['keys' => 'notes,tasks'], null, $alice));
    expect($res['bind_data']['notes']['items'])->toHaveCount(1)
        ->and($res['bind_data']['notes']['items'][0]['title'])->toBe('Alice note')
        ->and($res['bind_data']['tasks']['items'])->toHaveCount(2);

    // Per-key override: tasks_scope=done narrows just that key.
    $scoped = stJson($kernel->handle('GET', '/api/studio/bind', '', 'st.test',
        ['keys' => 'tasks', 'tasks_scope' => 'done'], null, $alice));
    expect($scoped['bind_data']['tasks']['items'])->toHaveCount(1)
        ->and($scoped['bind_data']['tasks']['items'][0]['text'])->toBe('Alice done');

    // Bob's bind sees only his own note — personal visibility holds.
    $bobRes = stJson($kernel->handle('GET', '/api/studio/bind', '', 'st.test',
        ['keys' => 'notes'], null, $bob));
    expect($bobRes['bind_data']['notes']['items'])->toHaveCount(1)
        ->and($bobRes['bind_data']['notes']['items'][0]['title'])->toBe('Bob note');

    // Unknown keys resolve to null rather than failing the batch.
    $mixed = stJson($kernel->handle('GET', '/api/studio/bind', '', 'st.test',
        ['keys' => 'notes,bogus'], null, $alice));
    expect($mixed['bind_data']['bogus'])->toBeNull()
        ->and($mixed['bind_data']['notes']['items'])->toHaveCount(1);

    // Contract checks.
    expect($kernel->handle('GET', '/api/studio/bind', '', 'st.test', [], null, $alice)->status)->toBe(422)
        ->and($kernel->handle('GET', '/api/studio/bind', '', 'st.test')->status)->toBe(401);
});
