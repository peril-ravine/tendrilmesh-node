<?php

declare(strict_types=1);

use TendrilMesh\Node\Http\Kernel;
use TendrilMesh\Node\Tests\Support\KernelFactory;

function projectsKernel(): array
{
    [$kernel, $store] = KernelFactory::make('projects');

    return [$kernel, $store];
}
function projectsCall(Kernel $kernel, string $method, string $path, ?string $body, ?string $token, array $query = []): object
{
    return $kernel->handle($method, $path, $body ?? '', 'projects.dev', $query, null, $token);
}

function projectsAdmin(Kernel $kernel): string
{
    $response = $kernel->handle('POST', '/api/auth/register',
        '{"name":"Root","email":"root@projects.dev","password":"password123"}', 'projects.dev');

    return 'Bearer '.json_decode($response->body, true)['token'];
}

test('project workspace aggregates blog gallery milestones songs links', function () {
    [$kernel, $store] = projectsKernel();
    $token = projectsAdmin($kernel);

    // Project with settings
    $store->upsert('projects', [
        'title' => 'Pond Build', 'slug' => 'pond-build', 'status' => 'published',
        'has_blog' => true, 'is_public' => true, 'outcomes' => ['songs', 'photos'],
    ]);

    // Blog post + gallery item tagged to the project
    $store->upsert('blog', ['title' => 'Week 12', 'slug' => 'week-12', 'project_slug' => 'pond-build']);
    $store->upsert('gallery', ['title' => 'Lilies', 'slug' => 'lilies', 'project_slug' => 'pond-build']);
    $store->upsert('gallery', ['title' => 'Other', 'slug' => 'other-pic']); // unlinked

    // Milestone + song link
    $store->createMilestone(['project_slug' => 'pond-build', 'title' => 'Dig basin']);
    $store->upsert('songs', ['title' => 'Pond Song', 'slug' => 'pond-song']);
    $store->linkSongProject('pond-song', 'pond-build', 'theme');

    // Outcome link: a song under outcome 'songs'
    $link = projectsCall($kernel, 'POST', '/api/admin/projects/pond-build/links',
        '{"outcome":"songs","collection":"songs","slug":"pond-song"}', $token);
    expect($link->status)->toBe(201);
    $linkId = json_decode($link->body, true)['id'];

    $ws = projectsCall($kernel, 'GET', '/api/admin/projects/pond-build/workspace', null, $token);
    $body = json_decode($ws->body, true);
    expect($ws->status)->toBe(200)
        ->and($body['settings']['has_blog'])->toBeTrue()
        ->and($body['settings']['is_public'])->toBeTrue()
        ->and($body['settings']['outcomes'])->toBe(['songs', 'photos'])
        ->and($body['blog'])->toHaveCount(1)
        ->and($body['blog'][0]['slug'])->toBe('week-12')
        ->and($body['gallery'])->toHaveCount(1)
        ->and($body['milestones'])->toHaveCount(1)
        ->and($body['songs'])->toHaveCount(1)
        ->and($body['songs'][0]['song']['title'])->toBe('Pond Song')
        ->and($body['links'])->toHaveCount(1)
        ->and($body['links'][0]['item']['title'])->toBe('Pond Song');

    // Link update + delete
    $upd = projectsCall($kernel, 'PUT', "/api/admin/project-links/{$linkId}", '{"position":3}', $token);
    expect($upd->status)->toBe(200);
    $del = projectsCall($kernel, 'DELETE', "/api/admin/project-links/{$linkId}", null, $token);
    expect($del->status)->toBe(200);
});

test('project items link create and unlink', function () {
    [$kernel, $store] = projectsKernel();
    $token = projectsAdmin($kernel);
    $store->upsert('projects', ['title' => 'Photos', 'slug' => 'photo-proj']);
    $store->upsert('gallery', ['title' => 'Existing', 'slug' => 'existing-pic']);

    // Create a blog post through the workspace endpoint
    $create = projectsCall($kernel, 'POST', '/api/admin/projects/photo-proj/items',
        '{"collection":"blog","data":{"title":"First Post","excerpt":"hi"}}', $token);
    $slug = json_decode($create->body, true)['slug'];
    expect($create->status)->toBe(201);
    $post = $store->find('blog', $slug);
    expect($post->project_slug)->toBe('photo-proj');

    // Link existing gallery item
    $link = projectsCall($kernel, 'POST', '/api/admin/projects/photo-proj/items',
        '{"collection":"gallery","slug":"existing-pic"}', $token);
    expect($link->status)->toBe(200)
        ->and($store->find('gallery', 'existing-pic')->project_slug)->toBe('photo-proj');

    // Unlink clears project_slug but keeps the item
    $un = projectsCall($kernel, 'DELETE', '/api/admin/projects/photo-proj/items',
        null, $token, ['collection' => 'gallery', 'slug' => 'existing-pic']);
    expect($un->status)->toBe(200)
        ->and($store->find('gallery', 'existing-pic')->project_slug ?? null)->toBeNull();

    // Missing collection item → 404
    $bad = projectsCall($kernel, 'POST', '/api/admin/projects/photo-proj/items',
        '{"collection":"gallery","slug":"nope"}', $token);
    expect($bad->status)->toBe(404);
});

test('private project hides linked content publicly', function () {
    [$kernel, $store] = projectsKernel();
    $token = projectsAdmin($kernel);

    $store->upsert('projects', ['title' => 'Secret', 'slug' => 'secret-proj', 'is_public' => false]);
    $store->upsert('projects', ['title' => 'Open', 'slug' => 'open-proj', 'is_public' => true]);
    $store->upsert('blog', ['title' => 'Secret Post', 'slug' => 'secret-post', 'project_slug' => 'secret-proj']);
    $store->upsert('blog', ['title' => 'Private Post', 'slug' => 'private-post', 'project_slug' => 'open-proj', 'is_public' => false]);
    $store->upsert('blog', ['title' => 'Public Post', 'slug' => 'public-post', 'project_slug' => 'open-proj']);
    $store->upsert('blog', ['title' => 'Standalone', 'slug' => 'standalone-post']);

    // Public list hides private-project + item-private posts
    $list = projectsCall($kernel, 'GET', '/api/content/blog', null, null);
    $slugs = array_map(fn ($i) => $i['slug'] ?? null, json_decode($list->body, true)['items']);
    expect($slugs)->toContain('public-post')
        ->toContain('standalone-post')
        ->not->toContain('secret-post')
        ->not->toContain('private-post');

    // Detail 404s for hidden items
    expect(projectsCall($kernel, 'GET', '/api/content/blog/secret-post', null, null)->status)->toBe(404);
    expect(projectsCall($kernel, 'GET', '/api/content/blog/private-post', null, null)->status)->toBe(404);
    expect(projectsCall($kernel, 'GET', '/api/content/blog/public-post', null, null)->status)->toBe(200);

    // Admin ?all=1 still sees everything
    $all = projectsCall($kernel, 'GET', '/api/content/blog', null, $token, ['all' => '1']);
    expect(count(json_decode($all->body, true)['items']))->toBe(4);
});

test('series can be linked as a project outcome', function () {
    [$kernel, $store] = projectsKernel();
    $token = projectsAdmin($kernel);
    $store->upsert('projects', ['title' => 'Docu', 'slug' => 'docu-proj']);
    $store->createSeries(['title' => 'Pond Progress', 'slug' => 'pond-progress']);

    $link = projectsCall($kernel, 'POST', '/api/admin/projects/docu-proj/links',
        '{"outcome":"series","collection":"series","slug":"pond-progress"}', $token);
    expect($link->status)->toBe(201);

    $ws = projectsCall($kernel, 'GET', '/api/admin/projects/docu-proj/workspace', null, $token);
    $body = json_decode($ws->body, true);
    expect($body['links'])->toHaveCount(1)
        ->and($body['links'][0]['collection'])->toBe('series')
        ->and($body['links'][0]['item']['title'])->toBe('Pond Progress');

    $bad = projectsCall($kernel, 'POST', '/api/admin/projects/docu-proj/links',
        '{"outcome":"series","collection":"series","slug":"missing"}', $token);
    expect($bad->status)->toBe(404);
});

test('public project endpoint exposes artifact and hides private content', function () {
    [$kernel, $store] = projectsKernel();
    $token = projectsAdmin($kernel);

    $store->upsert('projects', ['title' => 'Trillium', 'slug' => 'trillium', 'is_public' => true]);
    $store->upsert('projects', ['title' => 'Secret', 'slug' => 'secret', 'is_public' => false]);
    $store->createSeries(['title' => 'Rebuild', 'slug' => 'rebuild-series']);
    $store->createSeries(['title' => 'Future', 'slug' => 'future-series',
        'status' => 'published', 'publish_at' => '2999-01-01 00:00:00']);
    $store->upsert('blog', ['title' => 'Week 1', 'slug' => 'week-1', 'project_slug' => 'trillium']);
    $store->upsert('blog', ['title' => 'Draft', 'slug' => 'draft-post', 'project_slug' => 'trillium', 'status' => 'draft']);
    $store->upsert('gallery', ['title' => 'Shelf', 'slug' => 'shelf-pic', 'project_slug' => 'trillium']);
    $store->createMilestone(['project_slug' => 'trillium', 'title' => 'Frames in']);

    projectsCall($kernel, 'POST', '/api/admin/projects/trillium/links',
        '{"outcome":"series","collection":"series","slug":"rebuild-series"}', $token);
    projectsCall($kernel, 'POST', '/api/admin/projects/trillium/links',
        '{"outcome":"series","collection":"series","slug":"future-series"}', $token);
    projectsCall($kernel, 'POST', '/api/admin/projects/trillium/links',
        '{"outcome":"stories","collection":"blog","slug":"draft-post"}', $token);

    $pub = projectsCall($kernel, 'GET', '/api/projects/trillium', null, null);
    expect($pub->status)->toBe(200);
    $body = json_decode($pub->body, true);
    expect($body['project']['title'])->toBe('Trillium')
        ->and($body['blog'])->toHaveCount(1)
        ->and($body['gallery'])->toHaveCount(1)
        ->and($body['milestones'])->toHaveCount(1)
        // unreleased series + draft post links are filtered out
        ->and($body['links'])->toHaveCount(1)
        ->and($body['links'][0]['item']['title'])->toBe('Rebuild');

    // Private project 404s publicly
    expect(projectsCall($kernel, 'GET', '/api/projects/secret', null, null)->status)->toBe(404);
    expect(projectsCall($kernel, 'GET', '/api/projects/missing', null, null)->status)->toBe(404);
});

test('project admin gates', function () {
    [$kernel, $store] = projectsKernel();
    projectsAdmin($kernel); // first registrant becomes admin
    $store->upsert('projects', ['title' => 'P', 'slug' => 'p1']);

    expect(projectsCall($kernel, 'GET', '/api/admin/projects/p1/workspace', null, null)->status)->toBe(401);

    projectsCall($kernel, 'POST', '/api/auth/register',
        '{"name":"Fan","email":"fan@projects.dev","password":"password123"}', 'projects.dev');
    $login = projectsCall($kernel, 'POST', '/api/auth/login',
        '{"email":"fan@projects.dev","password":"password123"}', null);
    $fan = 'Bearer '.json_decode($login->body, true)['token'];
    expect(projectsCall($kernel, 'GET', '/api/admin/projects/p1/workspace', null, $fan)->status)->toBe(403);
});
