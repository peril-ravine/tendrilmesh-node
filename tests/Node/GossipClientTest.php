<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use TendrilMesh\Core\Gossip\GossipMessage;
use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Gossip\GossipClient;

function gossipTestClient(): GossipClient
{
    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'gossip-node',
        signingKey: 'shared-signing-key',
        address: 'http://gossip.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: sys_get_temp_dir().'/tendrilmesh-node-gossip-'.getmypid(),
    );

    return new GossipClient($config, new Client, new Logger('test', [new NullHandler]));
}

function gossipTestMessage(int $hopCount = 0): array
{
    return [
        'message_id' => 'test-msg-'.bin2hex(random_bytes(4)),
        'type' => GossipMessage::TYPE_PEER_DISCOVERY,
        'from_peer_id' => 'test-pubkey',
        'timestamp' => time(),
        'hop_count' => $hopCount,
        'payload' => [],
        'reputation_token' => '',
    ];
}

it('fanOut returns 0 immediately when hop limit is reached', function () {
    $client = gossipTestClient();

    expect($client->fanOut(gossipTestMessage(GossipMessage::MAX_HOPS), ['http://127.0.0.1:1']))->toBe(0);
});

it('fanOut tolerates unreachable peers without serializing timeouts', function () {
    $client = gossipTestClient();
    // Port 1 refuses connections instantly; the bound that matters is
    // that N dead peers cost ~one timeout, not N sequential timeouts.
    $peers = array_fill(0, GossipMessage::FAN_OUT, 'http://127.0.0.1:1');

    $start = microtime(true);
    $contacted = $client->fanOut(gossipTestMessage(), $peers);
    $elapsed = microtime(true) - $start;

    expect($contacted)->toBe(0)
        ->and($elapsed)->toBeLessThan(10.0);
});
