<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Auth;

use TendrilMesh\Node\Content\ContentStore;

/**
 * Bearer-token auth for the node's APIs.
 *
 * Two token sources, checked in order:
 *  1. TENDRILMESH_ADMIN_TOKEN env var — a break-glass admin credential,
 *     compared in constant time.
 *  2. api_tokens table in the content DB — service tokens issued via
 *     `bin/node token:create` and user access tokens from /api/auth/*.
 *
 * actor() returns ['name','user_id','role','kind'] or null.
 */
final class ApiAuth
{
    public function __construct(
        private readonly ContentStore $store,
        private readonly ?string $adminToken = null,
    ) {}

    /**
     * Resolve an Authorization header to an actor, or null.
     * Accepts "Bearer <token>" (case-insensitive scheme).
     *
     * @return array{name: string, user_id: int|null, role: string, kind: string}|null
     */
    public function actor(?string $authorization): ?array
    {
        if ($authorization === null || $authorization === '') {
            return null;
        }

        if (! preg_match('/^Bearer\s+(\S+)\s*$/i', $authorization, $m)) {
            return null;
        }

        $token = $m[1];

        if ($this->adminToken !== null && $this->adminToken !== ''
            && hash_equals($this->adminToken, $token)) {
            return ['name' => 'admin', 'user_id' => null, 'role' => 'admin', 'kind' => 'env'];
        }

        return $this->store->validateToken($token);
    }
}
