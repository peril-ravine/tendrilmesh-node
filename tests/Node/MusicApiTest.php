<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use Trellis\Node\Api\CommunityApi;
use Trellis\Node\Api\DashboardApi;
use Trellis\Node\Api\DigitalCommonsApi;
use Trellis\Node\Api\EventsApi;
use Trellis\Node\Api\MusicApi;
use Trellis\Node\Api\ObservabilityApi;
use Trellis\Node\Api\ReputationApi;
use Trellis\Node\Api\SeriesApi;
use Trellis\Node\Api\SiteAdminApi;
use Trellis\Node\Assets\AssetServer;
use Trellis\Node\Auth\ApiAuth;
use Trellis\Node\Auth\AuthService;
use Trellis\Node\Config\NodeConfig;
use Trellis\Node\Content\ContentMerger;
use Trellis\Node\Content\ContentStore;
use Trellis\Node\Gossip\GossipClient;
use Trellis\Node\Http\Kernel;
use Trellis\Node\Site\SiteConfigStore;

function musicKernel(): array
{
    @unlink(sys_get_temp_dir().'/trellis-node-music-sqlite-'.getmypid().'.sqlite');
    $storage = sys_get_temp_dir().'/trellis-node-music-test-'.getmypid();
    is_dir("{$storage}/site-definitions") or mkdir("{$storage}/site-definitions", 0755, true);
    file_put_contents("{$storage}/site-definitions/music.dev.json", json_encode([
        'site' => ['title' => 'Music', 'domain' => 'music.dev'],
        'pages' => [['slug' => 'home', 'route' => '/', 'title' => 'Home', 'sections' => []]],
    ]));

    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'music-node',
        signingKey: 'shared-signing-key',
        address: 'http://music.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: $storage,
    );
    $store = new ContentStore(sys_get_temp_dir().'/trellis-node-music-sqlite-'.getmypid().'.sqlite');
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
    );

    return [$kernel, $store];
}

function musicCall(Kernel $kernel, string $method, string $path, ?string $body, ?string $token, array $query = []): object
{
    return $kernel->handle($method, $path, $body ?? '', 'music.dev', $query, null, $token);
}

function musicAdmin(Kernel $kernel): string
{
    $response = $kernel->handle('POST', '/api/auth/register',
        '{"name":"Root","email":"root@music.dev","password":"password123"}', 'music.dev');

    return 'Bearer '.json_decode($response->body, true)['token'];
}

test('song detail resolves tracks, projects, and series', function () {
    [$kernel, $store] = musicKernel();
    $token = musicAdmin($kernel);

    // Seed song + project content
    $store->upsert('songs', [
        'title' => 'Static Electricity',
        'slug' => 'static-electricity',
        'status' => 'released',
    ]);
    $store->upsert('projects', [
        'title' => 'Neon album',
        'slug' => 'neon-album',
    ]);

    // Track CRUD
    $track = musicCall($kernel, 'POST', '/api/admin/song-tracks',
        '{"song_slug":"static-electricity","track_type":"master","file_path":"/media/master.wav","duration":214,"bpm":128,"musical_key":"A minor"}', $token);
    expect($track->status)->toBe(201);
    $trackId = json_decode($track->body, true)['track']['id'];

    expect(musicCall($kernel, 'POST', '/api/admin/song-tracks',
        '{"song_slug":"x","track_type":"bogus","file_path":"/a.wav"}', $token)->status)->toBe(422);

    // Link song to project
    expect(musicCall($kernel, 'POST', '/api/admin/song-projects',
        '{"song_slug":"static-electricity","project_slug":"neon-album","role":"single"}', $token)->status)->toBe(201);

    // GET without song_slug lists every link; with slug filters to one song
    $all = musicCall($kernel, 'GET', '/api/admin/song-projects', null, $token);
    $allRows = json_decode($all->body, true)['data'];
    expect($all->status)->toBe(200)
        ->and($allRows)->toHaveCount(1)
        ->and($allRows[0]['song_slug'])->toBe('static-electricity')
        ->and($allRows[0]['project_slug'])->toBe('neon-album');
    $one = musicCall($kernel, 'GET', '/api/admin/song-projects', null, $token,
        ['song_slug' => 'static-electricity']);
    expect(json_decode($one->body, true)['data'])->toHaveCount(1);

    // Milestones on the project
    $ms = musicCall($kernel, 'POST', '/api/admin/milestones',
        '{"project_slug":"neon-album","title":"Mix final","due_date":"2027-01-15","status":"in_progress"}', $token);
    expect($ms->status)->toBe(201);
    $msId = json_decode($ms->body, true)['milestone']['id'];
    expect(musicCall($kernel, 'POST', '/api/admin/milestones',
        '{"project_slug":"neon-album","title":"Bad","status":"nope"}', $token)->status)->toBe(422);

    // Public song detail: tracks + resolved project + series empty
    $detail = musicCall($kernel, 'GET', '/api/songs/static-electricity', null, null);
    $song = json_decode($detail->body, true)['song'];
    expect($song['tracks'])->toHaveCount(1)
        ->and($song['tracks'][0]['bpm'])->toBe(128)
        ->and($song['projects'][0]['role'])->toBe('single')
        ->and($song['projects'][0]['project']['title'])->toBe('Neon album')
        ->and($song['series'])->toBe([]);

    // Public milestones by project
    $milestones = musicCall($kernel, 'GET', '/api/milestones', null, null, ['project_slug' => 'neon-album']);
    $rows = json_decode($milestones->body, true)['data'];
    expect($rows)->toHaveCount(1)->and($rows[0]['status'])->toBe('in_progress');
    expect(musicCall($kernel, 'GET', '/api/milestones', null, null)->status)->toBe(422);

    // Draft / non-public songs hidden
    $store->upsert('songs', ['title' => 'Secret', 'slug' => 'secret-song', 'status' => 'draft']);
    $store->upsert('songs', ['title' => 'Hidden', 'slug' => 'hidden-song', 'is_public' => false]);
    expect(musicCall($kernel, 'GET', '/api/songs/secret-song', null, null)->status)->toBe(404);
    expect(musicCall($kernel, 'GET', '/api/songs/hidden-song', null, null)->status)->toBe(404);
    $list = musicCall($kernel, 'GET', '/api/songs', null, null);
    expect(json_decode($list->body, true)['total'])->toBe(1);

    // Series membership surfaces on song detail
    $series = $store->createSeries(['title' => 'Demos', 'kind' => 'music']);
    $store->addSeriesItem($series['id'], ['collection' => 'songs', 'slug' => 'static-electricity']);
    $detail2 = json_decode(musicCall($kernel, 'GET', '/api/songs/static-electricity', null, null)->body, true)['song'];
    expect($detail2['series'])->toHaveCount(1)->and($detail2['series'][0]['title'])->toBe('Demos');

    // Update + delete track; unlink project; delete milestone
    expect(musicCall($kernel, 'PUT', "/api/admin/song-tracks/{$trackId}", '{"bpm":140}', $token)->status)->toBe(200);
    expect($store->findSongTrack($trackId)['bpm'])->toBe(140);
    expect(musicCall($kernel, 'DELETE', "/api/admin/song-tracks/{$trackId}", null, $token)->status)->toBe(200);
    expect(musicCall($kernel, 'DELETE', '/api/admin/song-projects', null, $token,
        ['song_slug' => 'static-electricity', 'project_slug' => 'neon-album'])->status)->toBe(200);
    expect(musicCall($kernel, 'DELETE', "/api/admin/milestones/{$msId}", null, $token)->status)->toBe(200);
});

test('music admin endpoints are admin-gated', function () {
    [$kernel] = musicKernel();
    musicAdmin($kernel);

    expect(musicCall($kernel, 'GET', '/api/admin/song-tracks', null, null)->status)->toBe(401);
    expect(musicCall($kernel, 'GET', '/api/admin/milestones', null, null)->status)->toBe(401);

    musicCall($kernel, 'POST', '/api/auth/register',
        '{"name":"Fan","email":"fan@music.dev","password":"password123"}', 'music.dev');
    $fanLogin = musicCall($kernel, 'POST', '/api/auth/login',
        '{"email":"fan@music.dev","password":"password123"}', null);
    $fanToken = 'Bearer '.json_decode($fanLogin->body, true)['token'];
    expect(musicCall($kernel, 'POST', '/api/admin/song-tracks', '{}', $fanToken)->status)->toBe(403);
    expect(musicCall($kernel, 'GET', '/api/admin/milestones', null, $fanToken)->status)->toBe(403);
});
