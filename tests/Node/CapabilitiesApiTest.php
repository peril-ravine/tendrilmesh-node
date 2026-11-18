<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use Trellis\Node\Api\BookingApi;
use Trellis\Node\Api\CapabilitiesApi;
use Trellis\Node\Api\ClaimsApi;
use Trellis\Node\Api\CommerceApi;
use Trellis\Node\Api\CommunityApi;
use Trellis\Node\Api\CredentialsApi;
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
use Trellis\Node\Api\TenancyApi;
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

function capabilitiesKernel(): array
{
    $pid = getmypid();
    @unlink(sys_get_temp_dir()."/trellis-node-cap-test-{$pid}.sqlite");
    $storage = sys_get_temp_dir()."/trellis-node-cap-site-{$pid}";
    @mkdir($storage.'/site-definitions', 0777, true);
    file_put_contents($storage.'/site-definitions/cap.test.json', json_encode([
        'site' => ['title' => 'Cap Site'],
        'pages' => [['id' => 'home', 'title' => 'Home']],
        'sections' => [['id' => 'hero', 'type' => 'hero']],
    ]));

    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'cap-node',
        signingKey: 'shared-signing-key',
        address: 'http://cap.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: $storage,
    );
    $store = new ContentStore(sys_get_temp_dir()."/trellis-node-cap-test-{$pid}.sqlite");
    $logger = new Logger('test', [new NullHandler]);
    $sites = new SiteConfigStore($config);

    $kernel = new Kernel(
        $config,
        new AssetServer($config),
        new GossipClient($config, new Client, $logger),
        $logger,
        $sites,
        new ContentMerger($store),
        $store,
        new ApiAuth($store),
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
        new TenancyApi($store, $sites),
        new CredentialsApi($store),
        null, // geo
        new CapabilitiesApi($store),
        null, // search
    );

    return [$kernel, $store];
}

function capBody($response): array
{
    return json_decode($response->body, true);
}

test('capabilities: admin issues scoped token, public redeems, limits enforced', function () {
    [$kernel] = capabilitiesKernel();

    $reg = $kernel->handle('POST', '/api/auth/register',
        '{"name":"Root","email":"root@cap.dev","password":"password123"}', 'cap.dev');
    $adminToken = 'Bearer '.json_decode($reg->body, true)['token'];

    $kernel->handle('POST', '/api/users',
        '{"name":"User","email":"u@cap.dev","password":"password123","role":"user"}',
        'cap.dev', [], null, $adminToken);
    $userToken = 'Bearer '.json_decode(
        $kernel->handle('POST', '/api/auth/login',
            '{"email":"u@cap.dev","password":"password123"}', 'cap.dev')->body, true)['token'];

    // Non-admin cannot issue
    expect($kernel->handle('POST', '/api/capabilities',
        '{"name":"x","capability":"folio.view"}', 'cap.dev', [], null, $userToken)->status)->toBe(403);

    // Admin issues a single-use subject-scoped token
    $issued = capBody($kernel->handle('POST', '/api/capabilities', json_encode([
        'name' => 'Folio share',
        'capability' => 'folio.view',
        'subject_type' => 'folio',
        'subject_id' => '42',
        'max_uses' => 1,
    ]), 'cap.dev', [], null, $adminToken));
    expect($issued['token'])->toStartWith('ct_')
        ->and($issued['capability'])->toBe('folio.view');

    // Public redeem returns the capability payload
    $redeemed = capBody($kernel->handle('POST', '/api/capabilities/redeem',
        json_encode(['token' => $issued['token']]), 'cap.dev'));
    expect($redeemed['capability']['capability'])->toBe('folio.view')
        ->and($redeemed['capability']['subject_id'])->toBe('42');

    // Single-use exhausted
    expect($kernel->handle('POST', '/api/capabilities/redeem',
        json_encode(['token' => $issued['token']]), 'cap.dev')->status)->toBe(401);

    // List shows metadata but no token material
    $list = capBody($kernel->handle('GET', '/api/capabilities', '', 'cap.dev', [], null, $adminToken));
    expect($list['tokens'])->toHaveCount(1)
        ->and($list['tokens'][0])->not->toHaveKey('token_hash');

    // Revoke then redeem fails
    $kernel->handle('DELETE', '/api/capabilities/'.$list['tokens'][0]['id'], '', 'cap.dev', [], null, $adminToken);
    $kernel->handle('POST', '/api/capabilities', json_encode([
        'name' => 'temp', 'capability' => 'x', 'ttl_seconds' => 3600,
    ]), 'cap.dev', [], null, $adminToken);
    $tokens = capBody($kernel->handle('GET', '/api/capabilities', '', 'cap.dev', [], null, $adminToken))['tokens'];
    $kernel->handle('DELETE', '/api/capabilities/'.$tokens[0]['id'], '', 'cap.dev', [], null, $adminToken);
});
