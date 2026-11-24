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
 *   meetings — shared scheduling + minutes. Unlike notes/tasks these
 *           are communal: every member sees all meetings. A meeting in
 *           `planning` carries proposed time slots that members answer
 *           yes/no/maybe; once a time is chosen it becomes `scheduled`.
 *           Agenda and minutes are shared documents on the meeting.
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
 *   GET    /api/studio/meetings?scope=active|past|all
 *   POST   /api/studio/meetings              {title, slots?: [iso…], scheduled_start?}
 *   GET    /api/studio/meetings/{slug}
 *   PUT    /api/studio/meetings/{slug}       {title?, status?, scheduled_start?, agenda?, minutes?}
 *   POST   /api/studio/meetings/{slug}/respond  {slot: int, response: yes|no|maybe}
 *   DELETE /api/studio/meetings/{slug}       (creator or admin)
 */
final class StudioApi
{
    use ApiResponses;

    private const NOTES = 'studio_notes';

    private const TASKS = 'studio_tasks';

    private const MEETINGS = 'studio_meetings';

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
            $rest === 'meetings' => $this->meetings($method, $query, $input, $actor),
            str_starts_with($rest, 'meetings/') => $this->meetingRoute(
                $method, substr($rest, 9), $input, $actor),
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

    // ------------------------------------------------ meetings

    /** Meetings are communal — every member sees all of them. */
    private function meetings(string $method, array $query, array $input, array $actor): array
    {
        if ($method === 'GET') {
            $scope = (string) ($query['scope'] ?? 'active');
            $now = time();
            $items = array_values(array_filter(
                $this->store->all(self::MEETINGS),
                static function ($m) use ($scope, $now) {
                    $status = (string) ($m->stage ?? 'planning');
                    if ($status === 'cancelled' && $scope !== 'all') {
                        return false;
                    }
                    $when = strtotime((string) ($m->scheduled_start ?? ''));

                    return match ($scope) {
                        'past' => $status === 'held'
                            || ($when !== false && $when < $now),
                        'all' => true,
                        default => $status !== 'held'
                            && ($when === false || $when >= $now),
                    };
                },
            ));
            usort($items, static function ($a, $b) {
                // Soonest scheduled first; planning (no time yet) last.
                $aw = strtotime((string) ($a->scheduled_start ?? ''));
                $bw = strtotime((string) ($b->scheduled_start ?? ''));
                if (($aw === false) !== ($bw === false)) {
                    return $aw === false ? 1 : -1;
                }
                if ($aw !== false && $aw !== $bw) {
                    return $aw <=> $bw;
                }

                return strcmp((string) ($a->created_at ?? ''), (string) ($b->created_at ?? ''));
            });

            return $this->ok(['items' => array_map(
                static fn ($i) => self::meetingOut($i), $items)]);
        }
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }

        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '') {
            return $this->error('title is required', 422);
        }
        $slots = self::normalizeSlots($input['slots'] ?? []);
        if ($slots === null) {
            return $this->error('slots must be a list of date/time strings', 422);
        }
        $scheduled = self::normalizeTime($input['scheduled_start'] ?? null);
        if ($scheduled === false) {
            return $this->error('scheduled_start must be a date/time string or null', 422);
        }
        if ($slots === [] && $scheduled === null) {
            return $this->error('provide slots to poll or scheduled_start for a fixed time', 422);
        }

        $uid = (int) $actor['user_id'];
        $item = [
            'title' => mb_substr($title, 0, 200),
            'status' => self::STATUS,
            'stage' => $scheduled !== null && $slots === [] ? 'scheduled' : 'planning',
            'created_by' => $uid,
            'created_by_name' => (string) ($actor['name'] ?? ''),
            'slots' => $slots,
            'scheduled_start' => $scheduled,
            'agenda' => '',
            'minutes' => '',
        ];
        $slug = $this->slugFor('meet', $uid);
        $this->store->upsert(self::MEETINGS, $item, $slug);

        return ['status' => 201, 'body' => ['meeting' => self::meetingOut(
            $this->fetchItem(self::MEETINGS, $slug))]];
    }

    private function meetingRoute(string $method, string $rest, array $input, array $actor): array
    {
        if (str_ends_with($rest, '/respond')) {
            $slug = substr($rest, 0, -8);

            return $this->meetingRespond($method, $slug, $input, $actor);
        }

        return $this->meetingItem($method, $rest, $input, $actor);
    }

    private function meetingItem(string $method, string $slug, array $input, array $actor): array
    {
        $item = $this->fetchItem(self::MEETINGS, $slug);
        if ($item === null) {
            return $this->error('Not found', 404);
        }

        if ($method === 'GET') {
            return $this->ok(['meeting' => self::meetingOut($item)]);
        }
        if ($method === 'DELETE') {
            // Creator or admin only.
            if (! $this->isAdmin($actor)
                && (int) ($item->created_by ?? 0) !== (int) $actor['user_id']) {
                return $this->error('Not found', 404);
            }
            $this->store->delete(self::MEETINGS, $slug);

            return $this->ok(['deleted' => true]);
        }
        if ($method !== 'PUT') {
            return $this->error('Method not allowed', 405);
        }

        $data = get_object_vars($item);
        unset($data['status'], $data['position'], $data['updated_at'], $data['created_at']);
        $data['status'] = self::STATUS;

        if (array_key_exists('title', $input)) {
            $title = trim((string) $input['title']);
            if ($title === '') {
                return $this->error('title cannot be empty', 422);
            }
            $data['title'] = mb_substr($title, 0, 200);
        }
        if (array_key_exists('status', $input)) {
            $status = (string) $input['status'];
            if (! in_array($status, ['planning', 'scheduled', 'held', 'cancelled'], true)) {
                return $this->error('status must be planning|scheduled|held|cancelled', 422);
            }
            $data['stage'] = $status;
        }
        if (array_key_exists('scheduled_start', $input)) {
            $scheduled = self::normalizeTime($input['scheduled_start']);
            if ($scheduled === false) {
                return $this->error('scheduled_start must be a date/time string or null', 422);
            }
            $data['scheduled_start'] = $scheduled;
        }
        if (array_key_exists('agenda', $input)) {
            $data['agenda'] = mb_substr((string) $input['agenda'], 0, 20000);
        }
        if (array_key_exists('minutes', $input)) {
            $data['minutes'] = mb_substr((string) $input['minutes'], 0, 20000);
        }
        $this->store->upsert(self::MEETINGS, $data, $slug);

        return $this->ok(['meeting' => self::meetingOut(
            $this->fetchItem(self::MEETINGS, $slug))]);
    }

    private function meetingRespond(string $method, string $slug, array $input, array $actor): array
    {
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        $item = $this->fetchItem(self::MEETINGS, $slug);
        if ($item === null) {
            return $this->error('Not found', 404);
        }
        if ((string) ($item->stage ?? '') === 'cancelled') {
            return $this->error('Meeting is cancelled', 422);
        }

        $slot = $input['slot'] ?? null;
        if (! is_int($slot) && ! (is_string($slot) && ctype_digit($slot))) {
            return $this->error('slot (index) is required', 422);
        }
        $slot = (int) $slot;
        $slots = $item->slots ?? [];
        if (! is_array($slots) || ! isset($slots[$slot]) || ! is_object($slots[$slot])) {
            return $this->error('No such slot', 422);
        }

        $response = $input['response'] ?? null;
        if (! in_array($response, ['yes', 'no', 'maybe'], true)) {
            return $this->error('response must be yes|no|maybe', 422);
        }

        $data = get_object_vars($item);
        unset($data['status'], $data['position'], $data['updated_at'], $data['created_at']);
        $data['status'] = self::STATUS;

        // Responses are objects after JSON decode; normalize to arrays.
        $responses = [];
        foreach ((array) ($slots[$slot]->responses ?? []) as $uid => $r) {
            $responses[(string) $uid] = is_object($r) ? get_object_vars($r) : (array) $r;
        }
        $myId = (string) (int) $actor['user_id'];
        // Toggle: answering the same value again clears the response.
        if (($responses[$myId]['r'] ?? null) === $response) {
            unset($responses[$myId]);
        } else {
            $responses[$myId] = [
                'name' => (string) ($actor['name'] ?? ''),
                'r' => $response,
            ];
        }
        $data['slots'][$slot]->responses = (object) $responses;
        $this->store->upsert(self::MEETINGS, $data, $slug);

        return $this->ok(['meeting' => self::meetingOut(
            $this->fetchItem(self::MEETINGS, $slug))]);
    }

    /** @return list<array{start: string, responses: object}>|null */
    private static function normalizeSlots(mixed $slots): ?array
    {
        if (! is_array($slots)) {
            return null;
        }
        $out = [];
        foreach ($slots as $slot) {
            if (! is_string($slot) || trim($slot) === '' || strlen($slot) > 40) {
                return null;
            }
            $out[] = ['start' => trim($slot), 'responses' => new \stdClass];
        }

        return $out;
    }

    private static function normalizeTime(mixed $value): string|null|false
    {
        if ($value === null || $value === '') {
            return null;
        }
        $value = (string) $value;
        if (strlen($value) > 40 || strtotime($value) === false) {
            return false;
        }

        return $value;
    }

    /** @return array<string, mixed> */
    private static function meetingOut(object $item): array
    {
        $slots = [];
        foreach ((array) ($item->slots ?? []) as $slot) {
            if (! is_object($slot)) {
                continue;
            }
            $responses = [];
            foreach ((array) ($slot->responses ?? []) as $uid => $r) {
                $responses[(string) $uid] = is_object($r)
                    ? get_object_vars($r)
                    : (array) $r;
            }
            $slots[] = [
                'start' => (string) ($slot->start ?? ''),
                'responses' => (object) $responses,
            ];
        }

        return [
            'slug' => (string) ($item->slug ?? ''),
            'title' => (string) ($item->title ?? ''),
            'status' => (string) ($item->stage ?? 'planning'),
            'created_by' => (int) ($item->created_by ?? 0),
            'created_by_name' => (string) ($item->created_by_name ?? ''),
            'slots' => $slots,
            'scheduled_start' => $item->scheduled_start ?? null,
            'agenda' => (string) ($item->agenda ?? ''),
            'minutes' => (string) ($item->minutes ?? ''),
            'updated_at' => (string) ($item->updated_at ?? ''),
            'created_at' => (string) ($item->created_at ?? ''),
        ];
    }
}
