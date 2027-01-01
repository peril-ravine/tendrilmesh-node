<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Api;

use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Content\ContentStore;
use TendrilMesh\Node\Realtime\ReverbBroadcaster;

/**
 * Atomic first-come-first-served claims + domain event broadcast
 * (H.3 primitive 7).
 *
 * Routes (all under /api/claims):
 *   GET    /claims                 list (?resource_type&resource_id&status&claimant_user_id)
 *   POST   /claims                 claim {resource_type,resource_id,ttl_minutes?}
 *   GET    /claims/{id}            detail
 *   POST   /claims/{id}/release    release own claim (or admin / resource admin)
 *   DELETE /claims/{id}            same as release
 *
 * Every successful claim/release broadcasts `claim.created` /
 * `claim.released` on the `claims.{resource_type}` Reverb channel so
 * dashboards and waitlists update live. Claims support optional TTL;
 * expired claims free the resource automatically.
 */
final class ClaimsApi
{
    use ApiResponses;

    public function __construct(
        private readonly ContentStore $store,
        private readonly ?ReverbBroadcaster $realtime = null,
        private readonly ?NodeConfig $config = null,
    ) {}

    /** @return array{status: int, body: mixed} */
    public function handle(string $method, string $path, array $query, array $input, ?array $actor): array
    {
        $rest = substr($path, strlen('/api/claims'));
        $rest = $rest === '' ? '/' : $rest;

        if ($actor === null) {
            return $this->error('Authentication required.', 401);
        }

        if ($rest === '/' && $method === 'GET') {
            return $this->ok(['claims' => $this->store->claims($query)]);
        }
        if ($rest === '/' && $method === 'POST') {
            return $this->claim($actor, $input);
        }
        if (preg_match('#^/(\d+)$#', $rest, $m) === 1 && $method === 'GET') {
            $claim = $this->store->findClaim((int) $m[1]);
            if ($claim === null) {
                return $this->error('Claim not found.', 404);
            }

            return $this->ok(['claim' => $claim]);
        }
        if (preg_match('#^/(\d+)/release$#', $rest, $m) === 1 && $method === 'POST') {
            return $this->release($actor, (int) $m[1]);
        }
        if (preg_match('#^/(\d+)$#', $rest, $m) === 1 && $method === 'DELETE') {
            return $this->release($actor, (int) $m[1]);
        }

        return $this->error('Not found.', 404);
    }

    /** @param  array<string, mixed>  $actor  @param  array<string, mixed>  $input */
    private function claim(array $actor, array $input): array
    {
        $type = trim((string) ($input['resource_type'] ?? ''));
        $rid = trim((string) ($input['resource_id'] ?? ''));
        if ($type === '' || $rid === '') {
            return $this->error('resource_type and resource_id are required.', 422);
        }
        $ttl = isset($input['ttl_minutes']) ? max(0, (int) $input['ttl_minutes']) : null;
        if ($ttl === 0) {
            $ttl = null;
        }

        $id = $this->store->tryClaim(
            $type, $rid,
            (int) ($actor['user_id'] ?? 0),
            $actor['name'] ?? ($input['claimant_label'] ?? null),
            $ttl
        );
        if ($id === null) {
            $held = $this->store->activeClaim($type, $rid);

            return $this->error('Resource already claimed.', 409, [
                'holder' => $held['claimant_label'] ?? null,
                'claim_id' => $held['id'] ?? null,
            ]);
        }

        $claim = $this->store->findClaim($id);
        $this->broadcast('claim.created', $type, $claim);

        return $this->ok(['claim' => $claim]);
    }

    /** @param  array<string, mixed>  $actor */
    private function release(array $actor, int $id): array
    {
        $claim = $this->store->findClaim($id);
        if ($claim === null) {
            return $this->error('Claim not found.', 404);
        }
        if ($claim['status'] !== 'active') {
            return $this->error('Claim is not active.', 409);
        }
        $isOwner = (int) $claim['claimant_user_id'] === (int) ($actor['user_id'] ?? 0);
        if (! $isOwner && ! $this->isAdmin($actor)) {
            return $this->error('Not your claim.', 403);
        }
        $this->store->releaseClaim(id: $id);
        $claim['status'] = 'released';
        $this->broadcast('claim.released', (string) $claim['resource_type'], $claim);

        return $this->ok(['released' => $id]);
    }

    /** @param  array<string, mixed>|null  $claim */
    private function broadcast(string $event, string $resourceType, ?array $claim): void
    {
        $this->realtime?->broadcast($event, ['claims.'.$resourceType.'.'.$this->channelDomain()], [
            'claim' => $claim,
            'at' => gmdate('c'),
        ]);
    }

    /** @return array{status: int, body: mixed} */
    private function ok(mixed $body): array
    {
        return ['status' => 200, 'body' => $body];
    }

    /** @param  array<string, mixed>|null  $extra */
    private function error(string $message, int $status = 400, ?array $extra = null): array
    {
        return ['status' => $status, 'body' => ['error' => $message] + ($extra ?? [])];
    }

    /** Channel domain suffix — matches the node's site domain so
     *  fan-out Reverb endpoints can't cross-deliver between nodes. */
    private function channelDomain(): string
    {
        return (string) ($this->config?->defaultSite ?? 'local');
    }
}
