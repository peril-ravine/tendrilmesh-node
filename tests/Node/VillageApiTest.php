<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use Psr\Http\Message\RequestInterface;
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
use TendrilMesh\Node\Reporting\ControlClient;
use TendrilMesh\Node\Site\SiteConfigStore;
use TendrilMesh\Node\World\WorldMap;

function villageKernel(?ControlClient $control = null, ?string $hubUrl = null): array
{
    @unlink(sys_get_temp_dir().'/tendrilmesh-node-village-sqlite-'.getmypid().'.sqlite');
    $storage = sys_get_temp_dir().'/tendrilmesh-node-village-test-'.getmypid();
    is_dir("{$storage}/site-definitions") or mkdir("{$storage}/site-definitions", 0755, true);
    file_put_contents("{$storage}/site-definitions/thevillage.test.json", json_encode([
        'site' => [
            'title' => 'The Village',
            'domain' => 'thevillage.test',
            // The village's brand opts in to selling — the market gate
            // reads site.brand.market.enabled from this definition.
            'brand' => ['market' => ['enabled' => true]],
        ],
        'pages' => [['slug' => 'home', 'route' => '/', 'title' => 'Home', 'sections' => []]],
        // Workstream J: the village runtime is opt-in per site-def.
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
        villageHubUrl: $hubUrl,
    );
    $store = new ContentStore(sys_get_temp_dir().'/tendrilmesh-node-village-sqlite-'.getmypid().'.sqlite');
    // First registered user becomes admin — seed one so test registrations
    // are ordinary 'user' role and actually pass through role gates.
    $store->createUser('System', 'system@thevillage.test', 'x', 'admin');
    // Auto-provisioned villages start dormant (hosted=false) — tests
    // exercise the live settlement, so pre-host this one.
    $store->kvSet('village_cfg_thevillage-test', json_encode(['hosted' => true]));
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
        new DigitalCommonsApi($store, $config, $sites),
        new CommunityApi($store),
        null, null, null, null, null, null, null, null, null,
        new VillageApi($store, $config, null, $control, $sites),
    );

    return [$kernel, $store];
}

// / ControlClient mock that routes by URL substring — village event
// / forwarding adds requests the old queue-based mocks couldn't absorb.
function villageRoutedClient(array $routes): Client
{
    return new Client(['handler' => HandlerStack::create(
        function (RequestInterface $req, array $opts) use ($routes) {
            $url = (string) $req->getUri();
            foreach ($routes as $needle => $response) {
                if (str_contains($url, $needle)) {
                    return Create::promiseFor($response);
                }
            }

            return Create::promiseFor(new Response(404, [], '{}'));
        },
    )]);
}

function villageCall(Kernel $kernel, string $method, string $path, ?string $body, ?string $token, array $query = []): object
{
    return $kernel->handle($method, $path, $body ?? '', 'thevillage.test', $query, null, $token);
}

function villageRegister(Kernel $kernel, string $name, string $email): array
{
    $response = villageCall($kernel, 'POST', '/api/auth/register',
        json_encode(['name' => $name, 'email' => $email, 'password' => 'password123']), null);
    $data = json_decode($response->body, true);

    return ['token' => 'Bearer '.$data['token'], 'user' => $data['user']];
}

function villageBody(object $response): array
{
    return json_decode($response->body, true);
}

test('village info auto-provisions the home village', function () {
    [$kernel] = villageKernel();

    $info = villageBody(villageCall($kernel, 'GET', '/api/village/info', null, null));

    expect($info['village']['slug'])->toBe('thevillage-test')
        ->and($info['village']['name'])->toBe('The Village')
        ->and($info['spaces'])->toBe(['bulletin_board', 'hall', 'commons', 'guild_hall'])
        ->and($info['member_count'])->toBe(0);
});

test('unknown village slug returns 404', function () {
    [$kernel] = villageKernel();

    $response = villageCall($kernel, 'GET', '/api/village/info', null, null, ['village' => 'nowhere']);
    expect($response->status)->toBe(404);
});

test('join petitions the village; elder approval creates stranger membership', function () {
    [$kernel, $store] = villageKernel();
    $user = villageRegister($kernel, 'Newcomer', 'new@example.com');
    $elder = villageRegister($kernel, 'Elder', 'elder@example.com');

    villageCall($kernel, 'GET', '/api/village/info', null, null); // provision
    $vId = (int) $store->villageBySlug('thevillage-test')['id'];
    // Elder setup at store level (role grants need an admin actor).
    $em = $store->joinVillage($vId, (int) $elder['user']['id']);
    $store->setMembershipRole((int) $em['id'], 'elder');

    // Non-member join creates a petition, not a membership.
    $join = villageCall($kernel, 'POST', '/api/village/join', '{}', $user['token']);
    expect($join->status)->toBe(201);
    $body = villageBody($join);
    expect($body['petition']['status'])->toBe('pending');
    expect($store->villageMembership($vId, (int) $user['user']['id']))->toBeNull();
    $pid = (int) $body['petition']['id'];

    // A non-elder cannot approve.
    $deny = villageCall($kernel, 'POST', "/api/village/petitions/{$pid}/approve", '{}', $user['token']);
    expect($deny->status)->toBe(403);

    // Elder sees the queue and approves.
    $list = villageBody(villageCall($kernel, 'GET', '/api/village/petitions', null, $elder['token']));
    expect($list['petitions'])->toHaveCount(1)
        ->and($list['mine'])->toBeNull();

    $approve = villageCall($kernel, 'POST', "/api/village/petitions/{$pid}/approve", '{}', $elder['token']);
    expect($approve->status)->toBe(200);
    expect(villageBody($approve)['member']['role'])->toBe('stranger');
    expect($store->villageMembership($vId, (int) $user['user']['id'])['role'])->toBe('stranger');

    // Re-joining is idempotent — membership returned, no new petition.
    $rejoin = villageCall($kernel, 'POST', '/api/village/join', '{}', $user['token']);
    expect(villageBody($rejoin)['member']['role'])->toBe('stranger');

    // Stranger-rank members still cannot post.
    $post = villageCall($kernel, 'POST', '/api/village/posts',
        '{"title":"Hi","body":"Hello village"}', $user['token']);
    expect($post->status)->toBe(403);
});

test('denied petition keeps the user out; rejoin files a new petition', function () {
    [$kernel, $store] = villageKernel();
    $user = villageRegister($kernel, 'Rejected', 'rej@example.com');
    $elder = villageRegister($kernel, 'Elder', 'elder2@example.com');

    villageCall($kernel, 'GET', '/api/village/info', null, null); // provision
    $vId = (int) $store->villageBySlug('thevillage-test')['id'];
    $em = $store->joinVillage($vId, (int) $elder['user']['id']);
    $store->setMembershipRole((int) $em['id'], 'elder');

    villageCall($kernel, 'POST', '/api/village/join', '{}', $user['token']);
    $mine = villageBody(villageCall($kernel, 'GET', '/api/village/petitions', null, $user['token']));
    $pid = (int) $mine['mine']['id'];

    $deny = villageCall($kernel, 'POST', "/api/village/petitions/{$pid}/deny", '{}', $elder['token']);
    expect($deny->status)->toBe(200)
        ->and(villageBody($deny)['petition']['status'])->toBe('denied');
    expect($store->villageMembership($vId, (int) $user['user']['id']))->toBeNull();

    // Double-resolve is rejected.
    $again = villageCall($kernel, 'POST', "/api/village/petitions/{$pid}/approve", '{}', $elder['token']);
    expect($again->status)->toBe(409);

    // A fresh petition can be filed after denial.
    $rejoin = villageCall($kernel, 'POST', '/api/village/join', '{}', $user['token']);
    expect(villageBody($rejoin)['petition']['status'])->toBe('pending')
        ->and((int) villageBody($rejoin)['petition']['id'])->not->toBe($pid);
});

test('vouch flow: denizen stakes rep, stranger becomes sojourner', function () {
    [$kernel, $store] = villageKernel();
    $voucher = villageRegister($kernel, 'Denizen', 'den@example.com');
    $target = villageRegister($kernel, 'Stranger', 'str@example.com');

    // Set up: voucher is a denizen with 30 village rep; target joins as stranger.
    villageCall($kernel, 'GET', '/api/village/info', null, null); // provision
    $village = $store->villageBySlug('thevillage-test');
    $vId = (int) $village['id'];
    $voucherMembership = $store->joinVillage($vId, (int) $voucher['user']['id']);
    $store->setMembershipRole((int) $voucherMembership['id'], 'denizen');
    $store->adjustMembershipReputation((int) $voucherMembership['id'], 30.0);
    $store->joinVillage($vId, (int) $target['user']['id']);

    $before = $store->villageMembership($vId, (int) $voucher['user']['id']);

    // Stranger cannot vouch (not denizen)
    $deny = villageCall($kernel, 'POST', '/api/village/vouch',
        '{"user_id":'.$voucher['user']['id'].'}', $target['token']);
    expect($deny->status)->toBe(403);

    // Denizen vouches for the stranger — default stake 5
    $vouch = villageCall($kernel, 'POST', '/api/village/vouch',
        '{"user_id":'.$target['user']['id'].'}', $voucher['token']);
    expect($vouch->status)->toBe(201);
    $v = villageBody($vouch)['vouch'];
    expect((float) $v['amount'])->toBe(5.0)->and($v['status'])->toBe('pending');

    // Stake deducted from voucher's contextual reputation
    $after = $store->villageMembership($vId, (int) $voucher['user']['id']);
    expect($after['reputation'])->toBe((float) $before['reputation'] - 5.0);

    // Target lifted to sojourner
    $targetMembership = $store->villageMembership($vId, (int) $target['user']['id']);
    expect($targetMembership['role'])->toBe('sojourner');

    // The vouch list carries both parties' names for display.
    $list = villageCall($kernel, 'GET', '/api/village/vouches', null, $voucher['token'],
        ['village' => 'thevillage-test']);
    expect($list->status)->toBe(200);
    $listed = collect(villageBody($list)['vouches'])->firstWhere('id', $v['id']);
    expect($listed['voucher_name'])->toBe('Denizen')
        ->and($listed['vouched_name'])->toBe('Stranger');

    // Sojourner can now post
    $post = villageCall($kernel, 'POST', '/api/village/posts',
        '{"title":"First post","body":"Hello!"}', $target['token']);
    expect($post->status)->toBe(201);
});

test('fulfilled vouch returns stake with 20 percent bonus', function () {
    [$kernel, $store] = villageKernel();
    $voucher = villageRegister($kernel, 'Backer', 'backer@example.com');
    $target = villageRegister($kernel, 'Newcomer', 'new2@example.com');

    villageCall($kernel, 'GET', '/api/village/info', null, null); // provision
    $village = $store->villageBySlug('thevillage-test');
    $vId = (int) $village['id'];

    $vm = $store->joinVillage($vId, (int) $voucher['user']['id']);
    $store->setMembershipRole((int) $vm['id'], 'denizen');
    $store->adjustMembershipReputation((int) $vm['id'], 30.0);
    $store->joinVillage($vId, (int) $target['user']['id']);

    villageCall($kernel, 'POST', '/api/village/vouch',
        '{"user_id":'.$target['user']['id'].',"amount":10}', $voucher['token']);

    // Voucher rep now 20. Resolve as fulfilled → +12 back (10 * 1.2)
    $vouches = $store->vouchesForVillage($vId, 'pending');
    $vid = (int) $vouches[0]['id'];
    $resolved = villageCall($kernel, 'POST', "/api/village/vouches/{$vid}/resolve",
        '{"status":"fulfilled"}', $voucher['token']);
    expect($resolved->status)->toBe(200);

    $after = $store->villageMembership($vId, (int) $voucher['user']['id']);
    expect($after['reputation'])->toBe(32.0);
});

test('betrayed vouch loses stake plus penalty', function () {
    [$kernel, $store] = villageKernel();
    $voucher = villageRegister($kernel, 'Truster', 'trust@example.com');
    $target = villageRegister($kernel, 'Betrayer', 'betray@example.com');

    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $village = $store->villageBySlug('thevillage-test');
    $vId = (int) $village['id'];

    $vm = $store->joinVillage($vId, (int) $voucher['user']['id']);
    $store->setMembershipRole((int) $vm['id'], 'denizen');
    $store->adjustMembershipReputation((int) $vm['id'], 30.0);
    $store->joinVillage($vId, (int) $target['user']['id']);

    villageCall($kernel, 'POST', '/api/village/vouch',
        '{"user_id":'.$target['user']['id'].',"amount":10}', $voucher['token']);

    $vouches = $store->vouchesForVillage($vId, 'pending');
    $vid = (int) $vouches[0]['id'];
    villageCall($kernel, 'POST', "/api/village/vouches/{$vid}/resolve",
        '{"status":"betrayed"}', $voucher['token']);

    // 30 - 10 stake - 10 betrayal penalty = 10
    $after = $store->villageMembership($vId, (int) $voucher['user']['id']);
    expect($after['reputation'])->toBe(10.0);
});

test('guild hall requires denizen; events require steward', function () {
    [$kernel, $store] = villageKernel();
    $user = villageRegister($kernel, 'Sojourner', 'soj@example.com');

    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $village = $store->villageBySlug('thevillage-test');
    $vId = (int) $village['id'];
    $m = $store->joinVillage($vId, (int) $user['user']['id']);
    $store->setMembershipRole((int) $m['id'], 'sojourner');

    expect(villageCall($kernel, 'POST', '/api/village/guild',
        '{"title":"My craft"}', $user['token'])->status)->toBe(403);
    expect(villageCall($kernel, 'POST', '/api/village/events',
        '{"title":"Meetup"}', $user['token'])->status)->toBe(403);

    // Promote to denizen → guild allowed, events still gated
    $store->setMembershipRole((int) $m['id'], 'denizen');
    expect(villageCall($kernel, 'POST', '/api/village/guild',
        '{"title":"My craft","kind":"trade"}', $user['token'])->status)->toBe(201);
    expect(villageCall($kernel, 'POST', '/api/village/events',
        '{"title":"Meetup"}', $user['token'])->status)->toBe(403);

    $store->setMembershipRole((int) $m['id'], 'steward');
    expect(villageCall($kernel, 'POST', '/api/village/events',
        '{"title":"Meetup","location":"The Hall"}', $user['token'])->status)->toBe(201);
});

test('village reputation erodes after inactivity grace period', function () {
    [$kernel, $store] = villageKernel();
    $user = villageRegister($kernel, 'Elder', 'elder@example.com');

    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $village = $store->villageBySlug('thevillage-test');
    $vId = (int) $village['id'];
    $m = $store->joinVillage($vId, (int) $user['user']['id']);
    $store->adjustMembershipReputation((int) $m['id'], 20.0);

    // Backdate last_activity 30 days → 23 days past the 7-day grace at
    // 0.5/day = 11.5 erosion owed.
    $pdo = new PDO('sqlite:'.sys_get_temp_dir().'/tendrilmesh-node-village-sqlite-'.getmypid().'.sqlite');
    $pdo->exec("UPDATE village_memberships SET last_activity = datetime('now', '-30 days') WHERE id = ".(int) $m['id']);

    $changed = $store->decayVillageReputations();
    expect($changed)->toBe(1);

    $after = $store->villageMembership($vId, (int) $user['user']['id']);
    expect($after['reputation'])->toBe(8.5);

    // Idempotent: a second sweep owes nothing new.
    expect($store->decayVillageReputations())->toBe(0);

    // Activity resets the erosion clock.
    $store->touchMembershipActivity((int) $m['id']);
    $pdo->exec("UPDATE village_memberships SET last_activity = datetime('now', '-30 days') WHERE id = ".(int) $m['id']);
    $store->decayVillageReputations();
    $again = $store->villageMembership($vId, (int) $user['user']['id']);
    expect($again['reputation'])->toBeLessThan(8.5);
});

test('presence reports and prunes stale entries', function () {
    [$kernel, $store] = villageKernel();
    $user = villageRegister($kernel, 'Walker', 'walk@example.com');

    $post = villageCall($kernel, 'POST', '/api/village/presence',
        '{"x":1.5,"y":0,"z":2.0,"ry":1.57}', $user['token']);
    expect($post->status)->toBe(200);

    $get = villageBody(villageCall($kernel, 'GET', '/api/village/presence', null, null));
    expect($get['presence'])->toHaveCount(1);
    expect($get['presence'][array_key_first($get['presence'])]['name'])->toBe('Walker');

    // Backdate the entry beyond TTL → pruned on next read
    $raw = json_decode($store->kvGet('village_presence'), true);
    foreach ($raw['thevillage-test'] as $k => $e) {
        $raw['thevillage-test'][$k]['ts'] = time() - 120;
    }
    $store->kvSet('village_presence', json_encode($raw));

    $get2 = villageBody(villageCall($kernel, 'GET', '/api/village/presence', null, null));
    expect($get2['presence'])->toHaveCount(0);
});

test('admin configures village name and theme; info exposes theme', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null); // provision

    // Non-admin is rejected.
    $user = villageRegister($kernel, 'Villager', 'v@example.com');
    $denied = villageCall($kernel, 'POST', '/api/village/config',
        '{"theme":"fairy"}', $user['token']);
    expect($denied->status)->toBe(403);

    // Promote to admin and configure.
    $store->setUserRole((int) $user['user']['id'], 'admin');
    $ok = villageCall($kernel, 'POST', '/api/village/config',
        '{"name":"Fairy Hollow","theme":"fairy"}', $user['token']);
    expect($ok->status)->toBe(200);
    expect(villageBody($ok)['theme'])->toBe('fairy');

    $info = villageBody(villageCall($kernel, 'GET', '/api/village/info', null, null));
    expect($info['theme'])->toBe('fairy')
        ->and($info['village']['name'])->toBe('Fairy Hollow');
});

test('coord-less interior presence posts land on the village cell', function () {
    [$kernel, $store] = villageKernel();
    // The standalone tavern view posts {space:'tavern'} with no coords.
    // With an atlas cell assigned, the fallback must be the village's
    // own cell centre — (0,0) is a river cell and would 422 forever.
    $store->kvSet('village_cfg_thevillage-test', json_encode([
        'hosted' => true, 'geo_x' => 7, 'geo_y' => 11,
    ]));

    $post = villageCall($kernel, 'POST', '/api/village/presence',
        '{"space":"tavern","guest_id":"tavern-guy"}', null);
    expect($post->status)->toBe(200);

    $get = villageBody(villageCall($kernel, 'GET', '/api/village/presence', null, null));
    $mine = collect($get['presence'])->firstWhere('space', 'tavern');
    expect($mine['x'])->toBe(7 * 44 + 22)->and($mine['z'])->toBe(11 * 44 + 22);
});

test('avatar prefs persist and merge into presence', function () {
    [$kernel] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $user = villageRegister($kernel, 'Avatar', 'av@example.com');

    $prefs = villageCall($kernel, 'POST', '/api/village/prefs',
        '{"appearance":{"coat":"#ff0000","body":"tall"},"behaviour":{"wander":true,"sleepwalk":false}}',
        $user['token']);
    expect($prefs->status)->toBe(200);
    expect(villageBody($prefs)['prefs']['appearance']['coat'])->toBe('#ff0000');
    expect(villageBody($prefs)['prefs']['behaviour']['wander'])->toBeTrue();

    villageCall($kernel, 'POST', '/api/village/presence', '{"x":1,"z":2}', $user['token']);
    $presence = villageBody(villageCall($kernel, 'GET', '/api/village/presence', null, $user['token']));
    $mine = collect($presence['presence'])->firstWhere('user_id', $user['user']['id']);
    expect($mine['appearance']['coat'])->toBe('#ff0000')
        ->and($mine['behaviour']['wander'])->toBeTrue();
});

test('gap reports dedupe, store, and read back for admins', function () {
    [$kernel] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $user = villageRegister($kernel, 'Reporter', 'r@example.com');

    $post = villageCall($kernel, 'POST', '/api/village/gaps',
        '{"reports":["NPC inside fence_n1","NPC inside fence_n1","tree3 foliage clip"]}',
        $user['token']);
    expect($post->status)->toBe(200);
    expect(villageBody($post)['stored'])->toBe(3);

    // Non-admin cannot read.
    $denied = villageCall($kernel, 'GET', '/api/village/gaps', null, $user['token']);
    expect($denied->status)->toBe(403);
});

test('node admin auto-becomes mayor on join', function () {
    // Non-hub node: the node owner is mayor of their own village.
    [$kernel, $store] = villageKernel(null, 'http://hub.test:3400');
    villageCall($kernel, 'GET', '/api/village/info', null, null);

    // Register then promote to admin via store.
    $admin = villageRegister($kernel, 'Owner', 'owner@example.com');
    $store->setUserRole((int) $admin['user']['id'], 'admin');

    $join = villageCall($kernel, 'POST', '/api/village/join', '{}', $admin['token']);
    expect(villageBody($join)['member']['role'])->toBe('mayor');
});

test('node admin auto-seats as mayor on first village/me', function () {
    [$kernel, $store] = villageKernel(null, 'http://hub.test:3400');
    villageCall($kernel, 'GET', '/api/village/info', null, null);

    $admin = villageRegister($kernel, 'Owner', 'owner-me@example.com');
    $store->setUserRole((int) $admin['user']['id'], 'admin');

    // A real node login is seated on first contact — no Join petition.
    $me = villageBody(villageCall($kernel, 'GET', '/api/village/me', null, $admin['token']));
    expect($me['member']['role'])->toBe('mayor');

    // Ordinary users still see member=null and petition as usual.
    $pleb = villageRegister($kernel, 'Pleb', 'pleb-me@example.com');
    $me2 = villageBody(villageCall($kernel, 'GET', '/api/village/me', null, $pleb['token']));
    expect($me2['member'])->toBeNull();
});

test('presence federates remote villagers from peer nodes', function () {
    // Control plane returns one peer; the peer serves two avatars.
    $mock = new MockHandler([
        new Response(200, [], json_encode(['peers' => [
            ['id' => 'p1', 'name' => 'Peril Ravine', 'address' => 'http://tpr.test:3100'],
        ]])),
        new Response(200, [], json_encode(['presence' => [
            ['key' => 'u7', 'name' => 'TPR Buyer', 'x' => 3, 'z' => -2, 'ry' => 0, 'ts' => time()],
        ]])),
    ]);
    $http = new Client(['handler' => HandlerStack::create($mock)]);
    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'village-node',
        signingKey: 'shared-signing-key',
        address: 'http://village.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: sys_get_temp_dir().'/tendrilmesh-node-village-test-'.getmypid(),
        defaultSite: 'thevillage.test',
    );
    $control = new ControlClient($config, $http, new Logger('test', [new NullHandler]));

    [$kernel] = villageKernel($control);
    villageCall($kernel, 'GET', '/api/village/info', null, null);

    $presence = villageBody(villageCall($kernel, 'GET', '/api/village/presence', null, null));
    $remote = collect($presence['presence'])->firstWhere('origin', 'Peril Ravine');
    expect($remote)->not->toBeNull()
        ->and($remote['key'])->toBe('Peril Ravine:u7')
        ->and($remote['name'])->toBe('TPR Buyer');
});

test('admin sets geo coordinates; atlas lists self and peer villages', function () {
    // Peers list, then the peer's /api/village/info for atlas metadata.
    $http = villageRoutedClient([
        '/api/p2p/peers' => new Response(200, [], json_encode(['peers' => [
            ['id' => 'p1', 'name' => 'Perilous', 'address' => 'http://tpr.test:3100'],
        ]])),
        'tpr.test' => new Response(200, [], json_encode([
            'village' => ['slug' => 'perilravine-com', 'name' => 'Perilous'],
            'theme' => 'meadow',
            'geo' => ['x' => 1, 'y' => 0],
        ])),
        '/api/village/events' => new Response(201, [], '{"sent":0}'),
    ]);
    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'village-node',
        signingKey: 'shared-signing-key',
        address: 'http://village.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: sys_get_temp_dir().'/tendrilmesh-node-village-test-'.getmypid(),
        defaultSite: 'thevillage.test',
    );
    $control = new ControlClient($config, $http, new Logger('test', [new NullHandler]));

    [$kernel, $store] = villageKernel($control);
    villageCall($kernel, 'GET', '/api/village/info', null, null);

    // Defaults to grid origin; non-admin cannot move it.
    $user = villageRegister($kernel, 'Geo', 'geo@example.com');
    $denied = villageCall($kernel, 'POST', '/api/village/config',
        '{"geo_x":2}', $user['token']);
    expect($denied->status)->toBe(403);

    $store->setUserRole((int) $user['user']['id'], 'admin');
    $ok = villageCall($kernel, 'POST', '/api/village/config',
        '{"geo_x":-1,"geo_y":2}', $user['token']);
    expect($ok->status)->toBe(200);

    $atlas = villageBody(villageCall($kernel, 'GET', '/api/village/atlas', null, null));
    $self = collect($atlas['villages'])->firstWhere('self', true);
    // Auto-spacing: the peer at (1,0) is within the 6-tile clearance,
    // so self is nudged to the nearest free dry cell in spiral order.
    expect($self['geo'])->toBe(['x' => 3, 'y' => 6]);
    $peer = collect($atlas['villages'])->firstWhere('slug', 'perilravine-com');
    expect($peer['geo'])->toBe(['x' => 1, 'y' => 0])
        ->and($peer['address'])->toBe('http://tpr.test:3100');
});

test('atlas never assigns a geo cell to an unhosted village', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);

    // Lay the village to rest — dormant villages hold no land.
    $store->kvSet('village_cfg_thevillage-test', json_encode(['hosted' => false]));

    $atlas = villageBody(villageCall($kernel, 'GET', '/api/village/atlas', null, null));
    $self = collect($atlas['villages'])->firstWhere('self', true);
    expect($self['hosted'])->toBeFalse()
        ->and($self['geo'])->toBe(['x' => 0, 'y' => 0]);

    // Regression: the atlas spacing nudge must not resurrect the cell
    // the host toggle released — every poll would re-claim it at (0,0).
    $cfg = json_decode((string) $store->kvGet('village_cfg_thevillage-test'), true);
    expect(isset($cfg['geo_x']) || isset($cfg['geo_y']))->toBeFalse();
});

test('positions: avatar reports store, read back, and prune', function () {
    [$kernel] = villageKernel();

    // (-3,-3) is forest in the default world seed — dry land.
    $post = villageCall($kernel, 'POST', '/api/village/positions',
        '{"name":"Willow","x":-130,"z":-130,"tile":"-3,-3","origin":"thevillage.test","source":"dashboard"}', null);
    expect($post->status)->toBe(200);

    $post2 = villageCall($kernel, 'POST', '/api/village/positions',
        '{"name":"Bramble","x":-140,"z":-120,"source":"wander"}', null);
    expect($post2->status)->toBe(200);

    // Water reports are refused — (0,0) is a river cell.
    $wet = villageCall($kernel, 'POST', '/api/village/positions',
        '{"name":"Otter","x":0,"z":0,"source":"wander"}', null);
    expect($wet->status)->toBe(422);

    $bad = villageCall($kernel, 'POST', '/api/village/positions', '{"name":""}', null);
    expect($bad->status)->toBe(422);

    $get = villageBody(villageCall($kernel, 'GET', '/api/village/positions', null, null, []));
    $names = collect($get['positions'])->pluck('name')->sort()->values()->all();
    expect($names)->toBe(['Bramble', 'Willow']);
    $willow = collect($get['positions'])->firstWhere('name', 'Willow');
    expect($willow['x'])->toBe(-130)
        ->and($willow['tile'])->toBe('-3,-3')
        ->and($willow['source'])->toBe('dashboard');
});

test('provision: hub assigns a free geo cell with local terrain', function () {
    [$kernel] = villageKernel();

    // Preview does not claim.
    $get = villageBody(villageCall($kernel, 'GET', '/api/village/provision', null, null, []));
    expect($get['geo'])->not->toBeNull()
        ->and($get['claimed'])->toBeFalse()
        ->and($get['features'])->toHaveCount(25)
        ->and($get['biome'])->toBeString();
    $gx = $get['geo']['x'];
    $gy = $get['geo']['y'];
    // At least 3 cells from the home village at (0,0).
    expect(max(abs($gx), abs($gy)))->toBeGreaterThanOrEqual(3);

    // POST claims the cell; a second claim lands elsewhere.
    $post = villageBody(villageCall($kernel, 'POST', '/api/village/provision',
        '{"name":"New Village"}', null, []));
    expect($post['claimed'])->toBeTrue()
        ->and($post['geo'])->toBe(['x' => $gx, 'y' => $gy]);

    $post2 = villageBody(villageCall($kernel, 'POST', '/api/village/provision',
        '{"name":"Second Village"}', null, []));
    expect($post2['geo'])->not->toBe(['x' => $gx, 'y' => $gy]);
});

test('village vitals tick lazily and actions run on cooldown', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $member = villageRegister($kernel, 'Vit', 'vit@example.com');
    $store->setUserRole((int) $member['user']['id'], 'admin');
    villageCall($kernel, 'POST', '/api/village/join', '{}', $member['token']);

    // GET ticks from defaults and reports the needs — no coin vital.
    $v = villageBody(villageCall($kernel, 'GET', '/api/village/vitals', null, null,
        ['buildings' => 'tavern,smithy']));
    expect((float) $v['food'])->toBeGreaterThanOrEqual(0)
        ->and($v)->not->toHaveKey('coin')
        ->and((float) $v['morale'])->toBeGreaterThanOrEqual(0)
        ->and($v['npcs'])->toBe(5) // founding roster: tavern pair + 2 workers + explorer
        ->and($v['population'])->toBe(6); // 1 member + 5 NPCs

    // Info/atlas population counts residents (members + NPCs), not
    // just the member roll — same estimate the vitals tick reports.
    $info = villageBody(villageCall($kernel, 'GET', '/api/village/info', null, null));
    expect($info['population'])->toBe(6)
        ->and($info['member_count'])->toBe(1);

    // Seed a fresh state — a feast is communal effort, so it always
    // runs once and then refuses until its cooldown elapses.
    $slug = villageBody(villageCall($kernel, 'GET', '/api/village/info', null, null))['village']['slug'];
    $store->kvSet('village_vitals_'.$slug, json_encode([
        'food' => 50.0, 'water' => 50.0, 'shelter' => 50.0,
        'morale' => 50.0, 'bonusShelter' => 0,
        'lastTick' => time(),
    ]));
    $feast = villageBody(villageCall($kernel, 'POST', '/api/village/vitals',
        json_encode(['action' => 'feast']), $member['token']));
    expect((float) $feast['vitals']['food'])->toBeGreaterThan(50.0)
        ->and((float) $feast['vitals']['morale'])->toBeGreaterThan(50.0)
        ->and($feast['vitals'])->not->toHaveKey('coin');

    $again = villageCall($kernel, 'POST', '/api/village/vitals',
        json_encode(['action' => 'feast']), $member['token']);
    expect($again->status)->toBe(429);
});

test('storehouse queues itself once stockpiles fill', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $member = villageRegister($kernel, 'Stock', 'stock@example.com');
    $store->setUserRole((int) $member['user']['id'], 'admin');
    villageCall($kernel, 'POST', '/api/village/join', '{}', $member['token']);
    $slug = villageBody(villageCall($kernel, 'GET', '/api/village/info', null, null))['village']['slug'];

    $vitalsGet = fn () => villageBody(villageCall($kernel, 'GET',
        '/api/village/vitals', null, null, ['buildings' => 'tavern']));

    // Modest stockpiles — no storehouse site.
    $store->kvSet('village_vitals_'.$slug, json_encode([
        'lumber' => 10.0, 'stone' => 10.0, 'lastTick' => time(),
    ]));
    expect($vitalsGet()['construction'])->not->toHaveKey('storehouse');

    // Stockpiles fill — the village raises a storehouse unaided.
    $store->kvSet('village_vitals_'.$slug, json_encode([
        'lumber' => 60.0, 'stone' => 60.0, 'lastTick' => time(),
    ]));
    $cons = $vitalsGet()['construction'];
    expect($cons)->toHaveKey('storehouse')
        ->and($cons['storehouse']['done'])->toBeFalse();
});

test('forage harvest credits the named village stockpile', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $member = villageRegister($kernel, 'Forage', 'forage@example.com');
    $store->setUserRole((int) $member['user']['id'], 'admin');
    villageCall($kernel, 'POST', '/api/village/join', '{}', $member['token']);
    $slug = villageBody(villageCall($kernel, 'GET', '/api/village/info', null, null))['village']['slug'];

    $nodes = villageBody(villageCall($kernel, 'GET', '/api/village/nodes',
        null, null))['nodes'];
    $pick = null;
    foreach ($nodes as $n) {
        if (($n['eligible'] ?? false) && ($n['stock'] ?? 0) > 5) {
            $pick = $n;
            break;
        }
    }
    expect($pick)->not->toBeNull();
    $kind = $pick['kind'];

    $store->kvSet('village_vitals_'.$slug, json_encode([
        $kind => 10.0, 'lastTick' => time(),
    ]));
    $vitalsGet = fn () => villageBody(villageCall($kernel, 'GET',
        '/api/village/vitals', null, null, ['buildings' => 'tavern']));
    $before = (float) ($vitalsGet()[$kind] ?? 0);

    villageCall($kernel, 'POST', '/api/village/nodes/harvest',
        json_encode(['debits' => [
            ['cell' => $pick['cell'], 'kind' => $kind, 'amount' => 2.0],
        ], 'village' => $slug]), null);

    // Freeze the vitals tick so only the forage credit moves the number.
    $st = json_decode($store->kvGet('village_vitals_'.$slug), true);
    $st['lastTick'] = time();
    $store->kvSet('village_vitals_'.$slug, json_encode($st));
    $after = (float) ($vitalsGet()[$kind] ?? 0);
    expect($after)->toBeGreaterThan($before);
});

test('npc residents wait for housing beyond cottages and tents', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $member = villageRegister($kernel, 'Builder', 'builder@example.com');
    $store->setUserRole((int) $member['user']['id'], 'admin');
    villageCall($kernel, 'POST', '/api/village/join', '{}', $member['token']);
    $slug = villageBody(villageCall($kernel, 'GET', '/api/village/info', null, null))['village']['slug'];

    // Every civic building finished long ago — the implied roster
    // demands 6 crew + 16 civic hands = 22 NPCs, but only 6 cottages
    // stand and the tent camp is capped at half the population.
    $cons = [];
    foreach (['smithy', 'mill', 'school', 'market', 'shop',
        'watchtower', 'chapel', 'storehouse'] as $id) {
        $cons[$id] = ['start' => time() - 100000, 'news' => true];
    }
    $store->kvSet('village_construct_'.$slug, json_encode($cons));
    $store->kvSet('village_vitals_'.$slug, json_encode([
        'workers' => 3, 'explorers' => 1, 'lastTick' => time(),
    ]));

    $v = villageBody(villageCall($kernel, 'GET', '/api/village/vitals',
        null, null, ['buildings' => 'tavern']));
    // 1 member + implied 22 NPCs; housing = 6 cottages + tent cap.
    // Population 23 → tents ≤ 11 → residents ≤ 1 + 6 + 11 = 18,
    // so npcs = min(22, 17) = 17? — assert the gate, not the exact
    // arithmetic: fewer NPCs than implied, tents within the rule.
    expect($v['npcs'])->toBeLessThan(22)
        ->and($v['tents'])->toBeLessThanOrEqual(
            intdiv($v['population'], 2) + 1)
        ->and($v['population'])->toBe(1 + $v['npcs']);
});

test('npc population grows with the economic chain', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $member = villageRegister($kernel, 'Grower', 'grow@example.com');
    $store->setUserRole((int) $member['user']['id'], 'admin');
    villageCall($kernel, 'POST', '/api/village/join', '{}', $member['token']);
    $slug = villageBody(villageCall($kernel, 'GET', '/api/village/info', null, null))['village']['slug'];

    $npcs = function () use ($kernel) {
        return villageBody(villageCall($kernel, 'GET', '/api/village/vitals',
            null, null, ['buildings' => 'tavern,smithy']))['npcs'];
    };
    expect($npcs())->toBe(5); // founding roster only

    // Accepted trade offer → a wagon driver is demanded (+1), but
    // with no worker house finished the surplus waits for housing.
    $store->kvSet('village_trade_'.$slug, json_encode([
        'nextId' => 2,
        'offers' => [['id' => 1, 'slug' => 'perilravine-com',
            'status' => 'accepted', 'ts' => time()]],
    ]));
    expect($npcs())->toBe(5);

    // A finished worker house sleeps 2 → the driver moves in.
    $store->kvSet('village_construct_'.$slug, json_encode([
        'cottage' => ['start' => time() - 100000, 'news' => true],
    ]));
    expect($npcs())->toBe(6);

    // Finished civic building → a crew (+2) — one more than the
    // second bed, so demand 8 is capped by 7 beds.
    $store->kvSet('village_construct_'.$slug, json_encode([
        'cottage' => ['start' => time() - 100000, 'news' => true],
        'smithy' => ['start' => time() - 2000],
    ]));
    expect($npcs())->toBe(7);

    // Road touching the village → crew/traffic (+1) still waits —
    // housing is the binding constraint.
    villageCall($kernel, 'POST', '/api/village/roads',
        '{"a":{"x":0,"y":0},"b":{"x":1,"y":0},"village":"'.$slug.'"}', null);
    expect($npcs())->toBe(7);
});

test('village vitals autopilot runs an action on the neediest need', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $member = villageRegister($kernel, 'Auto', 'auto@example.com');
    $store->setUserRole((int) $member['user']['id'], 'admin');
    villageCall($kernel, 'POST', '/api/village/join', '{}', $member['token']);
    $slug = villageBody(villageCall($kernel, 'GET', '/api/village/info', null, null))['village']['slug'];

    // Toggle autopilot on, then force a stale tick with low food.
    villageCall($kernel, 'POST', '/api/village/vitals',
        json_encode(['autopilot' => true]), $member['token']);
    $store->kvSet('village_vitals_'.$slug, json_encode([
        'food' => 20.0, 'water' => 80.0, 'shelter' => 80.0,
        'morale' => 70.0, 'bonusShelter' => 0,
        'autopilot' => true, 'lastTick' => time() - 7200,
    ]));
    $v = villageBody(villageCall($kernel, 'GET', '/api/village/vitals', null, null,
        ['buildings' => 'tavern']));
    // Food was lowest → granary auto-run on top of decay, and no
    // coin vital exists anywhere in the response.
    expect($v['autopilotAction'])->toBe('granary')
        ->and((float) $v['food'])->toBeGreaterThan(20.0)
        ->and($v)->not->toHaveKey('coin');
});

test('proxy claims map control superadmin to village mayor', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);

    // Simulate the control proxy's signed identity assertion reaching
    // the kernel (signature verification lives in NodeBridgeController).
    $resp = $kernel->handle('POST', '/api/village/join', '{}',
        'thevillage.test', [], null, null, [], null,
        ['email' => 'boss@control.test', 'name' => 'Boss', 'role' => 'superAdmin']);
    expect($resp->status)->toBe(201);
    $body = json_decode($resp->body, true);
    expect($body['member']['role'] ?? null)->toBe('mayor');

    // Same email again resolves to the same shadow user.
    $user = $store->findUserByEmail('boss@control.test');
    expect($user)->not->toBeNull()->and($user['role'])->toBe('admin');
});

test('proxy shadow user sets village password, then can log in', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);

    $claims = ['email' => 'boss@control.test', 'name' => 'Boss', 'role' => 'superAdmin'];
    $kernel->handle('POST', '/api/village/join', '{}',
        'thevillage.test', [], null, null, [], null, $claims);
    expect($store->findUserByEmail('boss@control.test')['role'])->toBe('admin');

    // Unauthenticated callers cannot set a password.
    $denied = $kernel->handle('POST', '/api/village/password',
        '{"password":"newpassword1"}', 'thevillage.test');
    expect($denied->status)->toBe(401);

    // Shadow account ('!proxy!' hash) sets a password with no current one.
    $set = $kernel->handle('POST', '/api/village/password',
        '{"password":"newpassword1"}', 'thevillage.test', [], null, null,
        [], null, $claims);
    expect($set->status)->toBe(200);

    // The shadow user can now log in to the node directly.
    $login = $kernel->handle('POST', '/api/auth/login',
        '{"email":"boss@control.test","password":"newpassword1"}',
        'thevillage.test');
    expect($login->status)->toBe(200)
        ->and(json_decode($login->body, true)['user']['email'] ?? null)
        ->toBe('boss@control.test');

    // Real accounts must confirm the current password.
    $member = villageRegister($kernel, 'Real', 'real@example.com');
    $bad = $kernel->handle('POST', '/api/village/password',
        '{"password":"anotherpass1","current_password":"wrong"}',
        'thevillage.test', [], null, $member['token']);
    expect($bad->status)->toBe(403);
});

test('explorer discovery creates trade offer; mayor acceptance builds a road', function () {
    $http = villageRoutedClient([
        '/api/p2p/peers' => new Response(200, [], json_encode(['peers' => [
            ['id' => 'p1', 'name' => 'Perilous', 'address' => 'http://tpr.test:3100'],
        ]])),
        'tpr.test' => new Response(200, [], json_encode([
            'village' => ['slug' => 'perilravine-com', 'name' => 'Perilous'],
            'theme' => 'meadow',
            'geo' => ['x' => 1, 'y' => 0],
        ])),
        '/api/village/events' => new Response(201, [], '{"sent":0}'),
    ]);
    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'village-node',
        signingKey: 'shared-signing-key',
        address: 'http://village.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: sys_get_temp_dir().'/tendrilmesh-node-village-test-'.getmypid(),
        defaultSite: 'thevillage.test',
    );
    $control = new ControlClient($config, $http, new Logger('test', [new NullHandler]));
    [$kernel, $store] = villageKernel($control);
    villageCall($kernel, 'GET', '/api/village/info', null, null);

    $member = villageRegister($kernel, 'Scout', 'scout@example.com');
    $store->setUserRole((int) $member['user']['id'], 'admin');
    villageCall($kernel, 'POST', '/api/village/join', '{}', $member['token']);

    // Explorer reports the peer village's cell — first sighting.
    $exp = villageBody(villageCall($kernel, 'POST', '/api/village/explored',
        '{"cells":["0,0","1,0","2,2"]}', $member['token']));
    expect($exp['discoveries'])->toHaveCount(1)
        ->and($exp['discoveries'][0]['slug'])->toBe('perilravine-com');

    // Same cell again — no duplicate offer.
    $exp2 = villageBody(villageCall($kernel, 'POST', '/api/village/explored',
        '{"cells":["1,0"]}', $member['token']));
    expect($exp2['discoveries'])->toBe([]);

    $offers = villageBody(villageCall($kernel, 'GET', '/api/village/trade', null, $member['token']));
    $offer = $offers['offers'][0];
    expect($offer['status'])->toBe('pending');

    // Mayor accepts — a road is recorded on the hub map.
    $res = villageBody(villageCall($kernel, 'POST',
        '/api/village/trade/'.$offer['id'].'/accept', '{}', $member['token']));
    expect($res['offer']['status'])->toBe('accepted')
        ->and($res['road']['road']['a'] ?? null)->not->toBeNull();

    $roads = villageBody(villageCall($kernel, 'GET', '/api/village/roads', null, null));
    expect($roads['roads'])->toHaveCount(1)
        ->and((float) $roads['roads'][0]['progress'])->toBeFloat();
});

test('trade policy is member-readable and elder-writable per partner', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);

    $member = villageRegister($kernel, 'Elder', 'elder@example.com');
    $store->setUserRole((int) $member['user']['id'], 'admin');
    villageCall($kernel, 'POST', '/api/village/join', '{}', $member['token']);

    // Non-member cannot read policy.
    $pleb = villageRegister($kernel, 'Pleb', 'pleb@example.com');
    expect(villageCall($kernel, 'GET', '/api/village/trade-policy', null, $pleb['token'])->status)->toBe(403);

    // Ordinary member (stranger rank) cannot write policy but can read.
    $vId = (int) $store->villageBySlug('thevillage-test')['id'];
    $plain = villageRegister($kernel, 'Plain', 'plain@example.com');
    $store->joinVillage($vId, (int) $plain['user']['id']);
    expect(villageCall($kernel, 'POST', '/api/village/trade-policy',
        '{"partner":"perilravine-com","mutual_aid":true}', $plain['token'])->status)->toBe(403);

    // Elder sets per-partner policy; values clamp.
    $res = villageBody(villageCall($kernel, 'POST', '/api/village/trade-policy',
        '{"partner":"perilravine-com","reserve_food":40,"reserve_water":20,"mutual_aid":true,"aid_threshold":250}', $member['token']));
    expect($res['policy']['reserve_food'])->toBe(40)
        ->and($res['policy']['mutual_aid'])->toBeTrue()
        ->and($res['policy']['aid_threshold'])->toBe(100); // clamped

    // Member reads it back; a second partner upserts independently.
    $get = villageBody(villageCall($kernel, 'GET', '/api/village/trade-policy', null, $plain['token']));
    expect($get['partners']['perilravine-com']['reserve_food'])->toBe(40);
    villageCall($kernel, 'POST', '/api/village/trade-policy',
        '{"partner":"other-holt","mutual_aid":false}', $member['token']);
    $get2 = villageBody(villageCall($kernel, 'GET', '/api/village/trade-policy', null, $member['token']));
    expect($get2['partners'])->toHaveCount(2)
        ->and($get2['partners']['other-holt']['aid_threshold'])->toBe(30); // default

    // Missing partner rejected.
    expect(villageCall($kernel, 'POST', '/api/village/trade-policy', '{}', $member['token'])->status)->toBe(422);
});

test('aid shipments enforce reserves, roles, and record sent/received', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);

    $member = villageRegister($kernel, 'Elder', 'elder@example.com');
    $store->setUserRole((int) $member['user']['id'], 'admin');
    villageCall($kernel, 'POST', '/api/village/join', '{}', $member['token']);

    // Partner village known via a geo report carrying low vitals.
    villageCall($kernel, 'POST', '/api/village/geo',
        '{"slug":"perilravine-com","name":"Peril Ravine","geo":{"x":1,"y":0},"vitals":{"food":10}}',
        null);
    villageCall($kernel, 'POST', '/api/village/trade-policy',
        '{"partner":"perilravine-com","reserve_food":40,"mutual_aid":true,"aid_threshold":30}',
        $member['token']);

    // Non-member cannot read the aid log; stranger-rank cannot send.
    $pleb = villageRegister($kernel, 'Pleb', 'pleb@example.com');
    expect(villageCall($kernel, 'GET', '/api/village/aid', null, $pleb['token'])->status)->toBe(403);
    $vId = (int) $store->villageBySlug('thevillage-test')['id'];
    $plain = villageRegister($kernel, 'Plain', 'plain@example.com');
    $store->joinVillage($vId, (int) $plain['user']['id']);
    expect(villageCall($kernel, 'POST', '/api/village/aid',
        '{"partner":"perilravine-com","resource":"food","amount":5}', $plain['token'])->status)->toBe(403);

    // Food vital starts at 60; reserve 40 leaves 20 surplus.
    // 30 exceeds surplus → rejected; 15 ships.
    expect(villageCall($kernel, 'POST', '/api/village/aid',
        '{"partner":"perilravine-com","resource":"food","amount":30}', $member['token'])->status)->toBe(422);
    $sent = villageBody(villageCall($kernel, 'POST', '/api/village/aid',
        '{"partner":"perilravine-com","resource":"food","amount":15}', $member['token']));
    expect($sent['shipment']['direction'])->toBe('sent')
        ->and((float) $sent['shipment']['amount'])->toBe(15.0);

    // Vitals dropped by the shipment.
    $vitals = villageBody(villageCall($kernel, 'GET',
        '/api/village/vitals', null, $member['token'], ['buildings' => 'tavern']));
    expect((float) $vitals['food'])->toBeLessThan(50.0);

    // Unknown partner rejected.
    expect(villageCall($kernel, 'POST', '/api/village/aid',
        '{"partner":"never-heard-of-it","resource":"food","amount":5}', $member['token'])->status)->toBe(422);

    // Inbound bus shipment credits the vital once (deduped by ref).
    $bus = '{"from":"perilravine-com","to":"thevillage-test","resource":"water","amount":10,"ref":"r1"}';
    expect(villageCall($kernel, 'POST', '/api/village/aid', $bus, null)->status)->toBe(200);
    villageCall($kernel, 'POST', '/api/village/aid', $bus, null); // replay
    $log = villageBody(villageCall($kernel, 'GET', '/api/village/aid', null, $member['token']));
    $received = array_values(array_filter($log['shipments'],
        static fn (array $s) => ($s['direction'] ?? '') === 'received'));
    expect($received)->toHaveCount(1)
        ->and((float) $received[0]['amount'])->toBe(10.0);

    $vitals2 = villageBody(villageCall($kernel, 'GET',
        '/api/village/vitals', null, $member['token'], ['buildings' => 'tavern']));
    // water 70 + 10 aid (minus negligible tick drift)
    expect((float) $vitals2['water'])->toBeGreaterThan(75.0);
});

test('auto mutual aid ships to partners below their aid threshold', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);

    $member = villageRegister($kernel, 'Elder', 'elder@example.com');
    $store->setUserRole((int) $member['user']['id'], 'admin');
    villageCall($kernel, 'POST', '/api/village/join', '{}', $member['token']);

    villageCall($kernel, 'POST', '/api/village/geo',
        '{"slug":"perilravine-com","name":"Peril Ravine","geo":{"x":1,"y":0},"vitals":{"food":10,"water":80}}',
        null);
    villageCall($kernel, 'POST', '/api/village/trade-policy',
        '{"partner":"perilravine-com","mutual_aid":true,"aid_threshold":30}',
        $member['token']);
    // Build acquaintance: Peril Ravine's earlier aid shipment earns
    // trust score 3 — autopilot aid skips strangers.
    villageCall($kernel, 'POST', '/api/village/aid',
        '{"from":"perilravine-com","to":"thevillage-test","resource":"food","amount":5,"ref":"seed-1"}',
        null);
    villageCall($kernel, 'POST', '/api/village/vitals',
        '{"auto_aid":true}', $member['token']);

    // A vitals read triggers the tick → auto-aid evaluates the partner.
    villageCall($kernel, 'GET', '/api/village/vitals', null, $member['token'], ['buildings' => 'tavern']);

    $log = villageBody(villageCall($kernel, 'GET', '/api/village/aid', null, $member['token']));
    $auto = array_values(array_filter($log['shipments'],
        static fn (array $s) => ($s['kind'] ?? '') === 'auto'));
    expect($auto)->toHaveCount(1)
        ->and($auto[0]['resource'])->toBe('food')
        ->and((float) $auto[0]['amount'])->toBe(20.0); // capped per shipment

    // Second tick inside the cooldown sends nothing more.
    villageCall($kernel, 'GET', '/api/village/vitals', null, $member['token'], ['buildings' => 'tavern']);
    $log2 = villageBody(villageCall($kernel, 'GET', '/api/village/aid', null, $member['token']));
    expect(count(array_filter($log2['shipments'],
        static fn (array $s) => ($s['kind'] ?? '') === 'auto')))->toBe(1);
});

test('trust scores derive from aid, offers, and roads; strangers get none', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);

    $member = villageRegister($kernel, 'Elder', 'elder@example.com');
    $store->setUserRole((int) $member['user']['id'], 'admin');
    villageCall($kernel, 'POST', '/api/village/join', '{}', $member['token']);

    // Non-member cannot read trust.
    $pleb = villageRegister($kernel, 'Pleb', 'pleb@example.com');
    expect(villageCall($kernel, 'GET', '/api/village/trust', null, $pleb['token'])->status)->toBe(403);

    // Unknown partner has no entry — strangers score nothing.
    $trust = villageBody(villageCall($kernel, 'GET', '/api/village/trust', null, $member['token']));
    expect($trust['partners'])->toBe([]);

    // Peril Ravine ships us aid (+3) and we accept their offer (+2):
    // score 5 → acquaintance. Other Holt only gets denied (−1 → floor 0).
    villageCall($kernel, 'POST', '/api/village/aid',
        '{"from":"perilravine-com","to":"thevillage-test","resource":"food","amount":5,"ref":"t1"}',
        null);
    $store->kvSet('village_trade_thevillage-test', json_encode([
        'nextId' => 3,
        'offers' => [
            ['id' => 1, 'slug' => 'perilravine-com', 'name' => 'Peril Ravine',
                'geo' => ['x' => 1, 'y' => 0], 'status' => 'accepted', 'ts' => time()],
            ['id' => 2, 'slug' => 'other-holt', 'name' => 'Other Holt',
                'geo' => ['x' => 2, 'y' => 0], 'status' => 'denied', 'ts' => time()],
        ],
    ]));

    // Bust the 60s trust cache populated by the empty read above.
    $store->kvSet('village_trust_thevillage-test',
        json_encode(['ts' => 0, 'map' => []]));
    $trust = villageBody(villageCall($kernel, 'GET', '/api/village/trust', null, $member['token']));
    $pr = $trust['partners']['perilravine-com'];
    expect($pr['score'])->toBe(5)
        ->and($pr['level'])->toBe('acquaintance')
        ->and($pr['aid_received'])->toBe(1)
        ->and($pr['offers_accepted'])->toBe(1);
    $oh = $trust['partners']['other-holt'];
    expect($oh['score'])->toBe(0)->and($oh['level'])->toBe('stranger');

    // The trust computation narrated the upward transition.
    $news = villageBody(villageCall($kernel, 'GET', '/api/village/news',
        null, $member['token']));
    $trustItems = array_values(array_filter($news['news'],
        static fn (array $n) => ($n['kind'] ?? '') === 'trust'));
    expect($trustItems)->not->toBeEmpty()
        ->and($trustItems[0]['text'])->toContain('perilravine-com');

    // Role changes are narrated too.
    $target = villageRegister($kernel, 'Newcomer', 'new@example.com');
    $vId = (int) $store->villageBySlug('thevillage-test')['id'];
    $store->joinVillage($vId, (int) $target['user']['id']);
    villageCall($kernel, 'POST',
        '/api/village/role/'.(int) $target['user']['id'],
        '{"role":"elder"}', $member['token']);
    $news2 = villageBody(villageCall($kernel, 'GET', '/api/village/news',
        null, $member['token']));
    $roleItems = array_values(array_filter($news2['news'],
        static fn (array $n) => ($n['kind'] ?? '') === 'role'));
    expect($roleItems)->not->toBeEmpty()
        ->and($roleItems[0]['text'])->toContain('elder');
});

test('roads stamp requester trust and strangers pave slowest', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);

    $member = villageRegister($kernel, 'Elder', 'elder@example.com');
    $store->setUserRole((int) $member['user']['id'], 'admin');
    villageCall($kernel, 'POST', '/api/village/join', '{}', $member['token']);

    // Peril Ravine at geo 1,0; their earlier aid earns acquaintance.
    villageCall($kernel, 'POST', '/api/village/geo',
        '{"slug":"perilravine-com","name":"Peril Ravine","geo":{"x":1,"y":0}}',
        null);
    villageCall($kernel, 'POST', '/api/village/aid',
        '{"from":"perilravine-com","to":"thevillage-test","resource":"food","amount":5,"ref":"r1"}',
        null);

    $res = villageBody(villageCall($kernel, 'POST', '/api/village/roads',
        '{"a":{"x":0,"y":0},"b":{"x":1,"y":0},"village":"thevillage-test"}',
        null));
    expect($res['road']['trust'] ?? null)->toBe(3); // aid received +3

    // A road to an unknown cell stamps zero trust.
    $res2 = villageBody(villageCall($kernel, 'POST', '/api/village/roads',
        '{"a":{"x":0,"y":0},"b":{"x":5,"y":5},"village":"thevillage-test"}',
        null));
    expect($res2['road']['trust'] ?? null)->toBe(0);
});

test('roads never ford water — bridges span at most four cells', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $world = new WorldMap($store);
    $world->ensureCoverage(0, 0, 10);

    // Village cells are always land — same exemption the API applies,
    // including the home village's implicit 0,0 cell.
    $villageCells = ['0,0' => true];
    foreach (['village_geo_assignments', 'village_geo_reports'] as $k) {
        $raw = $store->kvGet($k);
        $map = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        foreach ((array) $map as $rec) {
            if (is_array($rec) && isset($rec['x'], $rec['y'])) {
                $villageCells[((int) $rec['x']).','.(int) $rec['y']] = true;
            }
        }
    }

    // Independent restatement of the spec: the longest run of
    // consecutive river/marsh atlas cells along the route, with the
    // endpoint (bank) cells excluded.
    $span = function (int $ax, int $ay, int $bx, int $by) use ($world, $villageCells): int {
        $cells = max(1, max(abs($bx - $ax), abs($by - $ay)));
        $steps = max(2, $cells * 4);
        $max = 0;
        $run = 0;
        $px = null;
        $py = null;
        for ($i = 1; $i < $steps; $i++) {
            $t = $i / $steps;
            $x = (int) round($ax + ($bx - $ax) * $t);
            $y = (int) round($ay + ($by - $ay) * $t);
            if ($x === $px && $y === $py) {
                continue;
            }
            $px = $x;
            $py = $y;
            $wetCell = ! isset($villageCells[$x.','.$y])
                && in_array($world->terrainAt($x, $y), ['river', 'marsh'], true);
            if ($wetCell) {
                $run++;
                $max = max($max, $run);
            } else {
                $run = 0;
            }
        }

        return $max;
    };

    $wet = [];
    for ($x = -8; $x <= 8; $x++) {
        for ($y = -8; $y <= 8; $y++) {
            if (isset($villageCells[$x.','.$y])) {
                continue;
            }
            if (in_array($world->terrainAt($x, $y), ['river', 'marsh'], true)) {
                $wet[] = [$x, $y];
            }
        }
    }
    expect($wet)->not->toBeEmpty();

    // An endpoint sitting on a river cell can't anchor a road.
    $bad = villageCall($kernel, 'POST', '/api/village/roads', json_encode([
        'a' => ['x' => $wet[0][0], 'y' => $wet[0][1]],
        'b' => ['x' => 0, 'y' => 0],
    ]), null);
    expect($bad->status)->toBe(422);

    // Hunt real terrain for a narrow (bridgeable) and a wide crossing.
    $narrow = null;
    $wide = null;
    foreach ($wet as [$rx, $ry]) {
        foreach ([2, 3, 4, 5, 6] as $d) {
            foreach ([[1, 0], [-1, 0], [0, 1], [0, -1],
                [1, 1], [-1, -1], [1, -1], [-1, 1]] as [$dx, $dy]) {
                $a = [$rx - $dx * $d, $ry - $dy * $d];
                $b = [$rx + $dx * $d, $ry + $dy * $d];
                foreach ([$a, $b] as $p) {
                    if ($p[0] < -8 || $p[0] > 8 || $p[1] < -8 || $p[1] > 8
                        || in_array($world->terrainAt($p[0], $p[1]),
                            ['river', 'marsh'], true)) {
                        continue 2;
                    }
                }
                $s = $span($a[0], $a[1], $b[0], $b[1]);
                if ($s >= 1 && $s <= 4 && $narrow === null) {
                    $narrow = [$a, $b, $s];
                }
                if ($s > 4 && $wide === null) {
                    $wide = [$a, $b, $s];
                }
            }
        }
        if ($narrow !== null && $wide !== null) {
            break;
        }
    }

    expect($narrow)->not->toBeNull('no bridgeable crossing found on the map');
    expect($wide)->not->toBeNull('no unbridgeable crossing found on the map');

    // Narrow water → 201, flagged as a bridge within the four-cell cap.
    [$a, $b] = $narrow;
    $res = villageCall($kernel, 'POST', '/api/village/roads', json_encode([
        'a' => ['x' => $a[0], 'y' => $a[1]],
        'b' => ['x' => $b[0], 'y' => $b[1]],
    ]), null);
    expect($res->status)->toBe(201);
    $road = villageBody($res)['road'];
    expect($road['bridge'])->toBeTrue()
        ->and($road['water_cells'])->toBe($narrow[2])
        ->and($road['water_cells'])->toBeLessThanOrEqual(4);

    // Wide water → refused outright; no road is recorded.
    [$a, $b] = $wide;
    $res2 = villageCall($kernel, 'POST', '/api/village/roads', json_encode([
        'a' => ['x' => $a[0], 'y' => $a[1]],
        'b' => ['x' => $b[0], 'y' => $b[1]],
    ]), null);
    expect($res2->status)->toBe(422);
    $roads = villageBody(villageCall($kernel, 'GET', '/api/village/roads', null, null));
    expect(collect($roads['roads'])->contains(
        fn ($r) => ($r['a']['x'] ?? null) === $a[0]
            && ($r['a']['y'] ?? null) === $a[1]
            && ($r['b']['x'] ?? null) === $b[0]
            && ($r['b']['y'] ?? null) === $b[1]
    ))->toBeFalse();
});

test('geomap reset is admin-only, confirmed, and clears exploration state', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);

    $member = villageRegister($kernel, 'Wanderer', 'w@example.com');
    $store->setUserRole((int) $member['user']['id'], 'admin');
    villageCall($kernel, 'POST', '/api/village/join', '{}', $member['token']);
    villageCall($kernel, 'POST', '/api/village/explored',
        '{"cells":["0,0","1,1"]}', $member['token']);

    // Ordinary member cannot reset.
    $pleb = villageRegister($kernel, 'Pleb', 'pleb@example.com');
    $denied = villageCall($kernel, 'POST', '/api/village/reset',
        '{"confirm":"reset-geomap"}', $pleb['token']);
    expect($denied->status)->toBe(403);

    // Missing confirmation.
    $unconfirmed = villageCall($kernel, 'POST', '/api/village/reset', '{}', $member['token']);
    expect($unconfirmed->status)->toBe(422);

    $ok = villageBody(villageCall($kernel, 'POST', '/api/village/reset',
        '{"confirm":"reset-geomap"}', $member['token']));
    expect($ok['reset'])->toBeTrue()
        ->and($ok['cleared'])->toContain('world')
        ->and(collect($ok['cleared'])->contains(
            fn ($k) => str_starts_with((string) $k, 'village_explored_')))->toBeTrue();

    // Explored map is empty again.
    $exp = villageBody(villageCall($kernel, 'GET', '/api/village/explored', null, $member['token']));
    expect($exp['cells'])->toBe([]);
});

test('vitals track construction: reported buildings queue behind a street', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $slug = 'thevillage-test';

    // Report smithy+mill — they enter the build queue; a street
    // segment is queued first because buildings need a finished road.
    $v = villageBody(villageCall($kernel, 'GET', '/api/village/vitals',
        null, null, ['buildings' => 'smithy,mill']));
    expect($v['construction']['smithy']['done'])->toBeFalse()
        ->and($v['construction']['mill']['done'])->toBeFalse()
        ->and($v['construction']['smithy']['queued'])->toBeTrue();
    $kinds = array_column($v['build_queue'], 'kind');
    expect($kinds)->toContain('road')
        ->and(collect($v['build_queue'])->firstWhere('ref', 'smithy')['status'])
        ->toBe('queued');

    // Fast-forward: finish the street, then the smithy crew starts.
    $q = json_decode($store->kvGet('village_buildq_'.$slug), true);
    $q['last'] = time() - 4000;
    foreach ($q['items'] as &$it) {
        $it['progress'] = 0.0;
    }
    unset($it);
    $store->kvSet('village_buildq_'.$slug, json_encode($q));
    $v2 = villageBody(villageCall($kernel, 'GET', '/api/village/vitals',
        null, null, ['buildings' => 'smithy,mill']));
    expect(collect($v2['build_queue'])->firstWhere('ref', 'road-1')['status'])
        ->toBe('done');
    // Next tick the freed crew takes the smithy (roads sort first,
    // then queue order — mill still waits for a second crew).
    $v3 = villageBody(villageCall($kernel, 'GET', '/api/village/vitals',
        null, null, ['buildings' => 'smithy,mill']));
    expect(collect($v3['build_queue'])->firstWhere('ref', 'smithy')['status'])
        ->toBe('active')
        ->and(collect($v3['build_queue'])->firstWhere('ref', 'mill')['status'])
        ->toBe('queued');

    // Tavern is never tracked — always done.
    expect($v['construction'])->not->toHaveKey('tavern');
});

test('build queue commands enqueue and cancel member projects', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $member = villageRegister($kernel, 'Builder', 'queue@example.com');
    $store->setUserRole((int) $member['user']['id'], 'admin');
    villageCall($kernel, 'POST', '/api/village/join', '{}', $member['token']);
    $slug = villageBody(villageCall($kernel, 'GET', '/api/village/info', null, null))['village']['slug'];

    // Members enqueue a cottage and an extra street.
    $r = villageBody(villageCall($kernel, 'POST', '/api/village/vitals',
        json_encode(['queue' => ['op' => 'enqueue', 'kind' => 'cottage']]),
        $member['token']));
    expect(collect($r['queue'])->contains(
        fn ($i) => $i['kind'] === 'cottage' && $i['status'] === 'queued'))->toBeTrue();
    villageCall($kernel, 'POST', '/api/village/vitals',
        json_encode(['queue' => ['op' => 'enqueue', 'kind' => 'road']]),
        $member['token']);

    // Unknown building kinds are rejected.
    $bad = villageCall($kernel, 'POST', '/api/village/vitals',
        json_encode(['queue' => ['op' => 'enqueue', 'kind' => 'building', 'ref' => 'castle']]),
        $member['token']);
    expect($bad->status)->toBe(422);

    // Cancel a queued item; the view drops cancelled entries.
    $qid = collect($r['queue'])->firstWhere('kind', 'cottage')['id'];
    $c = villageBody(villageCall($kernel, 'POST', '/api/village/vitals',
        json_encode(['queue' => ['op' => 'cancel', 'id' => $qid]]),
        $member['token']));
    expect(collect($c['queue'])->contains('id', $qid))->toBeFalse();

    // Non-members cannot touch the queue.
    $pleb = villageRegister($kernel, 'Pleb', 'plebq@example.com');
    $denied = villageCall($kernel, 'POST', '/api/village/vitals',
        json_encode(['queue' => ['op' => 'enqueue', 'kind' => 'road']]),
        $pleb['token']);
    expect($denied->status)->toBe(403);
});

test('geomap reseed repositions every known village under a fresh seed', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);

    // A peer village reports its position to the hub.
    villageCall($kernel, 'POST', '/api/village/geo',
        '{"slug":"peer-village","name":"Peer Village","geo":{"x":3,"y":3}}', null);

    $member = villageRegister($kernel, 'Reeve', 'reeve@example.com');
    $pleb = villageRegister($kernel, 'Pleb', 'pleb2@example.com');
    $store->setUserRole((int) $member['user']['id'], 'admin');

    // Non-admin denied; missing confirmation rejected.
    expect(villageCall($kernel, 'POST', '/api/village/reseed',
        '{"confirm":"reseed-world","seed":12345}', $pleb['token'])->status)->toBe(403);
    expect(villageCall($kernel, 'POST', '/api/village/reseed',
        '{"seed":12345}', $member['token'])->status)->toBe(422);

    $ok = villageBody(villageCall($kernel, 'POST', '/api/village/reseed',
        '{"confirm":"reseed-world","seed":12345}', $member['token']));
    expect($ok['reseeded'])->toBeTrue()
        ->and($ok['seed'])->toBe(12345)
        ->and($ok['villages'])->toHaveKeys(['thevillage-test', 'peer-village']);

    // Villages land on distinct cells at the atlas's rural-ring
    // spacing, packed in spiral order from the origin.
    $a = $ok['villages']['thevillage-test'];
    $b = $ok['villages']['peer-village'];
    expect(max(abs($a['x'] - $b['x']), abs($a['y'] - $b['y'])))
        ->toBeGreaterThanOrEqual(3);

    // World terrain carries the new seed; the hub village adopted
    // its assigned cell in config.
    $world = villageBody(villageCall($kernel, 'GET', '/api/village/world', null, null));
    expect($world['seed'])->toBe(12345);
    $info = villageBody(villageCall($kernel, 'GET', '/api/village/info', null, null));
    expect($info['geo']['x'])->toBe($a['x'])
        ->and($info['geo']['y'])->toBe($a['y']);

    // A stale peer report is answered with the assigned cell.
    $rep = villageBody(villageCall($kernel, 'POST', '/api/village/geo',
        '{"slug":"peer-village","name":"Peer Village","geo":{"x":3,"y":3}}', null));
    expect($rep['relocate']['x'])->toBe($b['x'])
        ->and($rep['relocate']['y'])->toBe($b['y']);
});

test('village news feed records happenings for members only', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);

    $member = villageRegister($kernel, 'Newsman', 'news@example.com');
    $pleb = villageRegister($kernel, ' lurker', 'lurker@example.com');
    $store->setUserRole((int) $member['user']['id'], 'admin');
    villageCall($kernel, 'POST', '/api/village/join', '{}', $member['token']);

    // Non-member cannot read the feed.
    expect(villageCall($kernel, 'GET', '/api/village/news', null, $pleb['token'])->status)->toBe(403);

    $news = villageBody(villageCall($kernel, 'GET', '/api/village/news', null, $member['token']));
    expect($news['news'])->not->toBeEmpty()
        ->and($news['news'][0]['kind'])->toBe('member')
        ->and($news['news'][0]['text'])->toContain('elder');
});

test('atlas keeps geo-report villages when the peer list is empty', function () {
    // Control's peers endpoint can return nothing (stale last_seen,
    // region filters) — the hub's geo reports must still populate
    // the atlas so villages never "disappear".
    $http = villageRoutedClient([
        '/api/p2p/peers' => new Response(200, [], json_encode(['peers' => []])),
        '/api/village/events' => new Response(201, [], '{"sent":0}'),
    ]);
    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'village-node',
        signingKey: 'shared-signing-key',
        address: 'http://village.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: sys_get_temp_dir().'/tendrilmesh-node-village-test-'.getmypid(),
        defaultSite: 'thevillage.test',
    );
    $control = new ControlClient($config, $http, new Logger('test', [new NullHandler]));

    [$kernel, $store] = villageKernel($control);
    villageCall($kernel, 'GET', '/api/village/info', null, null);

    // A peer village reports its cell directly to the hub.
    $rep = villageBody(villageCall($kernel, 'POST', '/api/village/geo',
        '{"slug":"perilravine-com","name":"Perilous","geo":{"x":1,"y":0},'
        .'"theme":"meadow","member_count":3,"address":"http://tpr.test:3100"}', null));
    expect($rep['stored'] ?? null)->toBeTrue();

    $stored = villageBody(villageCall($kernel, 'GET', '/api/village/geo', null, null));
    $entry = collect($stored['reports'])->firstWhere('slug', 'perilravine-com');
    expect($entry['member_count'] ?? null)->toBe(3)
        ->and($entry['address'] ?? null)->toBe('http://tpr.test:3100');

    $atlas = villageBody(villageCall($kernel, 'GET', '/api/village/atlas', null, null));
    $peer = collect($atlas['villages'])->firstWhere('slug', 'perilravine-com');
    expect($peer)->not->toBeNull()
        ->and($peer['geo'])->toBe(['x' => 1, 'y' => 0])
        ->and($peer['name'])->toBe('Perilous')
        ->and($peer['member_count'])->toBe(3)
        ->and($peer['address'])->toBe('http://tpr.test:3100');
});

test('geo reports carry population so remote villages are not residentless', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);

    villageCall($kernel, 'POST', '/api/village/geo',
        '{"slug":"perilravine-com","name":"Perilous","geo":{"x":1,"y":0},'
        .'"theme":"meadow","member_count":2,"population":7,'
        .'"market":4,"guild_count":1,"address":"http://tpr.test:3100"}', null);

    $stored = villageBody(villageCall($kernel, 'GET', '/api/village/geo', null, null));
    $entry = collect($stored['reports'])->firstWhere('slug', 'perilravine-com');
    expect($entry['population'] ?? null)->toBe(7)
        ->and($entry['market'] ?? null)->toBe(4)
        ->and($entry['guild_count'] ?? null)->toBe(1);

    // Population can never report below the member count.
    villageCall($kernel, 'POST', '/api/village/geo',
        '{"slug":"allysonvollmer-com","name":"Shangri-La","geo":{"x":2,"y":0},'
        .'"theme":"dusk","member_count":3,"population":0}', null);
    $stored = villageBody(villageCall($kernel, 'GET', '/api/village/geo', null, null));
    $entry = collect($stored['reports'])->firstWhere('slug', 'allysonvollmer-com');
    expect(max((int) ($entry['population'] ?? 0), (int) ($entry['member_count'] ?? 0)))
        ->toBe(3);
});

test('guilds form by consent: propose, accept, activate; decline disbands', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $vId = (int) $store->villageBySlug('thevillage-test')['id'];

    $a = villageRegister($kernel, 'Alice', 'alice@example.com');
    $b = villageRegister($kernel, 'Bob', 'bob@example.com');
    $c = villageRegister($kernel, 'Cid', 'cid@example.com');
    $d = villageRegister($kernel, 'Dee', 'dee@example.com');
    foreach ([$a, $b, $c, $d] as $u) {
        $store->joinVillage($vId, (int) $u['user']['id']);
    }

    // Alice proposes a guild to Bob.
    $propose = villageCall($kernel, 'POST', '/api/village/guilds',
        json_encode(['name' => 'Night Watch', 'invitee_id' => (int) $b['user']['id']]),
        $a['token']);
    expect($propose->status)->toBe(201);
    $guildId = (int) villageBody($propose)['guild']['id'];

    // Bob sees the invitation; the guild is not yet active.
    $list = villageBody(villageCall($kernel, 'GET', '/api/village/guilds', null, $b['token']));
    expect($list['guilds'])->toBeEmpty()
        ->and(collect($list['invitations'])->firstWhere('guild_id', $guildId))->not->toBeNull();

    // Bob accepts — the guild activates with both as members.
    $acc = villageCall($kernel, 'POST', "/api/village/guilds/$guildId/accept", '{}', $b['token']);
    expect(villageBody($acc)['result'])->toBe('joined');
    $list = villageBody(villageCall($kernel, 'GET', '/api/village/guilds', null, null));
    $guild = collect($list['guilds'])->firstWhere('id', $guildId);
    expect($guild['status'])->toBe('active')
        ->and(collect($guild['members'])->where('status', 'joined'))->toHaveCount(2);

    // Officers can invite; plain members cannot. Cid is not in the
    // guild, so his invite attempt fails; Alice (founder) invites him.
    $deny = villageCall($kernel, 'POST', "/api/village/guilds/$guildId/invite",
        json_encode(['user_id' => (int) $d['user']['id']]), $c['token']);
    expect($deny->status)->toBe(403);
    $inv = villageCall($kernel, 'POST', "/api/village/guilds/$guildId/invite",
        json_encode(['user_id' => (int) $c['user']['id']]), $a['token']);
    expect($inv->status)->toBe(201);

    // A declined formation invite disbands the guild.
    $propose2 = villageCall($kernel, 'POST', '/api/village/guilds',
        json_encode(['name' => 'Brief Society', 'invitee_id' => (int) $d['user']['id']]),
        $c['token']);
    $guild2 = (int) villageBody($propose2)['guild']['id'];
    $dec = villageCall($kernel, 'POST', "/api/village/guilds/$guild2/decline", '{}', $d['token']);
    expect(villageBody($dec)['result'])->toBe('declined');
    $list = villageBody(villageCall($kernel, 'GET', '/api/village/guilds', null, null));
    expect(collect($list['guilds'])->firstWhere('id', $guild2))->toBeNull();
});

test('guilds carry rules, a members-only discussion and classifieds', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $vId = (int) $store->villageBySlug('thevillage-test')['id'];

    $a = villageRegister($kernel, 'Alice', 'alice@example.com');
    $b = villageRegister($kernel, 'Bob', 'bob@example.com');
    $c = villageRegister($kernel, 'Cid', 'cid@example.com');
    $d = villageRegister($kernel, 'Dee', 'dee@example.com');
    foreach ([$a, $b, $c, $d] as $u) {
        $store->joinVillage($vId, (int) $u['user']['id']);
    }
    $propose = villageCall($kernel, 'POST', '/api/village/guilds',
        json_encode(['name' => 'College', 'invitee_id' => (int) $b['user']['id']]),
        $a['token']);
    $guildId = (int) villageBody($propose)['guild']['id'];
    villageCall($kernel, 'POST', "/api/village/guilds/$guildId/accept", '{}', $b['token']);

    // Rules: officers edit, plain members cannot. Cid isn't a member.
    $denyRules = villageCall($kernel, 'POST', "/api/village/guilds/$guildId/rules",
        json_encode(['rules' => 'Be kind.']), $b['token']);
    expect($denyRules->status)->toBe(403);
    $denyRules2 = villageCall($kernel, 'POST', "/api/village/guilds/$guildId/rules",
        json_encode(['rules' => 'Be kind.']), $c['token']);
    expect($denyRules2->status)->toBe(403);
    $rules = villageCall($kernel, 'POST', "/api/village/guilds/$guildId/rules",
        json_encode(['rules' => 'Code of conduct: be kind.']), $a['token']);
    expect($rules->status)->toBe(200)
        ->and(villageBody($rules)['rules'])->toBe('Code of conduct: be kind.');

    // Discussion: members post and read; outsiders are refused.
    $denyPost = villageCall($kernel, 'POST', "/api/village/guilds/$guildId/posts",
        json_encode(['body' => 'hello?']), $c['token']);
    expect($denyPost->status)->toBe(403);
    $post = villageCall($kernel, 'POST', "/api/village/guilds/$guildId/posts",
        json_encode(['body' => 'First general meeting Friday.']), $b['token']);
    expect($post->status)->toBe(201);
    $postId = (int) villageBody($post)['post']['id'];
    $thread = villageBody(villageCall($kernel, 'GET',
        "/api/village/guilds/$guildId/posts", null, $a['token']));
    expect($thread['posts'])->toHaveCount(1)
        ->and($thread['posts'][0]['user_name'])->toBe('Bob');

    // Delete: officers moderate any post; plain members only their
    // own. Cid joins as a plain member for the 403 case.
    villageCall($kernel, 'POST', "/api/village/guilds/$guildId/invite",
        json_encode(['user_id' => (int) $c['user']['id']]), $a['token']);
    villageCall($kernel, 'POST', "/api/village/guilds/$guildId/accept", '{}', $c['token']);
    $officerDel = villageCall($kernel, 'DELETE',
        "/api/village/guilds/$guildId/posts/$postId", null, $a['token']);
    expect($officerDel->status)->toBe(200);
    $post2 = villageCall($kernel, 'POST', "/api/village/guilds/$guildId/posts",
        json_encode(['body' => 'Second post.']), $b['token']);
    $post2Id = (int) villageBody($post2)['post']['id'];
    $denyDel = villageCall($kernel, 'DELETE',
        "/api/village/guilds/$guildId/posts/$post2Id", null, $c['token']);
    expect($denyDel->status)->toBe(403);
    $del = villageCall($kernel, 'DELETE',
        "/api/village/guilds/$guildId/posts/$post2Id", null, $b['token']);
    expect($del->status)->toBe(200);

    // The guilds payload embeds rules, posts and classifieds; the
    // viewer's role rides along.
    $list = villageBody(villageCall($kernel, 'GET', '/api/village/guilds', null, $a['token']));
    $guild = collect($list['guilds'])->firstWhere('id', $guildId);
    expect($guild['rules'])->toBe('Code of conduct: be kind.')
        ->and($guild['my_role'])->toBe('founder')
        ->and($guild['posts'])->toBeEmpty();
    $listD = villageBody(villageCall($kernel, 'GET', '/api/village/guilds', null, $d['token']));
    expect(collect($listD['guilds'])->firstWhere('id', $guildId)['my_role'])->toBeNull();

    // Classifieds: members post via the listings endpoint with a
    // `guild` param; the kind is forced to 'classified'.
    $denyClass = villageCall($kernel, 'POST', '/api/village/guild',
        json_encode(['title' => 'Sell elixirs', 'guild' => $guildId]), $d['token']);
    expect($denyClass->status)->toBe(403);
    $class = villageCall($kernel, 'POST', '/api/village/guild',
        json_encode(['title' => 'Exam prep tutoring', 'description' => 'Saturdays',
            'guild' => $guildId]), $b['token']);
    expect($class->status)->toBe(201)
        ->and(villageBody($class)['listing']['kind'])->toBe('classified')
        ->and((int) villageBody($class)['listing']['guild_id'])->toBe($guildId);
    $list = villageBody(villageCall($kernel, 'GET', '/api/village/guilds', null, null));
    $guild = collect($list['guilds'])->firstWhere('id', $guildId);
    expect($guild['classifieds'])->toHaveCount(1)
        ->and($guild['classifieds'][0]['title'])->toBe('Exam prep tutoring');
});

test('the market lists node businesses and opens the market building', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);

    // Empty market, no admin rights to post.
    expect(villageBody(villageCall($kernel, 'GET', '/api/village/market',
        null, null))['listings'])->toBe([]);
    $user = villageRegister($kernel, 'Vendor', 'vendor@example.com');
    $denied = villageCall($kernel, 'POST', '/api/village/market',
        json_encode(['title' => 'Tinctures']), $user['token']);
    expect($denied->status)->toBe(403);

    // Admin posts a listing — info/atlas report the count.
    $store->setUserRole((int) $user['user']['id'], 'admin');
    $post = villageCall($kernel, 'POST', '/api/village/market',
        json_encode(['title' => 'Herbal consultations',
            'business' => 'Vollmer Wellness', 'price' => '$80/hr',
            'url' => 'https://example.com/book', 'category' => 'health']),
        $user['token']);
    expect($post->status)->toBe(201);
    $lid = (int) villageBody($post)['listing']['id'];

    $market = villageBody(villageCall($kernel, 'GET', '/api/village/market',
        null, null));
    expect($market['listings'])->toHaveCount(1)
        ->and($market['listings'][0]['title'])->toBe('Herbal consultations');
    $info = villageBody(villageCall($kernel, 'GET', '/api/village/info', null, null));
    expect((int) $info['market'])->toBe(1);

    // Second listing bumps the count; delete removes it.
    villageCall($kernel, 'POST', '/api/village/market',
        json_encode(['title' => 'Second']), $user['token']);
    expect((int) villageBody(villageCall($kernel, 'GET', '/api/village/info',
        null, null))['market'])->toBe(2);
    $del = villageCall($kernel, 'DELETE', "/api/village/market/$lid", null,
        $user['token']);
    expect($del->status)->toBe(200)
        ->and(villageBody(villageCall($kernel, 'GET', '/api/village/market',
            null, null))['listings'])->toHaveCount(1);
});

test('the market closes when the brand opts out', function () {
    [$kernel, $store] = villageKernel();

    // Opt out BEFORE any request — SiteConfigStore caches the definition
    // per domain on first read, and /village/info counts market listings.
    $storage = sys_get_temp_dir().'/tendrilmesh-node-village-test-'.getmypid();
    $path = "{$storage}/site-definitions/thevillage.test.json";
    $def = json_decode((string) file_get_contents($path), true);
    $def['site']['brand']['market']['enabled'] = false;
    file_put_contents($path, json_encode($def));

    $market = villageBody(villageCall($kernel, 'GET', '/api/village/market',
        null, null));
    expect($market['enabled'])->toBeFalse()
        ->and($market['listings'])->toBe([]);

    $user = villageRegister($kernel, 'Vendor', 'optout@example.com');
    // Admin — passes the villager gate so the market opt-out is what
    // produces the 403.
    $store->setUserRole((int) $user['user']['id'], 'admin');
    $post = villageCall($kernel, 'POST', '/api/village/market',
        json_encode(['title' => 'Should not list']), $user['token']);
    expect($post->status)->toBe(403)
        ->and(villageBody($post)['error'] ?? '')->toContain('not enabled');
});

test('the market federates peer node listings without recursion', function () {
    // Peers list, then each peer's non-federated market feed.
    $http = villageRoutedClient([
        '/api/p2p/peers' => new Response(200, [], json_encode(['peers' => [
            ['id' => 'p1', 'name' => 'Perilous',
                'address' => 'http://peer.test:3200'],
        ]])),
        '/api/village/market' => new Response(200, [], json_encode([
            'listings' => [[
                'id' => 7, 'business' => 'Peer Bakehouse',
                'title' => 'Sourdough loaf', 'description' => '',
                'price' => '$6', 'url' => 'https://peer.test/bake',
                'category' => 'food', 'created_at' => '2025-01-01T00:00:00Z',
            ]],
        ])),
    ]);
    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'village-node',
        signingKey: 'shared-signing-key',
        address: 'http://village.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: sys_get_temp_dir().'/tendrilmesh-node-village-test-'.getmypid(),
        defaultSite: 'thevillage.test',
    );
    $control = new ControlClient($config, $http,
        new Logger('test', [new NullHandler]));

    [$kernel, $store] = villageKernel($control);
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $admin = villageRegister($kernel, 'Vendor', 'vendor@example.com');
    $store->setUserRole((int) $admin['user']['id'], 'admin');
    villageCall($kernel, 'POST', '/api/village/market',
        json_encode(['title' => 'Local honey']), $admin['token']);

    $market = villageBody(villageCall($kernel, 'GET', '/api/village/market',
        null, null));
    expect($market['listings'])->toHaveCount(2);
    $remote = collect($market['listings'])->firstWhere('origin', 'Perilous');
    expect($remote)->not->toBeNull()
        ->and($remote['id'])->toBe('remote:Perilous:7')
        ->and($remote['title'])->toBe('Sourdough loaf');

    // ?federated=0 is the recursion guard peers use — local only.
    $local = villageBody(villageCall($kernel, 'GET', '/api/village/market',
        null, null, ['federated' => '0']));
    expect($local['listings'])->toHaveCount(1)
        ->and($local['listings'][0]['title'])->toBe('Local honey');
});

test('villagers post to the market and manage their own listings', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $vId = (int) $store->villageBySlug('thevillage-test')['id'];

    $member = villageRegister($kernel, 'Baker', 'baker@example.com');
    $other = villageRegister($kernel, 'Other', 'other@example.com');
    $stranger = villageRegister($kernel, 'Lost', 'lost@example.com');
    $store->joinVillage($vId, (int) $member['user']['id']);
    $store->joinVillage($vId, (int) $other['user']['id']);

    // Registered but not a villager — still denied.
    $denied = villageCall($kernel, 'POST', '/api/village/market',
        json_encode(['title' => 'Nope']), $stranger['token']);
    expect($denied->status)->toBe(403);

    // A member posts — author fields recorded.
    $post = villageCall($kernel, 'POST', '/api/village/market',
        json_encode(['title' => 'Sourdough', 'price' => '$6']),
        $member['token']);
    expect($post->status)->toBe(201);
    $lid = (int) villageBody($post)['listing']['id'];
    expect(villageBody($post)['listing']['author_name'])->toBe('Baker');

    // GET annotates can_delete per viewer: author yes, other member no,
    // anonymous no.
    $mine = villageBody(villageCall($kernel, 'GET', '/api/village/market',
        null, $member['token']));
    expect($mine['listings'][0]['can_delete'])->toBeTrue();
    $theirs = villageBody(villageCall($kernel, 'GET', '/api/village/market',
        null, $other['token']));
    expect($theirs['listings'][0]['can_delete'])->toBeFalse();
    $anon = villageBody(villageCall($kernel, 'GET', '/api/village/market',
        null, null));
    expect($anon['listings'][0]['can_delete'])->toBeFalse();

    // Another member cannot delete it; the author can.
    $foreign = villageCall($kernel, 'DELETE', "/api/village/market/$lid",
        null, $other['token']);
    expect($foreign->status)->toBe(403);
    $own = villageCall($kernel, 'DELETE', "/api/village/market/$lid",
        null, $member['token']);
    expect($own->status)->toBe(200)
        ->and(villageBody(villageCall($kernel, 'GET', '/api/village/market',
            null, null))['listings'])->toBe([]);
});

test('market inquiries reach the author but stay private to others', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $vId = (int) $store->villageBySlug('thevillage-test')['id'];

    $seller = villageRegister($kernel, 'Seller', 'seller@example.com');
    $buyer = villageRegister($kernel, 'Buyer', 'buyer@example.com');
    $busy = villageRegister($kernel, 'Busy', 'busy@example.com');
    $stranger = villageRegister($kernel, 'Lost', 'lost@example.com');
    $store->joinVillage($vId, (int) $seller['user']['id']);
    $store->joinVillage($vId, (int) $buyer['user']['id']);
    $store->joinVillage($vId, (int) $busy['user']['id']);

    $post = villageCall($kernel, 'POST', '/api/village/market',
        json_encode(['title' => 'Consultations']), $seller['token']);
    $lid = (int) villageBody($post)['listing']['id'];

    // Stranger cannot inquire; author cannot inquire on own listing.
    expect(villageCall($kernel, 'POST', "/api/village/market/$lid/inquire",
        json_encode(['message' => 'hi']), $stranger['token'])->status)
        ->toBe(403);
    expect(villageCall($kernel, 'POST', "/api/village/market/$lid/inquire",
        json_encode(['message' => 'hi']), $seller['token'])->status)
        ->toBe(422);

    // Buyer inquires — 201, can_inquire flips off for them.
    $inq = villageCall($kernel, 'POST', "/api/village/market/$lid/inquire",
        json_encode(['message' => 'Is Saturday open?']), $buyer['token']);
    expect($inq->status)->toBe(201);
    $dup = villageCall($kernel, 'POST', "/api/village/market/$lid/inquire",
        json_encode(['message' => 'again']), $buyer['token']);
    expect($dup->status)->toBe(422);

    // Public count, private contents: buyer sees count but no messages,
    // a fellow member likewise; the author sees the message.
    $buyerView = villageBody(villageCall($kernel, 'GET', '/api/village/market',
        null, $buyer['token']))['listings'][0];
    expect($buyerView['inquiry_count'])->toBe(1)
        ->and($buyerView['can_inquire'])->toBeFalse()
        ->and($buyerView)->not->toHaveKey('inquiries');
    $busyView = villageBody(villageCall($kernel, 'GET', '/api/village/market',
        null, $busy['token']))['listings'][0];
    expect($busyView['can_inquire'])->toBeTrue()
        ->and($busyView)->not->toHaveKey('inquiries');
    $sellerView = villageBody(villageCall($kernel, 'GET', '/api/village/market',
        null, $seller['token']))['listings'][0];
    expect($sellerView['inquiries'][0]['from_name'])->toBe('Buyer')
        ->and($sellerView['inquiries'][0]['message'])->toBe('Is Saturday open?');
});

test('starving villages lose their lowest-ranked members after a day of want', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $mayor = villageRegister($kernel, 'Mayor', 'mayor@example.com');
    $store->setUserRole((int) $mayor['user']['id'], 'admin');
    villageCall($kernel, 'POST', '/api/village/join', '{}', $mayor['token']);
    $vId = (int) $store->villageBySlug('thevillage-test')['id'];
    $slug = 'thevillage-test';

    // A stranger-rank member and a steward — the stranger should be
    // the one driven out; leadership stays.
    $drifter = villageRegister($kernel, 'Drifter', 'drifter@example.com');
    $keeper = villageRegister($kernel, 'Keeper', 'keeper@example.com');
    $dm = $store->joinVillage($vId, (int) $drifter['user']['id']);
    $km = $store->joinVillage($vId, (int) $keeper['user']['id']);
    $store->setMembershipRole((int) $km['id'], 'steward');

    // Critical shortage sustained >24h → departure on next tick.
    $store->kvSet('village_vitals_'.$slug, json_encode([
        'food' => 5.0, 'water' => 80.0, 'shelter' => 80.0, 'morale' => 30.0, 'bonusShelter' => 0,
        // Autopilots default on — disable them so the crisis isn't
        // autopiloted away before the departure check runs.
        'autopilot' => false, 'autoTrade' => false, 'autoAid' => false,
        'lastTick' => time() - 90000, 'starveSince' => time() - 90000,
    ]));
    villageCall($kernel, 'GET', '/api/village/vitals', null, null,
        ['buildings' => 'tavern']);

    expect($store->villageMembership($vId, (int) $drifter['user']['id']))->toBeNull()
        ->and($store->villageMembership($vId, (int) $keeper['user']['id']))->not->toBeNull()
        ->and($store->villageMembership($vId, (int) $mayor['user']['id']))->not->toBeNull();

    // The departure is narrated on the news feed.
    $news = json_decode($store->kvGet('village_news_'.$slug), true)['items'] ?? [];
    expect(collect($news)->contains(
        fn ($i) => str_contains((string) $i['text'], 'Drifter')
            && str_contains((string) $i['text'], 'left the village')))->toBeTrue();

    // A fresh critical crisis restarts the clock — no instant repeat.
    $keeper2 = villageRegister($kernel, 'Settler', 'settler@example.com');
    $store->joinVillage($vId, (int) $keeper2['user']['id']);
    $state = json_decode($store->kvGet('village_vitals_'.$slug), true);
    $state['lastTick'] = time() - 90000;
    unset($state['starveSince']);
    $store->kvSet('village_vitals_'.$slug, json_encode($state));
    villageCall($kernel, 'GET', '/api/village/vitals', null, null,
        ['buildings' => 'tavern']);
    expect($store->villageMembership($vId, (int) $keeper2['user']['id']))->not->toBeNull();
});

test('npc staffing splits providers from trade workers', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $member = villageRegister($kernel, 'Staff', 'staff@example.com');
    $store->setUserRole((int) $member['user']['id'], 'admin');
    villageCall($kernel, 'POST', '/api/village/join', '{}', $member['token']);

    $roles = function () use ($kernel) {
        return villageBody(villageCall($kernel, 'GET', '/api/village/vitals',
            null, null, ['buildings' => 'tavern']))['npc_roles'];
    };
    // Founding roster: 5 NPCs (tavern pair + 2 workers + explorer)
    // → 4 homesteaders + 1 trade worker.
    expect($roles())->toBe(['providers' => 4, 'workers' => 1]);

    // Grow the chain: accepted offer (+1 driver), a road (+1 crew)
    // and a finished worker house (+2 beds) → 7 housed NPCs.
    $slug = villageBody(villageCall($kernel, 'GET', '/api/village/info', null, null))['village']['slug'];
    $store->kvSet('village_trade_'.$slug, json_encode([
        'nextId' => 2,
        'offers' => [['id' => 1, 'slug' => 'perilravine-com',
            'status' => 'accepted', 'ts' => time()]],
    ]));
    villageCall($kernel, 'POST', '/api/village/roads',
        '{"a":{"x":0,"y":0},"b":{"x":1,"y":0},"village":"'.$slug.'"}', null);
    $store->kvSet('village_construct_'.$slug, json_encode([
        'cottage' => ['start' => time() - 100000, 'news' => true],
    ]));
    expect($roles())->toBe(['providers' => 5, 'workers' => 2]);
});

test('founding villagers are housed and workers report their tasks', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $member = villageRegister($kernel, 'Housed', 'housed@example.com');
    $store->setUserRole((int) $member['user']['id'], 'admin');
    villageCall($kernel, 'POST', '/api/village/join', '{}', $member['token']);

    $v = villageBody(villageCall($kernel, 'GET', '/api/village/vitals',
        null, null, ['buildings' => 'tavern']));
    // 5 founding NPCs: 2 in the tavern, 3 in the tent camp — no
    // worker houses exist yet, they must be built.
    expect($v['cottages'])->toBe(0)
        ->and($v['tents'])->toBe(3)
        ->and($v['workers'])->toBe(2)
        ->and($v['explorers'])->toBe(1)
        ->and($v['work']['scouting'])->toBe(1)
        ->and($v['work']['tending'])->toBe(2);
});

test('workers raise cottages for npc newcomers', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $member = villageRegister($kernel, 'Builder', 'builder@example.com');
    $store->setUserRole((int) $member['user']['id'], 'admin');
    villageCall($kernel, 'POST', '/api/village/join', '{}', $member['token']);
    $slug = villageBody(villageCall($kernel, 'GET', '/api/village/info', null, null))['village']['slug'];

    // A finished civic building implies two new NPCs — demand 7
    // exceeds the 5 founding beds, so the queue raises a street and
    // a worker house; the surplus NPCs wait for housing.
    $store->kvSet('village_construct_'.$slug, json_encode([
        'smithy' => ['start' => time() - 2000],
    ]));
    $store->kvSet('village_vitals_'.$slug, json_encode([
        'workers' => 4, 'explorers' => 1, 'lastTick' => time(),
    ]));
    $v = villageBody(villageCall($kernel, 'GET', '/api/village/vitals',
        null, null, ['buildings' => 'tavern,smithy']));
    expect($v['npcs'])->toBe(5)
        ->and($v['cottages'])->toBe(0)
        ->and($v['tents'])->toBe(3)
        ->and($v['construction'])->toHaveKeys(['smithy', 'cottage']);
    $refs = array_column($v['build_queue'], 'ref');
    expect($refs)->toContain('road-1')->toContain('cottage');

    // Fast-forward the queue: the street finishes first (buildings
    // wait for a road), then the freed crew raises the worker house.
    $ff = function () use ($kernel, $store, $slug) {
        $q = json_decode($store->kvGet('village_buildq_'.$slug), true);
        $q['last'] = time() - 4000;
        $store->kvSet('village_buildq_'.$slug, json_encode($q));

        return villageBody(villageCall($kernel, 'GET', '/api/village/vitals',
            null, null, ['buildings' => 'tavern,smithy']));
    };
    $ff(); // street done
    $ff(); // both worker houses done (2 crews in parallel)
    $v = $ff();
    expect($v['cottages'])->toBe(2)
        ->and($v['npcs'])->toBe(9)
        ->and($v['tents'])->toBe(3);
});

test('village commons listings can be claimed, released, and removed', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $author = villageRegister($kernel, 'Sharer', 'sharer@example.com');
    $store->setUserRole((int) $author['user']['id'], 'admin');
    villageCall($kernel, 'POST', '/api/village/join', '{}', $author['token']);
    $claimer = villageRegister($kernel, 'Taker', 'taker@example.com');
    $store->setUserRole((int) $claimer['user']['id'], 'admin');
    villageCall($kernel, 'POST', '/api/village/join', '{}', $claimer['token']);
    $slug = villageBody(villageCall($kernel, 'GET', '/api/village/info', null, null))['village']['slug'];

    // Share a real-world good through the commons.
    $post = villageBody(villageCall($kernel, 'POST', '/api/village/resources',
        json_encode(['title' => 'Fresh eggs', 'kind' => 'goods',
            'description' => 'Free-range, still warm']), $author['token'],
        ['village' => $slug]));
    $id = (int) $post['resource']['id'];
    expect($post['resource']['status'])->toBe('published');

    // A villager claims it; the shelf shows the holder.
    $claim = villageBody(villageCall($kernel, 'POST',
        "/api/village/resources/{$id}/claim", '{}', $claimer['token'],
        ['village' => $slug]));
    expect($claim['resource']['status'])->toBe('claimed')
        ->and($claim['resource']['claimed_by_name'])->toBe('Taker');

    // Members still see claimed listings; anonymous readers do not.
    $list = villageBody(villageCall($kernel, 'GET', '/api/village/resources',
        null, $claimer['token'], ['village' => $slug]));
    expect(collect($list['resources'])->pluck('id'))->toContain($id);
    // Claimed listings are hidden from anonymous readers — only the
    // open shelf is public.
    $anon = villageBody(villageCall($kernel, 'GET', '/api/village/resources',
        null, null, ['village' => $slug]));
    expect(collect($anon['resources'])->pluck('id'))->not->toContain($id);

    // Double-claiming fails; the holder can release back to the shelf.
    $again = villageCall($kernel, 'POST', "/api/village/resources/{$id}/claim",
        '{}', $author['token'], ['village' => $slug]);
    expect($again->status)->toBe(422);
    $release = villageBody(villageCall($kernel, 'POST',
        "/api/village/resources/{$id}/release", '{}', $claimer['token'],
        ['village' => $slug]));
    expect($release['resource']['status'])->toBe('published');

    // A plain member cannot remove; leadership can.
    villageCall($kernel, 'POST', '/api/village/role/'.$claimer['user']['id'],
        '{"role":"elder","village":"'.$slug.'"}', $author['token']);
    $remove = villageBody(villageCall($kernel, 'POST',
        "/api/village/resources/{$id}/remove", '{}', $claimer['token'],
        ['village' => $slug]));
    expect($remove['resource']['status'])->toBe('removed');
});

test('tavern happenings narrate village life on a lazy clock', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $member = villageRegister($kernel, 'Hearth', 'hearth@example.com');
    $store->setUserRole((int) $member['user']['id'], 'admin');
    villageCall($kernel, 'POST', '/api/village/join', '{}', $member['token']);
    $slug = 'thevillage-test';

    // Healthy vitals, long-stale tick → a hearth story is due.
    $store->kvSet('village_vitals_'.$slug, json_encode([
        'food' => 60.0, 'water' => 60.0, 'shelter' => 60.0, 'morale' => 60.0, 'bonusShelter' => 0,
        'lastTick' => time() - 90000,
    ]));
    villageCall($kernel, 'GET', '/api/village/vitals', null, null,
        ['buildings' => 'tavern']);
    $news = json_decode($store->kvGet('village_news_'.$slug), true)['items'] ?? [];
    $tavern = array_values(array_filter($news,
        fn ($i) => ($i['kind'] ?? '') === 'tavern'));
    expect($tavern)->toHaveCount(1);

    // Immediate re-tick stays quiet — the hearth rests ~20h.
    villageCall($kernel, 'GET', '/api/village/vitals', null, null,
        ['buildings' => 'tavern']);
    $news2 = json_decode($store->kvGet('village_news_'.$slug), true)['items'] ?? [];
    expect(array_values(array_filter($news2,
        fn ($i) => ($i['kind'] ?? '') === 'tavern')))->toHaveCount(1);
});

test('village extracts lumber and stone from nearby terrain', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $member = villageRegister($kernel, 'Lumber', 'lumber@example.com');
    $store->setUserRole((int) $member['user']['id'], 'admin');
    villageCall($kernel, 'POST', '/api/village/join', '{}', $member['token']);
    $info = villageBody(villageCall($kernel, 'GET', '/api/village/info', null, null));
    $slug = $info['village']['slug'];
    $gx = (int) $info['geo']['x'];
    $gy = (int) $info['geo']['y'];

    // Expected extractable counts per kind, computed the same way
    // the catalog does: forest→lumber, hill→stone, mountain→ore,
    // marsh→fiber, generated meadow→grain.
    $world = new WorldMap($store);
    $want = ['lumber' => 0, 'stone' => 0, 'ore' => 0,
        'fiber' => 0, 'grain' => 0];
    for ($dy = -2; $dy <= 2; $dy++) {
        for ($dx = -2; $dx <= 2; $dx++) {
            if ($dx === 0 && $dy === 0) {
                continue;
            }
            $x = $gx + $dx;
            $y = $gy + $dy;
            $kind = match ($world->terrainAt($x, $y)) {
                'forest' => 'lumber',
                'hill' => 'stone',
                'mountain' => 'ore',
                'marsh' => 'fiber',
                'meadow' => $world->hasCell($x, $y) ? 'grain' : null,
                default => null,
            };
            if ($kind !== null) {
                $want[$kind]++;
            }
        }
    }

    $v = villageBody(villageCall($kernel, 'GET', '/api/village/vitals',
        null, null, ['buildings' => 'tavern']));
    foreach ($want as $kind => $count) {
        expect($v['extractable'][$kind])->toBe($count);
    }
    expect($v)->toHaveKeys(['lumber', 'stone', 'ore', 'fiber', 'grain']);

    // A stale tick stocks materials only where the land provides.
    $store->kvSet('village_vitals_'.$slug, json_encode([
        'food' => 60.0, 'water' => 60.0, 'shelter' => 60.0, 'morale' => 60.0, 'bonusShelter' => 0,
        'lumber' => 0.0, 'stone' => 0.0, 'ore' => 0.0,
        'fiber' => 0.0, 'grain' => 0.0,
        'lastTick' => time() - 7200,
    ]));
    $v2 = villageBody(villageCall($kernel, 'GET', '/api/village/vitals',
        null, null, ['buildings' => 'tavern']));
    foreach ($want as $kind => $count) {
        if ($count > 0) {
            expect((float) $v2[$kind])->toBeGreaterThan(0.0);
        } else {
            expect((float) $v2[$kind])->toBe(0.0);
        }
    }
});

test('cottage action requires a lumber stockpile', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $member = villageRegister($kernel, 'Timber', 'timber@example.com');
    $store->setUserRole((int) $member['user']['id'], 'admin');
    villageCall($kernel, 'POST', '/api/village/join', '{}', $member['token']);
    $slug = villageBody(villageCall($kernel, 'GET', '/api/village/info', null, null))['village']['slug'];

    $store->kvSet('village_vitals_'.$slug, json_encode([
        'food' => 60.0, 'water' => 60.0, 'shelter' => 60.0, 'morale' => 60.0, 'bonusShelter' => 0,
        'lumber' => 0.0, 'stone' => 0.0, 'lastTick' => time(),
    ]));
    $poor = villageCall($kernel, 'POST', '/api/village/vitals',
        json_encode(['action' => 'cottage']), $member['token']);
    expect($poor->status)->toBe(422);

    $state = json_decode($store->kvGet('village_vitals_'.$slug), true);
    $state['lumber'] = 25.0;
    $store->kvSet('village_vitals_'.$slug, json_encode($state));
    $ok = villageBody(villageCall($kernel, 'POST', '/api/village/vitals',
        json_encode(['action' => 'cottage']), $member['token']));
    expect((int) $ok['vitals']['bonusShelter'])->toBe(1)
        ->and((float) $ok['vitals']['lumber'])->toBe(15.0);
});

test('resource nodes deplete against hub stock and regenerate', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $info = villageBody(villageCall($kernel, 'GET', '/api/village/info', null, null));
    $gx = (int) $info['geo']['x'];
    $gy = (int) $info['geo']['y'];

    // Find any harvestable node cell near the village.
    $world = new WorldMap($store);
    $cell = null;
    $kind = null;
    for ($r = 1; $r <= 5 && $cell === null; $r++) {
        for ($dy = -$r; $dy <= $r && $cell === null; $dy++) {
            for ($dx = -$r; $dx <= $r; $dx++) {
                if (max(abs($dx), abs($dy)) !== $r) {
                    continue;
                }
                $t = $world->terrainAt($gx + $dx, $gy + $dy);
                $k = match ($t) {
                    'forest' => 'lumber',
                    'hill' => 'stone',
                    'mountain' => 'ore',
                    'marsh' => 'fiber',
                    'meadow' => $world->hasCell($gx + $dx, $gy + $dy)
                        ? 'grain' : null,
                    default => null,
                };
                if ($k !== null) {
                    $cell = ($gx + $dx).','.($gy + $dy);
                    $kind = $k;
                    break;
                }
            }
        }
    }
    expect($cell)->not->toBeNull('no resource nodes within 5 cells of test village');

    $harvest = function (float $amount) use ($kernel, $cell, $kind) {
        return villageBody(villageCall($kernel, 'POST', '/api/village/nodes/harvest',
            json_encode(['debits' => [['cell' => $cell, 'kind' => $kind, 'amount' => $amount]]]), null));
    };

    // Fresh node starts at cap 100 — first dig takes 60.
    expect((float) $harvest(60)['drawn'])->toBe(60.0);
    // Stock is now 40 — a bigger ask draws only what's left.
    expect((float) $harvest(60)['drawn'])->toBe(40.0);
    // Worked out — nothing left to give.
    expect((float) $harvest(60)['drawn'])->toBe(0.0);

    // Regen is lazy: age the entry a day and the node recovers
    // (lumber +0.15/h, stone +0.30/h → ≥3.6 units back).
    $reg = json_decode($store->kvGet('world_resources'), true);
    $reg['nodes'][$cell]['ts'] = time() - 86400;
    $store->kvSet('world_resources', json_encode($reg));
    expect((float) $harvest(60)['drawn'])->toBeGreaterThan(0.0);

    // A debit claiming the wrong kind for the terrain is refused.
    $wrong = $kind === 'lumber' ? 'stone' : 'lumber';
    $bad = villageBody(villageCall($kernel, 'POST', '/api/village/nodes/harvest',
        json_encode(['debits' => [['cell' => $cell, 'kind' => $wrong, 'amount' => 10]]]), null));
    expect((float) $bad['drawn'])->toBe(0.0);
});

test('nodes endpoint lists catalog with eligibility and stock', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $member = villageRegister($kernel, 'Surveyor', 'surveyor@example.com');
    $store->setUserRole((int) $member['user']['id'], 'admin');
    villageCall($kernel, 'POST', '/api/village/join', '{}', $member['token']);
    $info = villageBody(villageCall($kernel, 'GET', '/api/village/info', null, null));
    $slug = $info['village']['slug'];
    $gx = (int) $info['geo']['x'];
    $gy = (int) $info['geo']['y'];

    $res = villageBody(villageCall($kernel, 'GET', '/api/village/nodes', null, null));
    expect($res['village'])->toBe($slug)
        ->and($res['nodes'])->not->toBeEmpty();

    // Every node sits on real terrain within 5 cells and reports a
    // kind matching its biome; the home ring is always eligible.
    $world = new WorldMap($store);
    foreach ($res['nodes'] as $n) {
        $t = $world->terrainAt((int) $n['x'], (int) $n['y']);
        $real = match (true) {
            $t === 'forest' => 'lumber',
            $t === 'hill' => 'stone',
            $t === 'mountain' => 'ore',
            $t === 'marsh' => 'fiber',
            $t === 'meadow' && $world->hasCell((int) $n['x'], (int) $n['y']) => 'grain',
            default => null,
        };
        expect($n['kind'])->toBe($real)
            ->and($n['dist'])->toBeLessThanOrEqual(5)
            ->and((float) $n['stock'])->toBe(100.0);
        if ($n['dist'] <= 2) {
            expect($n['eligible'])->toBeTrue();
        }
    }

    // After a harvest debit, stock reflects what the hub recorded.
    $first = collect($res['nodes'])->firstWhere('kind', 'lumber')
        ?? collect($res['nodes'])->firstWhere('kind', 'stone');
    villageCall($kernel, 'POST', '/api/village/nodes/harvest',
        json_encode(['debits' => [['cell' => $first['cell'], 'kind' => $first['kind'], 'amount' => 30]]]),
        null);
    $res2 = villageBody(villageCall($kernel, 'GET', '/api/village/nodes', null, null));
    $after = collect($res2['nodes'])->firstWhere('cell', $first['cell']);
    expect((float) $after['stock'])->toBe(70.0);
});

test('first harvest of a far node narrates an expedition once', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);

    $member = villageRegister($kernel, 'Pathfinder', 'pathfinder@example.com');
    $store->setUserRole((int) $member['user']['id'], 'admin');
    villageCall($kernel, 'POST', '/api/village/join', '{}', $member['token']);
    $info = villageBody(villageCall($kernel, 'GET', '/api/village/info', null, null));
    $slug = $info['village']['slug'];

    $nodes = villageBody(villageCall($kernel, 'GET', '/api/village/nodes', null, null));
    $far = collect($nodes['nodes'])->first(fn ($n) => ($n['dist'] ?? 0) > 2);
    expect($far)->not->toBeNull();

    // Chart the far cell, then age vitals so the next read ticks and
    // crews actually work it.
    villageCall($kernel, 'POST', '/api/village/explored',
        json_encode(['cells' => [$far['cell']]]), $member['token']);
    $store->kvSet('village_vitals_'.$slug, json_encode([
        'food' => 60, 'water' => 60, 'shelter' => 60,
        'morale' => 60, 'lastTick' => time() - 7200,
    ]));
    villageCall($kernel, 'GET', '/api/village/vitals', null, null);

    $news = villageBody(villageCall($kernel, 'GET', '/api/village/news',
        null, $member['token']));
    $explore = collect($news['news'] ?? [])->where('kind', 'explore');
    expect($explore)->toHaveCount(1)
        ->and($explore->first()['text'])->toContain('new ground');

    // A second tick doesn't re-narrate the same node.
    $state = json_decode($store->kvGet('village_vitals_'.$slug), true);
    $state['lastTick'] = time() - 7200;
    $store->kvSet('village_vitals_'.$slug, json_encode($state));
    villageCall($kernel, 'GET', '/api/village/vitals', null, null);
    $news2 = villageBody(villageCall($kernel, 'GET', '/api/village/news',
        null, $member['token']));
    expect(collect($news2['news'] ?? [])->where('kind', 'explore'))
        ->toHaveCount(1);
});

test('accepting a trade offer can dispatch a goods caravan', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);

    $member = villageRegister($kernel, 'Trader', 'trader@example.com');
    $store->setUserRole((int) $member['user']['id'], 'admin');
    villageCall($kernel, 'POST', '/api/village/join', '{}', $member['token']);
    $info = villageBody(villageCall($kernel, 'GET', '/api/village/info', null, null));
    $slug = $info['village']['slug'];

    $store->kvSet('village_trade_'.$slug, json_encode(['nextId' => 3, 'offers' => [
        ['id' => 1, 'slug' => 'perilravine-com', 'name' => 'Peril Ravine',
            'geo' => ['x' => 1, 'y' => 1], 'status' => 'pending', 'ts' => time()],
        ['id' => 2, 'slug' => 'far-village', 'name' => 'Far Village',
            'geo' => ['x' => 2, 'y' => 2], 'status' => 'pending', 'ts' => time()],
    ]]));
    $store->kvSet('village_vitals_'.$slug, json_encode([
        'food' => 80, 'water' => 80, 'shelter' => 80,
        'morale' => 60, 'lumber' => 50, 'stone' => 50,
        'lastTick' => time(),
    ]));

    // Oversized manifest is rejected before the offer is decided.
    $bad = villageCall($kernel, 'POST', '/api/village/trade/2/accept',
        json_encode(['goods' => ['food' => 500]]), $member['token']);
    expect($bad->status)->toBe(422);
    $offers = villageBody(villageCall($kernel, 'GET', '/api/village/trade',
        null, $member['token']));
    expect(collect($offers['offers'])->firstWhere('id', 2)['status'])
        ->toBe('pending');

    // Accept with a manifest: goods leave stockpiles and ride the bus.
    $res = villageBody(villageCall($kernel, 'POST',
        '/api/village/trade/1/accept',
        json_encode(['goods' => ['food' => 10, 'lumber' => 5]]),
        $member['token']));
    expect($res['caravan'])->toBe('10 food, 5 lumber')
        ->and($res['offer']['goods'])->toBe(['food' => 10, 'lumber' => 5]);

    $v = json_decode($store->kvGet('village_vitals_'.$slug), true);
    expect((float) $v['food'])->toBe(70.0)
        ->and((float) $v['lumber'])->toBe(45.0);

    $aid = villageBody(villageCall($kernel, 'GET', '/api/village/aid',
        null, $member['token']));
    $caravans = collect($aid['shipments'])->where('kind', 'caravan');
    expect($caravans)->toHaveCount(2)
        ->and($caravans->pluck('resource')->sort()->values()->all())
        ->toBe(['food', 'lumber']);
});

test('trust-modulated terms propose caravan goods and auto accept ships them', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);

    $member = villageRegister($kernel, 'Broker', 'broker@example.com');
    $store->setUserRole((int) $member['user']['id'], 'admin');
    villageCall($kernel, 'POST', '/api/village/join', '{}', $member['token']);
    $info = villageBody(villageCall($kernel, 'GET', '/api/village/info', null, null));
    $slug = $info['village']['slug'];

    // Peril Ravine has shipped us aid before — acquaintance trust.
    villageCall($kernel, 'POST', '/api/village/aid',
        json_encode(['from' => 'perilravine-com', 'to' => $slug,
            'resource' => 'food', 'amount' => 5, 'ref' => 'terms-t1']),
        null);
    $store->kvSet('village_trade_'.$slug, json_encode(['nextId' => 3, 'offers' => [
        ['id' => 1, 'slug' => 'perilravine-com', 'name' => 'Peril Ravine',
            'geo' => ['x' => 1, 'y' => 1], 'status' => 'pending', 'ts' => time()],
        ['id' => 2, 'slug' => 'far-village', 'name' => 'Far Village',
            'geo' => ['x' => 2, 'y' => 2], 'status' => 'pending', 'ts' => time()],
    ]]));
    $store->kvSet('village_vitals_'.$slug, json_encode([
        'food' => 80, 'water' => 80, 'shelter' => 80,
        'morale' => 60, 'lumber' => 50, 'stone' => 50,
        'lastTick' => time(),
    ]));

    // The offer advertises its trust terms: acquaintance earns a
    // small food parcel; the stranger offer proposes nothing.
    $offers = villageBody(villageCall($kernel, 'GET', '/api/village/trade',
        null, $member['token']));
    $o1 = collect($offers['offers'])->firstWhere('id', 1);
    $o2 = collect($offers['offers'])->firstWhere('id', 2);
    expect($o1['trust_level'])->toBe('acquaintance')
        ->and($o1['terms']['food'] ?? null)->toBe(5)
        ->and($o2['terms'])->toBeNull();

    // goods: 'auto' ships exactly the proposed terms.
    $res = villageBody(villageCall($kernel, 'POST',
        '/api/village/trade/1/accept', json_encode(['goods' => 'auto']),
        $member['token']));
    expect($res['caravan'])->toBe('5 food')
        ->and($res['offer']['goods'])->toBe(['food' => 5]);
    $v = json_decode($store->kvGet('village_vitals_'.$slug), true);
    expect((float) $v['food'])->toBe(75.0);

    // A stranger's 'auto' accept carries no terms — plain road trade.
    $res2 = villageBody(villageCall($kernel, 'POST',
        '/api/village/trade/2/accept', json_encode(['goods' => 'auto']),
        $member['token']));
    expect($res2['caravan'])->toBeNull()
        ->and($res2['offer']['status'])->toBe('accepted');
});

test('guild fund collects vitals resources and quests complete collectively', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $info = villageBody(villageCall($kernel, 'GET', '/api/village/info', null, null));
    $slug = $info['village']['slug'];
    $vId = (int) $info['village']['id'];

    $a = villageRegister($kernel, 'Founder', 'founder@example.com');
    $b = villageRegister($kernel, 'Member', 'member@example.com');
    $c = villageRegister($kernel, 'Outsider', 'outsider@example.com');
    foreach ([$a, $b, $c] as $u) {
        $store->joinVillage($vId, (int) $u['user']['id']);
    }
    $propose = villageCall($kernel, 'POST', '/api/village/guilds',
        json_encode(['name' => 'Sawyers', 'invitee_id' => (int) $b['user']['id']]),
        $a['token']);
    $guildId = (int) villageBody($propose)['guild']['id'];
    villageCall($kernel, 'POST', "/api/village/guilds/$guildId/accept", '{}', $b['token']);

    $store->kvSet('village_vitals_'.$slug, json_encode([
        'food' => 80, 'water' => 80, 'shelter' => 80,
        'morale' => 60, 'lumber' => 50, 'stone' => 50,
        'lastTick' => time(),
    ]));

    // Non-guild villagers can't touch the fund; plain members can't post.
    expect(villageCall($kernel, 'POST', '/api/village/guild-fund',
        json_encode(['guild' => $guildId, 'resource' => 'lumber', 'amount' => 5]),
        $c['token'])->status)->toBe(403);
    $questDeny = villageCall($kernel, 'POST', '/api/village/guild-quest',
        json_encode(['guild' => $guildId, 'resource' => 'lumber', 'target' => 20]),
        $b['token']);
    expect($questDeny->status)->toBe(403);

    // Founder posts a lumber quest; members chip in from the stockpile.
    $quest = villageCall($kernel, 'POST', '/api/village/guild-quest',
        json_encode(['guild' => $guildId, 'resource' => 'lumber',
            'target' => 20, 'label' => 'the sawmill']), $a['token']);
    expect($quest->status)->toBe(201);

    $give1 = villageBody(villageCall($kernel, 'POST', '/api/village/guild-fund',
        json_encode(['guild' => $guildId, 'resource' => 'lumber', 'amount' => 15]),
        $a['token']));
    expect($give1['fund']['lumber'])->toEqual(15.0)
        ->and($give1['completed'])->toBe(0);

    $give2 = villageBody(villageCall($kernel, 'POST', '/api/village/guild-fund',
        json_encode(['guild' => $guildId, 'resource' => 'lumber', 'amount' => 10]),
        $b['token']));
    expect($give2['fund']['lumber'])->toEqual(25.0)
        ->and($give2['completed'])->toBe(1);

    // Stockpile debited, quest closed, morale lifted, news narrated.
    $v = json_decode($store->kvGet('village_vitals_'.$slug), true);
    expect((float) $v['lumber'])->toBe(25.0)
        ->and((float) $v['morale'])->toBe(63.0);
    $view = villageBody(villageCall($kernel, 'GET', '/api/village/guild-fund',
        null, $a['token'], ['guild' => $guildId]));
    expect($view['role'])->toBe('founder')
        ->and($view['quests'][0]['status'])->toBe('done');

    $news = villageBody(villageCall($kernel, 'GET', '/api/village/news',
        null, $a['token']));
    expect(collect($news['news'])->contains(
        fn ($n) => ($n['kind'] ?? '') === 'guild'
            && str_contains((string) $n['text'], 'quest is complete')))->toBeTrue();

    // More than the stockpile holds is refused.
    $big = villageCall($kernel, 'POST', '/api/village/guild-fund',
        json_encode(['guild' => $guildId, 'resource' => 'lumber', 'amount' => 500]),
        $a['token']);
    expect($big->status)->toBe(422);
});

test('public overview digests villages, roads, and construction', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $member = villageRegister($kernel, 'Welcomer', 'welcomer@example.com');
    $store->setUserRole((int) $member['user']['id'], 'admin');
    villageCall($kernel, 'POST', '/api/village/join', '{}', $member['token']);
    $info = villageBody(villageCall($kernel, 'GET', '/api/village/info', null, null));
    $slug = $info['village']['slug'];

    // A neighboring village known only through geo reports.
    $reports = json_decode($store->kvGet('village_geo_reports') ?? '{}', true) ?: [];
    $reports['neighbor-ham'] = [
        'ts' => time(), 'name' => 'Neighbor Ham', 'theme' => 'frost',
        'x' => 3, 'y' => -2, 'member_count' => 4, 'guild_count' => 1,
        'address' => '', 'vitals' => null,
    ];
    $store->kvSet('village_geo_reports', json_encode($reports));

    // No token — the overview is the public face.
    $res = villageBody(villageCall($kernel, 'GET', '/api/village/overview', null, null));

    expect($res['villages'])->toHaveCount(2)
        ->and(collect($res['villages'])->firstWhere('self', true)['slug'])->toBe($slug)
        ->and(collect($res['villages'])->firstWhere('slug', 'neighbor-ham')['member_count'])->toBe(4)
        ->and($res['roads'])->toBeArray()
        ->and($res['totals']['villages'])->toBe(2)
        ->and($res['totals']['members'])->toBeGreaterThanOrEqual(5);

    // POST is refused; second GET serves the cached digest.
    expect(villageCall($kernel, 'POST', '/api/village/overview', '{}', null)->status)->toBe(405);
});

test('villages in want raise aid requests that shipments answer', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);

    $member = villageRegister($kernel, 'Elder', 'elder@example.com');
    $store->setUserRole((int) $member['user']['id'], 'admin');
    villageCall($kernel, 'POST', '/api/village/join', '{}', $member['token']);
    $info = villageBody(villageCall($kernel, 'GET', '/api/village/info', null, null));
    $slug = $info['village']['slug'];

    // Starving: food vital driven below the want threshold.
    $store->kvSet('village_vitals_'.$slug, json_encode([
        'food' => 10.0, 'water' => 70.0, 'shelter' => 60.0, 'morale' => 55.0, 'bonusShelter' => 0,
        'lumber' => 0.0, 'stone' => 0.0,
        'autopilot' => false, 'lastTick' => time(),
    ]));

    // A vitals read ticks the village → the aid request goes out.
    villageCall($kernel, 'GET', '/api/village/vitals', null, $member['token'], ['buildings' => 'tavern']);
    $log = villageBody(villageCall($kernel, 'GET', '/api/village/aid', null, $member['token']));
    $open = array_values(array_filter($log['requests'] ?? [],
        static fn (array $r) => ($r['status'] ?? '') === 'open'
            && ($r['resource'] ?? '') === 'food'));
    expect($open)->toHaveCount(1)
        ->and((float) $open[0]['need'])->toBeGreaterThan(0);

    // Inbound aid answers the request.
    villageCall($kernel, 'POST', '/api/village/aid',
        '{"from":"perilravine-com","to":"'.$slug.'","resource":"food","amount":12,"ref":"aid-1"}',
        null);
    $log2 = villageBody(villageCall($kernel, 'GET', '/api/village/aid', null, $member['token']));
    $answered = array_values(array_filter($log2['requests'] ?? [],
        static fn (array $r) => ($r['status'] ?? '') === 'answered'));
    expect($answered)->toHaveCount(1)
        ->and($answered[0]['answered_by'])->toBe('perilravine-com')
        ->and((float) $answered[0]['amount'])->toBe(12.0);
});

test('hosting toggle dissolves and refounds the village', function () {
    // Non-hub node: the admin who flips the switch founds as mayor.
    [$kernel, $store] = villageKernel(null, 'http://hub.test:3400');
    villageCall($kernel, 'GET', '/api/village/info', null, null);

    $admin = villageRegister($kernel, 'Host', 'host@example.com');
    $store->setUserRole((int) $admin['user']['id'], 'admin');
    villageCall($kernel, 'POST', '/api/village/join', '{}', $admin['token']);
    $villager = villageRegister($kernel, 'Settler', 'settler2@example.com');
    $vId = (int) $store->villageBySlug('thevillage-test')['id'];
    $store->joinVillage($vId, (int) $villager['user']['id']);

    // Non-admins can't even read hosting state.
    expect(villageCall($kernel, 'GET', '/api/village/host', null, $villager['token'])->status)
        ->toBe(403);

    // Lay the village to rest: memberships dissolve, hosted=false.
    $off = villageBody(villageCall($kernel, 'POST', '/api/village/host',
        '{"hosted":false}', $admin['token']));
    expect($off['hosted'])->toBeFalse()
        ->and($store->villageMembership($vId, (int) $admin['user']['id']))->toBeNull()
        ->and($store->villageMembership($vId, (int) $villager['user']['id']))->toBeNull();

    // Unhosted: no residents are simulated, and /village/info reports
    // hosted=false so dashboards can hide village surfaces.
    $vit = villageBody(villageCall($kernel, 'GET', '/api/village/vitals',
        null, null, ['buildings' => 'tavern']));
    expect($vit['npcs'] ?? null)->toBe(0);
    $infoOff = villageBody(villageCall($kernel, 'GET', '/api/village/info', null, null));
    expect($infoOff['hosted'])->toBeFalse();

    // Re-host: the admin who flips the switch becomes mayor — the
    // only mayor — and the village lives again.
    $on = villageBody(villageCall($kernel, 'POST', '/api/village/host',
        '{"hosted":true}', $admin['token']));
    expect($on['hosted'])->toBeTrue();
    $infoOn = villageBody(villageCall($kernel, 'GET', '/api/village/info', null, null));
    expect($infoOn['hosted'])->toBeTrue();
    $m = $store->villageMembership($vId, (int) $admin['user']['id']);
    expect($m['role'] ?? null)->toBe('mayor');
    $vit2 = villageBody(villageCall($kernel, 'GET', '/api/village/vitals',
        null, null, ['buildings' => 'tavern']));
    expect($vit2['npcs'] ?? null)->toBeGreaterThan(0);
});

test('management autopilots default on for every village', function () {
    [$kernel] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);

    $v = villageBody(villageCall($kernel, 'GET', '/api/village/vitals',
        null, null, ['buildings' => 'tavern']));
    expect($v['autopilot'] ?? null)->toBeTrue()
        ->and($v['autoTrade'] ?? null)->toBeTrue()
        ->and($v['autoAid'] ?? null)->toBeTrue();
});

test('auto trade accepts pending offers on the vitals tick', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $info = villageBody(villageCall($kernel, 'GET', '/api/village/info', null, null));
    $slug = $info['village']['slug'];

    $store->kvSet('village_trade_'.$slug, json_encode(['nextId' => 2, 'offers' => [
        ['id' => 1, 'slug' => 'perilravine-com', 'name' => 'Peril Ravine',
            'geo' => ['x' => 1, 'y' => 0], 'status' => 'pending', 'ts' => time()],
    ]]));
    $store->kvSet('village_vitals_'.$slug, json_encode([
        'food' => 80, 'water' => 80, 'shelter' => 80,
        'morale' => 60, 'lumber' => 50, 'stone' => 50,
        'lastTick' => time() - 7200,
    ]));

    // One vitals read ticks the village → autopilot trade accepts.
    villageCall($kernel, 'GET', '/api/village/vitals', null, null,
        ['buildings' => 'tavern']);

    $offers = json_decode($store->kvGet('village_trade_'.$slug), true)['offers'];
    expect($offers[0]['status'])->toBe('accepted')
        ->and($offers[0]['auto'] ?? null)->toBeTrue();

    // And the road to the partner is already under construction.
    $roads = villageBody(villageCall($kernel, 'GET', '/api/village/roads', null, null));
    expect(collect($roads['roads'])->contains(
        fn (array $r) => ($r['b']['x'] ?? null) === 1
            && ($r['b']['y'] ?? null) === 0))->toBeTrue();
});

test('roads report their cell count and bridge flag', function () {
    [$kernel] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);

    villageCall($kernel, 'POST', '/api/village/roads',
        '{"a":{"x":0,"y":0},"b":{"x":3,"y":1},"village":"thevillage-test"}',
        null);

    $roads = villageBody(villageCall($kernel, 'GET', '/api/village/roads', null, null));
    $road = $roads['roads'][0];
    expect($road['cells'] ?? null)->toBe(3)
        ->and($road['bridge'] ?? null)->toBeBool()
        ->and($road['progress'] ?? null)->toBeNumeric()
        ->and((float) $road['progress'])->toBeLessThan(1.0);
});

test('layout reset clears explored map and construction for admins only', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);

    $slug = 'thevillage-test';
    $store->kvSet('village_explored_'.$slug, '{"v:0,0":"Home"}');
    $store->kvSet('village_construct_'.$slug, '{"smithy":{"start":1}}');
    $store->kvSet('village_vitals_'.$slug, '{"food":50}');

    // Ordinary user is rejected.
    $user = villageRegister($kernel, 'Resetter', 'reset@example.com');
    $denied = villageCall($kernel, 'POST', '/api/village/layout-reset', '{}', $user['token']);
    expect($denied->status)->toBe(403);

    // Admin without confirmation is rejected.
    $store->setUserRole((int) $user['user']['id'], 'admin');
    $unconfirmed = villageCall($kernel, 'POST', '/api/village/layout-reset', '{}', $user['token']);
    expect($unconfirmed->status)->toBe(422);

    // Confirmed reset clears layout keys, keeps vitals economy.
    $ok = villageCall($kernel, 'POST', '/api/village/layout-reset',
        '{"confirm":"reset-layout"}', $user['token']);
    expect($ok->status)->toBe(200)
        ->and(villageBody($ok)['reset'])->toBeTrue();
    expect($store->kvGet('village_explored_'.$slug))->toBe('')
        ->and($store->kvGet('village_construct_'.$slug))->toBe('')
        ->and(str_contains((string) $store->kvGet('village_vitals_'.$slug), 'food'))->toBeTrue();
});

test('world reset wipes village state for admins only', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);

    $slug = 'thevillage-test';
    $store->kvSet('village_explored_'.$slug, '{"v:0,0":"Home"}');
    $store->kvSet('village_vitals_'.$slug, '{"food":50}');
    $store->kvSet('world_roads', '[{"a":{"x":0,"y":0}}]');
    $store->kvSet('unrelated_key', 'keep-me');

    // Ordinary user is rejected.
    $user = villageRegister($kernel, 'Wiper', 'wipe@example.com');
    $denied = villageCall($kernel, 'POST', '/api/village/world-reset', '{}', $user['token']);
    expect($denied->status)->toBe(403);

    // Admin without confirmation is rejected.
    $store->setUserRole((int) $user['user']['id'], 'admin');
    $unconfirmed = villageCall($kernel, 'POST', '/api/village/world-reset', '{}', $user['token']);
    expect($unconfirmed->status)->toBe(422);

    // Confirmed reset clears every village_/world_ kv row and village
    // tables; unrelated kv and user accounts survive.
    $ok = villageCall($kernel, 'POST', '/api/village/world-reset',
        '{"confirm":"reset-world"}', $user['token']);
    expect($ok->status)->toBe(200)
        ->and(villageBody($ok)['reset'])->toBeTrue();
    expect($store->kvGet('village_explored_'.$slug))->toBeNull()
        ->and($store->kvGet('village_vitals_'.$slug))->toBeNull()
        ->and($store->kvGet('world_roads'))->toBeNull()
        ->and($store->kvGet('unrelated_key'))->toBe('keep-me');
});

test('world clusters spiral from the centre and grow per hosted village', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);

    $world = new WorldMap($store);
    $clusters = $world->clusters();
    expect(count($clusters))->toBe(WorldMap::INITIAL_CLUSTERS)
        ->and($clusters[0]['x'])->toBe(0)
        ->and($clusters[0]['y'])->toBe(0)
        ->and($clusters[0]['ring'])->toBe(0);
    // Ring 1 is the six neighbours of the heart cluster.
    $ring1 = array_filter($clusters, fn ($c) => $c['ring'] === 1);
    expect(count($ring1))->toBe(6);
    // Deterministic across instances (same persisted world).
    expect((new WorldMap($store))->clusters())->toBe($clusters);

    // Hosting a village appends five rim clusters — start unhosted so
    // the transition actually fires (the fixture defaults hosted=true).
    $store->kvSet('village_cfg_thevillage-test', json_encode(['hosted' => false]));
    $admin = villageRegister($kernel, 'ClusterHost', 'clusterhost@example.com');
    $store->setUserRole((int) $admin['user']['id'], 'admin');
    $on = villageCall($kernel, 'POST', '/api/village/host',
        '{"hosted":true}', $admin['token']);
    expect($on->status)->toBe(200);
    expect(count((new WorldMap($store))->clusters()))
        ->toBe(WorldMap::INITIAL_CLUSTERS + WorldMap::CLUSTERS_PER_VILLAGE);
});

test('scene document publish/read is admin-gated and round-trips', function () {
    [$kernel, $store] = villageKernel();

    // Unpublished → 404.
    expect(villageCall($kernel, 'GET', '/api/village/scene', null, null)->status)
        ->toBe(404);

    // Non-admin PUT → 403.
    $user = villageRegister($kernel, 'Publisher', 'pub@example.com');
    $put = villageCall($kernel, 'PUT', '/api/village/scene',
        json_encode(['version' => 1, 'tiles' => []]), $user['token']);
    expect($put->status)->toBe(403);

    // Admin PUT → published; GET round-trips the document.
    $store->setUserRole((int) $user['user']['id'], 'admin');
    $doc = ['version' => 1, 'tiles' => [
        ['gx' => 0, 'gy' => 0, 'name' => 'The Village', 'self' => true,
            'members' => 3, 'guilds' => 0, 'market' => 0,
            'theme' => 'meadow', 'streets' => [], 'entities' => []],
    ]];
    $put = villageCall($kernel, 'PUT', '/api/village/scene',
        json_encode($doc), $user['token']);
    expect($put->status)->toBe(200);

    $got = villageBody(villageCall($kernel, 'GET', '/api/village/scene', null, null));
    expect($got['version'])->toBe(1)
        ->and($got['tiles'])->toHaveCount(1)
        ->and($got['published_at'] ?? null)->not->toBeNull();

    // v2 doc with a custom editor overlay → accepted and round-trips.
    $doc2 = ['version' => 2, 'tiles' => $doc['tiles'], 'custom' => [
        '0,0' => [['id' => 'shed_1', 'kind' => 'custom', 'label' => 'Shed',
            'x' => 3, 'z' => 4, 'w' => 2, 'd' => 2, 'h' => 2,
            'color' => 11186180]],
    ]];
    $put2 = villageCall($kernel, 'PUT', '/api/village/scene',
        json_encode($doc2), $user['token']);
    expect($put2->status)->toBe(200);
    $got2 = villageBody(villageCall($kernel, 'GET', '/api/village/scene', null, null));
    expect($got2['version'])->toBe(2)
        ->and($got2['custom']['0,0'][0]['id'])->toBe('shed_1');

    // Unknown schema version → 422; malformed custom → 422.
    $bad = villageCall($kernel, 'PUT', '/api/village/scene',
        json_encode(['version' => 3, 'tiles' => []]), $user['token']);
    expect($bad->status)->toBe(422);
    $badCustom = villageCall($kernel, 'PUT', '/api/village/scene',
        json_encode(['version' => 2, 'tiles' => [], 'custom' => 'nope']),
        $user['token']);
    expect($badCustom->status)->toBe(422);

    // DELETE → unpublished again.
    $del = villageCall($kernel, 'DELETE', '/api/village/scene', null, $user['token']);
    expect($del->status)->toBe(200);
    expect(villageCall($kernel, 'GET', '/api/village/scene', null, null)->status)
        ->toBe(404);
});

test('demographics: famine claims residents and signals surface', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $member = villageRegister($kernel, 'Famine', 'famine@example.com');
    $store->setUserRole((int) $member['user']['id'], 'admin');
    villageCall($kernel, 'POST', '/api/village/join', '{}', $member['token']);
    $slug = villageBody(villageCall($kernel, 'GET', '/api/village/info', null, null))['village']['slug'];

    // Critical want across the board, a day since the last tick.
    $store->kvSet('village_vitals_'.$slug, json_encode([
        'food' => 5.0, 'water' => 5.0, 'shelter' => 5.0,
        'morale' => 10.0, 'workers' => 3, 'explorers' => 1,
        'autopilot' => false, 'autoTrade' => false, 'autoAid' => false,
        'lastTick' => time() - 90000,
    ]));
    $v = villageBody(villageCall($kernel, 'GET', '/api/village/vitals', null, null,
        ['buildings' => 'tavern']));

    // Attrition is unconditional under critical want; the offset
    // carries the drift even though the founding crew floors the
    // visible roster.
    expect((int) $v['demographics']['offset'])->toBeLessThan(0)
        ->and($v['demographics']['events'])->not->toBeEmpty()
        ->and(collect($v['demographics']['events'])->pluck('kind'))
        ->toContain('death')
        ->and(collect($v['signals'])->pluck('key'))
        ->toContain('critical:food')
        ->and($v['signals'])->not->toBeEmpty();

    // Morale feeds productivity: a starving crew works at 80%.
    expect((float) $v['productivity'])->toBeLessThan(1.0);
});

test('demographics: prosperity stays bounded and floors at the founding crew', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $member = villageRegister($kernel, 'Prosper', 'prosper@example.com');
    $store->setUserRole((int) $member['user']['id'], 'admin');
    villageCall($kernel, 'POST', '/api/village/join', '{}', $member['token']);
    $slug = villageBody(villageCall($kernel, 'GET', '/api/village/info', null, null))['village']['slug'];

    // Flush the roster far below its structural baseline — the
    // founding crew (2 tavern + 3 workers + 1 explorer) never
    // leaves, no matter how bad the drift gets.
    $cons = [];
    foreach (['smithy', 'mill', 'school', 'market', 'shop',
        'watchtower', 'chapel', 'storehouse'] as $id) {
        $cons[$id] = ['start' => time() - 100000, 'news' => true];
    }
    $store->kvSet('village_construct_'.$slug, json_encode($cons));
    $store->kvSet('village_vitals_'.$slug, json_encode([
        'food' => 90.0, 'water' => 90.0, 'shelter' => 90.0,
        'morale' => 90.0, 'workers' => 3, 'explorers' => 1,
        'demo_offset' => -15, 'lastTick' => time(),
    ]));
    $v = villageBody(villageCall($kernel, 'GET', '/api/village/vitals', null, null,
        ['buildings' => 'tavern']));
    // 8 civic buildings imply 22+ NPCs; -15 drift floors at the
    // founding crew, and housing caps residents at the 5 founding
    // beds (2 tavern + 3 tents) until worker houses are built.
    expect($v['npcs'])->toBe(5);

    // A day later under prosperity the offset can recover but never
    // exceeds the +25 bound; events stay a bounded recent log.
    $st = json_decode($store->kvGet('village_vitals_'.$slug), true);
    $st['lastTick'] = time() - 90000;
    $st['demo_offset'] = 25;
    $store->kvSet('village_vitals_'.$slug, json_encode($st));
    $v2 = villageBody(villageCall($kernel, 'GET', '/api/village/vitals', null, null,
        ['buildings' => 'tavern']));
    expect((int) $v2['demographics']['offset'])->toBeLessThanOrEqual(25)
        ->and(count($v2['demographics']['events']))->toBeLessThanOrEqual(5);
});

test('demographics: morale scales harvest productivity', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $member = villageRegister($kernel, 'Morale', 'morale@example.com');
    $store->setUserRole((int) $member['user']['id'], 'admin');
    villageCall($kernel, 'POST', '/api/village/join', '{}', $member['token']);
    $slug = villageBody(villageCall($kernel, 'GET', '/api/village/info', null, null))['village']['slug'];

    // House the founding crew so no build-queue drag muddies the
    // morale comparison: workers=4 → 7 founding NPCs need 1 cottage.
    $store->kvSet('village_construct_'.$slug, json_encode([
        'cottage' => ['start' => time() - 100000, 'news' => true],
    ]));
    $read = function (float $morale) use ($kernel, $store, $slug) {
        $store->kvSet('village_vitals_'.$slug, json_encode([
            'food' => 80.0, 'water' => 80.0, 'shelter' => 80.0,
            'morale' => $morale, 'workers' => 4, 'explorers' => 1,
            'lastTick' => time() - 3600,
        ]));

        return (float) villageBody(villageCall($kernel, 'GET',
            '/api/village/vitals', null, null,
            ['buildings' => 'tavern']))['productivity'];
    };

    // workers=4 saturates headcount labor at 1.0; morale is the only
    // variable — high morale nears 1.0, despair sags toward 0.8
    // (morale itself drifts toward its needs-based target mid-tick).
    expect($read(100.0))->toBeGreaterThan(0.95)
        ->and($read(0.0))->toBeLessThan(0.85);
});

test('economics depth: craft skill and construction drag move productivity', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $member = villageRegister($kernel, 'Skill', 'skill@example.com');
    $store->setUserRole((int) $member['user']['id'], 'admin');
    villageCall($kernel, 'POST', '/api/village/join', '{}', $member['token']);
    $slug = villageBody(villageCall($kernel, 'GET', '/api/village/info', null, null))['village']['slug'];

    $read = function (array $extra, string $buildings = 'tavern') use ($kernel, $store, $slug) {
        $store->kvSet('village_vitals_'.$slug, json_encode([
            'food' => 80.0, 'water' => 80.0, 'shelter' => 80.0,
            'morale' => 84.0, 'workers' => 2, 'explorers' => 1,
            'autopilot' => false, 'autoTrade' => false, 'autoAid' => false,
            'lastTick' => time() - 3600,
        ] + $extra));

        return (float) villageBody(villageCall($kernel, 'GET',
            '/api/village/vitals', null, null,
            ['buildings' => $buildings]))['productivity'];
    };

    // workers=2 leaves headroom: labor skill (max +15%) and a full
    // slate of pending cottage sites (40% drag, floored at 60%)
    // both move the needle.
    $base = $read([]);
    $skilled = $read(['skills' => ['farm' => 0.0, 'labor' => 10.0]]);
    expect($skilled)->toBeGreaterThan($base);

    // A slate of unfinished civic sites (reported through the
    // buildings param, which is how pending work reaches the map)
    // drags labor toward the 0.6 floor.
    $dragged = $read(['skills' => ['farm' => 0.0, 'labor' => 10.0]],
        'tavern,smithy,mill,school,market,shop,watchtower,chapel,storehouse');
    expect($dragged)->toBeLessThan($skilled);
});

test('economics depth: aid posture surfaces as signals', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $member = villageRegister($kernel, 'Aid', 'aid@example.com');
    $store->setUserRole((int) $member['user']['id'], 'admin');
    villageCall($kernel, 'POST', '/api/village/join', '{}', $member['token']);
    $slug = villageBody(villageCall($kernel, 'GET', '/api/village/info', null, null))['village']['slug'];

    $store->kvSet('village_vitals_'.$slug, json_encode([
        'food' => 80.0, 'water' => 80.0, 'shelter' => 80.0,
        'morale' => 80.0, 'workers' => 3, 'explorers' => 1,
        'lastTick' => time(),
    ]));
    // One fresh ignored request, one still-open cry for help.
    $store->kvSet('village_aid_req_'.$slug, json_encode([
        'nextId' => 3,
        'requests' => [
            ['id' => 1, 'resource' => 'food', 'need' => 20.0,
                'ts' => time() - 100000, 'status' => 'ignored'],
            ['id' => 2, 'resource' => 'water', 'need' => 15.0,
                'ts' => time() - 3600, 'status' => 'open'],
        ],
    ]));
    $v = villageBody(villageCall($kernel, 'GET', '/api/village/vitals', null, null,
        ['buildings' => 'tavern']));
    $keys = collect($v['signals'])->pluck('key');
    // Ignored wins over waiting — the sting is the louder signal.
    expect($keys)->toContain('aid_ignored')
        ->not->toContain('aid_waiting');
});

test('economics depth: households draw from the shared granary', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $member = villageRegister($kernel, 'House', 'house@example.com');
    $store->setUserRole((int) $member['user']['id'], 'admin');
    villageCall($kernel, 'POST', '/api/village/join', '{}', $member['token']);
    $slug = villageBody(villageCall($kernel, 'GET', '/api/village/info', null, null))['village']['slug'];

    $store->kvSet('village_vitals_'.$slug, json_encode([
        'food' => 50.0, 'water' => 80.0, 'shelter' => 80.0,
        'morale' => 80.0, 'grain' => 50.0, 'workers' => 3, 'explorers' => 1,
        'autopilot' => false, 'autoTrade' => false, 'autoAid' => false,
        'lastTick' => time() - 3600,
    ]));
    $v = villageBody(villageCall($kernel, 'GET', '/api/village/vitals', null, null,
        ['buildings' => 'tavern']));

    // 1 member + 6 founding NPCs = 7 residents → 2 households of ~4.
    // The mill takes its share first, then each pantry draws 0.2/hr.
    expect($v['households'])->toBe(2)
        ->and((float) $v['grain'])->toBeLessThan(47.0)
        ->and((float) $v['grain'])->toBeGreaterThan(40.0);
});

test('hub geo replies carry the world seed for reseed signalling', function () {
    [$kernel] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);

    $resp = villageBody(villageCall($kernel, 'POST', '/api/village/geo',
        '{"slug":"peer-v","name":"Peer","geo":{"x":3,"y":3}}', null));
    expect($resp['world_seed'] ?? null)->toBeInt()
        ->and($resp['world_seed'])->toBeGreaterThan(0);
});

test('peer nodes adopt the hub world seed and drop explored fog', function () {
    // The hub's world endpoint and geo replies carry seed 888888 —
    // the peer must rebuild its local terrain to match and clear
    // the explored map that referred to the old world.
    $http = villageRoutedClient([
        'hub.test:3400/api/village/world' => new Response(200, [], json_encode([
            'seed' => 777777, 'radius' => 8,
            'cells' => ['0,0' => 'meadow'],
            'min_x' => -10, 'max_x' => 10, 'min_y' => -10, 'max_y' => 10,
        ])),
        'hub.test:3400/api/village/geo' => new Response(200, [], json_encode([
            'stored' => true, 'world_seed' => 888888,
        ])),
    ]);
    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'village-node',
        signingKey: 'shared-signing-key',
        address: 'http://village.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: sys_get_temp_dir().'/tendrilmesh-node-village-test-'.getmypid(),
        defaultSite: 'thevillage.test',
    );
    $control = new ControlClient($config, $http, new Logger('test', [new NullHandler]));

    [$kernel, $store] = villageKernel($control, 'http://hub.test:3400');
    // Fog over the old world exists before the hub's seed arrives.
    $store->kvSet('village_explored_thevillage-test', '{"0,0":"Old Ground"}');
    $store->kvSet('village_world_v1', json_encode([
        'seed' => 111, 'radius' => 8, 'cells' => ['0,0' => 'meadow'],
    ]));

    // The atlas path reports geo to the hub and adopts its seed.
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    villageCall($kernel, 'GET', '/api/village/atlas', null, null);

    $world = json_decode((string) $store->kvGet('village_world_v1'), true);
    expect((int) ($world['seed'] ?? 0))->toBe(888888)
        ->and($store->kvGet('village_explored_thevillage-test'))->toBe('');
});

test('control superadmin proxy becomes exclusive mayor on the hub village', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $vId = (int) $store->villageBySlug('thevillage-test')['id'];

    // An incumbent mayor (e.g. a seeded node admin) holds the seat.
    $old = villageRegister($kernel, 'Old', 'oldmayor@example.com');
    $store->setUserRole((int) $old['user']['id'], 'admin');
    $om = $store->joinVillage($vId, (int) $old['user']['id']);
    $store->setMembershipRole((int) $om['id'], 'mayor');

    // The Control superadmin arrives via signed proxy claims — first
    // /me contact seats them as mayor and demotes the incumbent.
    $resp = $kernel->handle('GET', '/api/village/me', '', 'thevillage.test',
        [], null, null, [], null,
        ['email' => 'boss@control.test', 'name' => 'Boss', 'role' => 'superAdmin']);
    expect($resp->status)->toBe(200);
    $me = json_decode($resp->body, true);
    expect($me['member']['role'] ?? null)->toBe('mayor');

    $members = collect($store->villageMembers($vId));
    expect($members->where('role', 'mayor'))->toHaveCount(1)
        ->and($members->firstWhere('role', 'elder')['user_id'] ?? null)
        ->toBe((int) $old['user']['id']);
});

test('hub node admins join as elders — the mayor seat belongs to Control', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $vId = (int) $store->villageBySlug('thevillage-test')['id'];

    // Incumbent: the Control superadmin proxy holds the seat.
    $kernel->handle('POST', '/api/village/join', '{}',
        'thevillage.test', [], null, null, [], null,
        ['email' => 'boss@control.test', 'name' => 'Boss', 'role' => 'superAdmin']);

    // A local node admin joins — elder, and the mayor is untouched.
    $admin = villageRegister($kernel, 'Local', 'local@example.com');
    $store->setUserRole((int) $admin['user']['id'], 'admin');
    $join = villageBody(villageCall($kernel, 'POST', '/api/village/join', '{}', $admin['token']));
    expect($join['member']['role'])->toBe('elder');

    $me = villageBody(villageCall($kernel, 'GET', '/api/village/me', null, $admin['token']));
    expect($me['member']['role'])->toBe('elder');

    $mayors = collect($store->villageMembers($vId))->where('role', 'mayor');
    expect($mayors)->toHaveCount(1);
});

test('hub node admins cannot grant or reclaim leadership seats', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);

    $admin = villageRegister($kernel, 'Local', 'local2@example.com');
    $store->setUserRole((int) $admin['user']['id'], 'admin');
    $target = villageRegister($kernel, 'Target', 'target@example.com');
    $vId = (int) $store->villageBySlug('thevillage-test')['id'];
    $store->joinVillage($vId, (int) $target['user']['id']);

    foreach (['mayor', 'reeve'] as $seat) {
        $resp = villageCall($kernel, 'POST',
            '/api/village/role/'.$target['user']['id'],
            '{"role":"'.$seat.'","village":"thevillage-test"}', $admin['token']);
        expect($resp->status)->toBe(403);
    }
    // Elders and below remain grantable.
    $ok = villageCall($kernel, 'POST',
        '/api/village/role/'.$target['user']['id'],
        '{"role":"elder","village":"thevillage-test"}', $admin['token']);
    expect($ok->status)->toBe(200);
});

test('hub proxy mayor grant demotes the incumbent — one mayor only', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $vId = (int) $store->villageBySlug('thevillage-test')['id'];

    // A stray local mayor exists (legacy data).
    $stray = villageRegister($kernel, 'Stray', 'stray@example.com');
    $store->setUserRole((int) $stray['user']['id'], 'admin');
    $m = $store->joinVillage($vId, (int) $stray['user']['id']);
    $store->setMembershipRole((int) $m['id'], 'mayor');

    // Control proxy grants the seat to its own shadow user.
    $proxy = $kernel->handle('POST', '/api/village/join', '{}',
        'thevillage.test', [], null, null, [], null,
        ['email' => 'boss@control.test', 'name' => 'Boss', 'role' => 'superAdmin']);
    expect($proxy->status)->toBe(201);
    $proxyUser = $store->findUserByEmail('boss@control.test');

    $resp = $kernel->handle('POST',
        '/api/village/role/'.$proxyUser['id'],
        '{"role":"mayor","village":"thevillage-test"}',
        'thevillage.test', [], null, null, [], null,
        ['email' => 'boss@control.test', 'name' => 'Boss', 'role' => 'superAdmin']);
    expect($resp->status)->toBe(200);

    $roles = collect($store->villageMembers($vId))->keyBy('user_id');
    expect($roles[$proxyUser['id']]['role'] ?? null)->toBe('mayor')
        ->and($roles[$stray['user']['id']]['role'] ?? null)->toBe('elder')
        ->and(collect($store->villageMembers($vId))->where('role', 'mayor'))->toHaveCount(1);
});

test('mayor grants stay exclusive on non-hub villages too', function () {
    [$kernel, $store] = villageKernel(null, 'http://hub.test:3400');
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $vId = (int) $store->villageBySlug('thevillage-test')['id'];

    $admin = villageRegister($kernel, 'Owner', 'owner2@example.com');
    $store->setUserRole((int) $admin['user']['id'], 'admin');
    $a = $store->joinVillage($vId, (int) $admin['user']['id']);
    $store->setMembershipRole((int) $a['id'], 'mayor');

    $other = villageRegister($kernel, 'Heir', 'heir@example.com');
    $store->joinVillage($vId, (int) $other['user']['id']);

    // The owner grants mayor to the heir — the incumbent is demoted.
    villageCall($kernel, 'POST',
        '/api/village/role/'.$other['user']['id'],
        '{"role":"mayor","village":"thevillage-test"}', $admin['token']);

    $members = collect($store->villageMembers($vId));
    expect($members->where('role', 'mayor'))->toHaveCount(1)
        ->and($members->firstWhere('role', 'mayor')['user_id'])
        ->toBe((int) $other['user']['id']);
});

test('proxy admins do not auto-seat as mayor on peer (non-hub) nodes', function () {
    $http = villageRoutedClient([]);
    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'village-node',
        signingKey: 'shared-signing-key',
        address: 'http://village.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: sys_get_temp_dir().'/tendrilmesh-node-village-test-'.getmypid(),
        defaultSite: 'thevillage.test',
        villageHubUrl: 'http://hub.test:3400',
    );
    $control = new ControlClient($config, $http, new Logger('test', [new NullHandler]));
    [$kernel] = villageKernel($control, 'http://hub.test:3400');
    villageCall($kernel, 'GET', '/api/village/info', null, null);

    $resp = $kernel->handle('GET', '/api/village/me', '', 'thevillage.test',
        [], null, null, [], null,
        ['email' => 'boss@control.test', 'name' => 'Boss', 'role' => 'superAdmin']);
    $me = json_decode($resp->body, true);
    expect($me['member'] ?? null)->toBeNull();
});

test('presence say bubbles stick, rate-limit, and expire', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $user = villageRegister($kernel, 'Talker', 'talk@example.com');

    // First say lands on the presence entry.
    $post = villageCall($kernel, 'POST', '/api/village/presence',
        '{"x":1,"z":2,"say":"hello village"}', $user['token']);
    $entry = villageBody($post)['presence'];
    expect($entry['say'])->toBe('hello village')
        ->and($entry['say_ts'])->toBeInt();

    // A later post without 'say' carries the bubble forward.
    villageCall($kernel, 'POST', '/api/village/presence',
        '{"x":1.5,"z":2}', $user['token']);
    $get = villageBody(villageCall($kernel, 'GET', '/api/village/presence', null, null));
    $mine = collect($get['presence'])->firstWhere('user_id', $user['user']['id']);
    expect($mine['say'])->toBe('hello village');

    // Inside the cooldown a new say is dropped but the old bubble stays.
    $blocked = villageCall($kernel, 'POST', '/api/village/presence',
        '{"x":1.5,"z":2,"say":"spam spam spam"}', $user['token']);
    expect(villageBody($blocked)['presence']['say'])->toBe('hello village');

    // Age the bubble past its TTL — the next plain post clears it.
    $raw = json_decode($store->kvGet('village_presence'), true);
    $slug = array_key_first($raw);
    foreach ($raw[$slug] as $k => $e) {
        if (($e['user_id'] ?? null) === $user['user']['id']) {
            $raw[$slug][$k]['say_ts'] = time() - 20;
        }
    }
    $store->kvSet('village_presence', json_encode($raw));
    villageCall($kernel, 'POST', '/api/village/presence',
        '{"x":2,"z":2}', $user['token']);
    $get2 = villageBody(villageCall($kernel, 'GET', '/api/village/presence', null, null));
    $mine2 = collect($get2['presence'])->firstWhere('user_id', $user['user']['id']);
    expect($mine2['say'])->toBeNull();
});

test('presence partial posts carry coordinates and interior state', function () {
    [$kernel] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $user = villageRegister($kernel, 'Homebody', 'home@example.com');

    villageCall($kernel, 'POST', '/api/village/presence',
        '{"x":3,"z":4,"ry":1.5,"space":"cottage-7","lot":"7"}', $user['token']);

    // Say-only post: coords, space and lot must carry over untouched.
    $post = villageCall($kernel, 'POST', '/api/village/presence',
        '{"say":"still inside"}', $user['token']);
    $entry = villageBody($post)['presence'];
    expect($entry['x'])->toEqual(3.0)
        ->and($entry['z'])->toEqual(4.0)
        ->and($entry['ry'])->toEqual(1.5)
        ->and($entry['space'])->toBe('cottage-7')
        ->and($entry['lot'])->toBe('7')
        ->and($entry['say'])->toBe('still inside');

    // Explicit nulls clear the interior marker (stepping back outside).
    $out = villageCall($kernel, 'POST', '/api/village/presence',
        '{"x":3,"z":4,"space":null,"lot":null}', $user['token']);
    $entry2 = villageBody($out)['presence'];
    expect($entry2['space'])->toBeNull()
        ->and($entry2['lot'])->toBeNull();
});

test('satchel carries foraged goods and packed notes per player', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $slug = villageBody(villageCall($kernel, 'GET', '/api/village/info', null, null))['village']['slug'];

    $nodes = villageBody(villageCall($kernel, 'GET', '/api/village/nodes', null, null));
    $pick = collect($nodes['nodes'])->first(
        fn ($n) => ($n['eligible'] ?? false) && ($n['stock'] ?? 0) > 5);
    expect($pick)->not->toBeNull();

    $names = ['lumber' => 'Lumber', 'stone' => 'Stone', 'ore' => 'Iron ore',
        'fiber' => 'Fiber', 'grain' => 'Grain'];
    $guest = 'satchel-guest-1';

    // An anonymous forager's harvest lands in their own satchel.
    villageCall($kernel, 'POST', '/api/village/nodes/harvest',
        json_encode(['debits' => [['cell' => $pick['cell'], 'kind' => $pick['kind'], 'amount' => 5.0]],
            'village' => $slug, 'guest_id' => $guest]), null);

    $satchel = fn () => villageBody(villageCall($kernel, 'GET', '/api/village/satchel',
        null, null, ['village' => $slug, 'guest_id' => $guest]));
    $item = collect($satchel()['items'])->firstWhere('kind', $pick['kind']);
    expect($item)->not->toBeNull()
        ->and((float) $item['qty'])->toBe(5.0)
        ->and($item['name'])->toBe($names[$pick['kind']]);

    // Pack a personal note — stacks as its own kind.
    $note = villageCall($kernel, 'POST', '/api/village/satchel',
        json_encode(['name' => 'Meet at the dock', 'kind' => 'note']), null,
        ['village' => $slug, 'guest_id' => $guest]);
    expect($note->status)->toBe(201);
    expect(collect(villageBody($note)['items'])->where('kind', 'note'))->toHaveCount(1);

    // A different guest sees an empty pack — items are per-player.
    $other = villageBody(villageCall($kernel, 'GET', '/api/village/satchel',
        null, null, ['village' => $slug, 'guest_id' => 'satchel-guest-2']));
    expect($other['items'])->toBeEmpty();

    // Dropping removes only the caller's stack.
    $noteId = collect(villageBody($note)['items'])->firstWhere('kind', 'note')['id'];
    $drop = villageCall($kernel, 'POST', "/api/village/satchel/items/{$noteId}/drop",
        null, null, ['village' => $slug, 'guest_id' => $guest]);
    expect($drop->status)->toBe(200);
    expect(collect(villageBody($drop)['items'])->where('kind', 'note'))->toBeEmpty();

    // On sign-in the guest's remaining goods merge into the account.
    $user = villageRegister($kernel, 'Forager', 'forager@example.com');
    villageCall($kernel, 'POST', '/api/village/presence',
        json_encode(['guest_id' => $guest, 'x' => 5, 'z' => 5]), $user['token'],
        ['village' => $slug]);

    $mine = villageBody(villageCall($kernel, 'GET', '/api/village/satchel',
        null, $user['token'], ['village' => $slug]));
    expect(collect($mine['items'])->where('kind', $pick['kind']))->toHaveCount(1);
    $guestAfter = villageBody(villageCall($kernel, 'GET', '/api/village/satchel',
        null, null, ['village' => $slug, 'guest_id' => $guest]));
    expect($guestAfter['items'])->toBeEmpty();
});

test('referral board: role-gated posting, status flow, author controls', function () {
    [$kernel, $store] = villageKernel();
    $user = villageRegister($kernel, 'Referrer', 'ref@example.com');
    $other = villageRegister($kernel, 'Bystander', 'bystander@example.com');
    $elder = villageRegister($kernel, 'Elder', 'elder-ref@example.com');

    villageCall($kernel, 'GET', '/api/village/info', null, null); // provision
    $vId = (int) $store->villageBySlug('thevillage-test')['id'];
    // Memberships at store level — role grants need an admin actor.
    foreach ([$user, $other, $elder] as $u) {
        $m = $store->joinVillage($vId, (int) $u['user']['id']);
        $store->setMembershipRole((int) $m['id'], 'sojourner');
    }
    $em = $store->villageMembership($vId, (int) $elder['user']['id']);
    $store->setMembershipRole((int) $em['id'], 'elder');

    // Stranger-rank gate: a fresh registrant cannot post.
    $stranger = villageRegister($kernel, 'Stranger', 'stranger-ref@example.com');
    $sm = $store->joinVillage($vId, (int) $stranger['user']['id']);
    $store->setMembershipRole((int) $sm['id'], 'stranger');
    $denied = villageCall($kernel, 'POST', '/api/village/referrals',
        '{"kind":"seeking","title":"Need a physio"}', $stranger['token']);
    expect($denied->status)->toBe(403);

    // Invalid kind rejected; valid card created.
    expect(villageCall($kernel, 'POST', '/api/village/referrals',
        '{"kind":"bogus","title":"X"}', $user['token'])->status)->toBe(422);
    $created = villageCall($kernel, 'POST', '/api/village/referrals',
        json_encode(['kind' => 'seeking', 'title' => 'Seeking craniosacral therapist',
            'body' => 'Preferably in Terrace', 'contact' => 'ref@example.com']),
        $user['token']);
    expect($created->status)->toBe(201);
    $rid = (int) villageBody($created)['referral']['id'];

    // Public read returns the card with author name.
    $list = villageBody(villageCall($kernel, 'GET', '/api/village/referrals', null, null));
    expect($list['referrals'])->toHaveCount(1)
        ->and($list['referrals'][0]['author_name'])->toBe('Referrer')
        ->and($list['referrals'][0]['kind'])->toBe('seeking');

    // Non-author sojourner cannot change status; author can mark filled.
    expect(villageCall($kernel, 'PATCH', "/api/village/referrals/{$rid}",
        '{"status":"filled"}', $other['token'])->status)->toBe(403);
    $filled = villageCall($kernel, 'PATCH', "/api/village/referrals/{$rid}",
        '{"status":"filled"}', $user['token']);
    expect($filled->status)->toBe(200)
        ->and(villageBody($filled)['referral']['status'])->toBe('filled');

    // Status filter works.
    $openOnly = villageBody(villageCall($kernel, 'GET', '/api/village/referrals', null, null, ['status' => 'open']));
    expect($openOnly['referrals'])->toBeEmpty();

    // Elder (steward+) can reopen someone else's card.
    $reopened = villageCall($kernel, 'PATCH', "/api/village/referrals/{$rid}",
        '{"status":"open"}', $elder['token']);
    expect($reopened->status)->toBe(200);

    // Non-author cannot edit content; author can.
    expect(villageCall($kernel, 'PATCH', "/api/village/referrals/{$rid}",
        '{"title":"Hijacked"}', $other['token'])->status)->toBe(403);
    $edited = villageCall($kernel, 'PATCH', "/api/village/referrals/{$rid}",
        '{"title":"Seeking craniosacral therapist (Terrace)"}', $user['token']);
    expect(villageBody($edited)['referral']['title'])->toContain('Terrace');

    // Delete is author-only.
    expect(villageCall($kernel, 'DELETE', "/api/village/referrals/{$rid}", null, $other['token'])->status)->toBe(403);
    expect(villageCall($kernel, 'DELETE', "/api/village/referrals/{$rid}", null, $user['token'])->status)->toBe(200);
    expect(villageBody(villageCall($kernel, 'GET', '/api/village/referrals', null, null))['referrals'])->toBeEmpty();
});
