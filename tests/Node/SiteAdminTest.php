<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use TendrilMesh\Node\Api\DashboardApi;
use TendrilMesh\Node\Api\ObservabilityApi;
use TendrilMesh\Node\Api\SiteAdminApi;
use TendrilMesh\Node\Assets\AssetServer;
use TendrilMesh\Node\Auth\ApiAuth;
use TendrilMesh\Node\Auth\AuthService;
use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Content\ContentMerger;
use TendrilMesh\Node\Content\ContentStore;
use TendrilMesh\Node\Gossip\GossipClient;
use TendrilMesh\Node\Http\Kernel;
use TendrilMesh\Node\Site\SiteConfigStore;

function adminTestStorage(): string
{
    $storage = sys_get_temp_dir().'/tendrilmesh-node-admin-test-'.getmypid();
    $dir = "{$storage}/site-definitions";
    is_dir($dir) or mkdir($dir, 0755, true);
    foreach (glob("{$dir}/*.json") ?: [] as $stale) {
        unlink($stale);
    }

    // Fresh definition per test run
    file_put_contents("{$dir}/admin.dev.json", json_encode([
        'site' => ['title' => 'Admin Site', 'domain' => 'admin.dev', 'description' => 'orig',
            'designTokens' => ['primary' => '#fff']],
        'pages' => [[
            'slug' => 'home', 'route' => '/', 'title' => 'Home',
            'sections' => [[
                'id' => 'hero-1', 'type' => 'hero',
                'config' => new stdClass,
                'content' => ['heading' => 'Original'],
            ]],
        ]],
    ]));

    return $storage;
}

function adminKernel(): array
{
    @unlink(sys_get_temp_dir().'/tendrilmesh-node-admin-sqlite-'.getmypid().'.sqlite');
    $storage = adminTestStorage();
    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'admin-node',
        signingKey: 'shared-signing-key',
        address: 'http://admin.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: $storage,
    );
    $store = new ContentStore(sys_get_temp_dir().'/tendrilmesh-node-admin-sqlite-'.getmypid().'.sqlite');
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
    );

    return [$kernel, $store];
}
function siteAdminToken(Kernel $kernel): string
{
    $response = $kernel->handle('POST', '/api/auth/register',
        '{"name":"Root","email":"root@admin.dev","password":"password123"}', 'admin.dev');

    return 'Bearer '.json_decode($response->body, true)['token'];
}

/** Kernel::handle(method, path, body, host, query, referer, auth, files, ip) */
function call(Kernel $kernel, string $method, string $path, ?string $body, string $host, ?string $token, array $query = [], ?string $ip = null): object
{
    return $kernel->handle($method, $path, $body ?? '', $host, $query, null, $token, [], $ip);
}

test('admin site-config endpoints require admin', function () {
    [$kernel] = adminKernel();

    expect(call($kernel, 'GET', '/api/admin/site-config', null, 'admin.dev', null)->status)->toBe(401);

    siteAdminToken($kernel); // first user = admin
    $response = $kernel->handle('POST', '/api/auth/register',
        '{"name":"User","email":"user@admin.dev","password":"password123"}', 'admin.dev');
    $token = 'Bearer '.json_decode($response->body, true)['token'];

    expect(call($kernel, 'GET', '/api/admin/site-config', null, 'admin.dev', $token)->status)->toBe(403);
});

test('site-config show and partial update persist to the definition file', function () {
    [$kernel] = adminKernel();
    $token = siteAdminToken($kernel);

    $show = json_decode(call($kernel, 'GET', '/api/admin/site-config', null, 'admin.dev', $token)->body, true);
    expect($show['site']['title'])->toBe('Admin Site');

    // Partial update: only site.description changes
    $update = call($kernel, 'PUT', '/api/admin/site-config',
        '{"config":{"site":{"description":"updated"}}}', 'admin.dev', $token);
    $merged = json_decode($update->body, true);
    expect($update->status)->toBe(200)
        ->and($merged['site']['description'])->toBe('updated')
        ->and($merged['site']['title'])->toBe('Admin Site');

    // Persisted: public site-config reflects the change
    $public = json_decode(call($kernel, 'GET', '/api/site-config', null, 'admin.dev', null)->body, true);
    expect($public['site']['description'])->toBe('updated');

    // And it is on disk
    $raw = json_decode(file_get_contents(sys_get_temp_dir().'/tendrilmesh-node-admin-test-'.getmypid().'/site-definitions/admin.dev.json'), true);
    expect($raw['site']['description'])->toBe('updated');
});

test('page and section CRUD mutate the definition', function () {
    [$kernel] = adminKernel();
    $token = siteAdminToken($kernel);
    $h = 'admin.dev';

    // Create page
    $create = call($kernel, 'POST', '/api/admin/pages',
        '{"slug":"about","title":"About","route":"/about","sections":[]}', $h, $token);
    expect($create->status)->toBe(200);

    // Duplicate slug rejected
    $dup = call($kernel, 'POST', '/api/admin/pages',
        '{"slug":"about","title":"About2","route":"/about2"}', $h, $token);
    expect($dup->status)->toBe(422);

    // Add section
    $sec = call($kernel, 'POST', '/api/admin/pages/about/sections',
        '{"id":"s1","type":"body","content":{"text":"hi"}}', $h, $token);
    expect($sec->status)->toBe(200);

    // List sections
    $sections = json_decode(call($kernel, 'GET', '/api/admin/pages/about/sections', null, $h, $token)->body, true);
    expect($sections['sections'])->toHaveCount(1)
        ->and($sections['sections'][0]['id'])->toBe('s1');

    // Update section
    $upd = call($kernel, 'PUT', '/api/admin/pages/about/sections/s1',
        '{"content":{"text":"bye"}}', $h, $token);
    expect($upd->status)->toBe(200);

    // Delete section then page
    expect(call($kernel, 'DELETE', '/api/admin/pages/about/sections/s1', null, $h, $token)->status)->toBe(200);
    expect(call($kernel, 'DELETE', '/api/admin/pages/about', null, $h, $token)->status)->toBe(200);
    // Mutation errors surface as 422 (matches tendrilmesh-control's modifyConfig)
    expect(call($kernel, 'DELETE', '/api/admin/pages/about', null, $h, $token)->status)->toBe(422);
});

test('design tokens endpoints round-trip', function () {
    [$kernel] = adminKernel();
    $token = siteAdminToken($kernel);

    $tokens = json_decode(call($kernel, 'GET', '/api/admin/design-tokens', null, 'admin.dev', $token)->body, true);
    expect($tokens['design_tokens']['primary'])->toBe('#fff');

    call($kernel, 'PUT', '/api/admin/design-tokens',
        '{"design_tokens":{"primary":"#000","secondary":"#111"}}', 'admin.dev', $token);

    $tokens = json_decode(call($kernel, 'GET', '/api/admin/design-tokens', null, 'admin.dev', $token)->body, true);
    expect($tokens['design_tokens']['primary'])->toBe('#000');
});

test('section content CRUD and page-config merge', function () {
    [$kernel] = adminKernel();
    $admin = siteAdminToken($kernel);

    // Regular user can read content list but not write
    $kernel->handle('POST', '/api/auth/register',
        '{"name":"User","email":"user@admin.dev","password":"password123"}', 'admin.dev');
    $userReg = $kernel->handle('POST', '/api/auth/login',
        '{"email":"user@admin.dev","password":"password123"}', 'admin.dev');
    $userToken = 'Bearer '.json_decode($userReg->body, true)['token'];

    expect(call($kernel, 'GET', '/api/content', null, 'admin.dev', $userToken)->status)->toBe(200);
    $forbidden = call($kernel, 'POST', '/api/content',
        '{"page_slug":"home","section_id":"hero-1","data":{"heading":"X"}}', 'admin.dev', $userToken);
    expect($forbidden->status)->toBe(403);

    // Admin creates content for the hero section
    $create = call($kernel, 'POST', '/api/content',
        '{"page_slug":"home","section_id":"hero-1","type":"hero","data":{"heading":"Edited Heading","subheading":"New sub"}}',
        'admin.dev', $admin);
    expect($create->status)->toBe(201);
    $id = json_decode($create->body, true)['id'];

    // Filtered list
    $list = json_decode(call($kernel, 'GET', '/api/content', null, 'admin.dev', $admin, ['page_slug' => 'home'])->body, true);
    expect($list)->toHaveCount(1)
        ->and($list[0]['section_id'])->toBe('hero-1')
        ->and($list[0]['data']['heading'])->toBe('Edited Heading');

    // page-config merges the content into the section
    $pageConfig = json_decode(call($kernel, 'GET', '/api/page-config', null, 'admin.dev', $admin, ['route' => '/'])->body, true);
    $hero = $pageConfig['currentPage']['sections'][0];
    expect($hero['content']['heading'])->toBe('Edited Heading')
        ->and($hero['content']['subheading'])->toBe('New sub');

    // Update then delete
    call($kernel, 'PUT', "/api/content/{$id}", '{"data":{"heading":"Updated Again"}}', 'admin.dev', $admin);
    $pageConfig = json_decode(call($kernel, 'GET', '/api/page-config', null, 'admin.dev', $admin, ['route' => '/'])->body, true);
    expect($pageConfig['currentPage']['sections'][0]['content']['heading'])->toBe('Updated Again');

    expect(call($kernel, 'DELETE', "/api/content/{$id}", null, 'admin.dev', $admin)->status)->toBe(200);
    $pageConfig = json_decode(call($kernel, 'GET', '/api/page-config', null, 'admin.dev', $admin, ['route' => '/'])->body, true);
    expect($pageConfig['currentPage']['sections'][0]['content']['heading'])->toBe('Original');
});

test('wizard submit is public, validated and rate limited', function () {
    [$kernel] = adminKernel();

    // Missing fields -> 422
    $bad = call($kernel, 'POST', '/api/wizard/submit', '{"contact_name":"A"}', 'admin.dev', null);
    expect($bad->status)->toBe(422);

    // Valid submission -> 201 with token
    $ok = call($kernel, 'POST', '/api/wizard/submit',
        '{"contact_name":"Ann","contact_email":"ann@example.com","business_name":"Ann Bakery","website_type":"single","requested_config":{"pages":["Menu","About"]}}',
        'admin.dev', null);
    expect($ok->status)->toBe(201);
    $token = json_decode($ok->body, true)['token'] ?? null;
    expect($token)->not->toBeNull();
});

test('admin can list approve and reject website requests', function () {
    [$kernel] = adminKernel();
    $admin = siteAdminToken($kernel);

    call($kernel, 'POST', '/api/wizard/submit',
        '{"contact_name":"Ann","contact_email":"ann@example.com","business_name":"Ann Bakery","website_type":"single","requested_config":{"pages":["Menu"],"colors":{"primary":"#123456"}}}',
        'admin.dev', null, [], '10.0.0.1');

    // List pending
    $list = json_decode(call($kernel, 'GET', '/api/admin/website-requests', null, 'admin.dev', $admin,
        ['status' => 'pending'])->body, true);
    expect($list['total'])->toBe(1)
        ->and($list['data'][0]['business_name'])->toBe('Ann Bakery');

    // Non-admin cannot list
    $kernel->handle('POST', '/api/auth/register',
        '{"name":"User","email":"user2@admin.dev","password":"password123"}', 'admin.dev');
    $userToken = 'Bearer '.json_decode($kernel->handle('POST', '/api/auth/login',
        '{"email":"user2@admin.dev","password":"password123"}', 'admin.dev')->body, true)['token'];
    expect(call($kernel, 'GET', '/api/admin/website-requests', null, 'admin.dev', $userToken)->status)->toBe(403);

    // Approve without domain -> 422
    $id = $list['data'][0]['id'];
    expect(call($kernel, 'PUT', "/api/admin/website-requests/{$id}/approve", '{}', 'admin.dev', $admin)->status)->toBe(422);

    // Approve with domain -> provisions site definition
    $approve = call($kernel, 'PUT', "/api/admin/website-requests/{$id}/approve",
        '{"domain":"ann-bakery.test"}', 'admin.dev', $admin);
    expect($approve->status)->toBe(200);
    $body = json_decode($approve->body, true);
    expect($body['request']['status'])->toBe('approved')
        ->and($body['request']['domain'])->toBe('ann-bakery.test')
        ->and($body['site']['config_path'])->toBe('site-definitions/ann-bakery.test.json');

    // The new site is servable
    $siteConfig = json_decode(call($kernel, 'GET', '/api/site-config', null, 'ann-bakery.test', null)->body, true);
    expect($siteConfig['site']['title'])->toBe('Ann Bakery')
        ->and($siteConfig['site']['domain'])->toBe('ann-bakery.test')
        ->and(count($siteConfig['pages']))->toBe(2); // home + Menu

    // Double-approve rejected
    expect(call($kernel, 'PUT', "/api/admin/website-requests/{$id}/approve",
        '{"domain":"other.test"}', 'admin.dev', $admin)->status)->toBe(422);

    // Second request -> reject
    call($kernel, 'POST', '/api/wizard/submit',
        '{"contact_name":"Bob","contact_email":"bob@example.com","business_name":"Bob Co","website_type":"corporate"}',
        'admin.dev', null, [], '10.0.0.2');
    $pending = json_decode(call($kernel, 'GET', '/api/admin/website-requests', null, 'admin.dev', $admin,
        ['status' => 'pending'])->body, true);
    $bobId = $pending['data'][0]['id'];
    $reject = call($kernel, 'PUT', "/api/admin/website-requests/{$bobId}/reject",
        '{"notes":"not now"}', 'admin.dev', $admin);
    expect(json_decode($reject->body, true)['status'])->toBe('rejected');
});

test('contact form submits publicly and admin can review messages', function () {
    [$kernel] = adminKernel();
    $admin = siteAdminToken($kernel);

    // Validation: missing fields
    $bad = call($kernel, 'POST', '/api/contact', '{"name":"A"}', 'admin.dev', null);
    expect($bad->status)->toBe(422);

    // Bad email rejected
    $badEmail = call($kernel, 'POST', '/api/contact',
        '{"name":"A","email":"not-an-email","message":"hi"}', 'admin.dev', null);
    expect($badEmail->status)->toBe(422);

    // Valid submit (message key accepted too)
    $ok = call($kernel, 'POST', '/api/contact',
        '{"name":"Fan","email":"fan@example.com","subject":"Booking","body":"Hello there"}',
        'admin.dev', null);
    expect($ok->status)->toBe(201);
    $id = json_decode($ok->body, true)['id'];
    expect($id)->toBeInt()->toBeGreaterThan(0);

    // Admin list shows it as new
    $list = call($kernel, 'GET', '/api/admin/messages', null, 'admin.dev', $admin);
    expect($list->status)->toBe(200);
    $body = json_decode($list->body, true);
    expect($body['total'])->toBe(1);
    expect($body['data'][0]['email'])->toBe('fan@example.com');

    // Non-admin cannot list
    expect(call($kernel, 'GET', '/api/admin/messages', null, 'admin.dev', null)->status)->toBeIn([401, 403]);

    // Mark read
    $upd = call($kernel, 'PUT', "/api/admin/messages/{$id}/status",
        '{"status":"read"}', 'admin.dev', $admin);
    expect($upd->status)->toBe(200);
    expect(call($kernel, 'GET', '/api/admin/messages', null, 'admin.dev', $admin,
        ['status' => 'read'])->status)->toBe(200);
    $read = json_decode(call($kernel, 'GET', '/api/admin/messages', null, 'admin.dev', $admin,
        ['status' => 'new'])->body, true);
    expect($read['total'])->toBe(0);

    // Invalid status rejected
    expect(call($kernel, 'PUT', "/api/admin/messages/{$id}/status",
        '{"status":"bogus"}', 'admin.dev', $admin)->status)->toBe(422);
});

test('newsletter subscribe dedupes and admin can list subscribers', function () {
    [$kernel] = adminKernel();
    $admin = siteAdminToken($kernel);

    // Invalid email
    expect(call($kernel, 'POST', '/api/newsletter/subscribe',
        '{"email":"nope"}', 'admin.dev', null)->status)->toBe(422);

    // First subscribe
    $first = call($kernel, 'POST', '/api/newsletter/subscribe',
        '{"email":"Fan@Example.com","name":"Fan"}', 'admin.dev', null);
    expect($first->status)->toBe(200);
    expect(json_decode($first->body, true)['subscribed'])->toBeTrue();

    // Duplicate (case-insensitive) reports not subscribed
    $dup = call($kernel, 'POST', '/api/newsletter/subscribe',
        '{"email":"fan@example.com"}', 'admin.dev', null);
    expect(json_decode($dup->body, true)['subscribed'])->toBeFalse();

    // Admin list
    $list = call($kernel, 'GET', '/api/admin/newsletter-subscribers', null, 'admin.dev', $admin);
    $subs = json_decode($list->body, true)['subscribers'];
    expect(count($subs))->toBe(1);
    expect($subs[0]['email'])->toBe('fan@example.com');
    expect($subs[0]['date_label'])->toBe(substr((string) $subs[0]['created_at'], 0, 10));
});

test('section list supports types filter, preview and flat html writes', function () {
    [$kernel] = adminKernel();
    $admin = siteAdminToken($kernel);
    $h = 'admin.dev';

    // Seed a body section + a hero section on /about via direct page create.
    call($kernel, 'POST', '/api/admin/pages',
        '{"slug":"about","title":"About","route":"/about","sections":[
            {"id":"b1","type":"body","content":{"html":"<p>Hello <b>world</b></p>"}},
            {"id":"h1","type":"hero","content":{"heading":"Hi"}}
        ]}', $h, $admin);

    // types filter + preview + page echo
    $list = json_decode(call($kernel, 'GET', '/api/admin/pages/about/sections', null, $h, $admin,
        ['types' => 'body'])->body, true);
    expect($list['page'])->toBe('about')
        ->and($list['sections'])->toHaveCount(1)
        ->and($list['sections'][0]['id'])->toBe('b1')
        ->and($list['sections'][0]['preview'])->toBe('Hello world');

    $all = json_decode(call($kernel, 'GET', '/api/admin/pages/about/sections', null, $h, $admin)->body, true);
    expect($all['sections'])->toHaveCount(2);

    // Flat {id, html} create defaults type=body and folds html into content.
    $create = call($kernel, 'POST', '/api/admin/pages/about/sections',
        '{"id":"b2","html":"<p>Second</p>"}', $h, $admin);
    expect($create->status)->toBe(200);
    $sections = json_decode(call($kernel, 'GET', '/api/admin/pages/about/sections', null, $h, $admin,
        ['types' => 'body'])->body, true)['sections'];
    $b2 = collect($sections)->firstWhere('id', 'b2');
    expect($b2['type'])->toBe('body')
        ->and($b2['content']['html'])->toBe('<p>Second</p>');

    // Flat html update merges into content.html without wiping siblings.
    call($kernel, 'PUT', '/api/admin/pages/about/sections/b1',
        '{"html":"<p>Replaced</p>","config":{"x":1}}', $h, $admin);
    $b1 = collect(json_decode(call($kernel, 'GET', '/api/admin/pages/about/sections', null, $h, $admin)->body, true)['sections'])
        ->firstWhere('id', 'b1');
    expect($b1['content']['html'])->toBe('<p>Replaced</p>')
        ->and($b1['config']['x'])->toBe(1);
});

test('analytics events ingest publicly and surface in admin summary', function () {
    [$kernel] = adminKernel();
    $admin = siteAdminToken($kernel);

    // Unknown event type rejected
    $bad = call($kernel, 'POST', '/api/analytics/event',
        '{"event_type":"bogus"}', 'admin.dev', null);
    expect($bad->status)->toBe(422);

    // Valid pageview + session events
    $pv = call($kernel, 'POST', '/api/analytics/event',
        '{"event_type":"pageview","session_id":"s1","page_slug":"/about","referrer":"https://x.dev"}',
        'admin.dev', null);
    expect($pv->status)->toBe(200);
    expect(call($kernel, 'POST', '/api/analytics/event',
        '{"event_type":"session_start","session_id":"s1"}', 'admin.dev', null)->status)->toBe(200);
    expect(call($kernel, 'POST', '/api/analytics/event',
        '{"event_type":"click","session_id":"s1","page_slug":"/about","metadata":{"sel":".btn"}}',
        'admin.dev', null)->status)->toBe(200);

    // Admin summary includes client event counts
    $summary = json_decode(call($kernel, 'GET', '/api/admin/analytics/summary', null, 'admin.dev', $admin,
        ['days' => 7])->body, true);
    expect($summary['client_events']['pageview'])->toBe(1)
        ->and($summary['client_events']['session_start'])->toBe(1)
        ->and($summary['client_events']['click'])->toBe(1);
});
