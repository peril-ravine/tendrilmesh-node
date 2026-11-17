<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use Trellis\Node\Api\BookingApi;
use Trellis\Node\Api\ClaimsApi;
use Trellis\Node\Api\CommerceApi;
use Trellis\Node\Api\CommunityApi;
use Trellis\Node\Api\DashboardApi;
use Trellis\Node\Api\DiagnosticsApi;
use Trellis\Node\Api\DigitalCommonsApi;
use Trellis\Node\Api\EventsApi;
use Trellis\Node\Api\GovernanceApi;
use Trellis\Node\Api\MediaApi;
use Trellis\Node\Api\MessagingApi;
use Trellis\Node\Api\MusicApi;
use Trellis\Node\Api\ObservabilityApi;
use Trellis\Node\Api\ReputationApi;
use Trellis\Node\Api\SchedulingApi;
use Trellis\Node\Api\SeriesApi;
use Trellis\Node\Api\SiteAdminApi;
use Trellis\Node\Api\SocialApi;
use Trellis\Node\Api\StorefrontApi;
use Trellis\Node\Api\VaultApi;
use Trellis\Node\Api\VillageApi;
use Trellis\Node\Api\WorkflowsApi;
use Trellis\Node\Assets\AssetServer;
use Trellis\Node\Auth\ApiAuth;
use Trellis\Node\Auth\AuthService;
use Trellis\Node\Config\NodeConfig;
use Trellis\Node\Content\ContentMerger;
use Trellis\Node\Content\ContentStore;
use Trellis\Node\Gossip\GossipClient;
use Trellis\Node\Http\Kernel;
use Trellis\Node\Security\FieldEncryptor;
use Trellis\Node\Site\SiteConfigStore;

function mediaKernel(): array
{
    @unlink(sys_get_temp_dir().'/trellis-node-media-test-'.getmypid().'.sqlite');
    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'media-node',
        signingKey: 'shared-signing-key',
        address: 'http://sched.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: sys_get_temp_dir().'/trellis-node-media-site-'.getmypid(),
    );
    $store = new ContentStore(sys_get_temp_dir().'/trellis-node-media-test-'.getmypid().'.sqlite');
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
        null, // timeline
        null, // realtime
        new DiagnosticsApi($store, $config, new AssetServer($config), $sites),
        null, // control
        new VillageApi($store, $config, null, null),
        new BookingApi($store, $sites),
        new SocialApi($store),
        null, // templates
        new WorkflowsApi($store),
        new SchedulingApi($store),
        new ClaimsApi($store),
        new StorefrontApi($store),
        new GovernanceApi($store),
        new VaultApi($store, new FieldEncryptor('test-vault-key-0123456789abcdef0123456789abcdef')),
        new MediaApi($store),
    );

    return [$kernel, $store];
}

function mediaRegister(Kernel $kernel, string $email): array
{
    $response = $kernel->handle('POST', '/api/auth/register',
        json_encode(['name' => ucfirst(explode('@', $email)[0]), 'email' => $email, 'password' => 'password123']),
        'media.dev');

    return json_decode($response->body, true);
}

function mediaToken(Kernel $kernel, string $email): string
{
    $login = $kernel->handle('POST', '/api/auth/login',
        json_encode(['email' => $email, 'password' => 'password123']), 'media.dev');

    return 'Bearer '.json_decode($login->body, true)['token'];
}

function mediaBody($response): array
{
    return json_decode($response->body, true) ?? [];
}

test('media assets + timestamped markers with resolve rights', function () {
    [$kernel] = mediaKernel();
    $admin = mediaRegister($kernel, 'director@media.dev');
    $adminToken = 'Bearer '.$admin['token'];
    $kernel->handle('POST', '/api/users',
        '{"name":"Reviewer","email":"rev@media.dev","password":"password123","role":"user"}',
        'media.dev', [], null, $adminToken);
    $revToken = mediaToken($kernel, 'rev@media.dev');

    // Register a video asset
    $asset = mediaBody($kernel->handle('POST', '/api/media/assets',
        json_encode(['title' => 'Rough Cut', 'kind' => 'video', 'path' => '/media/rc.mp4', 'duration_sec' => 600]),
        'media.dev', [], null, $adminToken));
    $mid = $asset['asset']['id'];
    expect($mid)->not->toBeNull();

    // Public listing
    $list = mediaBody($kernel->handle('GET', '/api/media/assets', '', 'media.dev'));
    expect($list['assets'])->toHaveCount(1);

    // Reviewer drops two timestamped notes
    mediaBody($kernel->handle('POST', "/api/media/assets/{$mid}/markers",
        '{"timestamp_sec":42,"body":"Cut the intro"}', 'media.dev', [], null, $revToken));
    $m2 = mediaBody($kernel->handle('POST', "/api/media/assets/{$mid}/markers",
        '{"timestamp_sec":130,"body":"Audio hot"}', 'media.dev', [], null, $revToken));

    // Detail includes markers
    $detail = mediaBody($kernel->handle('GET', "/api/media/assets/{$mid}", '', 'media.dev'));
    expect($detail['markers'])->toHaveCount(2);

    // Reviewer can resolve own marker
    $res = $kernel->handle('PATCH', "/api/media/markers/{$m2['marker']['id']}",
        '{"resolved":true}', 'media.dev', [], null, $revToken);
    expect($res->status)->toBe(200);

    // Unresolved filter
    $unres = mediaBody($kernel->handle('GET', "/api/media/assets/{$mid}/markers", '', 'media.dev', ['unresolved' => '1']));
    expect($unres['markers'])->toHaveCount(1);

    // Bad marker input rejected
    expect($kernel->handle('POST', "/api/media/assets/{$mid}/markers",
        '{"timestamp_sec":-1,"body":"x"}', 'media.dev', [], null, $revToken)->status)->toBe(422);
});
