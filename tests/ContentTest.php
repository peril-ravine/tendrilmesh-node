<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use Trellis\Node\Assets\AssetServer;
use Trellis\Node\Config\NodeConfig;
use Trellis\Node\Content\ContentMerger;
use Trellis\Node\Content\ContentStore;
use Trellis\Node\Gossip\GossipClient;
use Trellis\Node\Http\Kernel;
use Trellis\Node\Site\SiteConfigStore;

function contentTestStore(): ContentStore
{
    return new ContentStore(sys_get_temp_dir().'/trellis-node-content-test.sqlite');
}

function contentTestKernel(ContentStore $store, ?ContentMerger $merger = null): Kernel
{
    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'test-node',
        signingKey: 'shared-signing-key',
        address: 'http://node.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: sys_get_temp_dir().'/trellis-node-site-test',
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
    );
}

test('content store upserts and returns published items in order', function () {
    @unlink(sys_get_temp_dir().'/trellis-node-content-test.sqlite');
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
    @unlink(sys_get_temp_dir().'/trellis-node-content-test.sqlite');
    $store = contentTestStore();

    $path = sys_get_temp_dir().'/trellis-content-import.json';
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

test('content merger injects items into the renderer content key', function () {
    @unlink(sys_get_temp_dir().'/trellis-node-content-test.sqlite');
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
    @unlink(sys_get_temp_dir().'/trellis-node-content-test.sqlite');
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
    @unlink(sys_get_temp_dir().'/trellis-node-content-test.sqlite');
    $store = contentTestStore();
    $store->upsert('merch', ['name' => 'Ravine Tee', 'price' => '$32']);

    $kernel = contentTestKernel($store);
    $body = json_decode($kernel->handle('GET', '/api/content/merch', '', 'test.dev')->body, true);

    expect($body['items'])->toHaveCount(1)
        ->and($body['items'][0]['name'])->toBe('Ravine Tee');
});

test('kernel page-config merges content into sections', function () {
    @unlink(sys_get_temp_dir().'/trellis-node-content-test.sqlite');
    seedSiteDefinition();
    $store = contentTestStore();
    $store->upsert('blog', ['title' => 'Merged Post']);

    // Point the blog page's body section at the blog collection
    $dir = sys_get_temp_dir().'/trellis-node-site-test/site-definitions';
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
