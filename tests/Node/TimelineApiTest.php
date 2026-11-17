<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use Trellis\Node\Api\CommerceApi;
use Trellis\Node\Api\CommunityApi;
use Trellis\Node\Api\DashboardApi;
use Trellis\Node\Api\DigitalCommonsApi;
use Trellis\Node\Api\EventsApi;
use Trellis\Node\Api\MessagingApi;
use Trellis\Node\Api\MusicApi;
use Trellis\Node\Api\ObservabilityApi;
use Trellis\Node\Api\ReputationApi;
use Trellis\Node\Api\SeriesApi;
use Trellis\Node\Api\SiteAdminApi;
use Trellis\Node\Api\TimelineApi;
use Trellis\Node\Assets\AssetServer;
use Trellis\Node\Auth\ApiAuth;
use Trellis\Node\Auth\AuthService;
use Trellis\Node\Config\NodeConfig;
use Trellis\Node\Content\ContentMerger;
use Trellis\Node\Content\ContentStore;
use Trellis\Node\Gossip\GossipClient;
use Trellis\Node\Http\Kernel;
use Trellis\Node\Site\SiteConfigStore;

function timelineKernel(): array
{
    @unlink(sys_get_temp_dir().'/trellis-node-timeline-sqlite-'.getmypid().'.sqlite');
    $storage = sys_get_temp_dir().'/trellis-node-timeline-test-'.getmypid();
    is_dir("{$storage}/site-definitions") or mkdir("{$storage}/site-definitions", 0755, true);
    file_put_contents("{$storage}/site-definitions/timeline.dev.json", json_encode([
        'site' => ['title' => 'Timeline', 'domain' => 'timeline.dev'],
        'pages' => [['slug' => 'home', 'route' => '/', 'title' => 'Home', 'sections' => []]],
    ]));

    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'timeline-node',
        signingKey: 'shared-signing-key',
        address: 'http://timeline.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: $storage,
    );
    $store = new ContentStore(sys_get_temp_dir().'/trellis-node-timeline-sqlite-'.getmypid().'.sqlite');
    $logger = new Logger('test', [new NullHandler]);
    $auth = new ApiAuth($store);
    $sites = new SiteConfigStore($config);

    $kernel = new Kernel(
        $config,
        new AssetServer($config),
        new GossipClient($config, new Client, $logger),
        $logger,
        $sites,
        new ContentMerger($store),
        $store,
        $auth,
        new AuthService($store),
        new DashboardApi($store, $config),
        new ObservabilityApi($store, $config),
        new SiteAdminApi($sites, $store),
        new ReputationApi($store, $config),
        new DigitalCommonsApi($store, $config),
        new CommunityApi($store),
        new SeriesApi($store),
        new EventsApi($store),
        new MusicApi($store),
        new MessagingApi($store),
        new CommerceApi($store),
        new TimelineApi($store),
    );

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
        '{"title":"Trellis Platform","client_or_company":"Trellis Technologies","role":"Core Architect","era":"Modern Applications","tech_stack":["Dart","WASM"],"featured":true,"start_date":"2025-06-01","end_date":"2026-07-13"}', $token);
    expect($create->status)->toBe(201);
    $entry = json_decode($create->body, true)['entry'];
    expect($entry['slug'])->toBe('trellis-platform')
        ->and($entry['company_or_project'])->toBe('Trellis Technologies')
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
        ->and($data[0]['client_or_company'])->toBe('Trellis Technologies')
        ->and($data[0]['metadata']['image'])->toBeNull();

    // Era filter
    $filtered = timelineCall($kernel, 'GET', '/api/timeline', null, null, ['era' => 'Modern Applications']);
    expect(count(json_decode($filtered->body, true)['data']))->toBe(1);
    $other = timelineCall($kernel, 'GET', '/api/timeline', null, null, ['era' => 'Ancient']);
    expect(count(json_decode($other->body, true)['data']))->toBe(0);

    // Public detail
    $show = timelineCall($kernel, 'GET', '/api/timeline/trellis-platform', null, null);
    expect($show->status)->toBe(200)
        ->and(json_decode($show->body, true)['entry']['title'])->toBe('Trellis Platform');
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
    $gone = timelineCall($kernel, 'GET', '/api/timeline/trellis-platform', null, null);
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
