<?php

declare(strict_types=1);

namespace Trellis\Node\Auth;

use Trellis\Node\Content\ContentStore;

/**
 * Bearer-token auth for the node's write APIs.
 *
 * Two token sources, checked in order:
 *  1. TRELLIS_ADMIN_TOKEN env var — a break-glass admin credential,
 *     compared in constant time.
 *  2. api_tokens table in the content DB — named tokens issued via
 *     `bin/node token:create <name>` for CMS users/services.
 */
final class ApiAuth
{
    public function __construct(
        private readonly ContentStore $store,
        private readonly ?string $adminToken = null,
    ) {}

    /**
     * Resolve an Authorization header to an actor name, or null.
     * Accepts "Bearer <token>" (case-insensitive scheme).
     */
    public function actor(?string $authorization): ?string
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
            return 'admin';
        }

        return $this->store->validateToken($token);
    }
}
