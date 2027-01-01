<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Workload\Handlers;

use TendrilMesh\Node\Workload\WorkloadHandler;

/**
 * Built-in proof handler for the execution loop: `mesh.ping`
 * returns liveness + identity evidence. Advertise it via
 * meshCapabilities to make the node reachable for ping workloads.
 */
final class PingHandler implements WorkloadHandler
{
    public function __construct(
        private readonly string $peerId,
        private readonly string $nodeId,
    ) {}

    public function execute(array $payload, array $context): array
    {
        return [
            'pong' => true,
            'node_id' => $this->nodeId,
            'peer_id' => $this->peerId,
            'echo' => $payload['echo'] ?? null,
            'completed_at' => time(),
        ];
    }
}
