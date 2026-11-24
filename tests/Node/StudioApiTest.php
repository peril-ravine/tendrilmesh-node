<?php

declare(strict_types=1);

use Trellis\Node\Http\Kernel;
use Trellis\Node\Tests\Support\KernelFactory;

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

    // Scopes
    $todayScope = stJson($kernel->handle('GET', '/api/studio/tasks', '', 'st.test', ['scope' => 'today'], null, $u));
    expect(array_column($todayScope['items'], 'slug'))->toBe([$t1['slug']]);

    $upcoming = stJson($kernel->handle('GET', '/api/studio/tasks', '', 'st.test', ['scope' => 'upcoming'], null, $u));
    expect(array_column($upcoming['items'], 'slug'))->toBe([$t3['slug']]);

    $done = stJson($kernel->handle('GET', '/api/studio/tasks', '', 'st.test', ['scope' => 'done'], null, $u));
    expect(array_column($done['items'], 'slug'))->toBe([$t4['slug']]);

    $all = stJson($kernel->handle('GET', '/api/studio/tasks', '', 'st.test', [], null, $u));
    // open first by due (today < tomorrow < undated), done last
    expect(array_column($all['items'], 'slug'))->toBe([
        $t1['slug'], $t3['slug'], $t2['slug'], $t4['slug'],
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
