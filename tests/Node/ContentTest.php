<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use TendrilMesh\Node\Assets\AssetServer;
use TendrilMesh\Node\Auth\ApiAuth;
use TendrilMesh\Node\Auth\AuthService;
use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Content\ContentMerger;
use TendrilMesh\Node\Content\ContentStore;
use TendrilMesh\Node\Gossip\GossipClient;
use TendrilMesh\Node\Http\Kernel;
use TendrilMesh\Node\Site\SiteConfigStore;

function contentTestStore(): ContentStore
{
    return new ContentStore(sys_get_temp_dir().'/tendrilmesh-node-content-test-'.getmypid().'.sqlite');
}

function contentTestKernel(
    ContentStore $store,
    ?ContentMerger $merger = null,
    ?ApiAuth $auth = null,
    ?AuthService $authService = null,
): Kernel {
    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'test-node',
        signingKey: 'shared-signing-key',
        address: 'http://node.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: sys_get_temp_dir().'/tendrilmesh-node-site-test-'.getmypid(),
        defaultSite: null,
    );
    $logger = new Logger('test', [new NullHandler]);

    return new Kernel(
        $config,
        new AssetServer($config),
        new GossipClient($config, new Client, $logger),
        $logger,
        new SiteConfigStore($config),
        $merger ?? new ContentMerger($store),
        $store,
        $auth,
        $authService,
    );
}

test('content store upserts and returns published items in order', function () {
    @unlink(sys_get_temp_dir().'/tendrilmesh-node-content-test-'.getmypid().'.sqlite');
    $store = contentTestStore();

    $store->upsert('blog', ['title' => 'Second', 'position' => 2]);
    $store->upsert('blog', ['title' => 'First', 'position' => 1]);
    $store->upsert('blog', ['title' => 'Draft', 'status' => 'draft']);
    $store->upsert('events', ['name' => 'Show']);

    $titles = array_map(
        fn ($i) => $i->title ?? $i->name,
        $store->published('blog')
    );

    expect($titles)->toBe(['First', 'Second'])
        ->and($store->published('events'))->toHaveCount(1);
});

test('content store importFile loads collection payloads', function () {
    @unlink(sys_get_temp_dir().'/tendrilmesh-node-content-test-'.getmypid().'.sqlite');
    $store = contentTestStore();

    $path = sys_get_temp_dir().'/tendrilmesh-content-import-'.getmypid().'.json';
    file_put_contents($path, json_encode([
        'collection' => 'songs',
        'items' => [
            ['title' => 'Track A', 'duration' => '3:00'],
            ['title' => 'Track B', 'duration' => '4:00'],
        ],
    ]));

    expect($store->importFile($path))->toBe(2)
        ->and($store->published('songs'))->toHaveCount(2);
});

test('public stats summarize visitors and hourly mesh telemetry', function () {
    @unlink(sys_get_temp_dir().'/tendrilmesh-node-content-test-'.getmypid().'.sqlite');
    $store = contentTestStore();
    $store->logRequest('GET', '/', 200, 12, '192.0.2.10');
    $store->logRequest('GET', '/about', 200, 10, '192.0.2.10');
    $store->logRequest('GET', '/', 200, 8, '192.0.2.11');
    $store->upsertPeer('peer-one', 'http://peer.test:3000', 0);
    $store->recordMeshTelemetryEvent('received');
    $store->recordMeshTelemetryEvent('passthrough');

    $stats = $store->statsSummary();
    $disabledStats = $store->statsSummary(false);

    expect($stats['total_hits'])->toBe(3)
        ->and($stats['unique_visitors'])->toBe(2)
        ->and($stats['attached_nodes'])->toBe(1)
        ->and($stats['relay_status'])->toBe('READY')
        ->and($stats['messages_received_last_hour'])->toBe(1)
        ->and($stats['passthrough_last_hour'])->toBe(1)
        ->and($disabledStats['relay_status'])->toBe('OFF');
});

test('content merger injects items into the renderer content key', function () {
    @unlink(sys_get_temp_dir().'/tendrilmesh-node-content-test-'.getmypid().'.sqlite');
    $store = contentTestStore();
    $store->upsert('blog', ['title' => 'Post One']);

    $config = json_decode(json_encode([
        'site' => ['title' => 'T'],
        'pages' => [[
            'slug' => 'blog', 'route' => '/blog',
            'sections' => [[
                'id' => 'list', 'type' => 'blogList',
                'config' => ['contentSource' => 'blog'],
                'content' => ['title' => 'Blog'],
            ]],
        ]],
    ]));

    $merger = new ContentMerger($store);
    $merger->merge($config);

    $posts = $config->pages[0]->sections[0]->content->posts;
    expect($posts)->toHaveCount(1)
        ->and($posts[0]->title)->toBe('Post One');
});

test('content merger respects contentKey override and skips empty sources', function () {
    @unlink(sys_get_temp_dir().'/tendrilmesh-node-content-test-'.getmypid().'.sqlite');
    $store = contentTestStore();
    $store->upsert('gallery', ['imageUrl' => '/x.png']);

    $config = json_decode(json_encode([
        'pages' => [[
            'sections' => [
                [
                    'id' => 'g', 'type' => 'masonryGallery',
                    'config' => ['contentSource' => 'gallery', 'contentKey' => 'photos'],
                    'content' => ['title' => 'G'],
                ],
                [
                    'id' => 'e', 'type' => 'eventTimeline',
                    'config' => ['contentSource' => 'events'],
                    'content' => ['title' => 'E'],
                ],
            ],
        ]],
    ]));

    (new ContentMerger($store))->merge($config);

    expect($config->pages[0]->sections[0]->content->photos)->toHaveCount(1)
        ->and(isset($config->pages[0]->sections[1]->content->events))->toBeFalse();
});

test('kernel serves content collection api', function () {
    @unlink(sys_get_temp_dir().'/tendrilmesh-node-content-test-'.getmypid().'.sqlite');
    $store = contentTestStore();
    $store->upsert('merch', ['name' => 'Ravine Tee', 'price' => '$32']);

    $kernel = contentTestKernel($store);
    $body = json_decode($kernel->handle('GET', '/api/content/merch', '', 'test.dev')->body, true);

    expect($body['items'])->toHaveCount(1)
        ->and($body['items'][0]['name'])->toBe('Ravine Tee');
});

test('kernel page-config merges content into sections', function () {
    @unlink(sys_get_temp_dir().'/tendrilmesh-node-content-test-'.getmypid().'.sqlite');
    seedSiteDefinition();
    $store = contentTestStore();
    $store->upsert('blog', ['title' => 'Merged Post']);

    // Point the blog page's body section at the blog collection
    $dir = sys_get_temp_dir().'/tendrilmesh-node-site-test-'.getmypid().'/site-definitions';
    $def = json_decode(file_get_contents("{$dir}/test.dev.json"), true);
    $def['pages'][1]['sections'][] = [
        'id' => 'list', 'type' => 'blogList',
        'config' => ['contentSource' => 'blog'],
        'content' => ['title' => 'Posts'],
    ];
    file_put_contents("{$dir}/test.dev.json", json_encode($def));

    $kernel = contentTestKernel($store);
    $body = json_decode(
        $kernel->handle('GET', '/api/page-config', '', 'test.dev', ['route' => '/blog'])->body,
        true
    );

    $sections = $body['currentPage']['sections'];
    $list = end($sections);
    expect($list['content']['posts'][0]['title'])->toBe('Merged Post');
});

test('api tokens validate and reject', function () {
    @unlink(sys_get_temp_dir().'/tendrilmesh-node-content-test-'.getmypid().'.sqlite');
    $store = contentTestStore();

    $token = $store->createToken('editor');

    expect($store->validateToken($token)['name'])->toBe('editor')
        ->and($store->validateToken('tr_bogus'))->toBeNull();
});

test('content writes require a bearer token', function () {
    @unlink(sys_get_temp_dir().'/tendrilmesh-node-content-test-'.getmypid().'.sqlite');
    $store = contentTestStore();
    $kernel = contentTestKernel($store, null, new ApiAuth($store));

    $response = $kernel->handle(
        'POST', '/api/content/blog', '{"title":"Nope"}', 'test.dev'
    );

    expect($response->status)->toBe(401);
});

test('content write api creates, reads, updates and deletes items', function () {
    @unlink(sys_get_temp_dir().'/tendrilmesh-node-content-test-'.getmypid().'.sqlite');
    $store = contentTestStore();
    $token = $store->createToken('editor');
    $auth = new ApiAuth($store);
    $kernel = contentTestKernel($store, null, $auth);
    $bearer = 'Bearer '.$token;

    // POST single item
    $create = $kernel->handle(
        'POST', '/api/content/blog', '{"title":"Hello World","excerpt":"Hi"}',
        'test.dev', [], null, $bearer
    );
    expect($create->status)->toBe(201);

    // GET single item (public)
    $item = json_decode(
        $kernel->handle('GET', '/api/content/blog/hello-world', '', 'test.dev')->body,
        true
    );
    expect($item['title'])->toBe('Hello World');

    // PUT update
    $update = $kernel->handle(
        'PUT', '/api/content/blog/hello-world', '{"title":"Hello Again","excerpt":"Yo"}',
        'test.dev', [], null, $bearer
    );
    expect($update->status)->toBe(200)
        ->and(json_decode($update->body, true)['title'])->toBe('Hello Again');

    // DELETE
    $delete = $kernel->handle(
        'DELETE', '/api/content/blog/hello-world', '', 'test.dev', [], null, $bearer
    );
    expect($delete->status)->toBe(200)
        ->and($kernel->handle('GET', '/api/content/blog/hello-world', '', 'test.dev')->status)->toBe(404);
});

test('content write api accepts batch posts', function () {
    @unlink(sys_get_temp_dir().'/tendrilmesh-node-content-test-'.getmypid().'.sqlite');
    $store = contentTestStore();
    $token = $store->createToken('editor');
    $kernel = contentTestKernel($store, null, new ApiAuth($store));

    $response = $kernel->handle(
        'POST', '/api/content/events',
        '{"items":[{"name":"Show A"},{"name":"Show B"}]}',
        'test.dev', [], null, 'Bearer '.$token
    );

    expect($response->status)->toBe(201)
        ->and($store->published('events'))->toHaveCount(2);
});

test('admin env token authenticates writes', function () {
    @unlink(sys_get_temp_dir().'/tendrilmesh-node-content-test-'.getmypid().'.sqlite');
    $store = contentTestStore();
    $kernel = contentTestKernel($store, null, new ApiAuth($store, 's3cret'));

    $response = $kernel->handle(
        'POST', '/api/content/blog', '{"title":"Via Admin"}',
        'test.dev', [], null, 'Bearer s3cret'
    );

    expect($response->status)->toBe(201);
});

test('auth register login me refresh logout flow', function () {
    @unlink(sys_get_temp_dir().'/tendrilmesh-node-content-test-'.getmypid().'.sqlite');
    $store = contentTestStore();
    $kernel = contentTestKernel($store, null, new ApiAuth($store), new AuthService($store));

    // Register — first user becomes admin
    $reg = $kernel->handle('POST', '/api/auth/register',
        '{"name":"Ada","email":"ada@test.dev","password":"password123","password_confirmation":"password123"}',
        'test.dev');
    $regBody = json_decode($reg->body, true);
    expect($reg->status)->toBe(201)
        ->and($regBody['user']['role'])->toBe('admin')
        ->and($regBody['token'])->toStartWith('tr_')
        ->and($regBody['refresh_token'])->toStartWith('tr_');

    $access = 'Bearer '.$regBody['token'];
    $refresh = 'Bearer '.$regBody['refresh_token'];

    // /auth/me with access token
    $me = json_decode($kernel->handle('GET', '/api/auth/me', '', 'test.dev', [], null, $access)->body, true);
    expect($me['email'])->toBe('ada@test.dev')->and($me['role'])->toBe('admin');

    // Login again — multiple sessions are allowed (matches Control);
    // the register-issued pair stays valid alongside the new one.
    $login = json_decode($kernel->handle('POST', '/api/auth/login',
        '{"email":"ada@test.dev","password":"password123"}', 'test.dev')->body, true);
    expect($login['user']['name'])->toBe('Ada');

    // The register-issued refresh token still works — a separate session.
    $staleRefresh = $kernel->handle('POST', '/api/auth/refresh', '', 'test.dev', [], null, $refresh);
    expect($staleRefresh->status)->toBe(200);

    // Refresh rotates the login-issued pair
    $loginRefresh = 'Bearer '.$login['refresh_token'];
    $ref = json_decode($kernel->handle('POST', '/api/auth/refresh', '', 'test.dev', [], null, $loginRefresh)->body, true);
    expect($ref['token'])->not->toBe($login['token']);

    // Old refresh token is now dead
    $reused = $kernel->handle('POST', '/api/auth/refresh', '', 'test.dev', [], null, $loginRefresh);
    expect($reused->status)->toBe(401);

    // Logout revokes the access token
    $newAccess = 'Bearer '.$ref['token'];
    $kernel->handle('POST', '/api/auth/logout', '', 'test.dev', [], null, $newAccess);
    expect($kernel->handle('GET', '/api/auth/me', '', 'test.dev', [], null, $newAccess)->status)->toBe(401);
});

test('auth rejects bad credentials and duplicate emails', function () {
    @unlink(sys_get_temp_dir().'/tendrilmesh-node-content-test-'.getmypid().'.sqlite');
    $store = contentTestStore();
    $kernel = contentTestKernel($store, null, new ApiAuth($store), new AuthService($store));

    $kernel->handle('POST', '/api/auth/register',
        '{"name":"Bo","email":"bo@test.dev","password":"password123"}', 'test.dev');

    $dup = $kernel->handle('POST', '/api/auth/register',
        '{"name":"Bo2","email":"bo@test.dev","password":"password123"}', 'test.dev');
    expect($dup->status)->toBe(422);

    $bad = $kernel->handle('POST', '/api/auth/login',
        '{"email":"bo@test.dev","password":"wrong"}', 'test.dev');
    expect($bad->status)->toBe(401);

    $short = $kernel->handle('POST', '/api/auth/register',
        '{"name":"Cy","email":"cy@test.dev","password":"short"}', 'test.dev');
    expect($short->status)->toBe(400);
});

test('user access token can write content', function () {
    @unlink(sys_get_temp_dir().'/tendrilmesh-node-content-test-'.getmypid().'.sqlite');
    $store = contentTestStore();
    $kernel = contentTestKernel($store, null, new ApiAuth($store), new AuthService($store));

    $reg = json_decode($kernel->handle('POST', '/api/auth/register',
        '{"name":"Ed","email":"ed@test.dev","password":"password123"}', 'test.dev')->body, true);

    $create = $kernel->handle('POST', '/api/content/blog', '{"title":"User Post"}',
        'test.dev', [], null, 'Bearer '.$reg['token']);

    expect($create->status)->toBe(201)
        ->and($store->published('blog'))->toHaveCount(1);
});
