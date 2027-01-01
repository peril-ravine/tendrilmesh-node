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

/**
 * Stealth sites (`privacy.stealth`): anonymous callers get a sanitized
 * config surface, whitelisted content reads, default-deny on the rest
 * of the API, a neutral shell head, and noindex everywhere.
 */
function stealthStore(): ContentStore
{
    return new ContentStore(sys_get_temp_dir().'/tendrilmesh-node-stealth-test-'.getmypid().'.sqlite');
}

function seedStealthDefinition(): void
{
    $dir = sys_get_temp_dir().'/tendrilmesh-node-stealth-site-'.getmypid().'/site-definitions';
    is_dir($dir) or mkdir($dir, 0755, true);

    file_put_contents("{$dir}/stealth.test.json", json_encode([
        'site' => [
            'title' => 'Secret Paper',
            'description' => 'A secret publication',
            'domain' => 'stealth.test',
            'seo' => ['ogTitle' => 'Secret Paper', 'favicon' => '/assets/brand/favicon-32.png'],
            'dashboard' => ['apps' => ['secret_app' => ['content' => ['title' => 'Secret App']]]],
        ],
        'pages' => [
            ['id' => 'home', 'slug' => 'home', 'route' => '/', 'title' => 'Secret Paper', 'sections' => []],
            ['id' => 'inner', 'slug' => 'inner', 'route' => '/inner', 'title' => 'Inner Page', 'sections' => []],
        ],
        'office' => ['modules' => ['desk']],
        'auth' => ['allow_registration' => false],
        'privacy' => [
            'stealth' => true,
            'public_pages' => ['/'],
            'public_collections' => ['releases' => ['date', 'title']],
        ],
    ]));
}

function stealthKernel(?ContentStore $store = null, ?ApiAuth $auth = null): Kernel
{
    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'stealth-node',
        signingKey: 'shared-signing-key',
        address: 'http://stealth.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: sys_get_temp_dir().'/tendrilmesh-node-stealth-site-'.getmypid(),
        defaultSite: null,
    );
    $logger = new Logger('test', [new NullHandler]);

    return new Kernel(
        $config,
        new AssetServer($config),
        new GossipClient($config, new Client, $logger),
        $logger,
        new SiteConfigStore($config),
        $store !== null ? new ContentMerger($store) : null,
        $store,
        $auth,
        $auth !== null ? new AuthService($store ?? stealthStore()) : null,
    );
}

beforeEach(function () {
    @unlink(sys_get_temp_dir().'/tendrilmesh-node-stealth-test-'.getmypid().'.sqlite');
    seedStealthDefinition();
});

test('anonymous site-config is sanitized to public surface', function () {
    $kernel = stealthKernel();
    $body = json_decode($kernel->handle('GET', '/api/site-config', '', 'stealth.test')->body, true);

    expect(array_keys($body))->toBe(['site', 'pages', 'auth'])
        ->and($body['site']['title'])->toBe('')
        ->and($body['site']['description'])->toBe('')
        ->and($body['site'])->not->toHaveKey('seo')
        ->and($body['site'])->not->toHaveKey('dashboard')
        ->and($body['pages'])->toHaveCount(1)
        ->and($body['pages'][0]['route'])->toBe('/')
        ->and($body['pages'][0]['title'])->toBe('')
        ->and(json_encode($body))->not->toContain('Secret Paper')
        ->and(json_encode($body))->not->toContain('secret_app');
});

test('authenticated site-config returns the full definition', function () {
    $store = stealthStore();
    $token = $store->createToken('editor');
    $kernel = stealthKernel($store, new ApiAuth($store));

    $body = json_decode($kernel->handle(
        'GET', '/api/site-config', '', 'stealth.test', [], null,
        'Bearer '.$token
    )->body, true);

    expect($body['site']['title'])->toBe('Secret Paper')
        ->and($body['pages'])->toHaveCount(2)
        ->and($body['office']['modules'])->toBe(['desk']);
});

test('page-config serves only public routes anonymously', function () {
    $kernel = stealthKernel();

    $ok = json_decode($kernel->handle(
        'GET', '/api/page-config', '', 'stealth.test', ['route' => '/']
    )->body, true);
    expect($ok['currentPage']['route'])->toBe('/')
        ->and($ok['currentPage']['title'])->toBe('')
        ->and($ok['pages'])->toHaveCount(1);

    expect($kernel->handle(
        'GET', '/api/page-config', '', 'stealth.test', ['route' => '/inner']
    )->status)->toBe(404);
});

test('anonymous API is default-deny except allowlist', function () {
    $kernel = stealthKernel();

    expect($kernel->handle('GET', '/api/users', '', 'stealth.test')->status)->toBe(401)
        ->and($kernel->handle('GET', '/api/village/info', '', 'stealth.test')->status)->toBe(401)
        ->and($kernel->handle('GET', '/api/social/feed', '', 'stealth.test')->status)->toBe(401)
        // The peer-facing bulletin feed must stay reachable for
        // federation — it 404s here only because this kernel has no
        // SocialApi wired, but it must never hit the stealth 401.
        ->and($kernel->handle('GET', '/api/social/bulletin/federated', '', 'stealth.test')->status)->toBe(404)
        ->and($kernel->handle('GET', '/api/realtime', '', 'stealth.test')->status)->toBe(401)
        ->and($kernel->handle('GET', '/api/templates', '', 'stealth.test')->status)->toBe(401)
        // Config endpoints stay reachable (sanitized payloads).
        ->and($kernel->handle('GET', '/api/site-config', '', 'stealth.test')->status)->toBe(200)
        ->and($kernel->handle('GET', '/api/page-config', '', 'stealth.test', ['route' => '/'])->status)->toBe(200);
});

test('anonymous content reads require public_collections and strip fields', function () {
    $store = stealthStore();
    $store->upsert('releases', ['title' => 'Issue 9', 'date' => '2027-02-01', 'slug' => 'issue-9-secret', 'notes' => 'internal']);
    $store->upsert('blog', ['title' => 'Secret Post', 'body' => 'members only']);
    $kernel = stealthKernel($store);

    // Whitelisted collection: only declared fields survive.
    $ok = json_decode($kernel->handle('GET', '/api/content/releases', '', 'stealth.test')->body, true);
    expect($ok['items'])->toHaveCount(1)
        ->and($ok['items'][0])->toBe(['date' => '2027-02-01', 'title' => 'Issue 9'])
        ->and(json_encode($ok))->not->toContain('issue-9-secret')
        ->and(json_encode($ok))->not->toContain('internal');

    // Non-whitelisted collection: denied like any other API.
    expect($kernel->handle('GET', '/api/content/blog', '', 'stealth.test')->status)->toBe(401);

    // Single-item read on a whitelisted collection is stripped too.
    $item = json_decode($kernel->handle('GET', '/api/content/releases/issue-9-secret', '', 'stealth.test')->body, true);
    expect($item)->toBe(['date' => '2027-02-01', 'title' => 'Issue 9']);
});

test('authenticated content reads are unaffected', function () {
    $store = stealthStore();
    $store->upsert('blog', ['title' => 'Secret Post', 'body' => 'members only']);
    $token = $store->createToken('editor');
    $kernel = stealthKernel($store, new ApiAuth($store));

    $body = json_decode($kernel->handle(
        'GET', '/api/content/blog', '', 'stealth.test', [], null,
        'Bearer '.$token
    )->body, true);

    expect($body['items'][0]['title'])->toBe('Secret Post');
});

test('health endpoint drops the node name on stealth sites', function () {
    $kernel = stealthKernel();
    $body = json_decode($kernel->handle('GET', '/health', '', 'stealth.test')->body, true);

    expect($body)->toBe(['status' => 'healthy']);
});

test('shell head is neutral and robots.txt disallows all', function () {
    $kernel = stealthKernel();

    $html = $kernel->handle('GET', '/', '', 'stealth.test')->body;
    expect($html)->toContain('<title></title>')
        ->and($html)->toContain('noindex, nofollow')
        ->and($html)->not->toContain('Secret Paper')
        ->and($html)->not->toContain('og:title')
        ->and($html)->not->toContain('favicon')
        ->and($html)->not->toContain('canonical');

    $robots = $kernel->handle('GET', '/robots.txt', '', 'stealth.test');
    expect($robots->body)->toContain('Disallow: /');
});

test('non-stealth sites are unaffected by the gate', function () {
    $dir = sys_get_temp_dir().'/tendrilmesh-node-stealth-site-'.getmypid().'/site-definitions';
    file_put_contents("{$dir}/public.test.json", json_encode([
        'site' => ['title' => 'Public Site', 'domain' => 'public.test'],
        'pages' => [['id' => 'home', 'route' => '/', 'title' => 'Home', 'sections' => []]],
    ]));
    $kernel = stealthKernel();

    // No privacy block → no gate: API paths fall through to normal
    // routing (404 for unknown routes, not the stealth 401).
    $res = $kernel->handle('GET', '/api/users', '', 'public.test');
    expect($res->status)->not->toBe(401);

    $html = $kernel->handle('GET', '/', '', 'public.test')->body;
    expect($html)->toContain('Public Site');
});
