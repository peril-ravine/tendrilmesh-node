<?php

declare(strict_types=1);

namespace Trellis\Node\Api;

use Trellis\Node\Content\ContentStore;

/**
 * Community / fan-tools API: public fan registration and content comments
 * with moderation, plus admin review endpoints.
 *
 * Public surface:
 *   POST /api/fans                     — join/update a fan profile
 *   GET  /api/comments?collection&slug — approved comments for a target
 *   POST /api/comments                 — submit a comment (pending review)
 *
 * Admin surface (role admin|superAdmin):
 *   GET    /api/admin/fans[?search&city&subscribed_only&per_page]
 *   PUT    /api/admin/fans/{id}
 *   DELETE /api/admin/fans/{id}
 *   GET    /api/admin/comments[?status&collection&slug&per_page]
 *   PUT    /api/admin/comments/{id}/status
 *   DELETE /api/admin/comments/{id}
 */
final class CommunityApi
{
    private const COMMENT_STATUSES = ['pending', 'approved', 'rejected', 'spam'];

    public function __construct(
        private readonly ContentStore $store,
    ) {}

    private function isAdmin(array $actor): bool
    {
        return ($actor['role'] ?? '') === 'admin' || ($actor['role'] ?? '') === 'superAdmin';
    }

    /** @return array{status: int, body: mixed} */
    private function ok(mixed $body, int $status = 200): array
    {
        return ['status' => $status, 'body' => $body];
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function error(string $message, int $status = 400): array
    {
        return ['status' => $status, 'body' => ['error' => $message]];
    }

    // ------------------------------------------------------------------
    // Public endpoints
    // ------------------------------------------------------------------

    /** @param array<string, mixed> $input */
    public function fanJoin(array $input): array
    {
        $name = trim((string) ($input['name'] ?? ''));
        $email = strtolower(trim((string) ($input['email'] ?? '')));

        if ($name === '' || $email === '') {
            return $this->error('name and email are required', 422);
        }
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return $this->error('Invalid email address', 422);
        }

        $fan = $this->store->upsertFan([
            'name' => $name,
            'email' => $email,
            'city' => $input['city'] ?? null,
            'phone' => $input['phone'] ?? null,
            'is_subscribed' => $input['is_subscribed'] ?? $input['subscribe'] ?? true,
        ]);

        return $this->ok(['ok' => true, 'fan' => $this->publicFan($fan)], 201);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array{status: int, body: mixed}
     */
    public function commentsList(array $query): array
    {
        $collection = trim((string) ($query['collection'] ?? ''));
        $slug = trim((string) ($query['slug'] ?? ''));
        if ($collection === '' || $slug === '') {
            return $this->error('collection and slug are required', 422);
        }

        $page = $this->store->commentsPage([
            'collection' => $collection,
            'slug' => $slug,
            'per_page' => $query['per_page'] ?? 100,
        ], approvedOnly: true);

        return $this->ok([
            'data' => array_map(fn (array $c) => $this->publicComment($c), $page['data']),
            'total' => $page['total'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: mixed}
     */
    public function commentCreate(array $input, ?string $ip, ?int $userId = null): array
    {
        if ($this->store->countRequestsSince('POST', '/api/comments', $ip, '-1 hour') >= 20) {
            return $this->error('Too many comments — please try again later', 429);
        }

        $collection = trim((string) ($input['collection'] ?? ''));
        $slug = trim((string) ($input['slug'] ?? ''));
        $name = trim((string) ($input['author_name'] ?? $input['name'] ?? ''));
        $body = trim((string) ($input['body'] ?? $input['message'] ?? ''));
        $email = trim((string) ($input['author_email'] ?? $input['email'] ?? ''));

        if ($collection === '' || $slug === '') {
            return $this->error('collection and slug are required', 422);
        }
        if ($name === '' || $body === '') {
            return $this->error('name and comment are required', 422);
        }
        if (mb_strlen($body) > 5000) {
            return $this->error('Comment is too long', 422);
        }
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return $this->error('Invalid email address', 422);
        }

        $id = $this->store->createComment([
            'collection' => $collection,
            'slug' => $slug,
            'author_name' => $name,
            'author_email' => $email !== '' ? $email : null,
            'user_id' => $userId,
            'body' => $body,
            'status' => 'pending',
        ]);

        return $this->ok(['ok' => true, 'id' => $id, 'status' => 'pending'], 201);
    }

    // ------------------------------------------------------------------
    // Admin endpoints
    // ------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: mixed}|null
     */
    public function admin(string $method, string $path, array $query, array $input, array $actor): ?array
    {
        if (! $this->isAdmin($actor)) {
            return $this->error('Admin access required', 403);
        }

        try {
            return match (true) {
                $method === 'GET' && $path === '/api/admin/fans'
                    => $this->ok($this->store->fansPage($query)),
                $method === 'PUT' && preg_match('#^/api/admin/fans/(\d+)$#', $path, $m) === 1
                    => $this->updateFan((int) $m[1], $input),
                $method === 'DELETE' && preg_match('#^/api/admin/fans/(\d+)$#', $path, $m) === 1
                    => $this->deleteFan((int) $m[1]),
                $method === 'GET' && $path === '/api/admin/comments'
                    => $this->ok($this->store->commentsPage($query)),
                $method === 'PUT' && preg_match('#^/api/admin/comments/(\d+)/status$#', $path, $m) === 1
                    => $this->setCommentStatus((int) $m[1], $input),
                $method === 'DELETE' && preg_match('#^/api/admin/comments/(\d+)$#', $path, $m) === 1
                    => $this->deleteComment((int) $m[1]),
                default => null,
            };
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage(), 404);
        }
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    /** @param array<string, mixed> $input */
    private function updateFan(int $id, array $input): array
    {
        if ($this->store->findFan($id) === null) {
            return $this->error('Fan not found', 404);
        }
        if (isset($input['email'])
            && filter_var(strtolower(trim((string) $input['email'])), FILTER_VALIDATE_EMAIL) === false) {
            return $this->error('Invalid email address', 422);
        }
        $this->store->updateFan($id, $input);

        return $this->ok(['ok' => true, 'fan' => $this->publicFan($this->store->findFan($id))]);
    }

    private function deleteFan(int $id): array
    {
        if (! $this->store->deleteFan($id)) {
            return $this->error('Fan not found', 404);
        }

        return $this->ok(['ok' => true]);
    }

    /** @param array<string, mixed> $input */
    private function setCommentStatus(int $id, array $input): array
    {
        $status = (string) ($input['status'] ?? '');
        if (! in_array($status, self::COMMENT_STATUSES, true)) {
            return $this->error('status must be one of: '.implode(', ', self::COMMENT_STATUSES), 422);
        }
        if (! $this->store->setCommentStatus($id, $status)) {
            return $this->error('Comment not found', 404);
        }

        return $this->ok(['ok' => true]);
    }

    private function deleteComment(int $id): array
    {
        if (! $this->store->deleteComment($id)) {
            return $this->error('Comment not found', 404);
        }

        return $this->ok(['ok' => true]);
    }

    /** @param array<string, mixed> $fan */
    private function publicFan(array $fan): array
    {
        return [
            'id' => (int) $fan['id'],
            'name' => $fan['name'],
            'email' => $fan['email'],
            'city' => $fan['city'],
            'is_subscribed' => (bool) $fan['is_subscribed'],
            'join_date' => $fan['join_date'],
        ];
    }

    /** @param array<string, mixed> $c */
    private function publicComment(array $c): array
    {
        return [
            'id' => (int) $c['id'],
            'collection' => $c['collection'],
            'slug' => $c['slug'],
            'author_name' => $c['author_name'],
            'body' => $c['body'],
            'created_at' => $c['created_at'],
        ];
    }
}
