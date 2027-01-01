<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Workload;

/**
 * W.5 execution contract: a capability handler runs an accepted
 * workload offer. Handlers receive ONLY the offer payload and a
 * minimal context — never an ambient user session, token, or node
 * credential (MeshRuntime §1: workloads inherit no ambient
 * authority; authority is the intersection of the signed grant and
 * the submitter's authority on this node).
 */
interface WorkloadHandler
{
    /**
     * Execute the workload. Must be fast and side-effect-bounded —
     * the kernel calls this synchronously inside the admin request.
     * Throw to signal failure; the kernel records the error as the
     * offer's result.
     *
     * @param  array<string, mixed>  $payload  offer payload data
     * @param  array{offer_id: string, from_peer_id: string, deadline: int, lease_seconds: int}  $context
     * @return array<string, mixed> result payload (stored on the offer)
     */
    public function execute(array $payload, array $context): array;
}
