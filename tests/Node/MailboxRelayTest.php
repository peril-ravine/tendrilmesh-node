<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use TendrilMesh\Core\Gossip\GossipMessage;
use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Gossip\GossipClient;
use TendrilMesh\Node\Gossip\GossipStore;
use TendrilMesh\Node\Tests\Support\KernelFactory;

/**
 * W.2.0/W.2.1: multi-hop mailbox relay (epidemic forwarding, relay ≠
 * delivery) and the application-ack receipt that upgrades a
 * transport 'delivered' row to app-acked.
 */
function relayClient(string $tag, string $publicKey, MockHandler $mock, ?Closure $resolver = null): array
{
    $storage = sys_get_temp_dir()."/tendrilmesh-relay-{$tag}-".getmypid();
    @mkdir($storage, 0777, true);
    // ArrayObject stays live after return — a plain array would be a
    // snapshot taken before any request is recorded.
    $history = new ArrayObject;
    $stack = HandlerStack::create($mock);
    $stack->push(Middleware::history($history));
    $config = new NodeConfig(
        controlUrl: 'http://control.test', publicKey: $publicKey,
        displayName: $tag, signingKey: 'shared-signing-key',
        address: "http://{$tag}.test:3000", port: 3000,
        region: 'us', storagePath: $storage, meshEnabled: true,
    );
    $store = new GossipStore($storage.'/gossip.sqlite');
    $client = new GossipClient(
        $config, new Client(['handler' => $stack]), new Logger('t', [new NullHandler]),
        $store, null, $resolver
    );

    return [$client, $store, $history];
}

it('relays not-for-us mailbox mail hop-by-hop to the recipient', function () {
    // A → B → C, where only C is the addressee ('pk-d' names C's key).
    [$clientA, , $histA] = relayClient('ra', 'pk-a', new MockHandler([new Response(200, [], '{"accepted":true,"relayed":true}')]));
    [$clientB, $storeB, $histB] = relayClient('rb', 'pk-b', new MockHandler([new Response(200, [], '{"accepted":true}')]),
        fn () => ['http://rc.test:3000']);
    [$clientC] = relayClient('rc', 'pk-d', new MockHandler([]));

    // A sends to an unknown peer, routing via B.
    $delivered = $clientA->sendMailbox('pk-d', ['text' => 'multi-hop hello'], ['http://rb.test:3000']);
    expect($delivered)->toBe(1);

    // B receives: not the addressee → relays onward (never inboxed).
    $wireA = json_decode((string) $histA[0]['request']->getBody(), true);
    $rxB = $clientB->receiveMailbox($wireA);
    expect($rxB['accepted'])->toBeTrue()
        ->and($rxB['relayed'] ?? false)->toBeTrue();
    expect($clientB->inboxPending())->toBeEmpty();

    // The forwarded copy: hop incremented, origin peer preserved.
    $wireB = json_decode((string) $histB[0]['request']->getBody(), true);
    expect($wireB['hop_count'])->toBe(1)
        ->and($wireB['from_peer_id'])->toBe('pk-a')
        ->and($wireB['payload']['to'])->toBe('pk-d');

    // C is the addressee → durable inbox, plaintext body intact.
    $rxC = $clientC->receiveMailbox($wireB);
    expect($rxC['accepted'])->toBeTrue()
        ->and($rxC['reason'])->toBeNull();
    $pending = $clientC->inboxPending();
    expect($pending)->toHaveCount(1)
        ->and($pending[0]['payload']['body']['text'])->toBe('multi-hop hello');

    // Relay custody satisfied B's outbound obligation.
    expect($storeB->mailboxStats()['outbound_queued'])->toBe(0);
});

it('does not relay at the hop bound — quarantines instead', function () {
    [$clientB, $storeB, $histB] = relayClient('rb2', 'pk-b2', new MockHandler([]),
        fn () => ['http://rc.test:3000']);

    $message = mailboxMessage('pk-d', 'mb-hopmax');
    $message['hop_count'] = GossipMessage::MAX_HOPS;

    $rx = $clientB->receiveMailbox($message);
    expect($rx['accepted'])->toBeFalse()
        ->and($rx['reason'])->toBe('Max hops reached (3/3)')
        ->and($histB)->toHaveCount(0);
});

it('quarantines not-for-us mail when no relay resolver is configured', function () {
    [$clientB, , $histB] = relayClient('rb3', 'pk-b3', new MockHandler([])); // no resolver

    $rx = $clientB->receiveMailbox(mailboxMessage('pk-d', 'mb-noresolver'));
    expect($rx['accepted'])->toBeFalse()
        ->and($rx['reason'])->toBe('Not addressed to this node')
        ->and($histB)->toHaveCount(0);
});

it('application ack marks the origin outbound row app-acked, never inboxed', function () {
    [$clientA, $storeA, $histA] = relayClient('aa', 'pk-aa', new MockHandler([new Response(200, [], '{"accepted":true}')]));
    [$clientC, , $histC] = relayClient('cc', 'pk-cc', new MockHandler([new Response(200, [], '{"accepted":true}')]));

    // A → C direct.
    $clientA->sendMailbox('pk-cc', ['text' => 'ack me'], ['http://cc.test:3000']);
    $orig = json_decode((string) $histA[0]['request']->getBody(), true);
    $rxC = $clientC->receiveMailbox($orig);
    expect($rxC['accepted'])->toBeTrue();

    // C's app consumes, then returns the ack (what Kernel::sendMailboxAck does).
    expect($clientC->inboxConsume($orig['message_id']))->toBeTrue();
    $clientC->sendMailbox('pk-aa', ['kind' => 'mailbox.ack', 'message_id' => $orig['message_id']], ['http://aa.test:3000'], $orig['message_id']);

    // The ack arrives at A: stamps app_acked_at, does NOT enter inbox.
    $ack = json_decode((string) $histC[0]['request']->getBody(), true);
    expect($ack['payload']['ack_of'])->toBe($orig['message_id']);
    $rxA = $clientA->receiveMailbox($ack);
    expect($rxA['accepted'])->toBeTrue()
        ->and($rxA['reason'])->toBe('ack');
    expect($clientA->inboxPending())->toBeEmpty()
        ->and($storeA->mailboxStats()['outbound_app_acked'])->toBe(1);
});

it('consume endpoint returns an application ack to the sender', function () {
    $tag = 'mailack-'.getmypid();
    $storage = sys_get_temp_dir().'/tendrilmesh-node-mailack-site-'.getmypid();

    // Kernel with a mock-transport gossip client so the ack wire is captured.
    $mock = new MockHandler(array_fill(0, 10, new Response(200, [], '{"accepted":true}')));
    $history = [];
    $stack = HandlerStack::create($mock);
    $stack->push(Middleware::history($history));
    $config = new NodeConfig(
        controlUrl: 'http://control.test', publicKey: 'test-pubkey',
        displayName: 'mailack-node', signingKey: 'shared-signing-key',
        address: 'http://mailack.test:3000', port: 3000,
        region: 'us', storagePath: $storage, meshEnabled: true,
    );
    $gossip = new GossipClient(
        $config, new Client(['handler' => $stack]), new Logger('t', [new NullHandler]),
        new GossipStore($storage.'/gossip.sqlite')
    );

    [$kernel, $store] = KernelFactory::make('mailack', null, [], [], null, $gossip);

    // Sender 'sender-peer' is a known fresh peer at http://sender.test:3000.
    $store->upsertPeer('sender-peer', 'http://sender.test:3000', 50.0);

    // Admin token.
    $register = $kernel->handle('POST', '/api/auth/register',
        json_encode(['name' => 'Root', 'email' => 'root@mailack.test', 'password' => 'password123']),
        'mailack.test');
    $token = 'Bearer '.json_decode($register->body, true)['token'];

    // Deliver an inbox message from sender-peer.
    $message = mailboxMessage('http://mailack.test:3000', 'mb-ack-e2e');
    $kernel->handle('POST', '/api/p2p/mailbox', json_encode($message), 'mailack.test');

    // Consume via the admin route → Kernel fires sendMailboxAck.
    $res = $kernel->handle('POST', '/api/p2p/mailbox/inbox/consume',
        json_encode(['message_id' => 'mb-ack-e2e']), 'mailack.test', [], null, $token);
    expect(json_decode($res->body, true)['consumed'])->toBeTrue();

    // The ack went out addressed to the sender, acking the original id.
    // (Heartbeat gossip may also appear in the history — find the mail.)
    $ack = null;
    $ackRequest = null;
    foreach ($history as $entry) {
        $candidate = json_decode((string) $entry['request']->getBody(), true);
        if (($candidate['type'] ?? null) === GossipMessage::TYPE_MAILBOX) {
            $ack = $candidate;
            $ackRequest = $entry['request'];
            break;
        }
    }
    expect($ack)->not->toBeNull();
    expect($ack['payload']['to'])->toBe('sender-peer')
        ->and($ack['payload']['ack_of'])->toBe('mb-ack-e2e')
        ->and($ackRequest->getUri()->__toString())->toBe('http://sender.test:3000/api/p2p/mailbox');
});
