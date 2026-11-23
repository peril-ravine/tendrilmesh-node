<?php

declare(strict_types=1);

namespace Trellis\Node\Api;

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
}
