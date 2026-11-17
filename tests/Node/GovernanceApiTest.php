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
use Trellis\Node\Site\SiteConfigStore;

function govKernel(): array
{
    @unlink(sys_get_temp_dir().'/trellis-node-gov-test-'.getmypid().'.sqlite');
    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'gov-node',
        signingKey: 'shared-signing-key',
        address: 'http://sched.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: sys_get_temp_dir().'/trellis-node-gov-site-'.getmypid(),
    );
    $store = new ContentStore(sys_get_temp_dir().'/trellis-node-gov-test-'.getmypid().'.sqlite');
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
    );

    return [$kernel, $store];
}

function govRegister(Kernel $kernel, string $email): array
{
    $response = $kernel->handle('POST', '/api/auth/register',
        json_encode(['name' => ucfirst(explode('@', $email)[0]), 'email' => $email, 'password' => 'password123']),
        'gov.dev');

    return json_decode($response->body, true);
}

function govToken(Kernel $kernel, string $email): string
{
    $login = $kernel->handle('POST', '/api/auth/login',
        json_encode(['email' => $email, 'password' => 'password123']), 'gov.dev');

    return 'Bearer '.json_decode($login->body, true)['token'];
}

function govBody($response): array
{
    return json_decode($response->body, true) ?? [];
}

test('ballot lifecycle: create, vote, revise, retract, quorum close', function () {
    [$kernel] = govKernel();
    $admin = govRegister($kernel, 'mayor@gov.dev');
    $adminToken = 'Bearer '.$admin['token'];
    $kernel->handle('POST', '/api/users',
        '{"name":"A","email":"a@gov.dev","password":"password123","role":"user"}',
        'gov.dev', [], null, $adminToken);
    $kernel->handle('POST', '/api/users',
        '{"name":"B","email":"b@gov.dev","password":"password123","role":"user"}',
        'gov.dev', [], null, $adminToken);
    $tokenA = govToken($kernel, 'a@gov.dev');
    $tokenB = govToken($kernel, 'b@gov.dev');

    // Non-admin cannot create
    expect($kernel->handle('POST', '/api/governance/ballots',
        '{"title":"X","options":["a","b"]}', 'gov.dev', [], null, $tokenA)->status)->toBe(403);

    // Admin creates ballot with quorum 2
    $create = govBody($kernel->handle('POST', '/api/governance/ballots',
        json_encode(['title' => 'Approve budget', 'options' => ['yes', 'no', 'abstain'], 'quorum' => 2]),
        'gov.dev', [], null, $adminToken));
    $ballot = $create['ballot'];
    expect($ballot['status'])->toBe('open')
        ->and($ballot['options'])->toHaveCount(3);
    $bid = $ballot['id'];

    // A votes yes, revises to no
    $v1 = govBody($kernel->handle('POST', "/api/governance/ballots/{$bid}/vote",
        '{"option":"yes"}', 'gov.dev', [], null, $tokenA));
    expect($v1['ballot']['my_vote'])->toBe('yes');
    $v2 = govBody($kernel->handle('POST', "/api/governance/ballots/{$bid}/vote",
        '{"option":"no"}', 'gov.dev', [], null, $tokenA));
    expect($v2['ballot']['tally'])->toBe(['no' => 1]);

    // Invalid option rejected
    expect($kernel->handle('POST', "/api/governance/ballots/{$bid}/vote",
        '{"option":"maybe"}', 'gov.dev', [], null, $tokenB)->status)->toBe(422);

    // B votes no → quorum met, 2-0 → carried with winner 'no'
    govBody($kernel->handle('POST', "/api/governance/ballots/{$bid}/vote",
        '{"option":"no"}', 'gov.dev', [], null, $tokenB));
    $closed = govBody($kernel->handle('POST', "/api/governance/ballots/{$bid}/close", '', 'gov.dev', [], null, $adminToken));
    expect($closed['ballot']['status'])->toBe('carried')
        ->and($closed['ballot']['results']['winner'])->toBe('no');

    // Closed ballot rejects votes
    expect($kernel->handle('POST', "/api/governance/ballots/{$bid}/vote",
        '{"option":"yes"}', 'gov.dev', [], null, $tokenA)->status)->toBe(403);
});

test('quorum failure and winner resolution', function () {
    [$kernel] = govKernel();
    $admin = govRegister($kernel, 'mayor@gov.dev');
    $adminToken = 'Bearer '.$admin['token'];
    $kernel->handle('POST', '/api/users',
        '{"name":"A","email":"a@gov.dev","password":"password123","role":"user"}',
        'gov.dev', [], null, $adminToken);
    $tokenA = govToken($kernel, 'a@gov.dev');

    // Quorum 3, only 1 voter → failed_quorum
    $b1 = govBody($kernel->handle('POST', '/api/governance/ballots',
        json_encode(['title' => 'Quorum test', 'options' => ['x', 'y'], 'quorum' => 3]),
        'gov.dev', [], null, $adminToken))['ballot'];
    govBody($kernel->handle('POST', "/api/governance/ballots/{$b1['id']}/vote",
        '{"option":"x"}', 'gov.dev', [], null, $tokenA));
    $c1 = govBody($kernel->handle('POST', "/api/governance/ballots/{$b1['id']}/close", '', 'gov.dev', [], null, $adminToken));
    expect($c1['ballot']['status'])->toBe('failed_quorum');

    // Retract then revote with weight — winner resolved
    $b2 = govBody($kernel->handle('POST', '/api/governance/ballots',
        json_encode(['title' => 'Weight test', 'options' => ['x', 'y'], 'quorum' => 1]),
        'gov.dev', [], null, $adminToken))['ballot'];
    govBody($kernel->handle('POST', "/api/governance/ballots/{$b2['id']}/vote",
        '{"option":"x","weight":3}', 'gov.dev', [], null, $tokenA));
    $c2 = govBody($kernel->handle('POST', "/api/governance/ballots/{$b2['id']}/close", '', 'gov.dev', [], null, $adminToken));
    expect($c2['ballot']['status'])->toBe('carried')
        ->and($c2['ballot']['results']['winner'])->toBe('x');
});

test('proxy delegation adds vote weight; scorecards blind until close', function () {
    [$kernel] = govKernel();
    $admin = govRegister($kernel, 'admin2@gov.dev'); // first = admin
    $adminToken = 'Bearer '.$admin['token'];

    $kernel->handle('POST', '/api/users',
        '{"name":"Alice","email":"alice@gov.dev","password":"password123","role":"user"}',
        'gov.dev', [], null, $adminToken);
    $kernel->handle('POST', '/api/users',
        '{"name":"Bob","email":"bob@gov.dev","password":"password123","role":"user"}',
        'gov.dev', [], null, $adminToken);
    $aliceToken = 'Bearer '.json_decode($kernel->handle('POST', '/api/auth/login',
        '{"email":"alice@gov.dev","password":"password123"}', 'gov.dev')->body, true)['token'];
    $bobToken = 'Bearer '.json_decode($kernel->handle('POST', '/api/auth/login',
        '{"email":"bob@gov.dev","password":"password123"}', 'gov.dev')->body, true)['token'];

    // Ballot
    $ballot = govBody($kernel->handle('POST', '/api/governance/ballots',
        '{"title":"Fund the tool library","options":["yes","no"],"quorum":1}',
        'gov.dev', [], null, $adminToken));
    $bid = $ballot['ballot']['id'];

    // Alice delegates to Bob; Bob votes → weight 2 (self + delegation)
    govBody($kernel->handle('POST', "/api/governance/ballots/{$bid}/proxy",
        '{"proxy_email":"bob@gov.dev"}', 'gov.dev', [], null, $aliceToken));
    $voted = govBody($kernel->handle('POST', "/api/governance/ballots/{$bid}/vote",
        '{"option":"yes"}', 'gov.dev', [], null, $bobToken));
    $closedBallot = govBody($kernel->handle('POST', "/api/governance/ballots/{$bid}/close",
        '', 'gov.dev', [], null, $adminToken));
    // Bob's vote carries weight 2 (self + Alice's delegation)
    expect($closedBallot['ballot']['results']['tally']['yes'])->toBe(2);

    // Scorecard: criteria + blind entries
    $card = govBody($kernel->handle('POST', '/api/governance/scorecards',
        json_encode(['title' => 'Festival artist jury',
            'criteria' => [['key' => 'craft', 'weight' => 2], ['key' => 'fit', 'weight' => 1]]]),
        'gov.dev', [], null, $adminToken));
    $cid = $card['scorecard']['id'];

    $kernel->handle('POST', "/api/governance/scorecards/{$cid}/entries",
        '{"submission_ref":"app-001","scores":{"craft":9,"fit":7}}',
        'gov.dev', [], null, $adminToken);
    $kernel->handle('POST', "/api/governance/scorecards/{$cid}/entries",
        '{"submission_ref":"app-001","scores":{"craft":8,"fit":8}}',
        'gov.dev', [], null, $aliceToken);

    // Open card: results blind (no reviewer ids)
    $open = govBody($kernel->handle('GET', "/api/governance/scorecards/{$cid}", '', 'gov.dev'));
    $entries = $open['scorecard']['results_view'][0]['scores'];
    expect($entries[0])->not->toHaveKey('reviewer_id');
    // weighted aggregate: craft (9*2+8*2)/4=8.5, fit (7+8)/2=7.5
    expect($open['scorecard']['results_view'][0]['aggregate']['craft'])->toBe(8.5);

    // Invalid criterion rejected
    expect($kernel->handle('POST', "/api/governance/scorecards/{$cid}/entries",
        '{"submission_ref":"app-002","scores":{"bogus":5}}',
        'gov.dev', [], null, $aliceToken)->status)->toBe(422);

    // Close → deanonymized results stored
    $closed = govBody($kernel->handle('POST', "/api/governance/scorecards/{$cid}/close",
        '', 'gov.dev', [], null, $adminToken));
    expect($closed['scorecard']['status'])->toBe('closed');
    expect($closed['scorecard']['results']['submissions'])->toHaveCount(1);
});
