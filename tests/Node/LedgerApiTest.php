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
use Trellis\Node\Api\GeoApi;
use Trellis\Node\Api\GovernanceApi;
use Trellis\Node\Api\LedgerApi;
use Trellis\Node\Api\MediaApi;
use Trellis\Node\Api\MessagingApi;
use Trellis\Node\Api\MusicApi;
use Trellis\Node\Api\ObservabilityApi;
use Trellis\Node\Api\ReputationApi;
use Trellis\Node\Api\SchedulingApi;
use Trellis\Node\Api\SearchApi;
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

function ledgerKernel(): array
{
    $pid = getmypid();
    @unlink(sys_get_temp_dir()."/trellis-node-ledger-test-{$pid}.sqlite");
    $storage = sys_get_temp_dir()."/trellis-node-ledger-site-{$pid}";
    @mkdir($storage.'/site-definitions', 0777, true);
    file_put_contents($storage.'/site-definitions/ledger.test.json', json_encode([
        'site' => ['title' => 'Ledger Site'],
        'pages' => [['id' => 'home', 'title' => 'Home']],
        'sections' => [['id' => 'hero', 'type' => 'hero']],
    ]));

    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'ledger-node',
        signingKey: 'shared-signing-key',
        address: 'http://ledger.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: $storage,
    );
    $store = new ContentStore(sys_get_temp_dir()."/trellis-node-ledger-test-{$pid}.sqlite");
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
        new GeoApi($store),
        new SearchApi($store),
        new CapabilitiesApi($store),
        new LedgerApi($store),
    );

    return [$kernel, $store];
}

function ledgerBody($response): array
{
    return json_decode($response->body, true);
}

test('ledger: balanced entries post, imbalance rejected, reversal works, trial balance holds', function () {
    [$kernel, $store] = ledgerKernel();

    $reg = $kernel->handle('POST', '/api/auth/register',
        '{"name":"Treasurer","email":"treasurer@ledger.dev","password":"password123"}', 'ledger.dev');
    $adminToken = 'Bearer '.json_decode($reg->body, true)['token'];

    $kernel->handle('POST', '/api/users',
        '{"name":"Viewer","email":"viewer@ledger.dev","password":"password123","role":"user"}',
        'ledger.dev', [], null, $adminToken);
    $userToken = 'Bearer '.json_decode(
        $kernel->handle('POST', '/api/auth/login',
            '{"email":"viewer@ledger.dev","password":"password123"}', 'ledger.dev')->body, true)['token'];

    // Non-admin blocked
    expect($kernel->handle('GET', '/api/admin/ledger/accounts', '', 'ledger.dev', [], null, $userToken)->status)->toBe(403);

    // Chart of accounts
    foreach ([
        ['1000', 'Cash', 'asset'],
        ['1100', 'Loans Receivable', 'asset'],
        ['2000', 'Member Shares', 'equity'],
        ['3000', 'Interest Income', 'income'],
        ['4000', 'Loan Loss Expense', 'expense'],
    ] as [$code, $name, $type]) {
        expect($kernel->handle('POST', '/api/admin/ledger/accounts',
            json_encode(['code' => $code, 'name' => $name, 'type' => $type]),
            'ledger.dev', [], null, $adminToken)->status)->toBe(201);
    }

    // Disburse a $10,000 loan: DR Loans Receivable / CR Cash
    $entry = ledgerBody($kernel->handle('POST', '/api/admin/ledger/entries', json_encode([
        'memo' => 'Loan disbursement #1',
        'ref_type' => 'loan',
        'ref_id' => 'LN-001',
        'lines' => [
            ['account_code' => '1100', 'debit_cents' => 1000000],
            ['account_code' => '1000', 'credit_cents' => 1000000],
        ],
    ]), 'ledger.dev', [], null, $adminToken));
    expect($entry['id'])->toBeInt()->and($entry['lines'])->toHaveCount(2);

    // Imbalance rejected
    expect($kernel->handle('POST', '/api/admin/ledger/entries', json_encode([
        'memo' => 'bad',
        'lines' => [
            ['account_code' => '1100', 'debit_cents' => 100],
            ['account_code' => '1000', 'credit_cents' => 99],
        ],
    ]), 'ledger.dev', [], null, $adminToken)->status)->toBe(422);

    // Single-sided line rejected
    expect($kernel->handle('POST', '/api/admin/ledger/entries', json_encode([
        'memo' => 'bad2',
        'lines' => [
            ['account_code' => '1100', 'debit_cents' => 100, 'credit_cents' => 100],
            ['account_code' => '1000', 'credit_cents' => 100],
        ],
    ]), 'ledger.dev', [], null, $adminToken)->status)->toBe(422);

    // Interest payment received: DR Cash $500 / CR Interest Income $500
    ledgerBody($kernel->handle('POST', '/api/admin/ledger/entries', json_encode([
        'memo' => 'Interest payment LN-001',
        'ref_type' => 'loan_payment',
        'ref_id' => 'LN-001-P1',
        'lines' => [
            ['account_code' => '1000', 'debit_cents' => 50000],
            ['account_code' => '3000', 'credit_cents' => 50000],
        ],
    ]), 'ledger.dev', [], null, $adminToken));

    // Trial balance must balance
    $tb = ledgerBody($kernel->handle('GET', '/api/admin/ledger/trial-balance', '', 'ledger.dev', [], null, $adminToken));
    expect($tb['balanced'])->toBeTrue()
        ->and($tb['total_debits_cents'])->toBe($tb['total_credits_cents']);

    // Balances: Cash = -1000000+50000 debit-normal → -950000? cash debits 50000 credits 1000000 → -950000 (overdrawn, fine for test)
    // Loans Receivable = +1000000
    $lr = ledgerBody($kernel->handle('GET', '/api/admin/ledger/accounts/2/balance', '', 'ledger.dev', [], null, $adminToken));
    expect($lr['balance_cents'])->toBe(1000000);

    // Reverse the disbursement
    $rev = ledgerBody($kernel->handle('POST', "/api/admin/ledger/entries/{$entry['id']}/reverse",
        '{}', 'ledger.dev', [], null, $adminToken));
    expect($rev['reversing_entry_id'])->toBe($entry['id']);

    // After reversal LR balance = 0
    $lr2 = ledgerBody($kernel->handle('GET', '/api/admin/ledger/accounts/2/balance', '', 'ledger.dev', [], null, $adminToken));
    expect($lr2['balance_cents'])->toBe(0);

    // Entries by ref
    $byRef = ledgerBody($kernel->handle('GET', '/api/admin/ledger/entries', '',
        'ledger.dev', ['ref_type' => 'loan', 'ref_id' => 'LN-001'], null, $adminToken));
    expect($byRef['entries'])->toHaveCount(1);
});

test('amortization: exact-cent schedule sums to principal, zero-rate works', function () {
    [$kernel] = ledgerKernel();
    $reg = $kernel->handle('POST', '/api/auth/register',
        '{"name":"Dir","email":"dir@fund.dev","password":"password123"}', 'ledger.dev');
    $adminToken = 'Bearer '.json_decode($reg->body, true)['token'];

    $bad = $kernel->handle('GET', '/api/admin/ledger/amortize', '', 'ledger.dev',
        ['principal_cents' => 0, 'apr_percent' => 5, 'term_months' => 12], null, $adminToken);
    expect($bad->status)->toBe(422);

    // $10,000 @ 6% APR, 12 months
    $r = ledgerBody($kernel->handle('GET', '/api/admin/ledger/amortize', '', 'ledger.dev',
        ['principal_cents' => 1000000, 'apr_percent' => 6, 'term_months' => 12], null, $adminToken));
    expect($r['schedule'])->toHaveCount(12)
        ->and($r['final_balance_cents'])->toBe(0)
        ->and($r['monthly_payment_cents'])->toBeGreaterThan(0);
    // Exactness: sum of principal portions == original principal
    $sumPrincipal = array_sum(array_column($r['schedule'], 'principal_cents'));
    $sumInterest = array_sum(array_column($r['schedule'], 'interest_cents'));
    expect($sumPrincipal)->toBe(1000000)
        ->and($r['total_interest_cents'])->toBe($sumInterest)
        ->and($r['total_paid_cents'])->toBe(1000000 + $sumInterest);
    // Payment consistency: every period's payment = principal + interest parts
    foreach ($r['schedule'] as $row) {
        expect($row['payment_cents'])->toBe($row['principal_cents'] + $row['interest_cents']);
    }

    // Zero APR: equal split, last period absorbs remainder
    $z = ledgerBody($kernel->handle('GET', '/api/admin/ledger/amortize', '', 'ledger.dev',
        ['principal_cents' => 100001, 'apr_percent' => 0, 'term_months' => 3], null, $adminToken));
    expect(array_sum(array_column($z['schedule'], 'principal_cents')))->toBe(100001)
        ->and(array_sum(array_column($z['schedule'], 'interest_cents')))->toBe(0);
});
