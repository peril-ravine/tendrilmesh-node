<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Api;

/**
 * Shared proxy-actor resolution.
 *
 * The control app asserts who the caller is (HMAC-verified upstream
 * in NodeBridgeController); API classes map that identity onto a
 * node-local shadow user via ContentStore::ensureProxyUser() so
 * membership, roles, and privileged actions work for dashboard users.
 *
 * Requires the using class to expose a `ContentStore $store` property.
 */
trait ResolvesProxyActors
{
    /**
     * @param  array{email?: string, name?: string, role?: string}|null  $claims
     * @return array{name: string, user_id: int|null, role: string, kind: string}|null
     */
    private function actorFromProxyClaims(?array $claims): ?array
    {
        if ($claims === null) {
            return null;
        }
        $email = strtolower(trim((string) ($claims['email'] ?? '')));
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        $privileged = in_array($claims['role'] ?? '', ['admin', 'superAdmin'], true);
        $user = $this->store->ensureProxyUser(
            $email,
            trim((string) ($claims['name'] ?? '')),
            $privileged
        );

        return [
            'name' => (string) ($claims['name'] ?? $email),
            'user_id' => $user['id'],
            'role' => $user['role'],
            'kind' => 'proxy',
        ];
    }
}
