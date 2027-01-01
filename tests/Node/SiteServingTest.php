<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use TendrilMesh\Node\Assets\AssetServer;
use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Gossip\GossipClient;
use TendrilMesh\Node\Http\Kernel;
use TendrilMesh\Node\Site\SiteConfigStore;

function nodeTestConfig(?string $defaultSite = null, ?string $publicPath = null): NodeConfig
{
    $storage = sys_get_temp_dir().'/tendrilmesh-node-site-test-'.getmypid();

    return new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'test-node',
        signingKey: 'shared-signing-key',
        address: 'http://node.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: $storage,
        defaultSite: $defaultSite,
        publicPath: $publicPath,
    );
}

function seedSiteDefinition(): void
{
    $dir = sys_get_temp_dir().'/tendrilmesh-node-site-test-'.getmypid().'/site-definitions';
    is_dir($dir) or mkdir($dir, 0755, true);

    file_put_contents("{$dir}/test.dev.json", json_encode([
        'site' => ['title' => 'Test Site', 'domain' => 'test.dev', 'description' => 'A test site'],
        'pages' => [
            ['id' => 'home', 'slug' => 'home', 'type' => 'page', 'route' => '/', 'title' => 'Home', 'sections' => []],
            ['id' => 'blog', 'slug' => 'blog', 'type' => 'page', 'route' => '/blog', 'title' => 'Blog', 'sections' => []],
        ],
    ]));
}

function testKernel(?string $defaultSite = null, ?string $publicPath = null): Kernel
{
    $config = nodeTestConfig($defaultSite, $publicPath);
    $logger = new Logger('test', [new NullHandler]);

    return new Kernel(
        $config,
        new AssetServer($config),
        new GossipClient($config, new Client, $logger),
        $logger,
        new SiteConfigStore($config),
    );
}

test('domainFor strips port and lowercases host', function () {
    $store = new SiteConfigStore(nodeTestConfig());

    expect($store->domainFor('LOCALHOST:3000'))->toBe('localhost')
        ->and($store->domainFor('PerilRavine.com'))->toBe('perilravine.com');
});

test('defaultSite overrides the request host', function () {
    $store = new SiteConfigStore(nodeTestConfig('test.dev'));

    expect($store->domainFor('anything.example.com'))->toBe('test.dev');
});

test('forDomain loads the matching site definition', function () {
    seedSiteDefinition();
    $store = new SiteConfigStore(nodeTestConfig());

    $config = $store->forDomain('test.dev:8080');

    expect($config['site']['title'])->toBe('Test Site')
        ->and($config['pages'])->toHaveCount(2);
});

test('forDomain throws when no definition exists', function () {
    $store = new SiteConfigStore(nodeTestConfig());

    expect(fn () => $store->forDomain('missing.example.com'))
        ->toThrow(RuntimeException::class);
});

test('pageForRoute matches route and slug', function () {
    seedSiteDefinition();
    $store = new SiteConfigStore(nodeTestConfig());
    $config = $store->forDomain('test.dev');

    expect($store->pageForRoute($config, '/blog')['slug'])->toBe('blog')
        ->and($store->pageForRoute($config, 'blog')['route'])->toBe('/blog')
        ->and($store->pageForRoute($config, '/nope'))->toBeNull()
        ->and($store->pageForRoute($config, null))->toBeNull();
});

test('domains lists available definitions', function () {
    seedSiteDefinition();
    $store = new SiteConfigStore(nodeTestConfig());

    expect($store->domains())->toContain('test.dev');
});

test('kernel serves site-config for the request host', function () {
    seedSiteDefinition();
    $kernel = testKernel();

    $response = $kernel->handle('GET', '/api/site-config', '', 'test.dev');

    expect($response->status)->toBe(200)
        ->and($response->contentType)->toBe('application/json')
        ->and($response->body)->toContain('Test Site');
});

test('kernel serves page-config with currentPage resolution', function () {
    seedSiteDefinition();
    $kernel = testKernel();

    $response = $kernel->handle('GET', '/api/page-config', '', 'test.dev', ['route' => '/blog']);
    $body = json_decode($response->body, true);

    expect($response->status)->toBe(200)
        ->and($body['currentPage']['slug'])->toBe('blog')
        ->and($body['pages'])->toHaveCount(2);
});

test('kernel page-config falls back to referer path', function () {
    seedSiteDefinition();
    $kernel = testKernel();

    $response = $kernel->handle('GET', '/api/page-config', '', 'test.dev', [], 'http://test.dev/blog');
    $body = json_decode($response->body, true);

    expect($body['currentPage']['slug'])->toBe('blog');
});

test('kernel returns the frontend shell for page routes', function () {
    seedSiteDefinition();
    $kernel = testKernel();

    $response = $kernel->handle('GET', '/blog', '', 'test.dev');

    expect($response->status)->toBe(200)
        ->and($response->contentType)->toContain('text/html')
        ->and($response->body)->toContain('/wasm/frontend/main.mjs')
        ->and($response->body)->toContain('api-url');
});

test('kernel returns the dashboard shell for /dashboard when the site opts in', function () {
    seedSiteDefinition();
    // Nodes only serve the dashboard app when the site definition
    // declares site.dashboard — administration lives on TendrilMesh-Control.
    $dir = sys_get_temp_dir().'/tendrilmesh-node-site-test-'.getmypid().'/site-definitions';
    $def = json_decode(file_get_contents("{$dir}/test.dev.json"), true);
    $def['site']['dashboard'] = ['route' => '/dashboard'];
    file_put_contents("{$dir}/test.dev.json", json_encode($def));
    $kernel = testKernel();

    $response = $kernel->handle('GET', '/dashboard', '', 'test.dev');

    expect($response->body)->toContain('/wasm/dashboard/main.mjs')
        ->and($response->body)->toContain('/wasm/dashboard/dashboard.css')
        ->and($response->body)->toContain('/wasm/frontend/tendrilmesh.css')
        ->and($response->body)->toContain('phosphor-icons')
        ->and($response->body)->not->toContain('/wasm/dashboard/styles.css');
});

test('kernel serves the frontend shell for /dashboard when the site does not opt in', function () {
    seedSiteDefinition();
    $kernel = testKernel();

    $response = $kernel->handle('GET', '/dashboard/administration', '', 'test.dev');

    expect($response->body)->toContain('/wasm/frontend/main.mjs')
        ->and($response->body)->not->toContain('/wasm/dashboard/main.mjs');
});

test('shell inlines site.customCss and site.fonts from the site definition', function () {
    seedSiteDefinition();
    // Rewrite the seeded def with theme extras.
    $dir = sys_get_temp_dir().'/tendrilmesh-node-site-test-'.getmypid().'/site-definitions';
    $def = json_decode(file_get_contents("{$dir}/test.dev.json"), true);
    $def['site']['customCss'] = ".hero-section { letter-spacing: -0.02em; }\n</style><script>alert(1)</script>";
    $def['site']['fonts'] = ['Inter:400;700', ['family' => 'Playfair Display', 'weights' => '400;600']];
    file_put_contents("{$dir}/test.dev.json", json_encode($def));

    $kernel = testKernel();

    $response = $kernel->handle('GET', '/', '', 'test.dev');
    $body = $response->body;

    expect($body)->toContain('id="site-custom-css"')
        ->and($body)->toContain('letter-spacing: -0.02em')
        ->and($body)->toContain('family=Inter:wght@400;700')
        ->and($body)->toContain('family=Playfair+Display:wght@400;600')
        // </style breakout is stripped — no injected script survives
        ->and($body)->not->toContain('</style><script>')
        ->and($body)->not->toContain('alert(1)');
});

test('dashboard shell omits site.customCss and site.fonts', function () {
    seedSiteDefinition();
    $dir = sys_get_temp_dir().'/tendrilmesh-node-site-test-'.getmypid().'/site-definitions';
    $def = json_decode(file_get_contents("{$dir}/test.dev.json"), true);
    $def['site']['dashboard'] = ['route' => '/dashboard'];
    $def['site']['customCss'] = '.hero-section { letter-spacing: -0.02em; }';
    $def['site']['fonts'] = ['Inter:400;700'];
    file_put_contents("{$dir}/test.dev.json", json_encode($def));

    $kernel = testKernel();

    $response = $kernel->handle('GET', '/dashboard', '', 'test.dev');

    expect($response->body)->not->toContain('site-custom-css')
        ->and($response->body)->not->toContain('fonts.googleapis.com');
});

test('frontend shell links frontend stylesheets', function () {
    seedSiteDefinition();
    $kernel = testKernel();

    $response = $kernel->handle('GET', '/', '', 'test.dev');

    expect($response->body)->toContain('/wasm/frontend/styles.css')
        ->and($response->body)->toContain('/wasm/frontend/tendrilmesh.css')
        ->and($response->body)->not->toContain('phosphor-icons');
});

test('kernel 404s unknown api routes and unconfigured hosts', function () {
    seedSiteDefinition();
    $kernel = testKernel();

    expect($kernel->handle('GET', '/api/nonexistent', '', 'test.dev')->status)->toBe(404)
        ->and($kernel->handle('GET', '/', '', 'unknown.dev')->status)->toBe(404);
});

test('kernel answers CORS preflight requests', function () {
    $kernel = testKernel();

    $response = $kernel->handle('OPTIONS', '/api/page-config', '', 'test.dev');

    expect($response->status)->toBe(204);
});

test('api responses preserve empty JSON objects', function () {
    $dir = sys_get_temp_dir().'/tendrilmesh-node-site-test-'.getmypid().'/site-definitions';
    is_dir($dir) or mkdir($dir, 0755, true);
    file_put_contents("{$dir}/emptyobj.dev.json", json_encode([
        'site' => ['title' => 'EmptyObj', 'domain' => 'emptyobj.dev'],
        'pages' => [[
            'slug' => 'home', 'route' => '/', 'title' => 'Home',
            'sections' => [[
                'id' => 's1', 'type' => 'blogList', 'config' => new stdClass, 'content' => ['posts' => []],
            ]],
        ]],
    ]));

    $kernel = testKernel();
    $body = $kernel->handle('GET', '/api/page-config', '', 'emptyobj.dev', ['route' => '/'])->body;

    // "config": {} must survive as an object, not degrade to []
    expect($body)->toContain('"config":{}');
});

test('kernel serves real files from the public directory', function () {
    seedSiteDefinition();
    $public = sys_get_temp_dir().'/tendrilmesh-node-public-test-'.getmypid();
    is_dir("{$public}/brand") or mkdir("{$public}/brand", 0755, true);
    file_put_contents("{$public}/brand/logo.png", 'fake-png-bytes');
    file_put_contents("{$public}/favicon.ico", 'fake-ico');

    $kernel = testKernel(publicPath: $public);

    $logo = $kernel->handle('GET', '/brand/logo.png', '', 'test.dev');
    expect($logo->status)->toBe(200)
        ->and($logo->contentType)->toBe('image/png')
        ->and($logo->filePath)->not->toBeNull()
        ->and(file_get_contents($logo->filePath))->toBe('fake-png-bytes');

    $favicon = $kernel->handle('GET', '/favicon.ico', '', 'test.dev');
    expect($favicon->status)->toBe(200)
        ->and($favicon->contentType)->toBe('image/x-icon');
});

test('kernel falls back to the SPA shell for missing public paths', function () {
    seedSiteDefinition();
    $public = sys_get_temp_dir().'/tendrilmesh-node-public-test-'.getmypid();
    is_dir($public) or mkdir($public, 0755, true);

    $kernel = testKernel(publicPath: $public);

    $response = $kernel->handle('GET', '/brand/missing.png', '', 'test.dev');
    expect($response->status)->toBe(200)
        ->and($response->contentType)->toContain('text/html');
});

function seedRedirectsFile(string $domain = 'test.dev'): void
{
    $dir = sys_get_temp_dir().'/tendrilmesh-node-site-test-'.getmypid().'/site-definitions/redirects';
    is_dir($dir) or mkdir($dir, 0755, true);

    file_put_contents("{$dir}/{$domain}.json", json_encode([
        ['from' => '/old-page', 'to' => '/blog'],
        ['from' => '/song/{slug}', 'to' => '/songs/{slug}'],
        ['from' => '/merch/{id}', 'to' => '/merch', 'status' => 302],
        ['from' => '/writing/{slug}', 'to' => '/blog/{slug}'],
    ]));
}

test('kernel 301s exact-match redirects before the SPA shell', function () {
    seedSiteDefinition();
    seedRedirectsFile();
    $kernel = testKernel();

    $response = $kernel->handle('GET', '/old-page', '', 'test.dev');

    expect($response->status)->toBe(301)
        ->and($response->headers['Location'])->toBe('/blog');
});

test('kernel redirects substitute {param} captures into the target', function () {
    seedSiteDefinition();
    seedRedirectsFile();
    $kernel = testKernel();

    $song = $kernel->handle('GET', '/song/amber-grove', '', 'test.dev');
    expect($song->status)->toBe(301)
        ->and($song->headers['Location'])->toBe('/songs/amber-grove');

    $post = $kernel->handle('GET', '/writing/hello-world', '', 'test.dev');
    expect($post->headers['Location'])->toBe('/blog/hello-world');
});

test('kernel honors per-rule status codes', function () {
    seedSiteDefinition();
    seedRedirectsFile();
    $kernel = testKernel();

    $response = $kernel->handle('GET', '/merch/42', '', 'test.dev');

    expect($response->status)->toBe(302)
        ->and($response->headers['Location'])->toBe('/merch');
});

test('kernel preserves the query string on redirects', function () {
    seedSiteDefinition();
    seedRedirectsFile();
    $kernel = testKernel();

    $response = $kernel->handle('GET', '/old-page', '', 'test.dev', ['utm' => 'launch', 'ref' => 'bio']);

    expect($response->status)->toBe(301)
        ->and($response->headers['Location'])->toBe('/blog?utm=launch&ref=bio');
});

test('kernel falls through to the shell when no redirect matches', function () {
    seedSiteDefinition();
    seedRedirectsFile();
    $kernel = testKernel();

    $response = $kernel->handle('GET', '/blog', '', 'test.dev');

    expect($response->status)->toBe(200)
        ->and($response->contentType)->toContain('text/html');
});

test('site-def inline redirects merge with the redirects file', function () {
    seedSiteDefinition();
    $dir = sys_get_temp_dir().'/tendrilmesh-node-site-test-'.getmypid().'/site-definitions';
    $def = json_decode(file_get_contents("{$dir}/test.dev.json"), true);
    $def['redirects'] = [['from' => '/inline-old', 'to' => '/']];
    file_put_contents("{$dir}/test.dev.json", json_encode($def));
    seedRedirectsFile();
    $kernel = testKernel();

    $inline = $kernel->handle('GET', '/inline-old', '', 'test.dev');
    expect($inline->status)->toBe(301)
        ->and($inline->headers['Location'])->toBe('/');

    $file = $kernel->handle('GET', '/old-page', '', 'test.dev');
    expect($file->status)->toBe(301);
});

test('redirects file in a subdirectory is not listed as a domain', function () {
    seedSiteDefinition();
    seedRedirectsFile();
    $store = new SiteConfigStore(nodeTestConfig());

    expect($store->domains())->toContain('test.dev')
        ->and($store->domains())->not->toContain('test.dev.redirects');
});
