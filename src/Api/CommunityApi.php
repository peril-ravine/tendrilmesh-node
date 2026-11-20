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
 *   GET  /api/fan-groups[?search]      — list active fan groups
 *   GET  /api/fan-groups/{slug}        — group detail + members
 *
 * Admin surface (role admin|superAdmin):
 *   GET    /api/admin/fans[?search&city&subscribed_only&per_page]
 *   PUT    /api/admin/fans/{id}
 *   DELETE /api/admin/fans/{id}
 *   GET    /api/admin/comments[?status&collection&slug&per_page]
 *   PUT    /api/admin/comments/{id}/status
 *   DELETE /api/admin/comments/{id}
 *   GET    /api/admin/fan-groups[?search&status&per_page]
 *   POST   /api/admin/fan-groups
 *   PUT    /api/admin/fan-groups/{id}
 *   DELETE /api/admin/fan-groups/{id}
 *   POST   /api/admin/fan-groups/{id}/members        {fan_id}
 *   DELETE /api/admin/fan-groups/{id}/members/{fanId}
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

    /**
     * @param  array<string, mixed>  $query
     * @return array{status: int, body: mixed}
     */
    public function fanGroupsList(array $query): array
    {
        $page = $this->store->fanGroupsPage([
            'search' => $query['search'] ?? null,
            'status' => 'active',
            'per_page' => $query['per_page'] ?? 100,
        ]);

        return $this->ok([
            'data' => array_map(fn (array $g) => $this->publicFanGroup($g), $page['data']),
            'total' => $page['total'],
        ]);
    }

    public function fanGroupDetail(string $slug): array
    {
        $group = $this->store->findFanGroupBySlug($slug);
        if ($group === null || ($group['status'] ?? '') !== 'active') {
            return $this->error('Fan group not found', 404);
        }

        return $this->ok([
            'group' => $this->publicFanGroup($group),
            'members' => array_map(
                fn (array $m) => [
                    'id' => (int) $m['id'],
                    'name' => $m['name'],
                    'city' => $m['city'],
                    'joined_at' => $m['joined_at'],
                ],
                $this->store->fanGroupMembers((int) $group['id'])
            ),
        ]);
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
                $method === 'GET' && $path === '/api/admin/fans' => $this->ok($this->withDateLabels($this->store->fansPage($query), 'join_date', 'joined_label')),
                $method === 'PUT' && preg_match('#^/api/admin/fans/(\d+)$#', $path, $m) === 1 => $this->updateFan((int) $m[1], $input),
                $method === 'DELETE' && preg_match('#^/api/admin/fans/(\d+)$#', $path, $m) === 1 => $this->deleteFan((int) $m[1]),
                $method === 'GET' && $path === '/api/admin/comments' => $this->ok($this->commentsAdminPage($query)),
                $method === 'PUT' && preg_match('#^/api/admin/comments/(\d+)/status$#', $path, $m) === 1 => $this->setCommentStatus((int) $m[1], $input),
                $method === 'DELETE' && preg_match('#^/api/admin/comments/(\d+)$#', $path, $m) === 1 => $this->deleteComment((int) $m[1]),
                $method === 'GET' && $path === '/api/admin/fan-groups' => $this->ok($this->store->fanGroupsPage($query)),
                $method === 'POST' && $path === '/api/admin/fan-groups' => $this->createFanGroup($input),
                $method === 'PUT' && preg_match('#^/api/admin/fan-groups/(\d+)$#', $path, $m) === 1 => $this->updateFanGroup((int) $m[1], $input),
                $method === 'DELETE' && preg_match('#^/api/admin/fan-groups/(\d+)$#', $path, $m) === 1 => $this->deleteFanGroup((int) $m[1]),
                $method === 'POST' && preg_match('#^/api/admin/fan-groups/(\d+)/members$#', $path, $m) === 1 => $this->addGroupMember((int) $m[1], $input),
                $method === 'DELETE' && preg_match('#^/api/admin/fan-groups/(\d+)/members/(\d+)$#', $path, $m) === 1 => $this->removeGroupMember((int) $m[1], (int) $m[2]),
                default => null,
            };
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage(), 404);
        }
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    /**
     * Add a YYYY-MM-DD label column to each row of a {data,total} page —
     * templates can't substring dates client-side.
     *
     * @param  array{data: array<int, array<string, mixed>>, total: int}  $page
     * @return array{data: array<int, array<string, mixed>>, total: int}
     */
    /** Admin comment page + per-status totals for moderation badges. */
    private function commentsAdminPage(array $query): array
    {
        $page = $this->withDateLabels(
            $this->store->commentsPage($query), 'created_at', 'date_label'
        );
        $page['counts'] = $this->store->commentStatusCounts();

        return $page;
    }

    private function withDateLabels(array $page, string $source, string $label): array
    {
        foreach ($page['data'] as &$row) {
            $row[$label] = substr((string) ($row[$source] ?? ''), 0, 10);
        }
        unset($row);

        return $page;
    }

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

        // Notify the commenter (when they were logged in) of the decision.
        if ($status === 'approved') {
            $comment = $this->store->findComment($id);
            $commenterId = $comment !== null ? (int) ($comment['user_id'] ?? 0) : 0;
            if ($commenterId > 0) {
                $prefs = $this->store->notificationPreferences($commenterId);
                if (! empty($prefs['in_app_enabled']) && ! empty($prefs['comments_enabled'])) {
                    $this->store->createNotification($commenterId, 'comment.approved', [
                        'comment_id' => $id,
                        'collection' => $comment['collection'] ?? null,
                        'slug' => $comment['slug'] ?? null,
                    ]);
                }
            }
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

    /** @param array<string, mixed> $input */
    private function createFanGroup(array $input): array
    {
        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '') {
            return $this->error('name is required', 422);
        }
        $group = $this->store->createFanGroup($input);

        return $this->ok(['ok' => true, 'group' => $this->publicFanGroup($group)], 201);
    }

    /** @param array<string, mixed> $input */
    private function updateFanGroup(int $id, array $input): array
    {
        if ($this->store->findFanGroup($id) === null) {
            return $this->error('Fan group not found', 404);
        }
        $this->store->updateFanGroup($id, $input);

        return $this->ok(['ok' => true, 'group' => $this->publicFanGroup($this->store->findFanGroup($id))]);
    }

    private function deleteFanGroup(int $id): array
    {
        if (! $this->store->deleteFanGroup($id)) {
            return $this->error('Fan group not found', 404);
        }

        return $this->ok(['ok' => true]);
    }

    /** @param array<string, mixed> $input */
    private function addGroupMember(int $groupId, array $input): array
    {
        if ($this->store->findFanGroup($groupId) === null) {
            return $this->error('Fan group not found', 404);
        }
        $fanId = (int) ($input['fan_id'] ?? 0);
        if ($this->store->findFan($fanId) === null) {
            return $this->error('Fan not found', 404);
        }
        $this->store->addFanGroupMember($groupId, $fanId);

        return $this->ok(['ok' => true], 201);
    }

    private function removeGroupMember(int $groupId, int $fanId): array
    {
        if (! $this->store->removeFanGroupMember($groupId, $fanId)) {
            return $this->error('Membership not found', 404);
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

    /** @param array<string, mixed> $g */
    private function publicFanGroup(array $g): array
    {
        return [
            'id' => (int) $g['id'],
            'name' => $g['name'],
            'slug' => $g['slug'],
            'description' => $g['description'],
            'criteria' => isset($g['criteria']) ? json_decode((string) $g['criteria'], true) : null,
            'member_count' => isset($g['member_count']) ? (int) $g['member_count'] : null,
            'status' => $g['status'],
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
