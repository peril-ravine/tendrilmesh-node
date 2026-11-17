<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use Trellis\Node\Api\BookingApi;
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

function credentialsKernel(): array
{
    $pid = getmypid();
    @unlink(sys_get_temp_dir()."/trellis-node-cred-test-{$pid}.sqlite");
    $storage = sys_get_temp_dir()."/trellis-node-cred-site-{$pid}";
    @mkdir($storage.'/site-definitions', 0777, true);
    file_put_contents($storage.'/site-definitions/parent.test.json', json_encode([
        'site' => ['title' => 'Parent Site', 'tagline' => 'Base tagline'],
        'pages' => [['id' => 'home', 'title' => 'Home']],
        'sections' => [['id' => 'hero', 'type' => 'hero', 'config' => ['headline' => 'Parent Hero']]],
    ]));

    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'cred-node',
        signingKey: 'shared-signing-key',
        address: 'http://ten.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: $storage,
    );
    $store = new ContentStore(sys_get_temp_dir()."/trellis-node-cred-test-{$pid}.sqlite");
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
    );

    return [$kernel, $store];
}

function credentialsBody($response): array
{
    return json_decode($response->body, true);
}

test('credentials: issue, public verify, expiry, revoke', function () {
    [$kernel, $store] = credentialsKernel();

    // Admin registers first
    $reg = $kernel->handle('POST', '/api/auth/register',
        '{"name":"Root","email":"root@cred.dev","password":"password123"}', 'cred.dev');
    $adminToken = 'Bearer '.json_decode($reg->body, true)['token'];

    $kernel->handle('POST', '/api/users',
        '{"name":"Guide","email":"guide@cred.dev","password":"password123","role":"user"}',
        'cred.dev', [], null, $adminToken);
    $guideLogin = $kernel->handle('POST', '/api/auth/login',
        '{"email":"guide@cred.dev","password":"password123"}', 'cred.dev');
    $guideToken = 'Bearer '.json_decode($guideLogin->body, true)['token'];

    // Non-admin cannot attest for someone else
    $denied = $kernel->handle('POST', '/api/credentials',
        '{"subject":"other@cred.dev","type":"verified_guide"}',
        'cred.dev', [], null, $guideToken);
    expect($denied->status)->toBe(403);

    // Self-attestation works
    $self = $kernel->handle('POST', '/api/credentials',
        '{"subject":"guide@cred.dev","type":"member","payload":{"tier":"gold"}}',
        'cred.dev', [], null, $guideToken);
    expect($self->status)->toBe(201);

    // Admin issues verified credential with expiry
    $issued = $kernel->handle('POST', '/api/credentials',
        json_encode(['subject' => 'guide@cred.dev', 'type' => 'verified_guide',
            'payload' => ['wfr' => 'WFR-123'], 'expires_at' => '2099-01-01 00:00:00']),
        'cred.dev', [], null, $adminToken);
    expect($issued->status)->toBe(201);
    $cid = credentialsBody($issued)['credential']['id'];

    // Public verify endpoint (no auth)
    $verify = credentialsBody($kernel->handle('GET', '/api/credentials/verify', '', 'cred.dev',
        ['subject' => 'guide@cred.dev', 'type' => 'verified_guide']));
    expect($verify['verified'])->toBeTrue();
    expect($verify['credentials'][0]['payload']['wfr'])->toBe('WFR-123');

    // Wrong type → not verified
    $no = credentialsBody($kernel->handle('GET', '/api/credentials/verify', '', 'cred.dev',
        ['subject' => 'guide@cred.dev', 'type' => 'black_belt']));
    expect($no['verified'])->toBeFalse();

    // Force expiry → verify flips to false (read-time expiry sync)
    $store->db()->exec("UPDATE credentials SET expires_at = datetime('now', '-1 hour') WHERE id = {$cid}");
    $expired = credentialsBody($kernel->handle('GET', '/api/credentials/verify', '', 'cred.dev',
        ['subject' => 'guide@cred.dev', 'type' => 'verified_guide']));
    expect($expired['verified'])->toBeFalse();
    $store->db()->exec("UPDATE credentials SET expires_at = '2099-01-01 00:00:00' WHERE id = {$cid}");

    // Issuer can revoke; verify then false
    $revoke = $kernel->handle('POST', "/api/credentials/{$cid}/revoke",
        '{"reason":"lapsed"}', 'cred.dev', [], null, $adminToken);
    expect($revoke->status)->toBe(200);
    $after = credentialsBody($kernel->handle('GET', '/api/credentials/verify', '', 'cred.dev',
        ['subject' => 'guide@cred.dev', 'type' => 'verified_guide']));
    expect($after['verified'])->toBeFalse();
});
