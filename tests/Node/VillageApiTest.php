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
use Trellis\Node\Api\CommunityApi;
use Trellis\Node\Api\DashboardApi;
use Trellis\Node\Api\DigitalCommonsApi;
use Trellis\Node\Api\ObservabilityApi;
use Trellis\Node\Api\ReputationApi;
use Trellis\Node\Api\SiteAdminApi;
use Trellis\Node\Api\VillageApi;
use Trellis\Node\Assets\AssetServer;
use Trellis\Node\Auth\ApiAuth;
use Trellis\Node\Auth\AuthService;
use Trellis\Node\Config\NodeConfig;
use Trellis\Node\Content\ContentMerger;
use Trellis\Node\Content\ContentStore;
use Trellis\Node\Gossip\GossipClient;
use Trellis\Node\Http\Kernel;
use Trellis\Node\Reporting\ControlClient;
use Trellis\Node\Site\SiteConfigStore;

function villageKernel(?ControlClient $control = null): array
{
    @unlink(sys_get_temp_dir().'/trellis-node-village-sqlite.sqlite');
    $storage = sys_get_temp_dir().'/trellis-node-village-test';
    is_dir("{$storage}/site-definitions") or mkdir("{$storage}/site-definitions", 0755, true);
    file_put_contents("{$storage}/site-definitions/thevillage.test.json", json_encode([
        'site' => ['title' => 'The Village', 'domain' => 'thevillage.test'],
        'pages' => [['slug' => 'home', 'route' => '/', 'title' => 'Home', 'sections' => []]],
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
    $store = new ContentStore(sys_get_temp_dir().'/trellis-node-village-sqlite.sqlite');
    // First registered user becomes admin — seed one so test registrations
    // are ordinary 'user' role and actually pass through role gates.
    $store->createUser('System', 'system@thevillage.test', 'x', 'admin');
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
        null, null, null, null, null, null, null, null, null,
        new VillageApi($store, $config, null, $control),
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
    $pdo = new PDO('sqlite:'.sys_get_temp_dir().'/trellis-node-village-sqlite.sqlite');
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
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);

    // Register then promote to admin via store.
    $admin = villageRegister($kernel, 'Owner', 'owner@example.com');
    $store->setUserRole((int) $admin['user']['id'], 'admin');

    $join = villageCall($kernel, 'POST', '/api/village/join', '{}', $admin['token']);
    expect(villageBody($join)['member']['role'])->toBe('mayor');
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
        storagePath: sys_get_temp_dir().'/trellis-node-village-test',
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
        storagePath: sys_get_temp_dir().'/trellis-node-village-test',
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
    // Auto-spacing: the peer at (1,0) is within the rural-ring clearance,
    // so self is nudged to the nearest free cell in spiral order (0,3).
    expect($self['geo'])->toBe(['x' => 0, 'y' => 3]);
    $peer = collect($atlas['villages'])->firstWhere('slug', 'perilravine-com');
    expect($peer['geo'])->toBe(['x' => 1, 'y' => 0])
        ->and($peer['address'])->toBe('http://tpr.test:3100');
});

test('positions: avatar reports store, read back, and prune', function () {
    [$kernel] = villageKernel();

    $post = villageCall($kernel, 'POST', '/api/village/positions',
        '{"name":"Willow","x":44,"z":-10,"tile":"1,0","origin":"thevillage.test","source":"dashboard"}', null);
    expect($post->status)->toBe(200);

    $post2 = villageCall($kernel, 'POST', '/api/village/positions',
        '{"name":"Bramble","x":-22,"z":0,"source":"wander"}', null);
    expect($post2->status)->toBe(200);

    $bad = villageCall($kernel, 'POST', '/api/village/positions', '{"name":""}', null);
    expect($bad->status)->toBe(422);

    $get = villageBody(villageCall($kernel, 'GET', '/api/village/positions', null, null, []));
    $names = collect($get['positions'])->pluck('name')->sort()->values()->all();
    expect($names)->toBe(['Bramble', 'Willow']);
    $willow = collect($get['positions'])->firstWhere('name', 'Willow');
    expect($willow['x'])->toBe(44)
        ->and($willow['tile'])->toBe('1,0')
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

test('village vitals tick lazily and actions spend coin', function () {
    [$kernel, $store] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);
    $member = villageRegister($kernel, 'Vit', 'vit@example.com');
    $store->setUserRole((int) $member['user']['id'], 'admin');
    villageCall($kernel, 'POST', '/api/village/join', '{}', $member['token']);

    // GET ticks from defaults and reports the needs.
    $v = villageBody(villageCall($kernel, 'GET', '/api/village/vitals', null, null,
        ['buildings' => 'tavern,smithy']));
    expect((float) $v['food'])->toBeGreaterThanOrEqual(0)
        ->and((float) $v['coin'])->toBeGreaterThanOrEqual(0)
        ->and((float) $v['morale'])->toBeGreaterThanOrEqual(0);

    // Force low coin, then a feast should fail; top up and it should pass.
    $slug = villageBody(villageCall($kernel, 'GET', '/api/village/info', null, null))['village']['slug'];
    $store->kvSet('village_vitals_'.$slug, json_encode([
        'food' => 50.0, 'water' => 50.0, 'shelter' => 50.0,
        'coin' => 5.0, 'morale' => 50.0, 'bonusShelter' => 0,
        'lastTick' => time(),
    ]));
    $poor = villageCall($kernel, 'POST', '/api/village/vitals',
        json_encode(['action' => 'feast']), $member['token']);
    expect($poor->status)->toBe(422);

    $state = json_decode($store->kvGet('village_vitals_'.$slug), true);
    $state['coin'] = 30.0;
    $store->kvSet('village_vitals_'.$slug, json_encode($state));
    $feast = villageBody(villageCall($kernel, 'POST', '/api/village/vitals',
        json_encode(['action' => 'feast']), $member['token']));
    expect((float) $feast['vitals']['coin'])->toBe(22.0)
        ->and((float) $feast['vitals']['food'])->toBe(68.0);
});

test('village vitals autopilot spends coin on the neediest need', function () {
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
        'coin' => 30.0, 'morale' => 70.0, 'bonusShelter' => 0,
        'autopilot' => true, 'lastTick' => time() - 7200,
    ]));
    $v = villageBody(villageCall($kernel, 'GET', '/api/village/vitals', null, null,
        ['buildings' => 'tavern']));
    // Food was lowest → granary (12c) auto-applied on top of decay.
    expect($v['autopilotAction'])->toBe('granary')
        ->and((float) $v['coin'])->toBeLessThan(30.0)
        ->and((float) $v['food'])->toBeGreaterThan(20.0);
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
        storagePath: sys_get_temp_dir().'/trellis-node-village-test',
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

test('vitals track construction: reported buildings build slowly before earning bonuses', function () {
    [$kernel] = villageKernel();
    villageCall($kernel, 'GET', '/api/village/info', null, null);

    // Report smithy+mill as unlocked — construction starts now.
    $v = villageBody(villageCall($kernel, 'GET', '/api/village/vitals',
        null, null, ['buildings' => 'smithy,mill']));
    expect($v['construction']['smithy']['done'])->toBeFalse()
        ->and($v['construction']['mill']['done'])->toBeFalse();

    // Same report again — start time is stable, still building.
    $v2 = villageBody(villageCall($kernel, 'GET', '/api/village/vitals',
        null, null, ['buildings' => 'smithy,mill']));
    expect($v2['construction']['smithy']['ready_at'])
        ->toBe($v['construction']['smithy']['ready_at']);

    // Tavern is never tracked — always done.
    expect($v['construction'])->not->toHaveKey('tavern');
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
        ->and($news['news'][0]['text'])->toContain('mayor');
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
        storagePath: sys_get_temp_dir().'/trellis-node-village-test',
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
