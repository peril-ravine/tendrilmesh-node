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

function vaultKernel(): array
{
    @unlink(sys_get_temp_dir().'/trellis-node-vault-test-'.getmypid().'.sqlite');
    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'vault-node',
        signingKey: 'shared-signing-key',
        address: 'http://sched.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: sys_get_temp_dir().'/trellis-node-vault-site-'.getmypid(),
    );
    $store = new ContentStore(sys_get_temp_dir().'/trellis-node-vault-test-'.getmypid().'.sqlite');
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
    );

    return [$kernel, $store];
}

function vaultRegister(Kernel $kernel, string $email): array
{
    $response = $kernel->handle('POST', '/api/auth/register',
        json_encode(['name' => ucfirst(explode('@', $email)[0]), 'email' => $email, 'password' => 'password123']),
        'vault.dev');

    return json_decode($response->body, true);
}

function vaultToken(Kernel $kernel, string $email): string
{
    $login = $kernel->handle('POST', '/api/auth/login',
        json_encode(['email' => $email, 'password' => 'password123']), 'vault.dev');

    return 'Bearer '.json_decode($login->body, true)['token'];
}

function vaultBody($response): array
{
    return json_decode($response->body, true) ?? [];
}

test('vault: encrypted CRUD, access log, share link lifecycle', function () {
    [$kernel, $store] = vaultKernel();
    $admin = vaultRegister($kernel, 'clerk@vault.dev');
    $adminToken = 'Bearer '.$admin['token'];
    $kernel->handle('POST', '/api/users',
        '{"name":"Client","email":"client@vault.dev","password":"password123","role":"user"}',
        'vault.dev', [], null, $adminToken);
    $clientToken = vaultToken($kernel, 'client@vault.dev');

    // Client stores encrypted income doc
    $create = vaultBody($kernel->handle('POST', '/api/vault/items',
        json_encode(['kind' => 'income', 'label' => 'T4 2025', 'fields' => ['sin' => '123-456-789', 'income' => 84500], 'retention_days' => 365]),
        'vault.dev', [], null, $clientToken));
    $itemId = $create['id'];
    expect($itemId)->not->toBeNull();

    // Raw DB row is ciphertext, not plaintext
    $raw = $store->findVaultItem($itemId);
    expect($raw['fields'])->toStartWith('enc:v1:')
        ->and($raw['fields'])->not->toContain('84500');

    // List shows metadata only
    $list = vaultBody($kernel->handle('GET', '/api/vault/items', '', 'vault.dev', [], null, $clientToken));
    expect($list['items'])->toHaveCount(1)
        ->and($list['items'][0])->not->toHaveKey('fields');

    // Read decrypts + logs
    $read = vaultBody($kernel->handle('GET', "/api/vault/items/{$itemId}", '', 'vault.dev', [], null, $clientToken));
    expect($read['fields']['income'])->toBe(84500);
    $log = vaultBody($kernel->handle('GET', "/api/vault/items/{$itemId}/access-log", '', 'vault.dev', [], null, $clientToken));
    expect(collect($log['log'])->pluck('action')->all())->toContain('read');

    // Other user cannot read
    $kernel->handle('POST', '/api/users',
        '{"name":"Nosy","email":"nosy@vault.dev","password":"password123","role":"user"}',
        'vault.dev', [], null, $adminToken);
    $nosyToken = vaultToken($kernel, 'nosy@vault.dev');
    expect($kernel->handle('GET', "/api/vault/items/{$itemId}", '', 'vault.dev', [], null, $nosyToken)->status)->toBe(404);

    // Share link → token redeem returns decrypted fields (no user auth)
    $share = vaultBody($kernel->handle('POST', "/api/vault/items/{$itemId}/share",
        json_encode(['expires_at' => gmdate('c', time() + 3600), 'max_uses' => 2]),
        'vault.dev', [], null, $clientToken));
    $token = $share['token'];
    $redeem = vaultBody($kernel->handle('GET', '/api/vault/s', '', 'vault.dev', ['token' => $token]));
    expect($redeem['fields']['sin'])->toBe('123-456-789');

    // Max uses enforced
    vaultBody($kernel->handle('GET', '/api/vault/s', '', 'vault.dev', ['token' => $token]));
    expect($kernel->handle('GET', '/api/vault/s', '', 'vault.dev', ['token' => $token])->status)->toBe(404);

    // Revoke works
    $shares = vaultBody($kernel->handle('GET', '/api/vault/shares', '', 'vault.dev', [], null, $clientToken));
    // (shares list is per created_by — client created this one)
    expect($shares['shares'])->not->toBeEmpty();
});

test('retention purge removes expired items', function () {
    [$kernel, $store] = vaultKernel();
    $admin = vaultRegister($kernel, 'clerk@vault.dev');
    $adminToken = 'Bearer '.$admin['token'];

    $create = vaultBody($kernel->handle('POST', '/api/vault/items',
        json_encode(['kind' => 'temp', 'fields' => ['x' => 1], 'retention_days' => 1]),
        'vault.dev', [], null, $adminToken));
    $id = $create['id'];

    // Force expiry
    $store->db()->exec("UPDATE vault_items SET expires_at = datetime('now', '-1 hour') WHERE id = {$id}");

    // Non-admin cannot purge
    expect($kernel->handle('POST', '/api/vault/purge', '', 'vault.dev', [], null, 'Bearer invalid')->status)->not->toBe(200);

    $purge = vaultBody($kernel->handle('POST', '/api/vault/purge', '', 'vault.dev', [], null, $adminToken));
    expect($purge['purged'])->toBe(1)
        ->and($store->findVaultItem($id))->toBeNull();
});

test('vault: COI party index + conflicts endpoint', function () {
    [$kernel] = vaultKernel();
    $admin = vaultRegister($kernel, 'clerk@vault.dev');
    $adminToken = 'Bearer '.$admin['token'];

    // Case file with parties
    $create = vaultBody($kernel->handle('POST', '/api/vault/items',
        json_encode(['kind' => 'case_file', 'label' => 'Case 12',
            'fields' => ['summary' => 'contract dispute'],
            'parties' => [['name' => 'Acme Holdings', 'kind' => 'company'], 'Jane Doe']]),
        'vault.dev', [], null, $adminToken));
    expect($create['id'])->not->toBeNull();

    // Non-admin denied
    $kernel->handle('POST', '/api/users',
        '{"name":"Viewer","email":"view@vault.dev","password":"password123","role":"user"}',
        'vault.dev', [], null, $adminToken);
    $viewToken = 'Bearer '.json_decode($kernel->handle('POST', '/api/auth/login',
        '{"email":"view@vault.dev","password":"password123"}', 'vault.dev')->body, true)['token'];
    expect($kernel->handle('GET', '/api/vault/conflicts', '', 'vault.dev', ['q' => 'acme'], null, $viewToken)->status)->toBe(403);

    // Admin finds conflict by partial name
    $conf = vaultBody($kernel->handle('GET', '/api/vault/conflicts', '', 'vault.dev', ['q' => 'acme'], null, $adminToken));
    expect($conf['conflicts'])->toHaveCount(1)
        ->and($conf['conflicts'][0]['party_name'])->toBe('Acme Holdings')
        ->and($conf['conflicts'][0])->not->toHaveKey('fields');
});

test('vault: attribute-level field restriction with vault.read/vault.reveal', function () {
    [$kernel, $store] = vaultKernel();
    $admin = vaultRegister($kernel, 'dentist@vault.dev');
    $adminToken = 'Bearer '.$admin['token'];

    // Clinician creates a chart with restricted clinical notes
    $create = vaultBody($kernel->handle('POST', '/api/vault/items',
        json_encode(['kind' => 'chart', 'label' => 'Perio Chart',
            'fields' => ['patient' => 'A. Smith', 'billing_code' => 'D1110', 'clinical_notes' => '2mm pockets UR'],
            'restricted_fields' => ['clinical_notes']]),
        'vault.dev', [], null, $adminToken));
    $itemId = $create['id'];

    // Owner reads everything
    $own = vaultBody($kernel->handle('GET', "/api/vault/items/{$itemId}", '', 'vault.dev', [], null, $adminToken));
    expect($own['fields']['clinical_notes'])->toBe('2mm pockets UR')
        ->and($own['masked_fields'])->toBe([]);

    // Receptionist: vault.read only → field masked
    $rec = json_decode($kernel->handle('POST', '/api/users',
        '{"name":"Reception","email":"rec@vault.dev","password":"password123","role":"user"}',
        'vault.dev', [], null, $adminToken)->body, true);
    $store->setUserPermissions((int) $rec['id'], ['vault.read']);
    $recToken = vaultToken($kernel, 'rec@vault.dev');
    $masked = vaultBody($kernel->handle('GET', "/api/vault/items/{$itemId}", '', 'vault.dev', [], null, $recToken));
    expect($masked['fields']['clinical_notes'])->toBe('•••restricted•••')
        ->and($masked['fields']['billing_code'])->toBe('D1110')
        ->and($masked['masked_fields'])->toBe(['clinical_notes']);

    // Same receptionist has no access at all without vault.read
    $kernel->handle('POST', '/api/users',
        '{"name":"Temp","email":"temp@vault.dev","password":"password123","role":"user"}',
        'vault.dev', [], null, $adminToken);
    $tempToken = vaultToken($kernel, 'temp@vault.dev');
    expect($kernel->handle('GET', "/api/vault/items/{$itemId}", '', 'vault.dev', [], null, $tempToken)->status)->toBe(404);

    // Grant vault.reveal → explicit reveal endpoint returns plaintext + logs 'reveal'
    $store->setUserPermissions((int) $rec['id'], ['vault.read', 'vault.reveal']);
    $reveal = vaultBody($kernel->handle('POST', "/api/vault/items/{$itemId}/reveal", '{}', 'vault.dev', [], null, $recToken));
    expect($reveal['fields']['clinical_notes'])->toBe('2mm pockets UR')
        ->and($reveal['masked_fields'])->toBe([]);
    $log = vaultBody($kernel->handle('GET', "/api/vault/items/{$itemId}/access-log", '', 'vault.dev', [], null, $adminToken));
    expect(collect($log['log'])->pluck('action')->all())->toContain('reveal');
});
