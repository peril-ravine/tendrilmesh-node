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
use TendrilMesh\Node\Api\SocialApi;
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

function socialKernel(): array
{
    @unlink(sys_get_temp_dir().'/tendrilmesh-node-social-sqlite-'.getmypid().'.sqlite');
    $storage = sys_get_temp_dir().'/tendrilmesh-node-social-test-'.getmypid();
    is_dir("{$storage}/site-definitions") or mkdir("{$storage}/site-definitions", 0755, true);
    file_put_contents("{$storage}/site-definitions/thesocial.test.json", json_encode([
        'site' => ['title' => 'Social', 'domain' => 'thesocial.test'],
        'pages' => [['slug' => 'home', 'route' => '/', 'title' => 'Home', 'sections' => []]],
        // Workstream J: social + village are opt-in per site-def; the
        // community-market tests below exercise /api/village/market.
        'social' => true,
        'village' => true,
    ]));

    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'social-node',
        signingKey: 'shared-signing-key',
        address: 'http://social.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: $storage,
        defaultSite: 'thesocial.test',
    );
    $store = new ContentStore(sys_get_temp_dir().'/tendrilmesh-node-social-sqlite-'.getmypid().'.sqlite');
    $store->createUser('System', 'system@thesocial.test', 'x', 'admin');
    $store->kvSet('village_cfg_thesocial-test', json_encode(['hosted' => true]));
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
        new VillageApi($store, $config, null, null),
        null,
        new SocialApi($store),
    );

    return [$kernel, $store];
}
function socialCall(Kernel $kernel, string $method, string $path, ?string $body, ?string $token, array $query = []): object
{
    return $kernel->handle($method, $path, $body ?? '', 'thesocial.test', $query, null, $token);
}

function socialRegister(Kernel $kernel, string $name, string $email): array
{
    $response = socialCall($kernel, 'POST', '/api/auth/register',
        json_encode(['name' => $name, 'email' => $email, 'password' => 'password123']), null);
    $data = json_decode($response->body, true);

    return ['token' => 'Bearer '.$data['token'], 'user' => $data['user']];
}

function socialBody(object $response): array
{
    return json_decode($response->body, true);
}

test('social endpoints require auth for personal surfaces', function () {
    [$kernel] = socialKernel();

    expect(socialCall($kernel, 'GET', '/api/social/me', null, null)->status)->toBe(401)
        ->and(socialCall($kernel, 'GET', '/api/social/feed', null, null)->status)->toBe(401)
        ->and(socialCall($kernel, 'GET', '/api/social/directory', null, null, ['q' => 'al'])->status)->toBe(401)
        ->and(socialCall($kernel, 'POST', '/api/social/posts', '{"body":"hi"}', null)->status)->toBe(401);
});

test('onboarding sets bio, sends friend requests, marks onboarded', function () {
    [$kernel] = socialKernel();
    $a = socialRegister($kernel, 'Alice', 'alice@example.com');
    $b = socialRegister($kernel, 'Bob', 'bob@example.com');

    $me = socialBody(socialCall($kernel, 'GET', '/api/social/me', null, $a['token']));
    expect($me['onboarded'])->toBeFalse()
        ->and($me['user']['name'])->toBe('Alice');

    $res = socialBody(socialCall($kernel, 'POST', '/api/social/onboarding',
        json_encode(['bio' => 'Enjoys the quiet life', 'follow_ids' => [$b['user']['id']]]),
        $a['token']));
    expect($res['onboarded'])->toBeTrue()
        ->and($res['requests'][0]['status'])->toBe('requested');

    $me2 = socialBody(socialCall($kernel, 'GET', '/api/social/me', null, $a['token']));
    expect($me2['onboarded'])->toBeTrue()
        ->and($me2['user']['bio'])->toBe('Enjoys the quiet life');

    // Bob sees an incoming pending request.
    $follows = socialBody(socialCall($kernel, 'GET', '/api/social/follows', null, $b['token'],
        ['dir' => 'followers', 'status' => 'pending']));
    expect($follows['follows'])->toHaveCount(1)
        ->and($follows['counts']['pending_in'])->toBe(1);
});

test('friend requests accept into friends and feed reaches 3 degrees', function () {
    [$kernel] = socialKernel();
    $a = socialRegister($kernel, 'Ana', 'ana@example.com');
    $b = socialRegister($kernel, 'Ben', 'ben@example.com');
    $c = socialRegister($kernel, 'Cid', 'cid@example.com');
    $d = socialRegister($kernel, 'Dee', 'dee@example.com');

    // A → B request, B accepts → friends.
    socialCall($kernel, 'POST', '/api/social/follow/'.$b['user']['id'], '{}', $a['token']);
    $acc = socialBody(socialCall($kernel, 'POST',
        '/api/social/follow/'.$a['user']['id'].'/accept', '{}', $b['token']));
    expect($acc['status'])->toBe('friends');

    // B → C request, C accepts → B and C friends; C is A's friend-of-friend.
    socialCall($kernel, 'POST', '/api/social/follow/'.$c['user']['id'], '{}', $b['token']);
    socialCall($kernel, 'POST', '/api/social/follow/'.$b['user']['id'].'/accept', '{}', $c['token']);

    // D is a stranger — no connection.
    foreach ([['Ana posts', $a], ['Ben posts', $b], ['Cid posts', $c], ['Dee posts', $d]] as [$body, $u]) {
        socialCall($kernel, 'POST', '/api/social/posts',
            json_encode(['body' => $body]), $u['token']);
    }

    $feed = socialBody(socialCall($kernel, 'GET', '/api/social/feed', null, $a['token']));
    $bodies = array_column($feed['posts'], 'body');
    expect($bodies)->toContain('Ana posts')
        ->toContain('Ben posts')   // degree 1
        ->toContain('Cid posts')   // degree 2 (friend of friend)
        ->not->toContain('Dee posts'); // stranger — out of reach

    // Degree labels: self=0, friend=1, FoF=2.
    $byBody = collect($feed['posts'])->keyBy('body');
    expect($byBody['Ana posts']['degree'])->toBe(0)
        ->and($byBody['Ben posts']['degree'])->toBe(1)
        ->and($byBody['Cid posts']['degree'])->toBe(2);

    // D's own feed only sees D.
    $feedD = socialBody(socialCall($kernel, 'GET', '/api/social/feed', null, $d['token']));
    expect(array_column($feedD['posts'], 'body'))->toBe(['Dee posts']);
});

test('mutual pending requests become friends instantly', function () {
    [$kernel] = socialKernel();
    $a = socialRegister($kernel, 'Moe', 'moe@example.com');
    $b = socialRegister($kernel, 'Nia', 'nia@example.com');

    socialCall($kernel, 'POST', '/api/social/follow/'.$b['user']['id'], '{}', $a['token']);
    $res = socialBody(socialCall($kernel, 'POST',
        '/api/social/follow/'.$a['user']['id'], '{}', $b['token']));
    expect($res['status'])->toBe('friends');
});

test('directory search finds users and reports follow status', function () {
    [$kernel] = socialKernel();
    $a = socialRegister($kernel, 'Zed', 'zed@example.com');
    socialRegister($kernel, 'Zelda', 'zelda@example.com');
    socialRegister($kernel, 'Amy', 'amy@example.com');

    $dir = socialBody(socialCall($kernel, 'GET', '/api/social/directory', null, $a['token'],
        ['q' => 'zel']));
    expect($dir['users'])->toHaveCount(1)
        ->and($dir['users'][0]['name'])->toBe('Zelda')
        ->and($dir['users'][0])->not->toHaveKey('email');

    // Short queries return nothing.
    $short = socialBody(socialCall($kernel, 'GET', '/api/social/directory', null, $a['token'],
        ['q' => 'z']));
    expect($short['users'])->toBe([]);
});

test('suggestions surface village co-members not yet connected', function () {
    [$kernel, $store] = socialKernel();
    socialCall($kernel, 'GET', '/api/village/info', null, null);
    $a = socialRegister($kernel, 'Pat', 'pat@example.com');
    $b = socialRegister($kernel, 'Quinn', 'quinn@example.com');
    $store->joinVillage(1, (int) $b['user']['id']);

    $sug = socialBody(socialCall($kernel, 'GET', '/api/social/suggestions', null, $a['token']));
    // Pat isn't a village member yet — suggestions need shared villages.
    expect($sug['suggestions'])->toBe([]);

    $store->joinVillage(1, (int) $a['user']['id']);
    $sug2 = socialBody(socialCall($kernel, 'GET', '/api/social/suggestions', null, $a['token']));
    expect(collect($sug2['suggestions'])->pluck('name'))->toContain('Quinn');
});

test('public profile shows villages, posts, and follow status', function () {
    [$kernel] = socialKernel();
    $a = socialRegister($kernel, 'Rae', 'rae@example.com');
    $b = socialRegister($kernel, 'Sam', 'sam@example.com');

    socialCall($kernel, 'POST', '/api/social/posts',
        json_encode(['body' => 'Hello world']), $a['token']);
    socialCall($kernel, 'POST', '/api/social/follow/'.$b['user']['id'], '{}', $a['token']);

    $profile = socialBody(socialCall($kernel, 'GET',
        '/api/social/profile/'.$a['user']['id'], null, $b['token']));
    expect($profile['user']['name'])->toBe('Rae')
        ->and($profile['user'])->not->toHaveKey('email')
        ->and($profile['follow_status'])->toBe('incoming') // B was requested by A
        ->and($profile['is_self'])->toBeFalse()
        ->and(collect($profile['posts'])->pluck('body'))->toContain('Hello world');

    expect(socialCall($kernel, 'GET', '/api/social/profile/9999', null, $b['token'])->status)->toBe(404);
});

test('topic communities: create, join, member-gated feed', function () {
    [$kernel] = socialKernel();
    $a = socialRegister($kernel, 'Fern', 'fern@example.com');
    $b = socialRegister($kernel, 'Gus', 'gus@example.com');

    // Create a "hair cutting" style topic community.
    $created = socialBody(socialCall($kernel, 'POST', '/api/social/communities',
        json_encode(['name' => 'Hair Cutting Circle', 'description' => 'Shears and solidarity']),
        $a['token']));
    expect($created['community']['kind'])->toBe('topic')
        ->and($created['community']['slug'])->toBe('hair-cutting-circle');

    // B joins directly — no petition ladder for topic communities.
    $join = socialBody(socialCall($kernel, 'POST',
        '/api/social/communities/hair-cutting-circle/join', '{}', $b['token']));
    expect($join['member'])->toBeTrue()
        ->and($join['role'])->toBe('denizen');

    // Feed is member-gated; a third stranger can't read it.
    $c = socialRegister($kernel, 'Hal', 'hal@example.com');
    expect(socialCall($kernel, 'GET',
        '/api/social/communities/hair-cutting-circle/feed', null, $c['token'])->status)->toBe(403);

    // Members post to the community feed.
    $post = socialBody(socialCall($kernel, 'POST', '/api/social/posts',
        json_encode(['body' => 'Fresh fades Friday', 'community_id' => $created['community']['id']]),
        $b['token']));
    expect($post['post']['community_id'])->toBe($created['community']['id']);

    // Non-member can't post to it.
    expect(socialCall($kernel, 'POST', '/api/social/posts',
        json_encode(['body' => 'spam', 'community_id' => $created['community']['id']]),
        $c['token'])->status)->toBe(403);

    $feed = socialBody(socialCall($kernel, 'GET',
        '/api/social/communities/hair-cutting-circle/feed', null, $a['token']));
    expect(array_column($feed['posts'], 'body'))->toContain('Fresh fades Friday');

    // Communities list shows it with member count.
    $list = socialBody(socialCall($kernel, 'GET', '/api/social/communities', null, null));
    $comm = collect($list['communities'])->firstWhere('slug', 'hair-cutting-circle');
    expect($comm['member_count'])->toBe(2)
        ->and($comm['my_role'])->toBeNull(); // anonymous viewer
});

test('unfriend removes the connection both ways', function () {
    [$kernel] = socialKernel();
    $a = socialRegister($kernel, 'Ivy', 'ivy@example.com');
    $b = socialRegister($kernel, 'Jay', 'jay@example.com');

    socialCall($kernel, 'POST', '/api/social/follow/'.$b['user']['id'], '{}', $a['token']);
    socialCall($kernel, 'POST', '/api/social/follow/'.$a['user']['id'].'/accept', '{}', $b['token']);

    socialCall($kernel, 'DELETE', '/api/social/follow/'.$b['user']['id'], null, $a['token']);
    $status = socialBody(socialCall($kernel, 'GET',
        '/api/social/profile/'.$b['user']['id'], null, $a['token']));
    expect($status['follow_status'])->toBeNull();
});

test('community post kinds: help, give, and circle boards', function () {
    [$kernel] = socialKernel();
    $a = socialRegister($kernel, 'Mara', 'mara@example.com');
    $b = socialRegister($kernel, 'Nils', 'nils@example.com');

    $created = socialBody(socialCall($kernel, 'POST', '/api/social/communities',
        json_encode(['name' => 'Mutual Aid Net', 'description' => 'Neighbors helping neighbors']),
        $a['token']));
    $cid = $created['community']['id'];
    socialCall($kernel, 'POST', '/api/social/communities/mutual-aid-net/join', '{}', $b['token']);

    // Non-post kinds require a community.
    expect(socialCall($kernel, 'POST', '/api/social/posts',
        json_encode(['body' => 'free cookies', 'kind' => 'give']),
        $a['token'])->status)->toBe(422);

    // Members post to each board.
    foreach ([['Need a ladder', 'help'], ['Free tomato starts', 'give'], ['Dispute about the fence', 'circle']] as [$body, $kind]) {
        $res = socialBody(socialCall($kernel, 'POST', '/api/social/posts',
            json_encode(['body' => $body, 'kind' => $kind, 'community_id' => $cid]),
            $a['token']));
        expect($res['post']['kind'])->toBe($kind);
    }

    // Default feed shows only kind=post.
    socialCall($kernel, 'POST', '/api/social/posts',
        json_encode(['body' => 'Hello neighbors', 'community_id' => $cid]), $a['token']);
    $feed = socialBody(socialCall($kernel, 'GET',
        '/api/social/communities/mutual-aid-net/feed', null, $b['token']));
    expect(array_column($feed['posts'], 'body'))->toBe(['Hello neighbors']);

    // Kind filters split the boards.
    $help = socialBody(socialCall($kernel, 'GET',
        '/api/social/communities/mutual-aid-net/feed', null, $b['token'],
        ['kind' => 'help,give']));
    expect(array_column($help['posts'], 'kind'))->toEqualCanonicalizing(['help', 'give']);
    $circle = socialBody(socialCall($kernel, 'GET',
        '/api/social/communities/mutual-aid-net/feed', null, $b['token'],
        ['kind' => 'circle']));
    expect($circle['posts'])->toHaveCount(1)
        ->and($circle['posts'][0]['resolved_at'])->toBeNull();
});

test('circle resolve is facilitator-only and toggles', function () {
    [$kernel] = socialKernel();
    $facilitator = socialRegister($kernel, 'Pia', 'pia@example.com');
    $member = socialRegister($kernel, 'Quinn', 'quinn@example.com');

    $created = socialBody(socialCall($kernel, 'POST', '/api/social/communities',
        json_encode(['name' => 'Peace Circle', 'description' => 'Restorative justice']),
        $facilitator['token']));
    $cid = $created['community']['id'];
    socialCall($kernel, 'POST', '/api/social/communities/peace-circle/join', '{}', $member['token']);

    $post = socialBody(socialCall($kernel, 'POST', '/api/social/posts',
        json_encode(['body' => 'Noise complaint mediation', 'kind' => 'circle', 'community_id' => $cid]),
        $member['token']));
    $pid = $post['post']['id'];

    // Ordinary member cannot resolve.
    expect(socialCall($kernel, 'POST',
        "/api/social/communities/peace-circle/posts/$pid/resolve", '{}', $member['token'])->status)->toBe(403);

    // Mayor (community creator) can — twice to toggle back.
    $res = socialBody(socialCall($kernel, 'POST',
        "/api/social/communities/peace-circle/posts/$pid/resolve", '{}', $facilitator['token']));
    expect($res['post']['resolved_at'])->not->toBeNull();
    $res2 = socialBody(socialCall($kernel, 'POST',
        "/api/social/communities/peace-circle/posts/$pid/resolve", '{}', $facilitator['token']));
    expect($res2['post']['resolved_at'])->toBeNull();

    // Non-circle posts can't be resolved.
    $plain = socialBody(socialCall($kernel, 'POST', '/api/social/posts',
        json_encode(['body' => 'just chatting', 'community_id' => $cid]), $member['token']));
    expect(socialCall($kernel, 'POST',
        "/api/social/communities/peace-circle/posts/{$plain['post']['id']}/resolve",
        '{}', $facilitator['token'])->status)->toBe(422);
});

test('community market: scoped listings stay out of the global market', function () {
    [$kernel] = socialKernel();
    $a = socialRegister($kernel, 'Rae', 'rae@example.com');
    $b = socialRegister($kernel, 'Sam', 'sam@example.com');
    $c = socialRegister($kernel, 'Tess', 'tess@example.com');

    $created = socialBody(socialCall($kernel, 'POST', '/api/social/communities',
        json_encode(['name' => 'Fiber Arts', 'description' => 'Weaving and dyeing']),
        $a['token']));
    $slug = $created['community']['slug'];
    socialCall($kernel, 'POST', "/api/social/communities/$slug/join", '{}', $b['token']);

    // Non-member cannot post to the community market.
    expect(socialCall($kernel, 'POST', '/api/village/market',
        json_encode(['title' => 'Hand-dyed yarn', 'price' => '12']),
        $c['token'], ['community' => $slug])->status)->toBe(403);

    // Member posts a scoped listing.
    $post = socialCall($kernel, 'POST', '/api/village/market',
        json_encode(['title' => 'Hand-dyed yarn', 'price' => '12']),
        $b['token'], ['community' => $slug]);
    expect($post->status)->toBe(201);
    $listing = socialBody($post)['listing'];
    expect($listing['community_id'])->toBe($created['community']['id'])
        ->and($listing['community_slug'])->toBe($slug);

    // Scoped GET shows it; global GET does not.
    $scoped = socialBody(socialCall($kernel, 'GET',
        '/api/village/market', null, $b['token'],
        ['community' => $slug, 'federated' => '0']));
    expect(array_column($scoped['listings'], 'title'))->toContain('Hand-dyed yarn');
    $global = socialBody(socialCall($kernel, 'GET',
        '/api/village/market', null, null, ['federated' => '0']));
    expect(array_column($global['listings'], 'title'))->not->toContain('Hand-dyed yarn');

    // Member can inquire using the community slug as village context.
    $inq = socialCall($kernel, 'POST',
        "/api/village/market/{$listing['id']}/inquire",
        json_encode(['message' => 'Is it worsted?']), $a['token'],
        ['village' => $slug]);
    expect($inq->status)->toBe(201);
});

test('geo villages expose community surfaces but keep petition joins', function () {
    [$kernel, $store] = socialKernel();
    $a = socialRegister($kernel, 'Uma', 'uma@example.com');
    $store->createVillage('hometown', 'Hometown', 'A geo settlement');

    // Geo villages expose community surfaces — detail/feed work,
    // but join stays on the petition flow.
    $detail = socialBody(socialCall($kernel, 'GET',
        '/api/social/communities/hometown', null, $a['token']));
    expect($detail['community']['kind'])->toBe('geo');

    $join = socialCall($kernel, 'POST',
        '/api/social/communities/hometown/join', '{}', $a['token']);
    expect($join->status)->toBe(422);
});

test('bulletin board: global kind filtered through the 3-degree feed', function () {
    [$kernel] = socialKernel();
    $a = socialRegister($kernel, 'Vic', 'vic@example.com');
    $b = socialRegister($kernel, 'Wes', 'wes@example.com');
    $c = socialRegister($kernel, 'Xan', 'xan@example.com');

    // Bulletin posts are global — no community_id needed.
    $post = socialBody(socialCall($kernel, 'POST', '/api/social/posts',
        json_encode(['body' => 'Town hall moved to Saturday', 'kind' => 'bulletin']),
        $a['token']));
    expect($post['post']['kind'])->toBe('bulletin')
        ->and($post['post']['community_id'])->toBeNull();

    // A regular post and a bulletin post from the same author.
    socialCall($kernel, 'POST', '/api/social/posts',
        json_encode(['body' => 'Lovely day for a walk']), $a['token']);

    // Feed kind filter isolates the board — but only within 3 degrees.
    // B is a stranger to A: bulletin invisible until connected.
    $stranger = socialBody(socialCall($kernel, 'GET',
        '/api/social/feed', null, $b['token'], ['kind' => 'bulletin']));
    expect($stranger['posts'])->toBeEmpty();

    // Connect A↔B, then B sees the bulletin.
    socialCall($kernel, 'POST', '/api/social/follow/'.$b['user']['id'], '{}', $a['token']);
    socialCall($kernel, 'POST', '/api/social/follow/'.$a['user']['id'].'/accept', '{}', $b['token']);
    $friend = socialBody(socialCall($kernel, 'GET',
        '/api/social/feed', null, $b['token'], ['kind' => 'bulletin']));
    expect(array_column($friend['posts'], 'body'))
        ->toContain('Town hall moved to Saturday');

    // Default feed (no kind) still carries both post kinds.
    $all = socialBody(socialCall($kernel, 'GET', '/api/social/feed', null, $b['token']));
    $kinds = array_column($all['posts'], 'kind');
    expect($kinds)->toContain('bulletin')->toContain('post');
});

test('post delete: author and community mayor only', function () {
    [$kernel] = socialKernel();
    $a = socialRegister($kernel, 'Dee', 'dee@example.com');
    $b = socialRegister($kernel, 'Eli', 'eli@example.com');
    $c = socialRegister($kernel, 'Fay', 'fay@example.com');

    $post = socialBody(socialCall($kernel, 'POST', '/api/social/posts',
        json_encode(['body' => 'Delete me please']), $a['token']));
    $pid = $post['post']['id'];

    // Stranger cannot delete.
    expect(socialCall($kernel, 'DELETE', "/api/social/posts/{$pid}", null, $b['token'])->status)->toBe(403);
    // Anonymous cannot delete.
    expect(socialCall($kernel, 'DELETE', "/api/social/posts/{$pid}", null, null)->status)->toBe(401);
    // Author can.
    expect(socialCall($kernel, 'DELETE', "/api/social/posts/{$pid}", null, $a['token'])->status)->toBe(200);
    expect(socialCall($kernel, 'DELETE', "/api/social/posts/{$pid}", null, $a['token'])->status)->toBe(404);

    // Community mayor can delete member posts in their community.
    $comm = socialBody(socialCall($kernel, 'POST', '/api/social/communities',
        json_encode(['name' => 'Gardening']), $a['token']));
    $cid = $comm['community']['id'];
    socialCall($kernel, 'POST', "/api/social/communities/{$comm['community']['slug']}/join", '{}', $b['token']);
    $memberPost = socialBody(socialCall($kernel, 'POST', '/api/social/posts',
        json_encode(['body' => 'Pest advice', 'community_id' => $cid]), $b['token']));
    $mpid = $memberPost['post']['id'];

    // Non-member cannot delete; mayor (creator) can.
    expect(socialCall($kernel, 'DELETE', "/api/social/posts/{$mpid}", null, $c['token'])->status)->toBe(403);
    expect(socialCall($kernel, 'DELETE', "/api/social/posts/{$mpid}", null, $a['token'])->status)->toBe(200);
});

test('report and block: reports queue, blocks hide posts and directory rows', function () {
    [$kernel] = socialKernel();
    $a = socialRegister($kernel, 'Gus', 'gus@example.com');
    $b = socialRegister($kernel, 'Hal', 'hal@example.com');

    // Connect so B sees A's posts in feed.
    socialCall($kernel, 'POST', '/api/social/follow/'.$b['user']['id'], '{}', $a['token']);
    socialCall($kernel, 'POST', '/api/social/follow/'.$a['user']['id'].'/accept', '{}', $b['token']);
    socialCall($kernel, 'POST', '/api/social/posts',
        json_encode(['body' => 'Spammy post']), $a['token']);

    // Report A's post as B — need the post id from A's own feed.
    $aFeed = socialBody(socialCall($kernel, 'GET', '/api/social/feed', null, $a['token']));
    $pid = $aFeed['posts'][0]['id'];
    expect(socialCall($kernel, 'POST', "/api/social/posts/{$pid}/report",
        json_encode(['reason' => 'spam']), $b['token'])->status)->toBe(200);
    // Cannot report own post.
    expect(socialCall($kernel, 'POST', "/api/social/posts/{$pid}/report",
        '{}', $a['token'])->status)->toBe(422);

    // B blocks A: feed and directory drop A.
    expect(socialCall($kernel, 'POST', '/api/social/block/'.$a['user']['id'], '{}', $b['token'])->status)->toBe(200);
    $feed = socialBody(socialCall($kernel, 'GET', '/api/social/feed', null, $b['token']));
    expect(array_filter($feed['posts'], fn ($p) => (int) $p['author_user_id'] === (int) $a['user']['id']))->toBeEmpty();
    $dir = socialBody(socialCall($kernel, 'GET', '/api/social/directory', null, $b['token'], ['q' => 'Gus']));
    expect($dir['users'])->toBeEmpty();
    $blocks = socialBody(socialCall($kernel, 'GET', '/api/social/block', null, $b['token']));
    expect($blocks['blocked'])->toHaveCount(1);
    // Profile reports blocked state.
    $prof = socialBody(socialCall($kernel, 'GET', '/api/social/profile/'.$a['user']['id'], null, $b['token']));
    expect($prof['blocked'])->toBeTrue();

    // Unblock restores.
    expect(socialCall($kernel, 'DELETE', '/api/social/block/'.$a['user']['id'], null, $b['token'])->status)->toBe(200);
    $prof2 = socialBody(socialCall($kernel, 'GET', '/api/social/profile/'.$a['user']['id'], null, $b['token']));
    expect($prof2['blocked'])->toBeFalse();
});

test('feed pagination via before cursor and per-author post rate limit', function () {
    [$kernel, $store] = socialKernel();
    $a = socialRegister($kernel, 'Ivy', 'ivy@example.com');
    $b = socialRegister($kernel, 'Jay', 'jay@example.com');
    socialCall($kernel, 'POST', '/api/social/follow/'.$b['user']['id'], '{}', $a['token']);
    socialCall($kernel, 'POST', '/api/social/follow/'.$a['user']['id'].'/accept', '{}', $b['token']);

    $ids = [];
    for ($i = 0; $i < 5; $i++) {
        $p = socialBody(socialCall($kernel, 'POST', '/api/social/posts',
            json_encode(['body' => "post {$i}"]), $a['token']));
        $ids[] = $p['post']['id'];
    }
    // First page limit 2, then before=oldest-of-page for the next.
    $page1 = socialBody(socialCall($kernel, 'GET', '/api/social/feed', null, $b['token'], ['limit' => 2]));
    expect($page1['posts'])->toHaveCount(2);
    $cursor = end($page1['posts'])['id'];
    $page2 = socialBody(socialCall($kernel, 'GET', '/api/social/feed', null, $b['token'],
        ['limit' => 2, 'before' => $cursor]));
    expect($page2['posts'])->toHaveCount(2)
        ->and($page2['posts'][0]['id'])->toBeLessThan($cursor);

    // Rate limit: 60 posts/hour per author — seed 59 directly, then one more API post hits the cap.
    $uid = (int) $a['user']['id'];
    for ($i = 0; $i < 54; $i++) {
        $store->createSocialPost($uid, "filler {$i}");
    }
    // 5 via API + 54 seeded = 59; one more allowed, next rejected.
    expect(socialCall($kernel, 'POST', '/api/social/posts', json_encode(['body' => 'x60']), $a['token'])->status)->toBe(201);
    expect(socialCall($kernel, 'POST', '/api/social/posts', json_encode(['body' => 'x61']), $a['token'])->status)->toBe(429);
});

test('post edit: author only, validates body', function () {
    [$kernel] = socialKernel();
    $a = socialRegister($kernel, 'Kit', 'kit@example.com');
    $b = socialRegister($kernel, 'Lou', 'lou@example.com');

    $post = socialBody(socialCall($kernel, 'POST', '/api/social/posts',
        json_encode(['body' => 'Original text']), $a['token']));
    $pid = $post['post']['id'];

    // Stranger cannot edit.
    expect(socialCall($kernel, 'PATCH', "/api/social/posts/{$pid}",
        json_encode(['body' => 'hijack']), $b['token'])->status)->toBe(403);
    // Anonymous cannot edit.
    expect(socialCall($kernel, 'PATCH', "/api/social/posts/{$pid}",
        json_encode(['body' => 'hijack']), null)->status)->toBe(401);
    // Empty body rejected.
    expect(socialCall($kernel, 'PATCH', "/api/social/posts/{$pid}",
        json_encode(['body' => '  ']), $a['token'])->status)->toBe(422);
    // Author edits.
    $res = socialBody(socialCall($kernel, 'PATCH', "/api/social/posts/{$pid}",
        json_encode(['body' => 'Edited text']), $a['token']));
    expect($res['post']['body'])->toBe('Edited text');
});

test('admin reports queue: list, resolve, reopen; non-admins forbidden', function () {
    [$kernel, $store] = socialKernel();
    $admin = $store->findUserByEmail('system@thesocial.test');
    $adminToken = 'Bearer '.$store->issueTokenForUser((int) $admin['id'], 'admin', 'access', 3600);
    $a = socialRegister($kernel, 'Mia', 'mia@example.com');
    $b = socialRegister($kernel, 'Ned', 'ned@example.com');

    $post = socialBody(socialCall($kernel, 'POST', '/api/social/posts',
        json_encode(['body' => 'Reported content']), $a['token']));
    $pid = $post['post']['id'];
    socialCall($kernel, 'POST', "/api/social/posts/{$pid}/report",
        json_encode(['reason' => 'spam']), $b['token']);

    // Non-admin and anonymous are rejected.
    expect(socialCall($kernel, 'GET', '/api/social/admin/reports', null, $b['token'])->status)->toBe(403)
        ->and(socialCall($kernel, 'GET', '/api/social/admin/reports', null, null)->status)->toBe(401);

    // Admin sees the open report with post + author context.
    $queue = socialBody(socialCall($kernel, 'GET', '/api/social/admin/reports', null, $adminToken));
    expect($queue['open_count'])->toBe(1)
        ->and($queue['reports'])->toHaveCount(1)
        ->and($queue['reports'][0]['reason'])->toBe('spam')
        ->and($queue['reports'][0]['post_body'])->toBe('Reported content')
        ->and($queue['reports'][0]['author_name'])->toBe('Mia')
        ->and($queue['reports'][0]['reporter_name'])->toBe('Ned')
        ->and($queue['reports'][0]['post_deleted'])->toBeFalse()
        ->and($queue['reports'][0]['reviewed'])->toBeFalse()
        ->and($queue['reports'][0]['post_excerpt'])->toBe('Reported content')
        ->and($queue['reports'][0]['date_label'])->not->toBeEmpty();

    // Resolve drops it from the open queue; ?all=1 still shows it.
    $rid = $queue['reports'][0]['id'];
    expect(socialCall($kernel, 'POST', "/api/social/admin/reports/{$rid}/resolve", '{}', $adminToken)->status)->toBe(200);
    $queue2 = socialBody(socialCall($kernel, 'GET', '/api/social/admin/reports', null, $adminToken));
    expect($queue2['reports'])->toBeEmpty()->and($queue2['open_count'])->toBe(0);
    $all = socialBody(socialCall($kernel, 'GET', '/api/social/admin/reports', null, $adminToken, ['all' => '1']));
    expect($all['reports'])->toHaveCount(1)->and($all['reports'][0]['reviewed'])->toBeTrue();

    // Reopen restores it to the open queue.
    socialCall($kernel, 'POST', "/api/social/admin/reports/{$rid}/reopen", '{}', $adminToken);
    $queue3 = socialBody(socialCall($kernel, 'GET', '/api/social/admin/reports', null, $adminToken));
    expect($queue3['open_count'])->toBe(1);
});
