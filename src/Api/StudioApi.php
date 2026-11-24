<?php

declare(strict_types=1);

namespace Trellis\Node\Api;

use Trellis\Node\Content\ContentStore;

/**
 * Studio — the node's private work surfaces (Office "studio" modules).
 *
 * Two lightweight per-user primitives backed by content collections:
 *
 *   notes — scratch-pad documents (title optional, markdown-ish body,
 *           pinned flag); never published, never leaves the owner.
 *   tasks — daily + persistent to-do items (text, done flag, optional
 *           YYYY-MM-DD due date, optional list name).
 *
 * Items carry `owner` = user_id inside their data payload and use the
 * `private` status column so /api/content/{collection} (published-only)
 * can never expose them. Auth: any signed-in member; admins may read
 * and moderate everyone's items.
 *
 * Routes (all require a bearer token):
 *   GET    /api/studio/notes
 *   POST   /api/studio/notes                 {title?, body?, pinned?}
 *   GET    /api/studio/notes/{slug}
 *   PUT    /api/studio/notes/{slug}          {title?, body?, pinned?}
 *   DELETE /api/studio/notes/{slug}
 *   GET    /api/studio/tasks?scope=all|today|upcoming|done
 *   POST   /api/studio/tasks                 {text, due?, list?, done?}
 *   PUT    /api/studio/tasks/{slug}          {text?, done?, due?, list?}
 *   DELETE /api/studio/tasks/{slug}
 */
final class StudioApi
{
    use ApiResponses;

    private const NOTES = 'studio_notes';

    private const TASKS = 'studio_tasks';

    /** Private status keeps items out of the public content API. */
    private const STATUS = 'private';

    public function __construct(
        private readonly ContentStore $store,
    ) {}

    /** @return array{status: int, body: mixed}|null */
    public function handle(
        string $method,
        string $path,
        array $query,
        array $input,
        ?array $actor,
    ): ?array {
        if (! str_starts_with($path, '/api/studio/')) {
            return null;
        }
        if ($actor === null || $actor['user_id'] === null) {
            return $this->error('Authentication required', 401);
        }

        $rest = substr($path, strlen('/api/studio/'));

        return match (true) {
            $rest === 'notes' => $this->notes($method, $input, $actor),
            str_starts_with($rest, 'notes/') => $this->noteItem(
                $method, substr($rest, 6), $input, $actor),
            $rest === 'tasks' => $this->tasks($method, $query, $input, $actor),
            str_starts_with($rest, 'tasks/') => $this->taskItem(
                $method, substr($rest, 6), $input, $actor),
            default => $this->error('Unknown studio resource', 404),
        };
    }

    private function isAdmin(?array $actor): bool
    {
        return in_array($actor['role'] ?? '', ['admin', 'superAdmin'], true);
    }

    /** Items the actor may see: own items, or everything for admins. */
    private function visible(string $collection, array $actor): array
    {
        $uid = (int) $actor['user_id'];
        $admin = $this->isAdmin($actor);

        return array_values(array_filter(
            $this->store->all($collection),
            static fn ($item) => $admin
                || (int) ($item->owner ?? 0) === $uid,
        ));
    }

    private function owned(string $collection, string $slug, array $actor): ?object
    {
        $item = $this->fetchItem($collection, $slug);
        if ($item === null) {
            return null;
        }
        if (! $this->isAdmin($actor)
            && (int) ($item->owner ?? 0) !== (int) $actor['user_id']) {
            return null; // not found rather than forbidden — no existence leak
        }

        return $item;
    }

    /** Single item in all() shape (timestamps included), any status. */
    private function fetchItem(string $collection, string $slug): ?object
    {
        foreach ($this->store->all($collection) as $item) {
            if ((string) ($item->slug ?? '') === $slug) {
                return $item;
            }
        }

        return null;
    }

    private function slugFor(string $prefix, int $uid): string
    {
        return $prefix.'-'.$uid.'-'.bin2hex(random_bytes(4));
    }

    // ------------------------------------------------ notes

    private function notes(string $method, array $input, array $actor): array
    {
        if ($method === 'GET') {
            $items = $this->visible(self::NOTES, $actor);
            usort($items, static fn ($a, $b) => strcmp((string) ($b->updated_at ?? ''), (string) ($a->updated_at ?? '')));

            return $this->ok(['items' => array_map(
                static fn ($i) => self::noteOut($i), $items)]);
        }
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }

        $body = trim((string) ($input['body'] ?? ''));
        if ($body === '') {
            return $this->error('body is required', 422);
        }

        $uid = (int) $actor['user_id'];
        $item = [
            'title' => mb_substr(trim((string) ($input['title'] ?? '')), 0, 200),
            'body' => mb_substr($body, 0, 50000),
            'pinned' => (bool) ($input['pinned'] ?? false),
            'owner' => $uid,
            'status' => self::STATUS,
        ];
        $slug = $this->store->upsert(self::NOTES, $item, $this->slugFor('note', $uid));

        return ['status' => 201, 'body' => ['note' => self::noteOut(
            $this->fetchItem(self::NOTES, $slug))]];
    }

    private function noteItem(string $method, string $slug, array $input, array $actor): array
    {
        if ($method === 'GET') {
            $item = $this->owned(self::NOTES, $slug, $actor);

            return $item === null
                ? $this->error('Not found', 404)
                : $this->ok(['note' => self::noteOut($item)]);
        }
        if ($method === 'DELETE') {
            $item = $this->owned(self::NOTES, $slug, $actor);
            if ($item === null) {
                return $this->error('Not found', 404);
            }
            $this->store->delete(self::NOTES, $slug);

            return $this->ok(['deleted' => true]);
        }
        if ($method !== 'PUT') {
            return $this->error('Method not allowed', 405);
        }

        $item = $this->owned(self::NOTES, $slug, $actor);
        if ($item === null) {
            return $this->error('Not found', 404);
        }
        $data = get_object_vars($item);
        unset($data['status'], $data['position'], $data['updated_at'], $data['created_at']);
        if (array_key_exists('title', $input)) {
            $data['title'] = mb_substr(trim((string) $input['title']), 0, 200);
        }
        if (array_key_exists('body', $input)) {
            $body = trim((string) $input['body']);
            if ($body === '') {
                return $this->error('body cannot be empty', 422);
            }
            $data['body'] = mb_substr($body, 0, 50000);
        }
        if (array_key_exists('pinned', $input)) {
            $data['pinned'] = (bool) $input['pinned'];
        }
        $data['status'] = self::STATUS;
        $this->store->upsert(self::NOTES, $data, $slug);

        return $this->ok(['note' => self::noteOut(
            $this->fetchItem(self::NOTES, $slug))]);
    }

    /** @return array<string, mixed> */
    private static function noteOut(object $item): array
    {
        return [
            'slug' => (string) ($item->slug ?? ''),
            'title' => (string) ($item->title ?? ''),
            'body' => (string) ($item->body ?? ''),
            'pinned' => (bool) ($item->pinned ?? false),
            'owner' => (int) ($item->owner ?? 0),
            'updated_at' => (string) ($item->updated_at ?? ''),
            'created_at' => (string) ($item->created_at ?? ''),
        ];
    }

    // ------------------------------------------------ tasks

    private function tasks(string $method, array $query, array $input, array $actor): array
    {
        if ($method === 'GET') {
            $scope = (string) ($query['scope'] ?? 'all');
            $today = date('Y-m-d');
            $items = array_values(array_filter(
                $this->visible(self::TASKS, $actor),
                static function ($t) use ($scope, $today) {
                    $due = (string) ($t->due ?? '');
                    $done = (bool) ($t->done ?? false);

                    return match ($scope) {
                        'done' => $done,
                        'today' => ! $done && $due === $today,
                        'upcoming' => ! $done && $due !== '' && $due > $today,
                        default => true,
                    };
                },
            ));
            usort($items, static function ($a, $b) {
                // Open tasks first (done last), then by due date
                // (undated last within open), then oldest first.
                $ad = (bool) ($a->done ?? false) <=> (bool) ($b->done ?? false);
                if ($ad !== 0) {
                    return $ad;
                }
                $au = (string) ($a->due ?? '');
                $bu = (string) ($b->due ?? '');
                if (($au === '') !== ($bu === '')) {
                    return $au === '' ? 1 : -1;
                }
                if ($au !== $bu) {
                    return strcmp($au, $bu);
                }

                return strcmp((string) ($a->created_at ?? ''), (string) ($b->created_at ?? ''));
            });

            return $this->ok(['items' => array_map(
                static fn ($i) => self::taskOut($i), $items)]);
        }
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }

        $text = trim((string) ($input['text'] ?? ''));
        if ($text === '') {
            return $this->error('text is required', 422);
        }
        $due = self::normalizeDue($input['due'] ?? null);
        if ($due === false) {
            return $this->error('due must be YYYY-MM-DD or null', 422);
        }

        $uid = (int) $actor['user_id'];
        $item = [
            'text' => mb_substr($text, 0, 500),
            'done' => (bool) ($input['done'] ?? false),
            'due' => $due,
            'list' => mb_substr(trim((string) ($input['list'] ?? '')), 0, 100),
            'owner' => $uid,
            'status' => self::STATUS,
        ];
        $slug = $this->store->upsert(self::TASKS, $item, $this->slugFor('task', $uid));

        return ['status' => 201, 'body' => ['task' => self::taskOut(
            $this->fetchItem(self::TASKS, $slug))]];
    }

    private function taskItem(string $method, string $slug, array $input, array $actor): array
    {
        if ($method === 'GET') {
            $item = $this->owned(self::TASKS, $slug, $actor);

            return $item === null
                ? $this->error('Not found', 404)
                : $this->ok(['task' => self::taskOut($item)]);
        }
        if ($method === 'DELETE') {
            $item = $this->owned(self::TASKS, $slug, $actor);
            if ($item === null) {
                return $this->error('Not found', 404);
            }
            $this->store->delete(self::TASKS, $slug);

            return $this->ok(['deleted' => true]);
        }
        if ($method !== 'PUT') {
            return $this->error('Method not allowed', 405);
        }

        $item = $this->owned(self::TASKS, $slug, $actor);
        if ($item === null) {
            return $this->error('Not found', 404);
        }
        $data = get_object_vars($item);
        unset($data['status'], $data['position'], $data['updated_at'], $data['created_at']);
        if (array_key_exists('text', $input)) {
            $text = trim((string) $input['text']);
            if ($text === '') {
                return $this->error('text cannot be empty', 422);
            }
            $data['text'] = mb_substr($text, 0, 500);
        }
        if (array_key_exists('done', $input)) {
            $data['done'] = (bool) $input['done'];
        }
        if (array_key_exists('due', $input)) {
            $due = self::normalizeDue($input['due']);
            if ($due === false) {
                return $this->error('due must be YYYY-MM-DD or null', 422);
            }
            $data['due'] = $due;
        }
        if (array_key_exists('list', $input)) {
            $data['list'] = mb_substr(trim((string) $input['list']), 0, 100);
        }
        $data['status'] = self::STATUS;
        $this->store->upsert(self::TASKS, $data, $slug);

        return $this->ok(['task' => self::taskOut(
            $this->fetchItem(self::TASKS, $slug))]);
    }

    /** @return array<string, mixed>|false */
    private static function normalizeDue(mixed $due): array|string|false|null
    {
        if ($due === null || $due === '') {
            return null;
        }
        $due = (string) $due;

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $due) === 1 ? $due : false;
    }

    /** @return array<string, mixed> */
    private static function taskOut(object $item): array
    {
        return [
            'slug' => (string) ($item->slug ?? ''),
            'text' => (string) ($item->text ?? ''),
            'done' => (bool) ($item->done ?? false),
            'due' => $item->due ?? null,
            'list' => (string) ($item->list ?? ''),
            'owner' => (int) ($item->owner ?? 0),
            'updated_at' => (string) ($item->updated_at ?? ''),
            'created_at' => (string) ($item->created_at ?? ''),
        ];
    }
}
