<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Api;

use TendrilMesh\Node\Org\OrgTiers;

/**
 * Shared API response + role helpers.
 *
 * Every Api class used to carry private copies of these; the trait
 * keeps the `{status, body}` envelope and admin-role check identical
 * across the surface. A class may still override any of them by
 * defining its own method (class methods win over trait methods).
 */
trait ApiResponses
{
    /** @return array{status: int, body: mixed} */
    private function ok(mixed $body, int $status = 200): array
    {
        return ['status' => $status, 'body' => $body];
    }

    /** @return array{status: int, body: array{error: string}} */
    private function err(string $message, int $status = 400): array
    {
        return ['status' => $status, 'body' => ['error' => $message]];
    }

    /** @return array{status: int, body: array{error: string}} */
    private function error(string $message, int $status = 400): array
    {
        return ['status' => $status, 'body' => ['error' => $message]];
    }

    private function isAdmin(?array $actor): bool
    {
        return $actor !== null
            && in_array($actor['role'] ?? '', ['admin', 'superAdmin'], true);
    }

    /**
     * Fan an admin-attention event out to every admin/superAdmin user as
     * an in-app notification. Best-effort — a notification failure must
     * never break the triggering action. Requires the using class to
     * expose `ContentStore $store` (every Api class does).
     *
     * @param  array<string, mixed>  $data
     */
    private function notifyAdmins(string $type, array $data): void
    {
        try {
            foreach ($this->store->adminUserIds() as $adminId) {
                $this->store->createNotification($adminId, $type, $data);
            }
        } catch (\Throwable) {
            // Advisory fan-out; the underlying record already carries
            // the event.
        }
    }

    /**
     * Per-organization tier check — separate from the system role.
     * System admins/superAdmins pass as node operators; members need
     * users.org_tier >= $min (untagged members default to
     * OrgTiers::MEMBER).
     */
    private function orgTierAtLeast(?array $actor, int $min): bool
    {
        if ($actor === null) {
            return false;
        }
        if ($this->isAdmin($actor)) {
            return true;
        }
        $tier = $actor['org_tier'] ?? null;
        $level = $tier === null ? OrgTiers::MEMBER : (int) $tier;

        return $level >= $min;
    }
}
