<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use TendrilMesh\Node\Api\TemplatesApi;
use TendrilMesh\Node\Assets\AssetServer;
use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Content\ContentMerger;
use TendrilMesh\Node\Content\ContentStore;
use TendrilMesh\Node\Gossip\GossipClient;
use TendrilMesh\Node\Http\Kernel;
use TendrilMesh\Node\Reporting\ControlClient;
use TendrilMesh\Node\Site\SiteConfigStore;

function tplKernel(?Closure $remoteFetch = null, ?string $siteTemplatesJson = null): array
{
    $tag = 'tpl-'.getmypid().'-'.bin2hex(random_bytes(4));
    $storage = sys_get_temp_dir().'/'.$tag;
    $db = sys_get_temp_dir().'/'.$tag.'.sqlite';
    is_dir("{$storage}/site-definitions") or mkdir("{$storage}/site-definitions", 0755, true);
    is_dir("{$storage}/templates") or mkdir("{$storage}/templates", 0755, true);

    $definition = [
        'site' => ['title' => 'Tpl', 'domain' => 'tpl.test'],
        'pages' => [['slug' => 'home', 'route' => '/', 'title' => 'Home', 'sections' => []]],
    ];
    if ($siteTemplatesJson !== null) {
        $definition['templates'] = json_decode($siteTemplatesJson, true);
    }
    file_put_contents("{$storage}/site-definitions/tpl.test.json", json_encode($definition));

    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'tpl-node',
        signingKey: 'shared-signing-key',
        address: 'http://tpl.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: $storage,
        defaultSite: 'tpl.test',
    );
    $store = new ContentStore($db);
    $logger = new Logger('test', [new NullHandler]);
    $sites = new SiteConfigStore($config);
    $control = new ControlClient($config, new Client, $logger);

    $kernel = new Kernel(
        $config,
        new AssetServer($config),
        new GossipClient($config, new Client, $logger),
        $logger,
        $sites,
        new ContentMerger($store),
        $store,
        null, null, null, null, null, null, null, null, null, null,
        null, null, null, null, null, null, null, null, null, null,
        new TemplatesApi($store, $config, $sites, $control, $remoteFetch),
    );

    return [$kernel, $store, $storage];
}

function tplGet(Kernel $kernel, string $key): object
{
    return $kernel->handle('GET', "/api/templates/{$key}", '', 'tpl.test', [], null, null);
}

function tplBody(object $response): array
{
    return json_decode($response->body, true);
}

test('template endpoint serves site-definition overrides', function () {
    [$kernel] = tplKernel(siteTemplatesJson: '{"hero_card":"<div>hi {{name}}</div>"}');

    $response = tplGet($kernel, 'hero_card');
    expect($response->status)->toBe(200);
    $body = tplBody($response);
    expect($body['html'])->toBe('<div>hi {{name}}</div>')
        ->and($body['source'])->toBe('site')
        ->and($body['key'])->toBe('hero_card')
        ->and($body['v'])->not->toBeEmpty();
});

test('template file resolution', function () {
    [$kernel, , $storage] = tplKernel();
    file_put_contents("{$storage}/templates/local_card.html", '<p>from file</p>');

    $response = tplGet($kernel, 'local_card');
    expect($response->status)->toBe(200);
    $body = tplBody($response);
    expect($body['html'])->toBe('<p>from file</p>')->and($body['source'])->toBe('file');
});

test('template endpoint 404s unknown keys', function () {
    [$kernel] = tplKernel();

    expect(tplGet($kernel, 'nope_missing')->status)->toBe(404);
});

test('trusted peers serve templates and failures move trust', function () {
    $calls = [];
    $remote = Closure::fromCallable(function (string $url) use (&$calls): array {
        $calls[] = $url;
        if (str_contains($url, 'goodpeer') && str_contains($url, 'shared_card')) {
            return ['key' => 'shared_card', 'html' => '<b>peer</b>', 'v' => 'x', 'source' => 'file'];
        }

        return [];
    });
    [$kernel, $store] = tplKernel($remote);

    // Two trusted peers: goodpeer (high trust) and badpeer (low trust).
    $store->bootstrapTrustedPeer('good', 'http://goodpeer.test:3000', 50.0);
    $store->bootstrapTrustedPeer('bad', 'http://badpeer.test:3000', 10.0);

    $response = tplGet($kernel, 'shared_card');
    expect($response->status)->toBe(200);
    $body = tplBody($response);
    expect($body['source'])->toBe('peer')
        ->and($body['origin'])->toBe('http://goodpeer.test:3000')
        ->and($body['html'])->toBe('<b>peer</b>');

    // goodpeer was tried first (higher trust) and succeeded.
    expect($calls[0])->toBe('http://goodpeer.test:3000/api/templates/shared_card');

    // Success raised good's reputation; a subsequent miss lowers bad's.
    $peers = [];
    foreach ($store->peers() as $p) {
        $peers[$p['peer_id']] = $p;
    }
    expect((float) $peers['good']['reputation_score'])->toBeGreaterThan(50.0);

    // Now a key no peer has: both get tried, both fail → trust drops.
    $before = (float) $peers['bad']['reputation_score'];
    tplGet($kernel, 'absent_card');
    foreach ($store->peers() as $p) {
        $peers[$p['peer_id']] = $p;
    }
    expect((float) $peers['bad']['reputation_score'])->toBeLessThan($before);
});

test('peer-fetched templates are cached and served from cache', function () {
    $calls = 0;
    $remote = Closure::fromCallable(function (string $url) use (&$calls): array {
        $calls++;

        return ['html' => '<i>cached</i>'];
    });
    [$kernel, $store] = tplKernel($remote);
    $store->bootstrapTrustedPeer('p1', 'http://peer1.test:3000', 20.0);

    tplGet($kernel, 'cached_card');
    $second = tplGet($kernel, 'cached_card');
    expect($second->status)->toBe(200);
    expect(tplBody($second)['source'])->toBe('cache');
    expect($calls)->toBe(1);
});

test('template index lists site and file keys', function () {
    [$kernel, , $storage] = tplKernel(siteTemplatesJson: '{"site_only":"<p>x</p>"}');
    file_put_contents("{$storage}/templates/file_only.html", '<p>y</p>');

    $response = $kernel->handle('GET', '/api/templates', '', 'tpl.test', [], null, null);
    expect($response->status)->toBe(200);
    $templates = tplBody($response)['templates'];
    expect($templates['site_only'])->toBe('site')
        ->and($templates['file_only'])->toBe('file');
});

test('admin can write and delete template files; non-admin cannot', function () {
    [$kernel, , $storage] = tplKernel();
    $admin = ['email' => 'boss@tpl.test', 'name' => 'Boss', 'role' => 'admin'];

    // Non-admin (no actor) → 403.
    $denied = $kernel->handle('PUT', '/api/admin/templates/new_card', '<p>hi</p>',
        'tpl.test', [], null, null, [], null, null);
    expect($denied->status)->toBe(403);

    // Admin write → file appears and serves.
    $written = $kernel->handle('PUT', '/api/admin/templates/new_card',
        '{"html":"<p>admin wrote me</p>"}', 'tpl.test', [], null, null, [], null, $admin);
    expect($written->status)->toBe(200);
    expect(tplBody($written)['source'])->toBe('file');
    expect(is_file("{$storage}/templates/new_card.html"))->toBeTrue();

    $served = tplGet($kernel, 'new_card');
    expect($served->status)->toBe(200);
    expect(tplBody($served)['html'])->toBe('<p>admin wrote me</p>');

    // Admin delete → file gone, endpoint 404s (no peers).
    $deleted = $kernel->handle('DELETE', '/api/admin/templates/new_card', '',
        'tpl.test', [], null, null, [], null, $admin);
    expect($deleted->status)->toBe(200);
    expect(is_file("{$storage}/templates/new_card.html"))->toBeFalse();
    expect(tplGet($kernel, 'new_card')->status)->toBe(404);
});
