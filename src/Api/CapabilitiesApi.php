<?php

declare(strict_types=1);

namespace Trellis\Node\Api;

use Trellis\Node\Content\ContentStore;

/**
 * Generic capability tokens (H.3 primitive 1 follow-up).
 *
 * One token service for every "prove you may do X to Y" flow — guest
 * manage links, shared-resource access, delegated approvals — instead of
 * a bespoke token column per feature. Tokens are kind='capability' rows
 * in api_tokens: SHA-256 hashed, optionally user-bound, optionally scoped
 * to a subject, with TTL and use-count limits.
 *
 * Feature APIs keep their own enforcement; they call
 * ContentStore::redeemCapabilityToken() (or accept the raw token on their
 * own routes) and check `capability` + `subject_*` themselves.
 *
 * Routes:
 *   POST   /api/capabilities              admin — issue {name, capability,
 *                                         subject_type?, subject_id?,
 *                                         user_id?, ttl_seconds?, max_uses?}
 *                                         → raw token returned ONCE
 *   GET    /api/capabilities              admin — list (hashes never exposed)
 *   DELETE /api/capabilities/{id}         admin — revoke
 *   POST   /api/capabilities/redeem       public — {token} → capability
 *                                         payload or 401
 */
final class CapabilitiesApi
{
    public function __construct(
        private readonly ContentStore $store,
    ) {}

    /** @return array{status: int, body: mixed} */
    public function handle(string $method, string $path, array $query, array $input, ?array $actor): array
    {
        $prefix = '/api/capabilities';
        if (! str_starts_with($path, $prefix)) {
            return $this->error('Not found.', 404);
        }
        $rest = substr($path, strlen($prefix));
        $rest = $rest === '' ? '/' : $rest;

        return match (true) {
            $rest === '/redeem' && $method === 'POST' => $this->redeem($input),
            $rest === '/' && $method === 'POST' => $this->issue($input, $actor),
            $rest === '/' && $method === 'GET' => $this->list($actor),
            preg_match('#^/(\d+)$#', $rest, $m) === 1 && $method === 'DELETE' => $this->revoke((int) $m[1], $actor),
            default => $this->error('Not found.', 404),
        };
    }

    private function isAdmin(?array $actor): bool
    {
        return $actor !== null && in_array($actor['role'] ?? '', ['admin', 'superAdmin'], true);
    }

    private function issue(array $input, ?array $actor): array
    {
        if (! $this->isAdmin($actor)) {
            return $this->error('Admin role required.', 403);
        }
        $capability = trim((string) ($input['capability'] ?? ''));
        $name = trim((string) ($input['name'] ?? ''));
        if ($capability === '' || $name === '') {
            return $this->error('name and capability are required.', 422);
        }
        $subjectType = isset($input['subject_type']) ? (string) $input['subject_type'] : null;
        $subjectId = isset($input['subject_id']) ? (string) $input['subject_id'] : null;
        $userId = isset($input['user_id']) ? (int) $input['user_id'] : null;
        $ttl = isset($input['ttl_seconds']) ? max(1, (int) $input['ttl_seconds']) : null;
        $maxUses = isset($input['max_uses']) ? max(1, (int) $input['max_uses']) : null;

        $token = $this->store->issueCapabilityToken(
            $name, $capability, $subjectType, $subjectId, $userId, $ttl, $maxUses
        );

        return $this->ok([
            'token' => $token,
            'capability' => $capability,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
        ], 201);
    }

    private function list(?array $actor): array
    {
        if (! $this->isAdmin($actor)) {
            return $this->error('Admin role required.', 403);
        }

        return $this->ok(['tokens' => $this->store->listCapabilityTokens()]);
    }

    private function revoke(int $id, ?array $actor): array
    {
        if (! $this->isAdmin($actor)) {
            return $this->error('Admin role required.', 403);
        }
        $this->store->revokeCapabilityToken($id);

        return $this->ok(['revoked' => true]);
    }

    private function redeem(array $input): array
    {
        $token = (string) ($input['token'] ?? '');
        if ($token === '') {
            return $this->error('token is required.', 422);
        }
        $cap = $this->store->redeemCapabilityToken($token);
        if ($cap === null) {
            return $this->error('Invalid, expired, or exhausted capability token.', 401);
        }

        return $this->ok(['capability' => $cap]);
    }

    /** @return array{status: int, body: mixed} */
    private function ok(mixed $body, int $status = 200): array
    {
        return ['status' => $status, 'body' => $body];
    }

    /** @return array{status: int, body: mixed} */
    private function error(string $message, int $status): array
    {
        return ['status' => $status, 'body' => ['error' => $message]];
    }
}
