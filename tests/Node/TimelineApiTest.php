<?php

declare(strict_types=1);

use TendrilMesh\Node\Http\Kernel;
use TendrilMesh\Node\Tests\Support\KernelFactory;

function timelineKernel(): array
{
    [$kernel, $store] = KernelFactory::make('timeline');

    return [$kernel, $store];
}
function timelineCall(Kernel $kernel, string $method, string $path, ?string $body, ?string $token, array $query = []): object
{
    return $kernel->handle($method, $path, $body ?? '', 'timeline.dev', $query, null, $token);
}

function timelineAdmin(Kernel $kernel): string
{
    $response = $kernel->handle('POST', '/api/auth/register',
        '{"name":"Root","email":"root@timeline.dev","password":"password123"}', 'timeline.dev');

    return 'Bearer '.json_decode($response->body, true)['token'];
}

test('timeline entries CRUD, visibility and filters', function () {
    [$kernel] = timelineKernel();
    $token = timelineAdmin($kernel);

    // Admin create
    $create = timelineCall($kernel, 'POST', '/api/admin/timeline-entries',
        '{"title":"TendrilMesh Platform","client_or_company":"TendrilMesh Technologies","role":"Core Architect","era":"Modern Applications","tech_stack":["Dart","WASM"],"featured":true,"start_date":"2025-06-01","end_date":"2026-07-13"}', $token);
    expect($create->status)->toBe(201);
    $entry = json_decode($create->body, true)['entry'];
    expect($entry['slug'])->toBe('tendrilmesh-platform')
        ->and($entry['company_or_project'])->toBe('TendrilMesh Technologies')
        ->and($entry['tech_stack'])->toEqual(['Dart', 'WASM'])
        ->and($entry['featured'])->toBeTrue();

    // Draft entry should not appear publicly
    timelineCall($kernel, 'POST', '/api/admin/timeline-entries',
        '{"title":"Secret Project","status":"draft"}', $token);

    // Public list
    $list = timelineCall($kernel, 'GET', '/api/timeline', null, null);
    $data = json_decode($list->body, true)['data'];
    expect($list->status)->toBe(200)
        ->and(count($data))->toBe(1)
        ->and($data[0]['client_or_company'])->toBe('TendrilMesh Technologies')
        ->and($data[0]['metadata']['image'])->toBeNull();

    // Era filter
    $filtered = timelineCall($kernel, 'GET', '/api/timeline', null, null, ['era' => 'Modern Applications']);
    expect(count(json_decode($filtered->body, true)['data']))->toBe(1);
    $other = timelineCall($kernel, 'GET', '/api/timeline', null, null, ['era' => 'Ancient']);
    expect(count(json_decode($other->body, true)['data']))->toBe(0);

    // Public detail
    $show = timelineCall($kernel, 'GET', '/api/timeline/tendrilmesh-platform', null, null);
    expect($show->status)->toBe(200)
        ->and(json_decode($show->body, true)['entry']['title'])->toBe('TendrilMesh Platform');
    $missing = timelineCall($kernel, 'GET', '/api/timeline/secret-project', null, null);
    expect($missing->status)->toBe(404);

    // Admin list sees drafts
    $adminList = timelineCall($kernel, 'GET', '/api/admin/timeline-entries', null, $token);
    expect(count(json_decode($adminList->body, true)['data']))->toBe(2);

    // Update
    $id = $entry['id'];
    $update = timelineCall($kernel, 'PUT', "/api/admin/timeline-entries/{$id}",
        '{"era":"Current","featured":false}', $token);
    $updated = json_decode($update->body, true)['entry'];
    expect($updated['era'])->toBe('Current')
        ->and($updated['featured'])->toBeFalse();

    // Unauthenticated admin access rejected
    $anon = timelineCall($kernel, 'GET', '/api/admin/timeline-entries', null, null);
    expect($anon->status)->toBe(401);

    // Delete
    $del = timelineCall($kernel, 'DELETE', "/api/admin/timeline-entries/{$id}", null, $token);
    expect($del->status)->toBe(200);
    $gone = timelineCall($kernel, 'GET', '/api/timeline/tendrilmesh-platform', null, null);
    expect($gone->status)->toBe(404);
});

test('admin accepts comma-string list fields and returns display labels', function () {
    [$kernel] = timelineKernel();
    $token = timelineAdmin($kernel);

    // Template-collected bodies send tech_stack as a comma string.
    $create = timelineCall($kernel, 'POST', '/api/admin/timeline-entries',
        '{"title":"Template Entry","tech_stack":"Dart, WASM, PHP","tags":"web, mesh","era":"Now","featured":true,"start_date":"2026-01-01"}', $token);
    expect($create->status)->toBe(201);
    $entry = json_decode($create->body, true)['entry'];
    expect($entry['tech_stack'])->toEqual(['Dart', 'WASM', 'PHP'])
        ->and($entry['tags'])->toEqual(['web', 'mesh']);

    // Admin list rows carry display-ready labels.
    $list = timelineCall($kernel, 'GET', '/api/admin/timeline-entries', null, $token);
    $row = collect(json_decode($list->body, true)['data'])->firstWhere('id', $entry['id']);
    expect($row['tech_label'])->toBe('Dart, WASM, PHP')
        ->and($row['era_label'])->toBe('Now · 2026-01-01')
        ->and($row['meta_label'])->toContain('published')
        ->and($row['meta_label'])->toContain('★ featured');

    // Update path normalizes the same way.
    $update = timelineCall($kernel, 'PUT', "/api/admin/timeline-entries/{$entry['id']}",
        '{"tech_stack":"Go, Rust"}', $token);
    expect(json_decode($update->body, true)['entry']['tech_stack'])->toEqual(['Go', 'Rust']);
});
