<?php

declare(strict_types=1);

use TendrilMesh\Node\Http\Kernel;
use TendrilMesh\Node\Tests\Support\KernelFactory;

function e2eeKernel(): Kernel
{
    [$kernel] = KernelFactory::make('e2ee');

    return $kernel;
}

function e2eeUser(Kernel $kernel, string $email, string $name = 'Member'): array
{
    $reg = json_decode($kernel->handle('POST', '/api/auth/register',
        json_encode(['name' => $name, 'email' => $email, 'password' => 'password123']),
        'e2ee.test')->body, true);

    return ['token' => 'Bearer '.$reg['token'], 'id' => (int) $reg['user']['id']];
}

function e2eeCall(Kernel $kernel, string $method, string $path, ?array $body, string $token, array $query = []): array
{
    $res = $kernel->handle($method, $path, $body === null ? '' : json_encode($body),
        'e2ee.test', $query, null, $token);

    return [$res->status, json_decode($res->body, true) ?? []];
}

function e2eeFakePub(): string
{
    // 32 random bytes, base64url — shape-valid X25519 public key.
    return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
}

test('e2ee requires authentication', function () {
    $kernel = e2eeKernel();

    expect($kernel->handle('PUT', '/api/e2ee/key', '{}', 'e2ee.test')->status)->toBe(401)
        ->and($kernel->handle('GET', '/api/e2ee/keys?user_ids=1', '', 'e2ee.test')->status)->toBe(401);
});

test('device key registration validates and canonicalizes', function () {
    $kernel = e2eeKernel();
    $alice = e2eeUser($kernel, 'alice@e2ee.test', 'Alice');

    // Bad key sizes rejected.
    [$s1] = e2eeCall($kernel, 'PUT', '/api/e2ee/key',
        ['device_id' => 'dev1', 'public_key' => 'aGVsbG8='], $alice['token']);
    expect($s1)->toBe(422);
    [$s2] = e2eeCall($kernel, 'PUT', '/api/e2ee/key',
        ['device_id' => 'bad id!', 'public_key' => e2eeFakePub()], $alice['token']);
    expect($s2)->toBe(422);

    // Valid key registers; padded base64 is canonicalized.
    $padded = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $withPad = $padded.str_repeat('=', (4 - strlen($padded) % 4) % 4);
    [$s3, $b3] = e2eeCall($kernel, 'PUT', '/api/e2ee/key',
        ['device_id' => 'dev1', 'public_key' => $withPad], $alice['token']);
    expect($s3)->toBe(200)->and($b3['ok'])->toBeTrue();

    [$s4, $b4] = e2eeCall($kernel, 'GET', '/api/e2ee/keys', null, $alice['token'],
        ['user_ids' => (string) $alice['id']]);
    expect($s4)->toBe(200)
        ->and($b4['keys'])->toHaveCount(1)
        ->and($b4['keys'][0]['device_id'])->toBe('dev1')
        ->and($b4['keys'][0]['public_key'])->toBe($padded);
});

test('device key registration accepts scheme-tagged keys (X.10)', function () {
    $kernel = e2eeKernel();
    $alice = e2eeUser($kernel, 'pq@e2ee.test', 'Pq');

    // A tagged non-x25519 key up to 8KB is accepted and stored verbatim
    // (canonicalized base64, tag preserved).
    $pqcBytes = random_bytes(1184); // ML-KEM-768-sized public key
    $pqcB64 = rtrim(strtr(base64_encode($pqcBytes), '+/', '-_'), '=');
    [$s1] = e2eeCall($kernel, 'PUT', '/api/e2ee/key',
        ['device_id' => 'pq1', 'public_key' => "mlkem768:$pqcB64"], $alice['token']);
    expect($s1)->toBe(200);

    [, $keys] = e2eeCall($kernel, 'GET', '/api/e2ee/keys', null, $alice['token'],
        ['user_ids' => (string) $alice['id']]);
    expect($keys['keys'][0]['public_key'])->toBe("mlkem768:$pqcB64");

    // An explicit x25519 tag canonicalizes to the bare legacy form.
    [$s2] = e2eeCall($kernel, 'PUT', '/api/e2ee/key',
        ['device_id' => 'pq2', 'public_key' => 'x25519:'.e2eeFakePub()], $alice['token']);
    expect($s2)->toBe(200);

    // Oversized tagged keys and malformed tags are rejected.
    [$s3] = e2eeCall($kernel, 'PUT', '/api/e2ee/key',
        ['device_id' => 'pq3', 'public_key' => 'mlkem768:'.rtrim(strtr(base64_encode(random_bytes(8193)), '+/', '-_'), '=')],
        $alice['token']);
    expect($s3)->toBe(422);
    [$s4] = e2eeCall($kernel, 'PUT', '/api/e2ee/key',
        ['device_id' => 'pq4', 'public_key' => '!!bad-tag!!:'.e2eeFakePub()], $alice['token']);
    expect($s4)->toBe(422);
    // Tagged x25519 with wrong size still rejected.
    [$s5] = e2eeCall($kernel, 'PUT', '/api/e2ee/key',
        ['device_id' => 'pq5', 'public_key' => 'x25519:aGVsbG8='], $alice['token']);
    expect($s5)->toBe(422);
});

test('key envelopes accept PQC-sized tagged blobs', function () {
    $kernel = e2eeKernel();
    $alice = e2eeUser($kernel, 'pe@e2ee.test', 'Alice');
    $bob = e2eeUser($kernel, 'pb@e2ee.test', 'Bob');

    [, $b] = e2eeCall($kernel, 'POST', '/api/conversations', [
        'type' => 'direct',
        'participant_ids' => [$bob['id']],
        'e2ee' => true,
    ], $alice['token']);
    $convId = (int) $b['conversation']['id'];

    // A tagged envelope carrying ~1.6KB of KEM ciphertext + wrap box —
    // larger than the legacy 2048-char cap would allow untagged, but
    // well under the 16KB agility limit.
    $bigBlob = 'mlkem768:'.rtrim(strtr(base64_encode(random_bytes(1500)), '+/', '-_'), '=');
    [$s1, $r1] = e2eeCall($kernel, 'PUT', "/api/conversations/$convId/key-envelopes", [
        'key_envelopes' => ["{$alice['id']}:d1" => $bigBlob],
    ], $alice['token']);
    expect($s1)->toBe(200);

    [, $detail] = e2eeCall($kernel, 'GET', "/api/conversations/$convId", null, $alice['token']);
    expect($detail['key_envelopes'][0]['wrapped_key'])->toBe($bigBlob);
});

test('e2ee conversation stores envelopes; detail returns only own', function () {
    $kernel = e2eeKernel();
    $alice = e2eeUser($kernel, 'a2@e2ee.test', 'Alice');
    $bob = e2eeUser($kernel, 'b2@e2ee.test', 'Bob');
    $carol = e2eeUser($kernel, 'c2@e2ee.test', 'Carol');

    foreach ([$alice, $bob] as $u) {
        e2eeCall($kernel, 'PUT', '/api/e2ee/key',
            ['device_id' => 'd1', 'public_key' => e2eeFakePub()], $u['token']);
    }

    $envAlice = 'ZW52LTE='; // opaque wrapped blobs — node never reads them
    $envBob = 'ZW52LTI=';

    // Envelope for a non-participant must be rejected.
    [$s0] = e2eeCall($kernel, 'POST', '/api/conversations', [
        'type' => 'direct',
        'participant_ids' => [$bob['id']],
        'e2ee' => true,
        'e2ee_device_id' => 'd1',
        'key_envelopes' => [
            "{$alice['id']}:d1" => $envAlice,
            "{$bob['id']}:d1" => $envBob,
            "{$carol['id']}:d1" => 'evil',
        ],
    ], $alice['token']);
    expect($s0)->toBe(422);

    [$s1, $b1] = e2eeCall($kernel, 'POST', '/api/conversations', [
        'type' => 'direct',
        'participant_ids' => [$bob['id']],
        'e2ee' => true,
        'e2ee_device_id' => 'd1',
        'key_envelopes' => [
            "{$alice['id']}:d1" => $envAlice,
            "{$bob['id']}:d1" => $envBob,
        ],
    ], $alice['token']);
    expect($s1)->toBe(201)
        ->and($b1['conversation']['e2ee'])->toBeTrue();
    $convId = (int) $b1['conversation']['id'];

    // Alice sees only her own envelope; Bob sees only his.
    [, $da] = e2eeCall($kernel, 'GET', "/api/conversations/$convId", null, $alice['token']);
    expect($da['e2ee'])->toBeTrue()
        ->and($da['key_envelopes'])->toHaveCount(1)
        ->and($da['key_envelopes'][0]['wrapped_key'])->toBe($envAlice);

    [, $db] = e2eeCall($kernel, 'GET', "/api/conversations/$convId", null, $bob['token']);
    expect($db['key_envelopes'])->toHaveCount(1)
        ->and($db['key_envelopes'][0]['wrapped_key'])->toBe($envBob);

    // Carol (non-participant) can't see the conversation at all.
    expect(e2eeCall($kernel, 'GET', "/api/conversations/$convId", null, $carol['token'])[0])->toBe(404);
});

test('key-envelopes endpoint: creator wraps all, member wraps self only', function () {
    $kernel = e2eeKernel();
    $alice = e2eeUser($kernel, 'a4@e2ee.test', 'Alice');
    $bob = e2eeUser($kernel, 'b4@e2ee.test', 'Bob');

    [, $b] = e2eeCall($kernel, 'POST', '/api/conversations', [
        'type' => 'direct',
        'participant_ids' => [$bob['id']],
        'e2ee' => true,
    ], $alice['token']);
    $convId = (int) $b['conversation']['id'];

    // Non-e2ee conversations reject envelopes.
    [, $b2] = e2eeCall($kernel, 'POST', '/api/conversations', [
        'type' => 'direct', 'participant_ids' => [$bob['id']],
    ], $alice['token']);
    $plainId = (int) $b2['conversation']['id'];
    expect(e2eeCall($kernel, 'PUT', "/api/conversations/$plainId/key-envelopes",
        ['key_envelopes' => ["{$alice['id']}:d1" => 'YQ==']], $alice['token'])[0])->toBe(422);

    // Creator can wrap for everyone.
    [$s1, $r1] = e2eeCall($kernel, 'PUT', "/api/conversations/$convId/key-envelopes", [
        'e2ee_device_id' => 'd1',
        'key_envelopes' => [
            "{$alice['id']}:d1" => 'ZW52QQ==',
            "{$bob['id']}:d1" => 'ZW52Qg==',
        ],
    ], $alice['token']);
    expect($s1)->toBe(200)->and($r1['stored'])->toBe(2);

    // Bob may only write envelopes addressed to himself.
    expect(e2eeCall($kernel, 'PUT', "/api/conversations/$convId/key-envelopes", [
        'key_envelopes' => ["{$alice['id']}:d2" => 'aGk='],
    ], $bob['token'])[0])->toBe(403);

    [$s2, $r2] = e2eeCall($kernel, 'PUT', "/api/conversations/$convId/key-envelopes", [
        'e2ee_device_id' => 'd2',
        'key_envelopes' => ["{$bob['id']}:d2" => 'bmV3ZGV2aWNl'],
    ], $bob['token']);
    expect($s2)->toBe(200)->and($r2['stored'])->toBe(1);

    // Bob's detail now shows both of his device envelopes.
    [, $db] = e2eeCall($kernel, 'GET', "/api/conversations/$convId", null, $bob['token']);
    expect($db['key_envelopes'])->toHaveCount(2);

    // Epoch rotation: creator wraps a new key generation for Bob's
    // device at epoch 1 — both epochs remain retrievable.
    [$s3] = e2eeCall($kernel, 'PUT', "/api/conversations/$convId/key-envelopes", [
        'epoch' => 1,
        'key_envelopes' => ["{$bob['id']}:d1" => 'cm90YXRlZA=='],
    ], $alice['token']);
    expect($s3)->toBe(200);
    [, $db2] = e2eeCall($kernel, 'GET', "/api/conversations/$convId", null, $bob['token']);
    $epochs = array_map(
        fn ($e) => (int) $e['epoch'], $db2['key_envelopes']);
    sort($epochs);
    expect($epochs)->toBe([0, 0, 1]);

    // Epochs must advance sequentially — a jump is rejected.
    expect(e2eeCall($kernel, 'PUT', "/api/conversations/$convId/key-envelopes", [
        'epoch' => 5,
        'key_envelopes' => ["{$bob['id']}:d1" => 'anVtcA=='],
    ], $alice['token'])[0])->toBe(422);
});

test('e2ee message bodies and notification previews', function () {
    $kernel = e2eeKernel();
    $alice = e2eeUser($kernel, 'a3@e2ee.test', 'Alice');
    $bob = e2eeUser($kernel, 'b3@e2ee.test', 'Bob');

    [, $b] = e2eeCall($kernel, 'POST', '/api/conversations', [
        'type' => 'direct',
        'participant_ids' => [$bob['id']],
        'e2ee' => true,
        'key_envelopes' => [
            "{$alice['id']}:d1" => 'YQ==',
            "{$bob['id']}:d1" => 'Yg==',
        ],
    ], $alice['token']);
    $convId = (int) $b['conversation']['id'];

    // Encrypted body accepted in e2ee conv.
    $cipher = 'e2ee:'.rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
    [$s1, $m1] = e2eeCall($kernel, 'POST', "/api/conversations/$convId/messages",
        ['body' => $cipher], $alice['token']);
    expect($s1)->toBe(201)->and($m1['message']['body'])->toBe($cipher);

    // Plaintext body still works too (mixed-mode tolerated; clients
    // decide what to send).
    [$s2] = e2eeCall($kernel, 'POST', "/api/conversations/$convId/messages",
        ['body' => 'plain'], $alice['token']);
    expect($s2)->toBe(201);

    // e2ee: prefix rejected in non-e2ee conversations.
    [, $b2] = e2eeCall($kernel, 'POST', '/api/conversations', [
        'type' => 'direct', 'participant_ids' => [$bob['id']],
    ], $alice['token']);
    $plainId = (int) $b2['conversation']['id'];
    expect(e2eeCall($kernel, 'POST', "/api/conversations/$plainId/messages",
        ['body' => $cipher], $alice['token'])[0])->toBe(422);

    // Notification preview must not carry ciphertext or plaintext.
    [, $notifs] = e2eeCall($kernel, 'GET', '/api/notifications', null, $bob['token']);
    $msgNotif = null;
    foreach ($notifs['data'] as $n) {
        if (($n['type'] ?? '') === 'message.new') {
            $msgNotif = $n;
            break;
        }
    }
    expect($msgNotif)->not->toBeNull();
    $ndata = $msgNotif['data'] ?? [];
    expect(array_key_exists('preview', $ndata) ? $ndata['preview'] : 'ABSENT')->toBeNull();
});
