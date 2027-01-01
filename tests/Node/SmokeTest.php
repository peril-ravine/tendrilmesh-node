<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use TendrilMesh\Node\Api\DiagnosticsApi;
use TendrilMesh\Node\Assets\AssetServer;
use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Content\ContentMerger;
use TendrilMesh\Node\Content\ContentStore;
use TendrilMesh\Node\Gossip\GossipClient;
use TendrilMesh\Node\Http\Kernel;
use TendrilMesh\Node\Site\SiteConfigStore;

/**
 * Smoke suite — exercises the whole public surface of a node in-process:
 * HTML shells, config APIs, content collections, stats, static assets,
 * auth gating, and the diagnostics endpoint. Complements the per-feature
 * API tests by verifying the routes actually wire together.
 */
function smokeConfig(): array
{
    static $booted = false;
    $dir = sys_get_temp_dir().'/tendrilmesh-node-smoke-'.getmypid();
    $siteDir = "{$dir}/site-definitions";
    is_dir($siteDir) or mkdir($siteDir, 0755, true);

    file_put_contents("{$siteDir}/smoke.dev.json", json_encode([
        'site' => ['title' => 'Smoke Site', 'domain' => 'smoke.dev', 'description' => 'smoke'],
        'pages' => [
            ['id' => 'home', 'slug' => 'home', 'type' => 'page', 'route' => '/', 'title' => 'Home',
                'sections' => [['id' => 'h', 'type' => 'header', 'config' => [], 'content' => ['navigation' => []]]]],
            ['id' => 'blog', 'slug' => 'blog', 'type' => 'page', 'route' => '/blog', 'title' => 'Blog', 'sections' => []],
        ],
    ]));

    $publicDir = "{$dir}/public";
    is_dir("{$publicDir}/brand") or mkdir("{$publicDir}/brand", 0755, true);
    file_put_contents("{$publicDir}/brand/logo.png", 'png');
    file_put_contents("{$publicDir}/favicon.ico", 'ico');

    $wasmDir = "{$dir}/wasm/frontend";
    is_dir($wasmDir) or mkdir($wasmDir, 0755, true);
    file_put_contents("{$wasmDir}/main.wasm", 'wasm');
    file_put_contents("{$wasmDir}/main.mjs", 'js');

    if (! $booted) {
        $booted = true;
        $db = new ContentStore("{$dir}/content.sqlite");
        $db->upsert('blog', ['title' => 'Smoke Post', 'slug' => 'smoke-post', 'excerpt' => 'hi']);
        $db->upsert('statuses', ['body' => 'smoke status', 'slug' => 'status-1']);
    }

    return [
        'config' => new NodeConfig(
            controlUrl: 'http://control.test',
            publicKey: 'test-pubkey',
            displayName: 'smoke-node',
            signingKey: 'shared-signing-key',
            address: 'http://node.test:3000',
            port: 3000,
            region: 'us-east',
            storagePath: $dir,
            defaultSite: 'smoke.dev',
            publicPath: $publicDir,
        ),
        'store' => new ContentStore("{$dir}/content.sqlite"),
        'sites' => new SiteConfigStore(new NodeConfig(
            controlUrl: 'http://control.test',
            publicKey: 'test-pubkey',
            displayName: 'smoke-node',
            signingKey: 'shared-signing-key',
            address: 'http://node.test:3000',
            port: 3000,
            region: 'us-east',
            storagePath: $dir,
            defaultSite: 'smoke.dev',
            publicPath: $publicDir,
        )),
    ];
}

function smokeKernel(?string $defaultSite = 'smoke.dev'): Kernel
{
    $c = smokeConfig();
    $config = $c['config'];
    if ($defaultSite !== 'smoke.dev') {
        $config = new NodeConfig(
            controlUrl: $config->controlUrl,
            publicKey: $config->publicKey,
            displayName: $config->displayName,
            signingKey: $config->signingKey,
            address: $config->address,
            port: $config->port,
            region: $config->region,
            storagePath: $config->storagePath,
            defaultSite: $defaultSite,
            publicPath: $config->publicPath,
        );
    }
    $store = $c['store'];
    $logger = new Logger('smoke', [new NullHandler]);
    $assets = new AssetServer($config);
    $sites = new SiteConfigStore($config);

    return new Kernel(
        $config,
        $assets,
        new GossipClient($config, new Client, $logger),
        $logger,
        $sites,
        new ContentMerger($store),
        $store,
        null, // auth
        null, // authService
        null, // dashboard
        null, // observability
        null, // siteAdmin
        null, // reputation
        null, // digitalCommons
        null, // community
        null, // series
        null, // events
        null, // music
        null, // messaging
        null, // commerce
        null, // timeline
        null, // realtime
        new DiagnosticsApi($store, $config, $assets, $sites),
    );
}

test('smoke: frontend shell boots the WASM app', function () {
    $r = smokeKernel()->handle('GET', '/', '', 'smoke.dev');
    expect($r->status)->toBe(200)
        ->and($r->contentType)->toContain('text/html')
        ->and($r->body)->toContain('/wasm/frontend/main.mjs');
});

test('smoke: site-config and page-config resolve', function () {
    $kernel = smokeKernel();

    $site = $kernel->handle('GET', '/api/site-config', '', 'smoke.dev');
    expect($site->status)->toBe(200)
        ->and($site->body)->toContain('Smoke Site');

    $page = $kernel->handle('GET', '/api/page-config', '', 'smoke.dev', ['route' => '/blog']);
    $body = json_decode($page->body, true);
    expect($body['currentPage']['slug'])->toBe('blog');
});

test('smoke: content collections serve items', function () {
    $kernel = smokeKernel();
    foreach (['blog', 'statuses'] as $collection) {
        $r = $kernel->handle('GET', "/api/content/{$collection}", '', 'smoke.dev');
        $body = json_decode($r->body, true);
        expect($r->status)->toBe(200)->and($body['items'])->not->toBeEmpty();
    }
});

test('smoke: rendering-config returns merged sections for a route', function () {
    $kernel = smokeKernel();
    $r = $kernel->handle('GET', '/api/rendering-config', '', 'smoke.dev', ['route' => '/']);
    $body = json_decode($r->body, true);
    expect($r->status)->toBe(200)
        ->and($body['sections'])->not->toBeEmpty()
        ->and($body['page']['route'])->toBe('/');

    expect($kernel->handle('GET', '/api/rendering-config', '', 'smoke.dev', ['route' => '/nope'])->status)->toBe(404);
});

test('smoke: stats endpoint returns totals', function () {
    $r = smokeKernel()->handle('GET', '/api/stats', '', 'smoke.dev');
    $body = json_decode($r->body, true);
    expect($r->status)->toBe(200)->and($body)->toHaveKey('total_hits');
});

test('smoke: public assets and wasm bundles serve as files', function () {
    $kernel = smokeKernel();

    $logo = $kernel->handle('GET', '/brand/logo.png', '', 'smoke.dev');
    expect($logo->status)->toBe(200)->and($logo->contentType)->toBe('image/png');

    $wasm = $kernel->handle('GET', '/wasm/frontend/main.wasm', '', 'smoke.dev');
    expect($wasm->status)->toBe(200)->and($wasm->contentType)->toBe('application/wasm');
});

test('smoke: unknown api routes 404 and hosts without sites 404', function () {
    $kernel = smokeKernel(defaultSite: null);
    $api = $kernel->handle('GET', '/api/nope', '', 'smoke.dev');
    $host = $kernel->handle('GET', '/', '', 'unknown.dev');
    expect($api->status)->toBe(404);
    expect($host->status)->toBe(404);
});

test('smoke: diagnostics endpoint requires admin auth', function () {
    $kernel = smokeKernel();
    expect($kernel->handle('GET', '/api/admin/diagnostics', '', 'smoke.dev')->status)->toBe(401);
});
