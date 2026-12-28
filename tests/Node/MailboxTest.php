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
use TendrilMesh\Core\Gossip\GossipValidator;
use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Gossip\GossipClient;
use TendrilMesh\Node\Gossip\GossipStore;
use TendrilMesh\Node\Tests\Support\KernelFactory;

function mailboxMessage(string $to, string $id, array $body = ['text' => 'hello']): array
{
    $message = GossipMessage::create(
        GossipMessage::TYPE_MAILBOX,
        'sender-peer',
        ['to' => $to, 'body' => $body],
        time(),
        $id,
        ''
    );
    $message['ttl'] = GossipMessage::MAILBOX_TTL;
    $message['signature'] = (new GossipValidator('shared-signing-key'))->sign($message);

    return $message;
}

it('accepts an addressed mailbox message into the durable inbox', function () {
    [$kernel, , , , , $gossip] = KernelFactory::make('mailbox');
    // KernelFactory node address: http://mailbox.test:3000
    $message = mailboxMessage('http://mailbox.test:3000', 'mb-'.bin2hex(random_bytes(4)));

    $response = $kernel->handle('POST', '/api/p2p/mailbox', json_encode($message), 'mailbox.test');
    $body = json_decode($response->body, true);

    expect($response->status)->toBe(200)
        ->and($body['accepted'])->toBeTrue();

    $pending = $gossip->inboxPending();
    expect($pending)->toHaveCount(1)
        ->and($pending[0]['payload']['body']['text'])->toBe('hello')
        ->and($gossip->mailboxStats()['inbox_new'])->toBe(1);
});

it('rejects mailbox messages not addressed to this node', function () {
    [$kernel, , , , , $gossip] = KernelFactory::make('mailwrong');
    $message = mailboxMessage('http://someone-else.test:3000', 'mb-'.bin2hex(random_bytes(4)));

    $response = $kernel->handle('POST', '/api/p2p/mailbox', json_encode($message), 'mailwrong.test');
    $body = json_decode($response->body, true);

    expect($body['accepted'])->toBeFalse()
        ->and($body['reason'])->toBe('Not addressed to this node')
        ->and($gossip->inboxPending())->toBeEmpty();
});

it('deduplicates mailbox delivery — replay stores once', function () {
    [$kernel, , , , , $gossip] = KernelFactory::make('maildup');
    $message = mailboxMessage('http://maildup.test:3000', 'mb-dup-1');

    $kernel->handle('POST', '/api/p2p/mailbox', json_encode($message), 'maildup.test');
    $second = $kernel->handle('POST', '/api/p2p/mailbox', json_encode($message), 'maildup.test');
    $body = json_decode($second->body, true);

    expect($body['accepted'])->toBeFalse()
        ->and($gossip->inboxPending())->toHaveCount(1);
});

it('inbox consume marks messages consumed for the application', function () {
    [$kernel, , , , , $gossip] = KernelFactory::make('mailconsume');
    $message = mailboxMessage('http://mailconsume.test:3000', 'mb-consume-1');
    $kernel->handle('POST', '/api/p2p/mailbox', json_encode($message), 'mailconsume.test');

    $pending = $gossip->inboxPending();
    expect($pending)->toHaveCount(1);

    expect($gossip->inboxConsume($pending[0]['message_id']))->toBeTrue()
        ->and($gossip->inboxPending())->toBeEmpty()
        ->and($gossip->mailboxStats()['inbox_new'])->toBe(0);
});

it('sendMailbox queues, delivers, and marks outbound delivered', function () {
    $mock = new MockHandler([new Response(200, [], '{"accepted":true}')]);
    $history = [];
    $stack = HandlerStack::create($mock);
    $stack->push(Middleware::history($history));

    $storage = sys_get_temp_dir().'/tendrilmesh-mail-send-'.getmypid();
    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'sender-pubkey',
        displayName: 'sender-node',
        signingKey: 'shared-signing-key',
        address: 'http://sender.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: $storage,
        meshEnabled: true,
    );
    $client = new GossipClient(
        $config,
        new Client(['handler' => $stack]),
        new Logger('test', [new NullHandler]),
        new GossipStore($storage.'/gossip.sqlite')
    );

    $delivered = $client->sendMailbox(
        'recipient-peer',
        ['text' => 'store-and-forward'],
        ['http://recipient.test:3000']
    );

    expect($delivered)->toBe(1)
        ->and($mock->count())->toBe(0)
        ->and($history[0]['request']->getUri()->__toString())
        ->toBe('http://recipient.test:3000/api/p2p/mailbox');
});

it('seals mailbox bodies to a known peer box key and opens them on receipt', function () {
    // Recipient kernel with a real provisioned identity.
    [$kernel, , , , $recipientIdentity, $recipientGossip] = KernelFactory::make('mailseal');

    // Sender learns the recipient's keys the way gossip delivers them:
    // signing key id + advertised box key id recorded as peer evidence.
    $senderStorage = sys_get_temp_dir().'/tendrilmesh-mail-seal-'.getmypid();
    $senderStore = new GossipStore($senderStorage.'/gossip.sqlite');
    $senderStore->recordPeerKey(
        $recipientIdentity->peerId(),
        $recipientIdentity->signingKey()->publicKey(),
        'test-pubkey', // recipient's from_peer_id namespace
        $recipientIdentity->boxKey()->keyId()
    );
    $senderConfig = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'sender-pubkey',
        displayName: 'seal-sender',
        signingKey: 'shared-signing-key',
        address: 'http://seal-sender.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: $senderStorage,
        meshEnabled: true,
    );
    $history = [];
    $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{"accepted":true}')]));
    $stack->push(Middleware::history($history));
    $sender = new GossipClient(
        $senderConfig,
        new Client(['handler' => $stack]),
        new Logger('test', [new NullHandler]),
        $senderStore,
        null // no identity → HMAC-only is fine for this path
    );

    // 'to' is the recipient's from_peer_id (publicKey) — sender resolved
    // the route already; we hand it the target URL directly.
    $delivered = $sender->sendMailbox(
        'test-pubkey',
        ['text' => 'sealed hello', 'secret' => 42],
        ['http://mailseal.test:3000']
    );
    expect($delivered)->toBe(1);

    // The wire payload must be ciphertext, not plaintext.
    $sent = json_decode((string) $history[0]['request']->getBody(), true);
    $wireBody = $sent['payload']['body'];
    expect($wireBody['encoding'])->toBe('sealed')
        ->and(json_encode($wireBody))->not->toContain('sealed hello');

    // Recipient opens it into the durable inbox as plaintext.
    $response = $kernel->handle('POST', '/api/p2p/mailbox', json_encode($sent), 'mailseal.test');
    $result = json_decode($response->body, true);
    expect($result['accepted'])->toBeTrue();

    $pending = $recipientGossip->inboxPending();
    expect($pending)->toHaveCount(1)
        ->and($pending[0]['payload']['body']['text'])->toBe('sealed hello')
        ->and($pending[0]['payload']['body']['secret'])->toBe(42);
});

it('mailbox send/consume admin endpoints require authentication', function () {
    [$kernel] = KernelFactory::make('mailauth');

    $send = $kernel->handle('POST', '/api/p2p/mailbox/send', '{"to":"x","body":{}}', 'mailauth.test');
    $inbox = $kernel->handle('GET', '/api/p2p/mailbox/inbox', '', 'mailauth.test');

    expect($send->status)->toBe(401)
        ->and($inbox->status)->toBe(401);
});

// ---- W.2.2 admission caps -----------------------------------------------

function cappedMailboxClient(string $tag, GossipStore $store): GossipClient
{
    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'cap-pubkey',
        displayName: 'cap-node',
        signingKey: 'shared-signing-key',
        address: "http://{$tag}.test:3000",
        port: 3000,
        region: 'us-east',
        storagePath: sys_get_temp_dir()."/tendrilmesh-{$tag}-".getmypid(),
        meshEnabled: true,
    );

    return new GossipClient(
        $config,
        new Client,
        new Logger('test', [new NullHandler]),
        $store
    );
}

it('rejects inbound mail over the per-sender inbox cap', function () {
    $storage = sys_get_temp_dir().'/tendrilmesh-mail-cap-'.getmypid();
    $store = new GossipStore($storage.'/gossip.sqlite', null, 3, 100);
    $client = cappedMailboxClient('mailcap', $store);

    // Fill the sender's pending inbox to the cap.
    for ($i = 0; $i < 3; $i++) {
        $store->inboxStore(mailboxMessage('http://mailcap.test:3000', "fill-{$i}"));
    }

    $response = $client->receiveMailbox(
        mailboxMessage('http://mailcap.test:3000', 'over-quota-1')
    );

    expect($response['accepted'])->toBeFalse()
        ->and($response['reason'])->toBe('sender_quota')
        ->and($store->mailboxStats()['inbox_new'])->toBe(3);
});

it('rejects inbound mail when the global inbox cap is reached', function () {
    $storage = sys_get_temp_dir().'/tendrilmesh-mail-full-'.getmypid();
    $store = new GossipStore($storage.'/gossip.sqlite', null, 100, 4);
    $client = cappedMailboxClient('mailfull', $store);

    for ($i = 0; $i < 4; $i++) {
        $msg = mailboxMessage('http://mailfull.test:3000', "fill-{$i}");
        $msg['from_peer_id'] = "peer-{$i}";
        $msg['signature'] = (new GossipValidator('shared-signing-key'))->sign($msg);
        $store->inboxStore($msg);
    }

    $response = $client->receiveMailbox(
        mailboxMessage('http://mailfull.test:3000', 'over-full-1')
    );

    expect($response['accepted'])->toBeFalse()
        ->and($response['reason'])->toBe('inbox_full');
});

it('a capped-out message is not seen-deduped — retry succeeds after drain', function () {
    $storage = sys_get_temp_dir().'/tendrilmesh-mail-retry-'.getmypid();
    $store = new GossipStore($storage.'/gossip.sqlite', null, 1, 100);
    $client = cappedMailboxClient('mailretry', $store);

    $store->inboxStore(mailboxMessage('http://mailretry.test:3000', 'fill-0'));
    $message = mailboxMessage('http://mailretry.test:3000', 'retry-me');

    expect($client->receiveMailbox($message)['reason'])->toBe('sender_quota');

    // Application consumes the backlog — the same message id retries fine.
    $pending = $store->inboxPending();
    $store->inboxConsume($pending[0]['message_id']);

    expect($client->receiveMailbox($message)['accepted'])->toBeTrue();
});

it('skips enqueueing to a target whose pending queue is at cap', function () {
    $storage = sys_get_temp_dir().'/tendrilmesh-mail-ocap-'.getmypid();
    $store = new GossipStore($storage.'/gossip.sqlite', 2, null, null);

    for ($i = 0; $i < 2; $i++) {
        $store->enqueueMailbox(
            mailboxMessage('http://ocap.test:3000', "q-{$i}"),
            ['http://hot.test:3000']
        );
    }

    // Third message to the saturated target queues zero rows, while a
    // different target still accepts.
    $queued = $store->enqueueMailbox(
        mailboxMessage('http://ocap.test:3000', 'q-over'),
        ['http://hot.test:3000', 'http://cool.test:3000']
    );

    expect($queued)->toBe(1);
});
