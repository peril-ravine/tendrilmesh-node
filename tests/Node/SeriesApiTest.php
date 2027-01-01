<?php

declare(strict_types=1);

use TendrilMesh\Node\Http\Kernel;
use TendrilMesh\Node\Tests\Support\KernelFactory;

function seriesKernel(): array
{
    [$kernel, $store] = KernelFactory::make('series');

    return [$kernel, $store];
}
function seriesCall(Kernel $kernel, string $method, string $path, ?string $body, ?string $token, array $query = []): object
{
    return $kernel->handle($method, $path, $body ?? '', 'series.dev', $query, null, $token);
}

function seriesAdmin(Kernel $kernel): string
{
    $response = $kernel->handle('POST', '/api/auth/register',
        '{"name":"Root","email":"root@series.dev","password":"password123"}', 'series.dev');

    return 'Bearer '.json_decode($response->body, true)['token'];
}

test('series CRUD with sections and items', function () {
    [$kernel, $store] = seriesKernel();
    $token = seriesAdmin($kernel);

    // Seed a content item to reference
    $store->upsert('gallery', ['title' => 'Ravine One', 'slug' => 'ravine-1', 'status' => 'published']);

    // Create series
    $create = seriesCall($kernel, 'POST', '/api/admin/series',
        '{"title":"Live Shows 2026","kind":"events","description":"Tour dates"}', $token);
    $created = json_decode($create->body, true);
    expect($create->status)->toBe(201)
        ->and($created['series']['slug'])->toBe('live-shows-2026')
        ->and($created['series']['kind'])->toBe('events');
    $seriesId = $created['series']['id'];

    // Section
    $section = seriesCall($kernel, 'POST', "/api/admin/series/{$seriesId}/sections",
        '{"title":"Spring Run"}', $token);
    $sectionId = json_decode($section->body, true)['section']['id'];

    // Item referencing gallery content
    $item = seriesCall($kernel, 'POST', "/api/admin/series/{$seriesId}/items",
        json_encode(['collection' => 'gallery', 'slug' => 'ravine-1', 'section_id' => $sectionId]), $token);
    expect($item->status)->toBe(201);

    // Missing content item rejected
    $missing = seriesCall($kernel, 'POST', "/api/admin/series/{$seriesId}/items",
        '{"collection":"gallery","slug":"nope"}', $token);
    expect($missing->status)->toBe(404);

    // Public detail resolves item payload
    $detail = seriesCall($kernel, 'GET', '/api/series/live-shows-2026', null, null);
    $body = json_decode($detail->body, true);
    expect($detail->status)->toBe(200)
        ->and($body['series']['title'])->toBe('Live Shows 2026')
        ->and($body['sections'])->toHaveCount(1)
        ->and($body['items'])->toHaveCount(1)
        ->and($body['items'][0]['item']['title'])->toBe('Ravine One');

    // List endpoint
    $list = seriesCall($kernel, 'GET', '/api/series', null, null, ['kind' => 'events']);
    $listBody = json_decode($list->body, true);
    expect($listBody['total'])->toBe(1);

    // Delete cascades
    $del = seriesCall($kernel, 'DELETE', "/api/admin/series/{$seriesId}", null, $token);
    expect($del->status)->toBe(200)
        ->and($store->seriesItems($seriesId))->toBeEmpty()
        ->and($store->seriesSections($seriesId))->toBeEmpty();
});

test('series visibility and admin gates', function () {
    [$kernel] = seriesKernel();
    $admin = seriesAdmin($kernel);

    // Draft series hidden from public
    seriesCall($kernel, 'POST', '/api/admin/series',
        '{"title":"Secret","status":"draft"}', $admin);
    $public = seriesCall($kernel, 'GET', '/api/series', null, null);
    expect(json_decode($public->body, true)['total'])->toBe(0);
    $draft = seriesCall($kernel, 'GET', '/api/series/secret', null, null);
    expect($draft->status)->toBe(404);

    // Unauthenticated admin calls rejected
    expect(seriesCall($kernel, 'GET', '/api/admin/series', null, null)->status)->toBe(401);

    // Non-admin user forbidden
    seriesCall($kernel, 'POST', '/api/auth/register',
        '{"name":"Fan","email":"fan@series.dev","password":"password123"}', 'series.dev');
    $fanLogin = seriesCall($kernel, 'POST', '/api/auth/login',
        '{"email":"fan@series.dev","password":"password123"}', null);
    $fanToken = 'Bearer '.json_decode($fanLogin->body, true)['token'];
    expect(seriesCall($kernel, 'GET', '/api/admin/series', null, $fanToken)->status)->toBe(403);
});

test('series staged release hides future sections and items', function () {
    [$kernel, $store] = seriesKernel();
    $token = seriesAdmin($kernel);

    $store->upsert('gallery', ['title' => 'Now', 'slug' => 'now-1', 'status' => 'published']);
    $store->upsert('gallery', ['title' => 'Later', 'slug' => 'later-1', 'status' => 'published']);

    // Series itself scheduled for the future → fully hidden
    $future = seriesCall($kernel, 'POST', '/api/admin/series',
        '{"title":"Future Series","publish_at":"2999-01-01"}', $token);
    expect(json_decode($future->body, true)['series']['publish_at'])->toBe('2999-01-01 00:00:00');
    $futureSlug = json_decode($future->body, true)['series']['slug'];
    expect(seriesCall($kernel, 'GET', "/api/series/{$futureSlug}", null, null)->status)->toBe(404);
    expect(json_decode(seriesCall($kernel, 'GET', '/api/series', null, null)->body, true)['total'])->toBe(0);

    // Live series with one released section + one future section
    $create = seriesCall($kernel, 'POST', '/api/admin/series',
        '{"title":"Staged","kind":"general"}', $token);
    $sid = json_decode($create->body, true)['series']['id'];
    $slug = json_decode($create->body, true)['series']['slug'];

    $open = seriesCall($kernel, 'POST', "/api/admin/series/{$sid}/sections",
        '{"title":"Open Era"}', $token);
    $openId = json_decode($open->body, true)['section']['id'];
    $locked = seriesCall($kernel, 'POST', "/api/admin/series/{$sid}/sections",
        '{"title":"Locked Era","publish_at":"2999-06-01","description":"Teaser","theme":"noir","layout":"grid"}', $token);
    $lockedBody = json_decode($locked->body, true)['section'];
    expect($lockedBody['publish_at'])->toBe('2999-06-01 00:00:00')
        ->and($lockedBody['description'])->toBe('Teaser')
        ->and($lockedBody['theme'])->toBe('noir');
    $lockedId = $lockedBody['id'];

    // Unsectioned item + item in each section
    seriesCall($kernel, 'POST', "/api/admin/series/{$sid}/items",
        '{"collection":"gallery","slug":"now-1"}', $token);
    seriesCall($kernel, 'POST', "/api/admin/series/{$sid}/items",
        json_encode(['collection' => 'gallery', 'slug' => 'later-1', 'section_id' => $lockedId]), $token);

    $detail = seriesCall($kernel, 'GET', "/api/series/{$slug}", null, null);
    $body = json_decode($detail->body, true);
    expect($body['sections'])->toHaveCount(1)
        ->and($body['sections'][0]['id'])->toBe($openId)
        ->and($body['items'])->toHaveCount(1)
        ->and($body['items'][0]['slug'])->toBe('now-1');

    // Section publish_at in the past → visible
    seriesCall($kernel, 'PUT', "/api/admin/series-sections/{$lockedId}",
        '{"publish_at":"2000-01-01"}', $token);
    $detail2 = seriesCall($kernel, 'GET', "/api/series/{$slug}", null, null);
    $body2 = json_decode($detail2->body, true);
    expect($body2['sections'])->toHaveCount(2)
        ->and($body2['items'])->toHaveCount(2);

    // Admin list still shows the future series (publishedOnly=false)
    $adminList = seriesCall($kernel, 'GET', '/api/admin/series', null, $token);
    expect(json_decode($adminList->body, true)['total'])->toBe(2);
});

test('series admin detail and item reassignment', function () {
    [$kernel, $store] = seriesKernel();
    $token = seriesAdmin($kernel);

    $store->upsert('gallery', ['title' => 'A', 'slug' => 'a-1', 'status' => 'published']);
    $store->upsert('gallery', ['title' => 'B', 'slug' => 'b-1', 'status' => 'published']);

    $create = seriesCall($kernel, 'POST', '/api/admin/series',
        '{"title":"Manage Me","presentation":"slideshow","theme":"noir"}', $token);
    $body = json_decode($create->body, true);
    $sid = $body['series']['id'];
    expect($body['series']['presentation'])->toBe('slideshow')
        ->and($body['series']['theme'])->toBe('noir');

    $sec = seriesCall($kernel, 'POST', "/api/admin/series/{$sid}/sections",
        '{"title":"Era One","publish_at":"2999-01-01","layout":"strip"}', $token);
    $secId = json_decode($sec->body, true)['section']['id'];

    $item = seriesCall($kernel, 'POST', "/api/admin/series/{$sid}/items",
        '{"collection":"gallery","slug":"a-1"}', $token);
    $itemId = json_decode($item->body, true)['item']['id'];

    // Admin detail exposes unreleased sections + resolved payloads
    $detail = seriesCall($kernel, 'GET', "/api/admin/series/{$sid}/detail", null, $token);
    $d = json_decode($detail->body, true);
    expect($d['sections'])->toHaveCount(1)
        ->and($d['sections'][0]['publish_at'])->toBe('2999-01-01 00:00:00')
        ->and($d['items'])->toHaveCount(1)
        ->and($d['items'][0]['item']['title'])->toBe('A');

    // Reassign to the (unreleased) section — allowed for admins
    $re = seriesCall($kernel, 'PUT', "/api/admin/series-items/{$itemId}",
        json_encode(['section_id' => $secId]), $token);
    expect($re->status)->toBe(200);

    // section_id from another series rejected
    $other = seriesCall($kernel, 'POST', '/api/admin/series', '{"title":"Other"}', $token);
    $otherId = json_decode($other->body, true)['series']['id'];
    $otherSec = seriesCall($kernel, 'POST', "/api/admin/series/{$otherId}/sections",
        '{"title":"X"}', $token);
    $otherSecId = json_decode($otherSec->body, true)['section']['id'];
    $bad = seriesCall($kernel, 'PUT', "/api/admin/series-items/{$itemId}",
        json_encode(['section_id' => $otherSecId]), $token);
    expect($bad->status)->toBe(422);

    // Unsection via null
    $un = seriesCall($kernel, 'PUT', "/api/admin/series-items/{$itemId}",
        '{"section_id":null}', $token);
    expect($un->status)->toBe(200);
});
