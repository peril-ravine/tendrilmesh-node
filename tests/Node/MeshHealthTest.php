<?php

declare(strict_types=1);

use TendrilMesh\Node\Tests\Support\KernelFactory;

it('mesh health endpoint requires admin auth and aggregates all planes', function () {
    [$kernel, , , , , $gossip] = KernelFactory::make('meshhealth');

    expect($kernel->handle('GET', '/api/p2p/mesh/health', '', 'meshhealth.test')->status)->toBe(401);

    $token = wlAdminToken($kernel, 'meshhealth');

    // Seed observable state: a queued gossip claim + a local policy.
    $gossip->sendPolicyClaim('mesh.healthcheck', 1, ['ok' => true], ['http://unreachable.test:3000']);
    $gossip->setLocalPolicy('mesh.healthcheck', ['ok' => true]);

    $res = $kernel->handle('GET', '/api/p2p/mesh/health', '', 'meshhealth.test', [], null, $token);
    expect($res->status)->toBe(200);
    $body = json_decode($res->body, true);

    expect($body['mesh_enabled'])->toBeTrue()
        ->and($body['identity']['peer_id'])->toStartWith('pk:')
        ->and($body['gossip']['queues'])->toHaveKeys(['gossip_outbound', 'mailbox_outbound', 'state_outbound', 'workload_outbound'])
        ->and($body['gossip']['queues']['gossip_outbound'])->toHaveKeys(['queued', 'due', 'delivered', 'dead_letter', 'oldest_queued_at'])
        ->and($body['gossip']['policies'])->toBe(1)
        ->and($body['peers'])->toHaveKeys(['total', 'fresh', 'stale'])
        ->and($body['workloads'])->toBeArray()
        ->and($body['resources'])->toHaveKeys(['by_status', 'by_role'])
        ->and($body['replication_conflicts'])->toBeInt();

    // The seeded claim is durably queued (unreachable target → retry).
    expect($body['gossip']['queues']['gossip_outbound']['queued'] + $body['gossip']['queues']['gossip_outbound']['delivered'])
        ->toBeGreaterThanOrEqual(1);
});
