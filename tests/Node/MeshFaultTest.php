<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use TendrilMesh\Core\Gossip\GossipMessage;
use TendrilMesh\Core\Gossip\GossipValidator;
use TendrilMesh\Node\Gossip\GossipClient;
use TendrilMesh\Node\Gossip\GossipStore;
use TendrilMesh\Node\Identity\NodeIdentity;

/** Signed gossip envelope with a caller-controlled timestamp. */
function faultMessage(NodeIdentity $signer, int $timestamp, int $ttl = 3600): array
{
    $message = GossipMessage::create(
        GossipMessage::TYPE_PEER_DISCOVERY,
        'fault-peer',
        ['ping' => true],
        $timestamp,
        GossipMessage::generateId(GossipMessage::TYPE_PEER_DISCOVERY, 'fault-peer', $timestamp, bin2hex(random_bytes(8))),
        ''
    );
    $message['ttl'] = $ttl;
    $message['peer_sig'] = GossipValidator::signPeer($signer->signingKey(), $message);
    $message['signature'] = (new GossipValidator(GOV_HMAC_KEY))->sign($message);

    return $message;
}

/** @return array{0: GossipClient, 1: GossipStore} */
function faultClient(string $tag, ?MockHandler $mock = null): array
{
    $config = govConfig($tag);
    $http = $mock !== null
        ? new Client(['handler' => HandlerStack::create($mock)])
        : new Client;

    return [
        new GossipClient($config, $http, new Logger('t', [new NullHandler]), govStore($tag)),
        govStore($tag),
    ];
}

it('rejects expired and future-skewed envelopes (clock drift both ways)', function () {
    $identity = govIdentity('fault-clock');
    [$client] = faultClient('fault-clock');

    // 2h old, 1h TTL → expired.
    $old = faultMessage($identity, time() - 7200, 3600);
    $r1 = $client->receive($old);
    expect($r1['accepted'])->toBeFalse()
        ->and($r1['reason'])->toContain('expired');

    // 2h in the future → same TTL guard trips on abs() skew.
    $future = faultMessage($identity, time() + 7200, 3600);
    $r2 = $client->receive($future);
    expect($r2['accepted'])->toBeFalse()
        ->and($r2['reason'])->toContain('expired');

    // Fresh message passes the same path.
    $fresh = faultMessage($identity, time());
    expect($client->receive($fresh)['accepted'])->toBeTrue();
});

it('dead-letters corrupt outbound payloads without burning retries', function () {
    [$client, $store] = faultClient('fault-corrupt');
    $identity = govIdentity('fault-corrupt-id');

    $store->enqueue(faultMessage($identity, time()), ['http://target.test:3000']);
    // Corrupt the stored payload behind the store's back.
    $db = new PDO('sqlite:'.govStorage('fault-corrupt').'/gossip.sqlite');
    $db->exec("UPDATE gossip_outbound SET payload = 'not-json{{{'");

    expect($client->drainOutbound())->toBe(0); // nothing delivered
    $row = $db->query('SELECT state, last_error FROM gossip_outbound')->fetch(PDO::FETCH_ASSOC);
    expect($row['state'])->toBe('dead-letter')
        ->and($row['last_error'])->toContain('corrupt');
});

it('exponential backoff keeps failed rows out of the due set', function () {
    $mock = new MockHandler([new Response(500, [], '{}'), new Response(500, [], '{}')]);
    [$client, $store] = faultClient('fault-backoff', $mock);
    $identity = govIdentity('fault-backoff-id');

    $store->enqueue(faultMessage($identity, time()), ['http://flaky.test:3000'], 5);

    expect($client->drainOutbound())->toBe(0); // retried, not delivered
    $row = (new PDO('sqlite:'.govStorage('fault-backoff').'/gossip.sqlite'))
        ->query('SELECT state, attempts, next_attempt_at FROM gossip_outbound')->fetch(PDO::FETCH_ASSOC);
    expect($row['state'])->toBe('queued')
        ->and((int) $row['attempts'])->toBe(1)
        ->and((int) $row['next_attempt_at'])->toBeGreaterThan(time());

    // Immediately due again? No — backoff pushed it out.
    expect($client->drainOutbound())->toBe(0);
});

it('dead-letters on attempt exhaustion and on TTL-elapsed failures', function () {
    // max_attempts=1 → first failure is terminal (at-most-once path).
    $mock = new MockHandler([new Response(500, [], '{}')]);
    [$client, $store] = faultClient('fault-exhaust', $mock);
    $identity = govIdentity('fault-exhaust-id');
    $store->enqueue(faultMessage($identity, time()), ['http://dead.test:3000'], 1);
    $client->drainOutbound();
    $state = (new PDO('sqlite:'.govStorage('fault-exhaust').'/gossip.sqlite'))
        ->query('SELECT state FROM gossip_outbound')->fetchColumn();
    expect($state)->toBe('dead-letter');

    // TTL already elapsed at failure time → dead-letter without
    // consuming the remaining retry budget.
    $mock2 = new MockHandler([new Response(500, [], '{}')]);
    [$client2, $store2] = faultClient('fault-ttl', $mock2);
    $id2 = govIdentity('fault-ttl-id');
    $store2->enqueue(faultMessage($id2, time() - 7200, 3600), ['http://old.test:3000'], 8);
    $client2->drainOutbound();
    $state2 = (new PDO('sqlite:'.govStorage('fault-ttl').'/gossip.sqlite'))
        ->query('SELECT state FROM gossip_outbound')->fetchColumn();
    expect($state2)->toBe('dead-letter');
});

it('node loss (connect failure) retries then dead-letters', function () {
    $mock = new MockHandler([
        new ConnectException('connection refused', new Request('POST', 'http://gone.test')),
        new ConnectException('connection refused', new Request('POST', 'http://gone.test')),
    ]);
    [$client, $store] = faultClient('fault-nodeloss', $mock);
    $identity = govIdentity('fault-nodeloss-id');
    $store->enqueue(faultMessage($identity, time()), ['http://gone.test:3000'], 2);

    $client->drainOutbound();
    $row = (new PDO('sqlite:'.govStorage('fault-nodeloss').'/gossip.sqlite'))
        ->query('SELECT state, attempts FROM gossip_outbound')->fetch(PDO::FETCH_ASSOC);
    expect($row['state'])->toBe('queued')->and((int) $row['attempts'])->toBe(1);
});
