<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use TendrilMesh\Node\Api\CommunityApi;
use TendrilMesh\Node\Api\DashboardApi;
use TendrilMesh\Node\Api\DigitalCommonsApi;
use TendrilMesh\Node\Api\ObservabilityApi;
use TendrilMesh\Node\Api\ReputationApi;
use TendrilMesh\Node\Api\SiteAdminApi;
use TendrilMesh\Node\Api\VillageApi;
use TendrilMesh\Node\Assets\AssetServer;
use TendrilMesh\Node\Auth\ApiAuth;
use TendrilMesh\Node\Auth\AuthService;
use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Content\ContentMerger;
use TendrilMesh\Node\Content\ContentStore;
use TendrilMesh\Node\Gossip\GossipClient;
use TendrilMesh\Node\Http\Kernel;
use TendrilMesh\Node\Site\SiteConfigStore;
use TendrilMesh\Node\Tests\Support\KernelFactory;

/**
 * Workstream J.2 — Circle restorative cases: consent-gated,
 * facilitator-run, private records. Exercises the full lifecycle
 * plus the privacy and boundary rules from docs/Planning/Circle.md.
 */
function circleKernel(): array
{
    @unlink(sys_get_temp_dir().'/tendrilmesh-node-circle-sqlite-'.getmypid().'.sqlite');
    $storage = sys_get_temp_dir().'/tendrilmesh-node-circle-test-'.getmypid();
    is_dir("{$storage}/site-definitions") or mkdir("{$storage}/site-definitions", 0755, true);
    file_put_contents("{$storage}/site-definitions/thevillage.test.json", json_encode([
        'site' => [
            'title' => 'The Village',
            'domain' => 'thevillage.test',
        ],
        'pages' => [['slug' => 'home', 'route' => '/', 'title' => 'Home', 'sections' => []]],
        'village' => true,
    ]));

    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'village-node',
        signingKey: 'shared-signing-key',
        address: 'http://village.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: $storage,
        defaultSite: 'thevillage.test',
    );
    $store = new ContentStore(sys_get_temp_dir().'/tendrilmesh-node-circle-sqlite-'.getmypid().'.sqlite');
    $store->createUser('System', 'system@thevillage.test', 'x', 'admin');
    $store->kvSet('village_cfg_thevillage-test', json_encode(['hosted' => true]));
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
        new DigitalCommonsApi($store, $config, $sites),
        new CommunityApi($store),
        null, null, null, null, null, null, null, null, null,
        new VillageApi($store, $config, null, null, $sites),
    );

    return [$kernel, $store];
}

function circleCall(Kernel $kernel, string $method, string $path, ?string $body, ?string $token): object
{
    return $kernel->handle($method, $path, $body ?? '', 'thevillage.test', [], null, $token);
}

function circleRegister(Kernel $kernel, string $name, string $email): array
{
    $response = circleCall($kernel, 'POST', '/api/auth/register',
        json_encode(['name' => $name, 'email' => $email, 'password' => 'password123']), null);
    $data = json_decode($response->body, true);

    return ['token' => 'Bearer '.$data['token'], 'user' => $data['user']];
}

function circleBody(object $response): array
{
    return json_decode($response->body, true);
}

/** Provision the village and make $userId a member with $role. */
function circleMakeMember(Kernel $kernel, $store, int $userId, string $role = 'denizen'): void
{
    circleCall($kernel, 'GET', '/api/village/info', null, null); // provision
    $vId = (int) $store->villageBySlug('thevillage-test')['id'];
    $m = $store->joinVillage($vId, $userId);
    $store->setMembershipRole((int) $m['id'], $role);
}

test('circle endpoints 404 on a node without the village flag', function () {
    [$kernel] = KernelFactory::make('plainnode');

    expect($kernel->handle('GET', '/api/village/circle/cases', '', 'plainnode.test')->status)->toBe(404)
        ->and($kernel->handle('POST', '/api/village/circle/cases', '{}', 'plainnode.test')->status)->toBe(404);
});

test('only facilitators may open cases; non-members cannot be parties', function () {
    [$kernel, $store] = circleKernel();
    $facilitator = circleRegister($kernel, 'Facilitator', 'fac@example.com');
    $member = circleRegister($kernel, 'Member', 'member@example.com');
    $outsider = circleRegister($kernel, 'Outsider', 'out@example.com');

    circleMakeMember($kernel, $store, (int) $facilitator['user']['id'], 'mayor');
    circleMakeMember($kernel, $store, (int) $member['user']['id']);
    // $outsider deliberately has no membership.

    // Non-facilitator member cannot open a case.
    $denied = circleCall($kernel, 'POST', '/api/village/circle/cases',
        json_encode(['requester_id' => (int) $member['user']['id']]), $member['token']);
    expect($denied->status)->toBe(403);

    // Non-member cannot be named as a party.
    $badParty = circleCall($kernel, 'POST', '/api/village/circle/cases',
        json_encode(['respondent_id' => (int) $outsider['user']['id']]), $facilitator['token']);
    expect($badParty->status)->toBe(422);

    // Facilitator opens a case naming member + a second member.
    $respondent = circleRegister($kernel, 'Respondent', 'resp@example.com');
    circleMakeMember($kernel, $store, (int) $respondent['user']['id']);
    $created = circleCall($kernel, 'POST', '/api/village/circle/cases', json_encode([
        'requester_id' => (int) $member['user']['id'],
        'respondent_id' => (int) $respondent['user']['id'],
        'summary' => 'Fence dispute',
    ]), $facilitator['token']);
    expect($created->status)->toBe(201);
    $case = circleBody($created)['case'];
    expect($case['status'])->toBe('screening')
        ->and($case['facilitator_id'])->toBe((int) $facilitator['user']['id']);
});

test('full lifecycle: screen, consent, agreements, followup, close', function () {
    [$kernel, $store] = circleKernel();
    $facilitator = circleRegister($kernel, 'Facilitator', 'fac@example.com');
    $requester = circleRegister($kernel, 'Requester', 'req@example.com');
    $respondent = circleRegister($kernel, 'Respondent', 'resp@example.com');
    $bystander = circleRegister($kernel, 'Bystander', 'by@example.com');

    circleMakeMember($kernel, $store, (int) $facilitator['user']['id'], 'mayor');
    circleMakeMember($kernel, $store, (int) $requester['user']['id']);
    circleMakeMember($kernel, $store, (int) $respondent['user']['id']);
    circleMakeMember($kernel, $store, (int) $bystander['user']['id']);

    $created = circleCall($kernel, 'POST', '/api/village/circle/cases', json_encode([
        'requester_id' => (int) $requester['user']['id'],
        'respondent_id' => (int) $respondent['user']['id'],
    ]), $facilitator['token']);
    $caseId = (int) circleBody($created)['case']['id'];

    // Privacy: a community member who isn't a party gets 404, not 403.
    $hidden = circleCall($kernel, 'GET', "/api/village/circle/cases/{$caseId}", null, $bystander['token']);
    expect($hidden->status)->toBe(404);

    // Facilitator screens as suitable → consent stage.
    $screened = circleCall($kernel, 'POST', "/api/village/circle/cases/{$caseId}/screen",
        json_encode(['suitable' => true]), $facilitator['token']);
    expect(circleBody($screened)['case']['status'])->toBe('consent');

    // Parties consent → active once both have.
    circleCall($kernel, 'POST', "/api/village/circle/cases/{$caseId}/consent",
        json_encode(['consent' => true]), $requester['token']);
    $mid = circleBody(circleCall($kernel, 'GET', "/api/village/circle/cases/{$caseId}", null, $respondent['token']))['case'];
    expect($mid['status'])->toBe('consent');
    circleCall($kernel, 'POST', "/api/village/circle/cases/{$caseId}/consent",
        json_encode(['consent' => true]), $respondent['token']);
    $active = circleBody(circleCall($kernel, 'GET', "/api/village/circle/cases/{$caseId}", null, $facilitator['token']))['case'];
    expect($active['status'])->toBe('active');

    // Agreements + session log.
    circleCall($kernel, 'POST', "/api/village/circle/cases/{$caseId}/agreements", json_encode([
        'agreements' => [['text' => 'Repair the fence by Friday', 'owner_user_id' => (int) $respondent['user']['id']]],
    ]), $facilitator['token']);
    circleCall($kernel, 'POST', "/api/village/circle/cases/{$caseId}/session",
        json_encode(['note' => 'Both parties heard; agreement reached.']), $facilitator['token']);

    // Follow-up marks an agreement kept, moves to followup.
    circleCall($kernel, 'POST', "/api/village/circle/cases/{$caseId}/followup", json_encode([
        'agreement_index' => 0, 'state' => 'kept', 'note' => 'Fence repaired.',
    ]), $facilitator['token']);

    // Close with outcome.
    $closed = circleCall($kernel, 'POST', "/api/village/circle/cases/{$caseId}/close",
        json_encode(['outcome' => 'repaired']), $facilitator['token']);
    $final = circleBody($closed)['case'];
    expect($final['status'])->toBe('closed')
        ->and($final['outcome'])->toBe('repaired')
        ->and($final['closed_at'])->not->toBeNull()
        ->and($final['agreements'][0]['state'])->toBe('kept');

    // /mine shows the case to both parties.
    $mine = circleBody(circleCall($kernel, 'GET', '/api/village/circle/mine', null, $requester['token']));
    expect(array_column($mine['cases'], 'id'))->toContain($caseId);
});

test('decline and redirect paths close without penalty', function () {
    [$kernel, $store] = circleKernel();
    $facilitator = circleRegister($kernel, 'Facilitator', 'fac@example.com');
    $requester = circleRegister($kernel, 'Requester', 'req@example.com');
    $respondent = circleRegister($kernel, 'Respondent', 'resp@example.com');

    circleMakeMember($kernel, $store, (int) $facilitator['user']['id'], 'mayor');
    circleMakeMember($kernel, $store, (int) $requester['user']['id']);
    circleMakeMember($kernel, $store, (int) $respondent['user']['id']);

    // Case A: respondent declines consent → declined.
    $a = circleBody(circleCall($kernel, 'POST', '/api/village/circle/cases', json_encode([
        'requester_id' => (int) $requester['user']['id'],
        'respondent_id' => (int) $respondent['user']['id'],
    ]), $facilitator['token']))['case'];
    circleCall($kernel, 'POST', "/api/village/circle/cases/{$a['id']}/screen",
        json_encode(['suitable' => true]), $facilitator['token']);
    $declined = circleBody(circleCall($kernel, 'POST', "/api/village/circle/cases/{$a['id']}/consent",
        json_encode(['consent' => false]), $respondent['token']))['case'];
    expect($declined['status'])->toBe('declined')
        ->and($declined['outcome'])->toBe('declined');

    // Case B: unsuitable → redirected to moderation.
    $b = circleBody(circleCall($kernel, 'POST', '/api/village/circle/cases', json_encode([
        'requester_id' => (int) $requester['user']['id'],
        'respondent_id' => (int) $respondent['user']['id'],
    ]), $facilitator['token']))['case'];
    $redirected = circleBody(circleCall($kernel, 'POST', "/api/village/circle/cases/{$b['id']}/screen",
        json_encode(['suitable' => false, 'note' => 'Threats involved — to reports']), $facilitator['token']))['case'];
    expect($redirected['status'])->toBe('redirected')
        ->and($redirected['outcome'])->toBe('declined');
});
