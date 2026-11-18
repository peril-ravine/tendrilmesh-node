<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use Trellis\Node\Api\BookingApi;
use Trellis\Node\Api\CommerceApi;
use Trellis\Node\Api\CommunityApi;
use Trellis\Node\Api\DashboardApi;
use Trellis\Node\Api\DiagnosticsApi;
use Trellis\Node\Api\DigitalCommonsApi;
use Trellis\Node\Api\EventsApi;
use Trellis\Node\Api\MessagingApi;
use Trellis\Node\Api\MusicApi;
use Trellis\Node\Api\ObservabilityApi;
use Trellis\Node\Api\ReputationApi;
use Trellis\Node\Api\SeriesApi;
use Trellis\Node\Api\SiteAdminApi;
use Trellis\Node\Api\SocialApi;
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

function wfKernel(): array
{
    @unlink(sys_get_temp_dir().'/trellis-node-wf-test-'.getmypid().'.sqlite');
    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'wf-node',
        signingKey: 'shared-signing-key',
        address: 'http://wf.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: sys_get_temp_dir().'/trellis-node-wf-site-'.getmypid(),
    );
    $store = new ContentStore(sys_get_temp_dir().'/trellis-node-wf-test-'.getmypid().'.sqlite');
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
    );

    return [$kernel, $store];
}

function wfRegister(Kernel $kernel, string $email): array
{
    $response = $kernel->handle('POST', '/api/auth/register',
        json_encode(['name' => ucfirst(explode('@', $email)[0]), 'email' => $email, 'password' => 'password123']),
        'wf.dev');

    return json_decode($response->body, true);
}

function wfDefinition(): array
{
    return [
        'key' => 'editorial',
        'name' => 'Editorial Pipeline',
        'definition' => [
            'stages' => [
                ['key' => 'pitch', 'label' => 'Pitch'],
                ['key' => 'draft', 'label' => 'Draft', 'required_permission' => 'contributor'],
                ['key' => 'factcheck', 'label' => 'Fact-Check', 'required_permission' => 'fact_checker'],
                ['key' => 'published', 'label' => 'Published', 'terminal' => true],
            ],
            'transitions' => [
                ['from' => 'pitch', 'to' => 'draft'],
                ['from' => 'draft', 'to' => 'factcheck'],
                ['from' => 'factcheck', 'to' => 'published'],
                ['from' => 'factcheck', 'to' => 'draft', 'note' => 'returned'],
            ],
        ],
    ];
}

test('workflow definitions require admin and validate shape', function () {
    [$kernel] = wfKernel();
    $user = wfRegister($kernel, 'writer@wf.dev'); // first user = admin actually
    $token = 'Bearer '.$user['token'];

    // Non-admin rejection: create a second user and demote? First user is
    // admin; register a second user (role user) via admin API.
    $create = $kernel->handle('POST', '/api/users',
        '{"name":"Writer","email":"w2@wf.dev","password":"password123","role":"user"}',
        'wf.dev', [], null, $token);
    $writerId = json_decode($create->body, true)['id'];
    $writerLogin = $kernel->handle('POST', '/api/auth/login',
        '{"email":"w2@wf.dev","password":"password123"}', 'wf.dev');
    $writerToken = 'Bearer '.json_decode($writerLogin->body, true)['token'];

    // Non-admin cannot create definitions
    $deny = $kernel->handle('POST', '/api/workflows',
        json_encode(wfDefinition()), 'wf.dev', [], null, $writerToken);
    expect($deny->status)->toBe(403);

    // Admin creates definition
    $ok = $kernel->handle('POST', '/api/workflows',
        json_encode(wfDefinition()), 'wf.dev', [], null, $token);
    expect($ok->status)->toBe(200);

    // Invalid: fewer than two stages
    $bad = $kernel->handle('POST', '/api/workflows',
        json_encode(['key' => 'bad', 'name' => 'Bad', 'definition' => ['stages' => [['key' => 'only']]]]),
        'wf.dev', [], null, $token);
    expect($bad->status)->toBe(422);

    // List
    $list = json_decode($kernel->handle('GET', '/api/workflows', '', 'wf.dev', [], null, $token)->body, true);
    expect($list['workflows'])->toHaveCount(1)
        ->and($list['workflows'][0]['key'])->toBe('editorial');
});

test('instances follow gated transitions with audit trail', function () {
    [$kernel, $store] = wfKernel();
    $admin = wfRegister($kernel, 'root@wf.dev');
    $adminToken = 'Bearer '.$admin['token'];
    $adminId = $admin['user']['id'];

    $kernel->handle('POST', '/api/workflows', json_encode(wfDefinition()), 'wf.dev', [], null, $adminToken);

    // Second user gets 'contributor' permission
    $kernel->handle('POST', '/api/users',
        '{"name":"Writer","email":"writer@wf.dev","password":"password123","role":"user"}',
        'wf.dev', [], null, $adminToken);
    $writerLogin = $kernel->handle('POST', '/api/auth/login',
        '{"email":"writer@wf.dev","password":"password123"}', 'wf.dev');
    $writerToken = 'Bearer '.json_decode($writerLogin->body, true)['token'];
    $writerId = json_decode($writerLogin->body, true)['user']['id'];
    $kernel->handle('PUT', "/api/users/{$writerId}/permissions",
        '{"permissions":["contributor"]}', 'wf.dev', [], null, $adminToken);

    // Writer starts an instance (pitch is ungated)
    $start = $kernel->handle('POST', '/api/workflows/instances',
        json_encode(['workflow' => 'editorial', 'subject_type' => 'article', 'subject_id' => '42', 'data' => ['title' => 'Watershed']]),
        'wf.dev', [], null, $writerToken);
    $inst = json_decode($start->body, true);
    expect($start->status)->toBe(200)->and($inst['current_stage'])->toBe('pitch');

    // pitch → draft allowed (no gate on target? draft requires contributor — writer has it)
    $t1 = $kernel->handle('POST', "/api/workflows/instances/{$inst['id']}/transition",
        '{"to":"draft"}', 'wf.dev', [], null, $writerToken);
    expect($t1->status)->toBe(200);

    // draft → factcheck blocked (writer lacks fact_checker)
    $t2 = $kernel->handle('POST', "/api/workflows/instances/{$inst['id']}/transition",
        '{"to":"factcheck"}', 'wf.dev', [], null, $writerToken);
    expect($t2->status)->toBe(403);

    // Illegal jump blocked
    $t3 = $kernel->handle('POST', "/api/workflows/instances/{$inst['id']}/transition",
        '{"to":"published"}', 'wf.dev', [], null, $adminToken);
    expect($t3->status)->toBe(409);

    // Admin (fact_checker not needed — admin bypass) advances to factcheck
    $t4 = $kernel->handle('POST', "/api/workflows/instances/{$inst['id']}/transition",
        '{"to":"factcheck","note":"ready for check"}', 'wf.dev', [], null, $adminToken);
    expect($t4->status)->toBe(200)
        ->and(json_decode($t4->body, true)['current_stage'])->toBe('factcheck');

    // factcheck → draft return path
    $t5 = $kernel->handle('POST', "/api/workflows/instances/{$inst['id']}/transition",
        '{"to":"draft","note":"needs sources"}', 'wf.dev', [], null, $adminToken);
    expect($t5->status)->toBe(200);

    // Audit trail records every move
    $detail = json_decode($kernel->handle('GET', "/api/workflows/instances/{$inst['id']}", '', 'wf.dev', [], null, $adminToken)->body, true);
    $transitions = array_column($detail['transitions'], 'to_stage');
    expect($transitions)->toBe(['pitch', 'draft', 'factcheck', 'draft']);
    expect($detail['workflow'])->toBe('editorial');
});

test('terminal stage completes instance and freezes transitions', function () {
    [$kernel, $store] = wfKernel();
    $admin = wfRegister($kernel, 'root@wf.dev');
    $adminToken = 'Bearer '.$admin['token'];
    $kernel->handle('POST', '/api/workflows', json_encode(wfDefinition()), 'wf.dev', [], null, $adminToken);

    $start = $kernel->handle('POST', '/api/workflows/instances',
        json_encode(['workflow' => 'editorial']), 'wf.dev', [], null, $adminToken);
    $inst = json_decode($start->body, true);

    // Walk to completion: draft → factcheck → published
    foreach (['draft', 'factcheck', 'published'] as $stage) {
        $res = $kernel->handle('POST', "/api/workflows/instances/{$inst['id']}/transition",
            json_encode(['to' => $stage]), 'wf.dev', [], null, $adminToken);
        expect($res->status)->toBe(200);
    }
    $done = json_decode($kernel->handle('GET', "/api/workflows/instances/{$inst['id']}", '', 'wf.dev', [], null, $adminToken)->body, true);
    expect($done['status'])->toBe('completed')
        ->and($done['current_stage'])->toBe('published');

    // No further transitions or data patches
    expect($kernel->handle('POST', "/api/workflows/instances/{$inst['id']}/transition",
        '{"to":"draft"}', 'wf.dev', [], null, $adminToken)->status)->toBe(409)
        ->and($kernel->handle('PATCH', "/api/workflows/instances/{$inst['id']}/data",
            '{"data":{"x":1}}', 'wf.dev', [], null, $adminToken)->status)->toBe(409);
});

test('data patch merges and instance filters work', function () {
    [$kernel] = wfKernel();
    $admin = wfRegister($kernel, 'root@wf.dev');
    $adminToken = 'Bearer '.$admin['token'];
    $kernel->handle('POST', '/api/workflows', json_encode(wfDefinition()), 'wf.dev', [], null, $adminToken);

    $start = $kernel->handle('POST', '/api/workflows/instances',
        json_encode(['workflow' => 'editorial', 'subject_type' => 'article', 'data' => ['a' => 1]]),
        'wf.dev', [], null, $adminToken);
    $inst = json_decode($start->body, true);

    $patch = $kernel->handle('PATCH', "/api/workflows/instances/{$inst['id']}/data",
        '{"data":{"b":2}}', 'wf.dev', [], null, $adminToken);
    expect(json_decode($patch->body, true)['data'])->toBe(['a' => 1, 'b' => 2]);

    $filtered = json_decode($kernel->handle('GET', '/api/workflows/instances', '', 'wf.dev',
        ['subject_type' => 'article'], null, $adminToken)->body, true);
    expect($filtered['instances'])->toHaveCount(1);

    // Unauthenticated rejected
    expect($kernel->handle('GET', '/api/workflows', '', 'wf.dev')->status)->toBe(401);
});

test('board endpoint returns pipelines with actor-filtered targets', function () {
    [$kernel] = wfKernel();
    $admin = wfRegister($kernel, 'root@wf.dev');
    $adminToken = 'Bearer '.$admin['token'];
    $kernel->handle('POST', '/api/workflows', json_encode(wfDefinition()), 'wf.dev', [], null, $adminToken);

    $start = $kernel->handle('POST', '/api/workflows/instances',
        json_encode(['workflow' => 'editorial', 'subject_type' => 'article', 'subject_id' => '42']),
        'wf.dev', [], null, $adminToken);
    $inst = json_decode($start->body, true);

    $board = json_decode($kernel->handle('GET', '/api/workflows/board', '', 'wf.dev', [], null, $adminToken)->body, true);
    expect($board['board'])->toHaveCount(1);
    $pipe = $board['board'][0];
    expect($pipe['key'])->toBe('editorial')
        ->and($pipe['stages'])->toHaveCount(4);
    expect($pipe['instances'])->toHaveCount(1);
    $row = $pipe['instances'][0];
    expect($row['subject_id'])->toBe('42')
        ->and($row['stage'])->toBe('pitch')
        ->and($row['allowed_targets'])->toBe([['to' => 'draft', 'label' => 'Draft']]);

    // Non-admin without 'contributor' permission sees no target into gated stage
    $create = $kernel->handle('POST', '/api/users',
        '{"name":"Reader","email":"r@wf.dev","password":"password123","role":"user"}',
        'wf.dev', [], null, $adminToken);
    $readerId = json_decode($create->body, true)['id'];
    $login = $kernel->handle('POST', '/api/auth/login',
        '{"email":"r@wf.dev","password":"password123"}', 'wf.dev');
    $readerToken = 'Bearer '.json_decode($login->body, true)['token'];
    $board2 = json_decode($kernel->handle('GET', '/api/workflows/board', '', 'wf.dev', [], null, $readerToken)->body, true);
    expect($board2['board'][0]['instances'][0]['allowed_targets'])->toBe([]);

    // Grant the permission → target appears
    expect($readerId)->not->toBeNull();
    $kernel->handle('PUT', "/api/users/{$readerId}/permissions",
        '{"permissions":["contributor"]}', 'wf.dev', [], null, $adminToken);
    $board3 = json_decode($kernel->handle('GET', '/api/workflows/board', '', 'wf.dev', [], null, $readerToken)->body, true);
    expect($board3['board'][0]['instances'][0]['allowed_targets'])->toBe([['to' => 'draft', 'label' => 'Draft']]);
});

test('temporal FSM: stage timeout auto-transitions via sweep', function () {
    [$kernel] = wfKernel();
    $admin = wfRegister($kernel, 'timer@wf.dev');
    $adminToken = 'Bearer '.$admin['token'];
    $body = fn ($r) => json_decode($r->body, true);

    $kernel->handle('POST', '/api/workflows', json_encode([
        'key' => 'lease', 'name' => 'Lease',
        'definition' => [
            'stages' => [
                ['key' => 'pending', 'label' => 'Pending', 'timeout' => ['after_seconds' => 1, 'to' => 'expired', 'note' => 'auto-expire']],
                ['key' => 'active', 'label' => 'Active'],
                ['key' => 'expired', 'label' => 'Expired', 'terminal' => true],
            ],
            'transitions' => [['from' => 'pending', 'to' => 'active'], ['from' => 'pending', 'to' => 'expired'], ['from' => 'active', 'to' => 'expired']],
        ],
    ]), 'wf.dev', [], null, $adminToken);

    $inst = $body($kernel->handle('POST', '/api/workflows/instances',
        '{"workflow":"lease","subject_type":"lease","subject_id":"L-1"}',
        'wf.dev', [], null, $adminToken));
    $id = $inst['id'];

    $early = $body($kernel->handle('POST', '/api/workflows/sweep', '{}', 'wf.dev', [], null, $adminToken));
    expect($early['swept']['fired'])->toBe(0);

    sleep(2);

    $late = $body($kernel->handle('POST', '/api/workflows/sweep', '{}', 'wf.dev', [], null, $adminToken));
    expect($late['swept']['fired'])->toBe(1)
        ->and($late['swept']['transitions'][0]['to'])->toBe('expired');

    $detail = $body($kernel->handle('GET', "/api/workflows/instances/{$id}", '', 'wf.dev', [], null, $adminToken));
    expect($detail['status'])->toBe('completed')
        ->and($detail['current_stage'])->toBe('expired');
    $last = end($detail['transitions']);
    expect($last['note'])->toContain('timeout')
        ->and($last['actor_id'])->toBeNull();

    $pleb = wfRegister($kernel, 'pleb@wf.dev');
    expect($kernel->handle('POST', '/api/workflows/sweep', '{}', 'wf.dev', [], null,
        'Bearer '.$pleb['token'])->status)->toBe(403);
});
