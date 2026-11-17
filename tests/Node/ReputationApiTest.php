<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use Trellis\Node\Api\DashboardApi;
use Trellis\Node\Api\ObservabilityApi;
use Trellis\Node\Api\ReputationApi;
use Trellis\Node\Assets\AssetServer;
use Trellis\Node\Auth\ApiAuth;
use Trellis\Node\Auth\AuthService;
use Trellis\Node\Config\NodeConfig;
use Trellis\Node\Content\ContentMerger;
use Trellis\Node\Content\ContentStore;
use Trellis\Node\Gossip\GossipClient;
use Trellis\Node\Http\Kernel;
use Trellis\Node\Site\SiteConfigStore;

function reputationKernel(): array
{
    @unlink(sys_get_temp_dir().'/trellis-node-reputation-test-'.getmypid().'.sqlite');
    if (function_exists('seedSiteDefinition')) {
        seedSiteDefinition();
    }
    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'test-node',
        signingKey: 'shared-signing-key',
        address: 'http://node.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: sys_get_temp_dir().'/trellis-node-site-test-'.getmypid(),
    );
    $store = new ContentStore(sys_get_temp_dir().'/trellis-node-reputation-test-'.getmypid().'.sqlite');
    $logger = new Logger('test', [new NullHandler]);
    $auth = new ApiAuth($store);
    $authService = new AuthService($store);
    $dashboard = new DashboardApi($store, $config);
    $observability = new ObservabilityApi($store, $config);
    $reputation = new ReputationApi($store, $config);

    $kernel = new Kernel(
        $config,
        new AssetServer($config),
        new GossipClient($config, new Client, $logger),
        $logger,
        new SiteConfigStore($config),
        new ContentMerger($store),
        $store,
        $auth,
        $authService,
        $dashboard,
        $observability,
        null,
        $reputation,
    );

    return [$kernel, $store];
}

/** Register a user and return [userId, bearerToken]. */
function repUser(Kernel $kernel, string $name, string $email): array
{
    $response = $kernel->handle('POST', '/api/auth/register',
        json_encode(['name' => $name, 'email' => $email, 'password' => 'password123']), 'test.dev');
    $body = json_decode($response->body, true);

    return [$body['user']['id'], 'Bearer '.$body['token']];
}

test('reputation endpoints require auth where expected', function () {
    [$kernel] = reputationKernel();

    // show + verify are public
    expect($kernel->handle('GET', '/api/reputation/1', '', 'test.dev')->status)->toBe(404);
    expect($kernel->handle('POST', '/api/reputation/verify', '{"token":"bad"}', 'test.dev')->status)->toBe(422);

    // history, token, trust routes require a user actor
    expect($kernel->handle('GET', '/api/reputation/1/history', '', 'test.dev')->status)->toBe(401)
        ->and($kernel->handle('GET', '/api/reputation/token', '', 'test.dev')->status)->toBe(401)
        ->and($kernel->handle('GET', '/api/trust/relationships', '', 'test.dev')->status)->toBe(401)
        ->and($kernel->handle('POST', '/api/trust/establish', '{}', 'test.dev')->status)->toBe(401)
        ->and($kernel->handle('DELETE', '/api/trust/1', '', 'test.dev')->status)->toBe(401);
});

test('reputation show reports score and access level', function () {
    [$kernel, $store] = reputationKernel();
    [$userId, $token] = repUser($kernel, 'Rep', 'rep@test.dev');

    $response = $kernel->handle('GET', "/api/reputation/{$userId}", '', 'test.dev');
    $body = json_decode($response->body, true);

    expect($response->status)->toBe(200)
        ->and($body['user_id'])->toBe($userId)
        ->and($body['reputation_score'])->toEqual(0.0)
        ->and($body['access_level'])->toBe('restricted')
        ->and($body['can_access_p2p'])->toBeFalse();

    // Admin adjustment raises the score
    $store->applyReputationDelta($userId, 25.0, 'admin_adjustment', null, []);

    $response = $kernel->handle('GET', "/api/reputation/{$userId}", '', 'test.dev');
    $body = json_decode($response->body, true);
    expect($body['reputation_score'])->toEqual(25.0)
        ->and($body['access_level'])->toBe('trusted')
        ->and($body['can_access_p2p'])->toBeTrue();

    // History is visible to self and admin
    $history = $kernel->handle('GET', "/api/reputation/{$userId}/history", '', 'test.dev', [], null, $token);
    $historyBody = json_decode($history->body, true);
    expect($history->status)->toBe(200)
        ->and($historyBody['data'])->toHaveCount(1)
        ->and($historyBody['data'][0]['reason'])->toBe('admin_adjustment')
        ->and($historyBody['data'][0]['new_score'])->toEqual(25.0);
});

test('reputation token generates and verifies', function () {
    [$kernel, $store] = reputationKernel();
    [$userId, $token] = repUser($kernel, 'Tok', 'tok@test.dev');
    $store->applyReputationDelta($userId, 15.0, 'admin_adjustment', null, []);

    $gen = $kernel->handle('GET', '/api/reputation/token', '', 'test.dev', [], null, $token);
    $genBody = json_decode($gen->body, true);
    expect($gen->status)->toBe(200)
        ->and($genBody['score'])->toEqual(15.0)
        ->and($genBody['access_level'])->toBe('standard')
        ->and($genBody['token'])->toBeString();

    $verify = $kernel->handle('POST', '/api/reputation/verify',
        json_encode(['token' => $genBody['token']]), 'test.dev');
    $verifyBody = json_decode($verify->body, true);
    expect($verify->status)->toBe(200)
        ->and($verifyBody['valid'])->toBeTrue()
        ->and($verifyBody['user_id'])->toBe($userId)
        ->and($verifyBody['score'])->toEqual(15.0);
});

test('admin reputation update requires witnesses for large deltas', function () {
    [$kernel, $store] = reputationKernel();
    [$adminId, $adminToken] = repUser($kernel, 'Admin', 'admin@test.dev');
    [$userId] = repUser($kernel, 'Target', 'target@test.dev');

    // First user is admin; bump admin's own score via store for realism
    $store->applyReputationDelta($userId, 5.0, 'admin_adjustment', $adminId, []);

    $small = $kernel->handle('POST', "/api/reputation/{$userId}/update",
        json_encode(['score_change' => 0.5, 'reason' => 'helpful']), 'test.dev', [], null, $adminToken);
    expect($small->status)->toBe(200);

    $large = $kernel->handle('POST', "/api/reputation/{$userId}/update",
        json_encode(['score_change' => 5.0, 'reason' => 'big']), 'test.dev', [], null, $adminToken);
    expect($large->status)->toBe(422);

    $witnessed = $kernel->handle('POST', "/api/reputation/{$userId}/update",
        json_encode(['score_change' => 5.0, 'reason' => 'big', 'witness_peer_ids' => [1, 2]]),
        'test.dev', [], null, $adminToken);
    $witnessedBody = json_decode($witnessed->body, true);
    expect($witnessed->status)->toBe(200)
        ->and($witnessedBody['new_score'])->toEqual(10.5);

    // Non-admin cannot adjust
    [, $userToken] = repUser($kernel, 'Plain', 'plain@test.dev');
    $denied = $kernel->handle('POST', "/api/reputation/{$userId}/update",
        json_encode(['score_change' => 1.0, 'reason' => 'x']), 'test.dev', [], null, $userToken);
    expect($denied->status)->toBe(403);
});

test('trust establish verify and revoke flow', function () {
    [$kernel, $store] = reputationKernel();
    [$aliceId, $aliceToken] = repUser($kernel, 'Alice', 'alice@test.dev');
    [$bobId, $bobToken] = repUser($kernel, 'Bob', 'bob@test.dev');

    // Both need >= 10 reputation
    $store->applyReputationDelta($aliceId, 15.0, 'admin_adjustment', null, []);
    $store->applyReputationDelta($bobId, 20.0, 'admin_adjustment', null, []);

    // Bob generates a reputation token to share
    $gen = $kernel->handle('GET', '/api/reputation/token', '', 'test.dev', [], null, $bobToken);
    $bobReputationToken = json_decode($gen->body, true)['token'];

    // Alice establishes trust with Bob
    $establish = $kernel->handle('POST', '/api/trust/establish',
        json_encode(['peer_id' => $bobId, 'peer_reputation_token' => $bobReputationToken]),
        'test.dev', [], null, $aliceToken);
    $establishBody = json_decode($establish->body, true);

    expect($establish->status)->toBe(201)
        ->and($establishBody['relationship']['peer1_id'])->toBe($aliceId)
        ->and($establishBody['relationship']['peer2_id'])->toBe($bobId)
        ->and($establishBody['relationship']['trust_level'])->toBe(17.5)
        ->and($establishBody['trust_proof']['signature'])->toBeString();

    // Alice sees the relationship; Bob does too
    $aliceRels = $kernel->handle('GET', '/api/trust/relationships', '', 'test.dev',
        ['status' => 'active'], null, $aliceToken);
    $aliceRelsBody = json_decode($aliceRels->body, true);
    expect($aliceRelsBody['total'])->toBe(1)
        ->and($aliceRelsBody['data'][0]['peer']['id'])->toBe($bobId);

    // Verify the proof
    $proof = $establishBody['trust_proof'];
    $verify = $kernel->handle('POST', '/api/trust/verify', json_encode($proof), 'test.dev');
    $verifyBody = json_decode($verify->body, true);
    expect($verify->status)->toBe(200)
        ->and($verifyBody['valid'])->toBeTrue();

    // Tampered proof fails
    $badProof = $proof;
    $badProof['signature'] = str_repeat('0', 64);
    $badVerify = $kernel->handle('POST', '/api/trust/verify', json_encode($badProof), 'test.dev');
    expect($badVerify->status)->toBe(422);

    // Duplicate establish returns existing
    $dup = $kernel->handle('POST', '/api/trust/establish',
        json_encode(['peer_id' => $bobId, 'peer_reputation_token' => $bobReputationToken]),
        'test.dev', [], null, $aliceToken);
    expect(json_decode($dup->body, true)['message'])->toContain('already exists');

    // Bob cannot revoke Alice's view? Bob is a participant — can revoke
    $relId = $establishBody['relationship']['id'];
    $revoke = $kernel->handle('DELETE', "/api/trust/{$relId}", '', 'test.dev', [], null, $bobToken);
    expect($revoke->status)->toBe(200);

    // Now filtered out of active list
    $after = $kernel->handle('GET', '/api/trust/relationships', '', 'test.dev',
        ['status' => 'active'], null, $aliceToken);
    expect(json_decode($after->body, true)['total'])->toBe(0);
});

test('trust establish rejects low-reputation peers', function () {
    [$kernel, $store] = reputationKernel();
    [$aliceId, $aliceToken] = repUser($kernel, 'Alice', 'alice2@test.dev');
    [$bobId, $bobToken] = repUser($kernel, 'Bob', 'bob2@test.dev');

    // Alice has plenty, Bob has none
    $store->applyReputationDelta($aliceId, 20.0, 'admin_adjustment', null, []);

    $gen = $kernel->handle('GET', '/api/reputation/token', '', 'test.dev', [], null, $bobToken);
    $bobTokenStr = json_decode($gen->body, true)['token'];

    $establish = $kernel->handle('POST', '/api/trust/establish',
        json_encode(['peer_id' => $bobId, 'peer_reputation_token' => $bobTokenStr]),
        'test.dev', [], null, $aliceToken);
    expect($establish->status)->toBe(403);

    // And Alice (with score) cannot be approached by low-score Bob
    $aliceGen = $kernel->handle('GET', '/api/reputation/token', '', 'test.dev', [], null, $aliceToken);
    $aliceTokenStr = json_decode($aliceGen->body, true)['token'];
    $reverse = $kernel->handle('POST', '/api/trust/establish',
        json_encode(['peer_id' => $aliceId, 'peer_reputation_token' => $aliceTokenStr]),
        'test.dev', [], null, $bobToken);
    expect($reverse->status)->toBe(403);
});

test('reputation me endpoints resolve the actor and carry template fields', function () {
    [$kernel, $store] = reputationKernel();
    [$userId, $token] = repUser($kernel, 'Me', 'me@test.dev');
    $store->applyReputationDelta($userId, 25.0, 'admin_adjustment', null, []);

    $me = json_decode($kernel->handle('GET', '/api/reputation/me', '', 'test.dev',
        [], null, $token)->body, true);
    expect($me['user_id'])->toBe($userId)
        ->and($me['reputation_score'])->toEqual(25.0)
        ->and($me['stats_rows'])->toBeArray()
        ->and($me['stats_rows'][0])->toHaveKeys(['label', 'value']);

    $hist = json_decode($kernel->handle('GET', '/api/reputation/me/history', '', 'test.dev',
        [], null, $token)->body, true);
    expect($hist['data'])->toHaveCount(1)
        ->and($hist['data'][0]['reason'])->toBe('admin_adjustment');

    // Unauthenticated me requests are rejected
    expect($kernel->handle('GET', '/api/reputation/me', '', 'test.dev')->status)->toBe(401)
        ->and($kernel->handle('GET', '/api/reputation/me/history', '', 'test.dev')->status)->toBe(401);
});

test('trust relationships carry flat peer fields for templates', function () {
    [$kernel, $store] = reputationKernel();
    [$aliceId, $aliceToken] = repUser($kernel, 'Alice', 'alice2@test.dev');
    [$bobId, $bobToken] = repUser($kernel, 'Bob', 'bob2@test.dev');
    $store->applyReputationDelta($aliceId, 15.0, 'admin_adjustment', null, []);
    $store->applyReputationDelta($bobId, 20.0, 'admin_adjustment', null, []);

    $gen = $kernel->handle('GET', '/api/reputation/token', '', 'test.dev', [], null, $bobToken);
    $bobTokenStr = json_decode($gen->body, true)['token'];
    $kernel->handle('POST', '/api/trust/establish',
        json_encode(['peer_id' => $bobId, 'peer_reputation_token' => $bobTokenStr]),
        'test.dev', [], null, $aliceToken);

    $rels = json_decode($kernel->handle('GET', '/api/trust/relationships', '', 'test.dev',
        ['status' => 'active'], null, $aliceToken)->body, true);
    $row = $rels['data'][0];
    expect($row['peer_id'])->toBe($bobId)
        ->and($row['peer_name'])->toBe('Bob')
        ->and($row['trust_label'])->toBeString();
});
