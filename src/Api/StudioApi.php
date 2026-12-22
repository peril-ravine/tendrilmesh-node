<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Api;

use TendrilMesh\Node\Content\ContentStore;
use TendrilMesh\Node\Org\OrgTiers;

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
 *   ledger — communal simple books (the collective's replacement for
 *           spreadsheet tracking). Money kinds: income, expense,
 *           contribution (member investments). Inventory kinds:
 *           inventory_in (restock — cost + qty), inventory_out
 *           (consume — qty only), inventory_adjust (stock correction).
 *           All members read everything; members edit/delete only
 *           their own entries, admins can moderate all.
 *           Site commerce (merch sales, donations) mirrors settled
 *           events in via recordSiteLedgerEntry — entries carry
 *           created_by_name 'Site' and an external_ref marker.
 *   shipments — fulfillment batches (pick/pack/ship). A shipment holds
 *           order labels and a consumables list (e.g. 1 envelope +
 *           1 stamp per package); packing an order automatically posts
 *           inventory_out entries to the ledger so stock stays true.
 *   events — communal event planning (concerts, speaking gigs, book
 *           fairs). Fixed date/time/location, lifecycle
 *           planning → confirmed → done (or cancelled), rich-text
 *           notes, optional expected income for fundraising events.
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
 *   PUT    /api/studio/meetings/{slug}       {title?, status?, scheduled_start?, agenda?, minutes?, absent?: [{id,name}]}
 *   POST   /api/studio/meetings/{slug}/respond  {slot: int, response: yes|no|maybe}
 *   DELETE /api/studio/meetings/{slug}       (creator or admin)
 *   GET    /api/studio/calendar               tasks-due + meetings + issue dates + subscribed iCal feeds
 *   PUT    /api/studio/calendar/feeds          {add?: url, remove?: url} — per-user iCal subscriptions
 *   GET    /api/studio/ledger/entries?kind=&from=&to=
 *   POST   /api/studio/ledger/entries        {kind, category?, amount_cents?, qty?, item?, unit?, note?, entry_date?, flag?, subscriber?}
 *   PUT    /api/studio/ledger/entries/{slug} (creator or admin)
 *   DELETE /api/studio/ledger/entries/{slug} (creator or admin)
 *   GET    /api/studio/ledger/summary        totals + inventory stock levels
 *   POST   /api/studio/ledger/import         {entries:[{kind,category?,amount_cents?,qty?,item?,unit?,note?,entry_date?}]}  (max 500)
 *   GET    /api/studio/shipments?status=open|done|all
 *   POST   /api/studio/shipments            {title, orders?: [label…], consumables?: [{item, qty, unit}], include_subscribers?: bool}
 *   GET    /api/studio/shipments/{slug}
 *   PUT    /api/studio/shipments/{slug}     {title?, status?}
 *   POST   /api/studio/shipments/{slug}/orders          {label} or {labels: [label…]}
 *   DELETE /api/studio/shipments/{slug}/orders/{oid}
 *   POST   /api/studio/shipments/{slug}/orders/{oid}/transition  {to: pending|packed|shipped}
 *   DELETE /api/studio/shipments/{slug}      (creator or admin)
 *   GET    /api/studio/subscribers?status=active|lapsed|''
 *   POST   /api/studio/subscribers            {name, email?, addr1?, addr2?, city?, state?, zip?, sub_status?, since?, expires?, note?}
 *   GET    /api/studio/subscribers/{slug}
 *   PUT    /api/studio/subscribers/{slug}     (any member)
 *   DELETE /api/studio/subscribers/{slug}     (creator or admin)
 *   POST   /api/studio/subscribers/import    {entries: […same fields…]}  (max 1000)
 *   GET    /api/studio/events?scope=upcoming|past|all
 *   POST   /api/studio/events               {title, event_date, start_time?, end_time?, location?, status?, notes?, expected_cents?}
 *   GET    /api/studio/events/{slug}
 *   PUT    /api/studio/events/{slug}        (any member)
 *   DELETE /api/studio/events/{slug}        (creator or admin)
 *   GET    /api/studio/projects?scope=active|all
 *   POST   /api/studio/projects             {title, body?, stage?, series?, due_date?, links?}
 *   GET    /api/studio/projects/{slug}      project + resolved link items
 *   PUT    /api/studio/projects/{slug}      (owner or admin; links replaces the set)
 *   DELETE /api/studio/projects/{slug}      (owner or admin)
 *   GET    /api/studio/bind?keys=…           batched bind payloads for
 *                                           data-bound views (Roadmap K.1);
 *                                           per-key overrides via key_param
 */
final class StudioApi
{
    use ApiResponses;

    private const NOTES = 'studio_notes';

    private const TASKS = 'studio_tasks';

    private const MEETINGS = 'studio_meetings';

    private const LEDGER = 'studio_ledger';

    private const SHIPMENTS = 'studio_shipments';

    private const EVENTS = 'studio_events';

    private const PROJECTS = 'studio_projects';

    private const SUBSCRIBERS = 'studio_subscribers';

    private const CAL_FEED_CACHE = 'studio_calendar_cache';

    private const CAL_FEED_TTL = 900; // seconds

    private const DOCS = 'pencraft_docs';

    private const PROJECT_STAGES = ['active', 'paused', 'done', 'archived'];

    private const LINK_TYPES = ['task', 'note', 'meeting', 'event', 'doc', 'content'];

    /**
     * Content collections a studio link may point at — slug form is
     * `collection/item-slug`. Public site content the office can group
     * into a work project (Roadmap I: projects manage real site work).
     */
    private const CONTENT_LINK_COLLECTIONS = [
        'projects', 'blog', 'songs', 'events', 'merch', 'gallery',
    ];

    private const EVENT_STATUSES = ['planning', 'confirmed', 'done', 'cancelled'];

    private const LEDGER_KINDS = [
        'income', 'expense', 'contribution',
        'inventory_in', 'inventory_out', 'inventory_adjust',
    ];

    /** Reconciliation flags — money entries can be marked failed,
     *  refunded, or disputed so the books can be tied back to the
     *  payment stream. */
    private const LEDGER_FLAGS = ['failed', 'refunded', 'disputed'];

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

        // Ledger, subscribers, and shipments are shared board
        // collections — any signed-in member reads them, but writes
        // require the Management org tier (per-organization gating,
        // independent of the system admin role; system admins bypass
        // as node operators). Record-level rules still apply inside
        // the handlers: deletes and edits of packed/shipped records
        // stay creator-or-admin, and per-item ownership checks are
        // unchanged.
        if ($method !== 'GET' && $this->isOrgManagedResource($rest)) {
            $gate = $this->requireOrgTier($actor, OrgTiers::MANAGEMENT);
            if ($gate !== null) {
                return $gate;
            }
        }

        return match (true) {
            $rest === 'notes' => $this->notes($method, $query, $input, $actor),
            str_starts_with($rest, 'notes/') => $this->noteItem(
                $method, substr($rest, 6), $input, $actor),
            $rest === 'tasks' => $this->tasks($method, $query, $input, $actor),
            str_starts_with($rest, 'tasks/') => $this->taskItem(
                $method, substr($rest, 6), $input, $actor),
            $rest === 'meetings' => $this->meetings($method, $query, $input, $actor),
            str_starts_with($rest, 'meetings/') => $this->meetingRoute(
                $method, substr($rest, 9), $input, $actor),
            $rest === 'calendar' => $this->calendar($method, $actor),
            $rest === 'calendar/feeds' => $this->calendarFeeds($method, $input, $actor),
            $rest === 'ledger/entries' => $this->ledgerEntries($method, $query, $input, $actor),
            str_starts_with($rest, 'ledger/entries/') => $this->ledgerEntryItem(
                $method, substr($rest, 15), $input, $actor),
            $rest === 'ledger/summary' => $this->ledgerSummary($method),
            $rest === 'ledger/import' => $this->ledgerImport($method, $input, $actor),
            $rest === 'subscribers' => $this->subscribers($method, $query, $input, $actor),
            $rest === 'subscribers/import' => $this->subscriberImport($method, $input, $actor),
            str_starts_with($rest, 'subscribers/') => $this->subscriberItem(
                $method, substr($rest, 12), $input, $actor),
            $rest === 'shipments' => $this->shipments($method, $query, $input, $actor),
            str_starts_with($rest, 'shipments/') => $this->shipmentRoute(
                $method, substr($rest, 10), $input, $actor),
            $rest === 'events' => $this->events($method, $query, $input, $actor),
            str_starts_with($rest, 'events/') => $this->eventItem(
                $method, substr($rest, 7), $input, $actor),
            $rest === 'venues' => $this->venues($method, $input, $actor),
            str_starts_with($rest, 'venues/') => $this->venueRoute(
                $method, substr($rest, 7), $input, $actor),
            $rest === 'projects' => $this->projects($method, $query, $input, $actor),
            str_starts_with($rest, 'projects/') => $this->projectItem(
                $method, substr($rest, 9), $input, $actor),
            $rest === 'bind' => $this->bind($method, $query, $actor),
            default => $this->error('Unknown studio resource', 404),
        };
    }

    private function isAdmin(?array $actor): bool
    {
        return in_array($actor['role'] ?? '', ['admin', 'superAdmin'], true);
    }

    /**
     * Shared money/ops collections whose writes are org-tier gated:
     * the ledger, shipments, and the subscriber list.
     */
    private function isOrgManagedResource(string $rest): bool
    {
        return $rest === 'shipments' || str_starts_with($rest, 'shipments/')
            || $rest === 'subscribers' || str_starts_with($rest, 'subscribers/')
            || str_starts_with($rest, 'ledger/');
    }

    /**
     * Per-organization tier gate — separate from the system role.
     * System admins/superAdmins bypass as node operators; members
     * need users.org_tier >= $min (untagged members default to
     * OrgTiers::MEMBER).
     *
     * @return array{status: int, body: mixed}|null error response, or
     *                                              null when the actor clears the tier
     */
    private function requireOrgTier(array $actor, int $min): ?array
    {
        if ($this->orgTierAtLeast($actor, $min)) {
            return null;
        }

        return $this->error(
            'Your organization role does not permit this action.', 403);
    }

    /**
     * Items the actor may see: own items always; admins additionally see
     * everything only when $everyone is set (calendar/projects rely on
     * that; notes/tasks lists pass it only for ?view=all).
     */
    private function visible(string $collection, array $actor,
        bool $everyone = true): array
    {
        $uid = (int) $actor['user_id'];
        $admin = $everyone && $this->isAdmin($actor);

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

    /**
     * Bound a list response: ?limit (default 500, max 1000) & ?offset.
     * Returns [sliced items, {total, truncated}] so callers merge the
     * meta into their payload without changing the items shape.
     *
     * @param  array<int, object>  $items
     * @param  array<string, mixed>  $query
     * @return array{0: array<int, object>, 1: array{total: int, truncated: bool}}
     */
    private static function capList(array $items, array $query): array
    {
        $total = count($items);
        $limit = (int) ($query['limit'] ?? 500);
        $limit = $limit < 1 ? 500 : min($limit, 1000);
        $offset = max(0, (int) ($query['offset'] ?? 0));

        return [
            array_slice($items, $offset, $limit),
            ['total' => $total, 'truncated' => $offset + $limit < $total],
        ];
    }

    // ------------------------------------------------ bind channel

    /**
     * Bind channel (Roadmap K.1): resolve many list keys in one
     * request so clients can data-bind without per-view fetches.
     *   GET /api/studio/bind?keys=notes,tasks&tasks_scope=today
     *
     * Each key maps to the resource's own GET handler, so visibility
     * and shaping stay identical to the direct endpoints. Per-key
     * query overrides use the `key_param` convention (PHP flattens
     * dots to underscores anyway); unknown keys resolve to null.
     *
     * @return array{status: int, body: mixed}
     */
    private function bind(string $method, array $query, array $actor): array
    {
        if ($method !== 'GET') {
            return $this->error('Method not allowed', 405);
        }
        $keys = preg_split('/[\s,]+/', trim((string) ($query['keys'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $keys = array_values(array_unique($keys));
        if ($keys === []) {
            return $this->error('keys is required', 422);
        }

        // Bind key => studio sub-resource (same path space as the
        // direct endpoints, minus the /api/studio/ prefix).
        static $map = [
            'notes' => 'notes',
            'tasks' => 'tasks',
            'meetings' => 'meetings',
            'ledger' => 'ledger/entries',
            'ledger_summary' => 'ledger/summary',
            'subscribers' => 'subscribers',
            'shipments' => 'shipments',
            'events' => 'events',
            'venues' => 'venues',
            'projects' => 'projects',
            'calendar' => 'calendar',
        ];

        // Split global params from per-key `key_param` overrides.
        // Longest key first so `ledger_summary_x` isn't eaten by
        // the `ledger_` prefix.
        $global = $query;
        unset($global['keys']);
        $byLength = $keys;
        usort($byLength, static fn ($a, $b) => strlen((string) $b) <=> strlen((string) $a));
        $overrides = array_fill_keys($keys, []);
        foreach ($global as $param => $value) {
            foreach ($byLength as $key) {
                $prefix = $key.'_';
                if (str_starts_with((string) $param, $prefix)) {
                    $overrides[$key][substr((string) $param, strlen($prefix))] = $value;
                    unset($global[$param]);
                    break;
                }
            }
        }

        $out = [];
        foreach ($keys as $key) {
            $res = $map[$key] ?? null;
            if ($res === null) {
                $out[$key] = null;

                continue;
            }
            $result = $this->handle(
                'GET', '/api/studio/'.$res,
                array_merge($global, $overrides[$key]), [], $actor);
            $out[$key] = $result['body'] ?? null;
        }

        return $this->ok(['bind_data' => $out]);
    }

    // ------------------------------------------------ notes

    private function notes(string $method, array $query, array $input, array $actor): array
    {
        if ($method === 'GET') {
            // Notes are personal scratch space — even admins see only
            // their own unless they explicitly ask for everyone's.
            $everyone = $this->isAdmin($actor)
                && (string) ($query['view'] ?? '') === 'all';
            $items = $this->visible(self::NOTES, $actor, $everyone);
            usort($items, static fn ($a, $b) => strcmp((string) ($b->updated_at ?? ''), (string) ($a->updated_at ?? '')));
            [$page, $meta] = self::capList($items, $query);

            return $this->ok($meta + ['items' => array_map(
                static fn ($i) => self::noteOut($i), $page)]);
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
            // Tasks are personal — admins see only their own unless
            // they explicitly ask for everyone's.
            $everyone = $this->isAdmin($actor)
                && (string) ($query['view'] ?? '') === 'all';
            $items = array_values(array_filter(
                $this->visible(self::TASKS, $actor, $everyone),
                static function ($t) use ($scope, $today) {
                    $due = (string) ($t->due ?? '');
                    $done = (bool) ($t->done ?? false);

                    return match ($scope) {
                        'done' => $done,
                        // Today = due today OR overdue — an overdue open
                        // task is the most urgent thing on the list and
                        // must never be invisible outside 'all'.
                        'today' => ! $done && $due !== '' && $due <= $today,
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

            [$page, $meta] = self::capList($items, $query);

            return $this->ok($meta + ['items' => array_map(
                static fn ($i) => self::taskOut($i), $page)]);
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

            [$page, $meta] = self::capList($items, $query);

            return $this->ok($meta + ['items' => array_map(
                static fn ($i) => self::meetingOut($i), $page)]);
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
        // Neither slots nor a fixed time is allowed — the meeting opens
        // as a bare planning item and times can be added later.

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
        if (array_key_exists('absent', $input)) {
            // Absent members — minutes are tracked for people who
            // couldn't attend. [{id, name}] up to 200 entries.
            $absent = [];
            $raw = $input['absent'];
            if (is_array($raw)) {
                foreach (array_slice($raw, 0, 200) as $a) {
                    if (! is_array($a)) {
                        continue;
                    }
                    $id = (int) ($a['id'] ?? 0);
                    $name = mb_substr(trim((string) ($a['name'] ?? '')), 0, 80);
                    if ($id > 0) {
                        $absent[] = ['id' => $id, 'name' => $name];
                    }
                }
            }
            $data['absent'] = $absent;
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
            'absent' => array_values(array_map(
                static fn ($a) => is_object($a)
                    ? ['id' => (int) ($a->id ?? 0), 'name' => (string) ($a->name ?? '')]
                    : ['id' => (int) ($a['id'] ?? 0), 'name' => (string) ($a['name'] ?? '')],
                (array) ($item->absent ?? []),
            )),
            'updated_at' => (string) ($item->updated_at ?? ''),
            'created_at' => (string) ($item->created_at ?? ''),
        ];
    }

    // ------------------------------------------------ calendar

    /**
     * Unified calendar feed: open tasks with due dates, scheduled
     * meetings, and events parsed from the user's subscribed iCal
     * feeds (stored in user preferences.calendar_feeds).
     */
    private function calendar(string $method, array $actor): array
    {
        if ($method !== 'GET') {
            return $this->error('Method not allowed', 405);
        }

        $events = [];
        $userNames = [];

        // Tasks with a due date (open only). Admins see everyone's —
        // carry the owner's name so the calendar can attribute them.
        foreach ($this->visible(self::TASKS, $actor) as $t) {
            $due = trim((string) ($t->due ?? ''));
            if ($due === '' || (bool) ($t->done ?? false)) {
                continue;
            }
            $ownerId = (int) ($t->owner ?? 0);
            if (! array_key_exists($ownerId, $userNames)) {
                $userNames[$ownerId] = (string) ($this->store->findUser($ownerId)['name'] ?? '');
            }
            $events[] = [
                'kind' => 'task',
                'slug' => (string) ($t->slug ?? ''),
                'title' => (string) ($t->text ?? ''),
                'start' => $due,
                'all_day' => true,
                'owner' => $ownerId,
                'owner_name' => $userNames[$ownerId],
            ];
        }

        // Scheduled meetings (not held/cancelled).
        foreach ($this->store->all(self::MEETINGS) as $m) {
            $stage = (string) ($m->stage ?? 'planning');
            if (in_array($stage, ['held', 'cancelled'], true)) {
                continue;
            }
            $when = trim((string) ($m->scheduled_start ?? ''));
            if ($when === '') {
                continue;
            }
            $events[] = [
                'kind' => 'meeting',
                'slug' => (string) ($m->slug ?? ''),
                'title' => (string) ($m->title ?? 'Meeting'),
                'start' => $when,
                'all_day' => false,
            ];
        }

        // Issues — publish date + submissions deadline land on the
        // same calendar so editorial dates are visible everywhere.
        foreach ($this->store->all('pencraft_issues') as $i) {
            $title = (string) ($i->title ?? 'Issue');
            $status = (string) ($i->status ?? 'planning');
            if ($status === 'released') {
                continue;
            }
            $due = trim((string) ($i->submissions_due ?? ''));
            if ($due !== '') {
                $events[] = [
                    'kind' => 'issue-due',
                    'slug' => (string) ($i->slug ?? ''),
                    'title' => "$title — submissions due",
                    'start' => $due,
                    'all_day' => true,
                ];
            }
            $rel = trim((string) ($i->release_date ?? ''));
            if ($rel !== '') {
                $events[] = [
                    'kind' => 'issue-release',
                    'slug' => (string) ($i->slug ?? ''),
                    'title' => "$title — publish",
                    'start' => $rel,
                    'all_day' => true,
                ];
            }
        }

        // Subscribed iCal feeds — cached 15 min per URL so a slow/dead
        // feed doesn't stall every calendar load.
        $feeds = $this->calendarFeedUrls($actor);
        foreach ($feeds as $url) {
            foreach ($this->cachedFeedEvents($url) as $ev) {
                $events[] = $ev + ['kind' => 'feed', 'feed' => $url];
            }
        }

        return $this->ok(['events' => $events, 'feeds' => $feeds]);
    }

    /**
     * Manage the user's iCal subscriptions (Google/Apple/other
     * published calendars). Stored under user preferences so no new
     * collection is needed.
     */
    private function calendarFeeds(string $method, array $input, array $actor): array
    {
        if ($method !== 'PUT') {
            return $this->error('Method not allowed', 405);
        }
        $feeds = $this->calendarFeedUrls($actor);

        if (isset($input['add']) && is_string($input['add'])) {
            $url = trim($input['add']);
            if (! $this->validFeedUrl($url)) {
                return $this->error('feed must be an http(s) URL', 422);
            }
            if (count($feeds) >= 20) {
                return $this->error('too many feeds (max 20)', 422);
            }
            if (! in_array($url, $feeds, true)) {
                $feeds[] = $url;
            }
        }
        if (isset($input['remove']) && is_string($input['remove'])) {
            $feeds = array_values(array_filter(
                $feeds, static fn ($f) => $f !== trim($input['remove'])));
        }
        // Full replace is also accepted for clients that manage the list.
        if (isset($input['feeds']) && is_array($input['feeds'])) {
            $feeds = [];
            foreach (array_slice($input['feeds'], 0, 20) as $f) {
                $f = trim((string) $f);
                if ($this->validFeedUrl($f)) {
                    $feeds[] = $f;
                }
            }
            $feeds = array_values(array_unique($feeds));
        }

        $this->saveCalendarFeeds($actor, $feeds);

        return $this->ok(['feeds' => $feeds]);
    }

    /** @return list<string> */
    private function calendarFeedUrls(array $actor): array
    {
        $userId = (int) ($actor['user_id'] ?? 0);
        if ($userId <= 0) {
            return [];
        }
        $user = $this->store->findUser($userId);
        $prefs = is_array($user['preferences'] ?? null) ? $user['preferences'] : [];
        $feeds = $prefs['calendar_feeds'] ?? [];

        return is_array($feeds)
            ? array_values(array_filter(array_map('strval', $feeds),
                fn ($u) => $this->validFeedUrl($u)))
            : [];
    }

    private function saveCalendarFeeds(array $actor, array $feeds): void
    {
        $userId = (int) ($actor['user_id'] ?? 0);
        if ($userId <= 0) {
            return;
        }
        $user = $this->store->findUser($userId);
        $prefs = is_array($user['preferences'] ?? null) ? $user['preferences'] : [];
        $prefs['calendar_feeds'] = array_values($feeds);
        $this->store->updateUser($userId, ['preferences' => json_encode($prefs)]);
    }

    private function validFeedUrl(string $url): bool
    {
        if (strlen($url) > 500) {
            return false;
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (! in_array($scheme, ['http', 'https'], true)) {
            return false;
        }
        $host = (string) parse_url($url, PHP_URL_HOST);
        if ($host === '') {
            return false;
        }
        // SSRF guard: resolve and reject loopback/private/link-local.
        $ip = gethostbyname($host);
        if ($ip === $host) {
            return false; // unresolvable
        }

        return filter_var(
            $ip, FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /**
     * Feed events with a 15-minute server-side cache — repeated
     * calendar loads (tab switches, month nav) don't refetch remote
     * ICS feeds. Cache lives in a studio collection keyed by URL hash.
     *
     * @return list<array<string, mixed>>
     */
    private function cachedFeedEvents(string $url): array
    {
        $slug = 'feed-'.md5($url);
        $cached = $this->store->find(self::CAL_FEED_CACHE, $slug);
        if ($cached !== null) {
            $data = json_decode(json_encode($cached), true);
            $fetched = strtotime((string) ($data['fetched_at'] ?? ''));
            if ($fetched !== false && time() - $fetched < self::CAL_FEED_TTL) {
                return (array) ($data['events'] ?? []);
            }
        }

        $events = $this->icsEvents($url);
        $this->store->upsert(self::CAL_FEED_CACHE, [
            'url' => $url,
            'fetched_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'events' => $events,
        ], $slug);

        return $events;
    }

    /**
     * Fetch + parse VEVENTs from an iCal feed. Returns normalized
     * events: {title, start (ISO-8601 UTC), end?, all_day}.
     *
     * @return list<array<string, mixed>>
     */
    private function icsEvents(string $url): array
    {
        $ctx = stream_context_create(['http' => [
            'timeout' => 8,
            'user_agent' => 'TendrilMeshCalendar/1.0',
            'follow_location' => 1,
            'max_redirects' => 3,
        ]]);
        $raw = @file_get_contents($url, false, $ctx, 0, 2_000_000);
        if ($raw === false || $raw === '') {
            return [];
        }

        // Unfold folded lines (continuation starts with space/tab).
        $ics = preg_replace('/\r\n[ \t]/', '', $raw);
        $ics = preg_replace('/\r[ \t]/', '', (string) $ics);
        $ics = preg_replace('/\n[ \t]/', '', (string) $ics);

        preg_match_all('/BEGIN:VEVENT(.*?)END:VEVENT/s', (string) $ics, $blocks);
        $events = [];
        foreach (array_slice($blocks[1] ?? [], 0, 200) as $block) {
            $props = [];
            foreach (preg_split('/\r\n|\r|\n/', trim($block)) ?: [] as $line) {
                $pos = strpos($line, ':');
                if ($pos === false) {
                    continue;
                }
                $left = substr($line, 0, $pos);
                $value = substr($line, $pos + 1);
                $semi = strpos($left, ';');
                $name = strtoupper($semi === false ? $left : substr($left, 0, $semi));
                $params = $semi === false ? '' : substr($left, $semi + 1);
                $props[$name] = ['value' => $value, 'params' => $params];
            }

            $dtStart = $props['DTSTART']['value'] ?? null;
            if ($dtStart === null) {
                continue;
            }
            $tzid = '';
            if (preg_match('/TZID=([^;:]+)/i', (string) ($props['DTSTART']['params'] ?? ''), $tm) === 1) {
                $tzid = trim($tm[1], '"');
            }
            $parsed = self::icsDateTime((string) $dtStart, $tzid);
            if ($parsed === null) {
                continue;
            }
            [$startIso, $allDay] = $parsed;

            $dtEnd = isset($props['DTEND'])
                ? self::icsDateTime((string) $props['DTEND']['value'], $tzid)
                : null;

            $title = self::icsUnescape((string) ($props['SUMMARY']['value'] ?? ''));
            if ($title === '') {
                $title = self::icsUnescape((string) ($props['UID']['value'] ?? 'Event'));
            }

            $events[] = array_filter([
                'title' => mb_substr($title, 0, 200),
                'start' => $startIso,
                'end' => $dtEnd[0] ?? null,
                'all_day' => $allDay,
            ], static fn ($v) => $v !== null);
        }

        return $events;
    }

    /**
     * Parse an iCal DATE or DATE-TIME into [ISO-8601 UTC, allDay].
     * TZID values convert via the PHP tz database; floating times and
     * Z times are treated as UTC (floating is ambiguous by spec).
     *
     * @return array{0: string, 1: bool}|null
     */
    private static function icsDateTime(string $value, string $tzid): ?array
    {
        $value = trim($value);
        // DATE: YYYYMMDD
        if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $value, $m) === 1) {
            return [sprintf('%s-%s-%s', $m[1], $m[2], $m[3]), true];
        }
        // DATE-TIME: YYYYMMDDTHHMMSS[Z]
        if (preg_match('/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})/', $value, $m) !== 1) {
            return null;
        }
        $iso = sprintf('%s-%s-%sT%s:%s:%s', $m[1], $m[2], $m[3], $m[4], $m[5], $m[6]);
        try {
            if ($tzid !== '' && in_array($tzid, \DateTimeZone::listIdentifiers(), true)) {
                $dt = new \DateTimeImmutable($iso, new \DateTimeZone($tzid));
            } else {
                // Z or floating — treat as UTC.
                $dt = new \DateTimeImmutable($iso.'Z', new \DateTimeZone('UTC'));
            }
        } catch (\Throwable) {
            return null;
        }

        return [$dt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'), false];
    }

    private static function icsUnescape(string $v): string
    {
        $v = str_replace(['\\n', '\\N'], "\n", $v);
        $v = str_replace(['\\,', '\\;'], [',', ';'], $v);

        return trim(str_replace('\\\\', '\\', $v));
    }

    // ------------------------------------------------ ledger

    private const MONEY_KINDS = ['income', 'expense', 'contribution'];

    private function ledgerEntries(string $method, array $query, array $input, array $actor): array
    {
        if ($method === 'GET') {
            $kind = (string) ($query['kind'] ?? '');
            $from = (string) ($query['from'] ?? '');
            $to = (string) ($query['to'] ?? '');
            $items = array_values(array_filter(
                $this->store->all(self::LEDGER),
                static function ($e) use ($kind, $from, $to) {
                    if ($kind !== '' && (string) ($e->kind ?? '') !== $kind) {
                        return false;
                    }
                    $date = (string) ($e->entry_date ?? '');
                    if ($from !== '' && $date !== '' && $date < $from) {
                        return false;
                    }
                    if ($to !== '' && $date !== '' && $date > $to) {
                        return false;
                    }

                    return true;
                },
            ));
            usort($items, static function ($a, $b) {
                $ad = (string) ($a->entry_date ?? '');
                $bd = (string) ($b->entry_date ?? '');
                if ($ad !== $bd) {
                    return strcmp($bd, $ad); // newest date first
                }

                return strcmp((string) ($b->created_at ?? ''), (string) ($a->created_at ?? ''));
            });

            [$page, $meta] = self::capList($items, $query);

            return $this->ok($meta + ['items' => array_map(
                static fn ($i) => self::ledgerOut($i), $page)]);
        }
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }

        $clean = $this->ledgerValidate($input);
        if (isset($clean['error'])) {
            return $this->error($clean['error'], 422);
        }

        $uid = (int) $actor['user_id'];
        $item = $clean['data'] + [
            'created_by' => $uid,
            'created_by_name' => (string) ($actor['name'] ?? ''),
            'status' => self::STATUS,
        ];
        $slug = $this->slugFor('led', $uid);
        $this->store->upsert(self::LEDGER, $item, $slug);
        $this->touchSubscriberFromEntry($item);

        return ['status' => 201, 'body' => ['entry' => self::ledgerOut(
            $this->fetchItem(self::LEDGER, $slug))]];
    }

    private function ledgerEntryItem(string $method, string $slug, array $input, array $actor): array
    {
        $item = $this->fetchItem(self::LEDGER, $slug);
        if ($item === null) {
            return $this->error('Not found', 404);
        }
        $isOwner = (int) ($item->created_by ?? 0) === (int) $actor['user_id'];

        if ($method === 'GET') {
            return $this->ok(['entry' => self::ledgerOut($item)]);
        }
        if ($method === 'DELETE') {
            if (! $this->isAdmin($actor) && ! $isOwner) {
                return $this->error('Not found', 404);
            }
            $this->store->delete(self::LEDGER, $slug);

            return $this->ok(['deleted' => true]);
        }
        if ($method !== 'PUT') {
            return $this->error('Method not allowed', 405);
        }
        if (! $this->isAdmin($actor) && ! $isOwner) {
            return $this->error('Not found', 404);
        }

        $clean = $this->ledgerValidate($input, $item);
        if (isset($clean['error'])) {
            return $this->error($clean['error'], 422);
        }
        $data = get_object_vars($item);
        unset($data['status'], $data['position'], $data['updated_at'], $data['created_at']);
        $data = array_merge($data, $clean['data']);
        $data['status'] = self::STATUS;
        $this->store->upsert(self::LEDGER, $data, $slug);
        $this->touchSubscriberFromEntry($data);

        return $this->ok(['entry' => self::ledgerOut(
            $this->fetchItem(self::LEDGER, $slug))]);
    }

    /**
     * Validate + normalize a ledger entry payload. On success returns
     * ['data' => [...]]; on failure ['error' => msg]. Partial updates
     * merge over the existing item when $existing is given.
     *
     * @return array{data?: array<string, mixed>, error?: string}
     */
    private function ledgerValidate(array $input, ?object $existing = null): array
    {
        $kind = array_key_exists('kind', $input)
            ? (string) $input['kind']
            : (string) ($existing->kind ?? '');
        if (! in_array($kind, self::LEDGER_KINDS, true)) {
            return ['error' => 'kind must be one of: '.implode(', ', self::LEDGER_KINDS)];
        }
        $isMoney = in_array($kind, self::MONEY_KINDS, true);
        $isInv = str_starts_with($kind, 'inventory_');

        // Amount (money kinds + inventory_in carries a cost)
        $amount = array_key_exists('amount_cents', $input)
            ? $input['amount_cents']
            : ($existing->amount_cents ?? 0);
        $amountOk = is_int($amount)
            || (is_float($amount) && floor($amount) === $amount)
            || (is_string($amount) && ctype_digit($amount));
        if (! $amountOk) {
            return ['error' => 'amount_cents must be a non-negative integer'];
        }
        $amount = (int) $amount;
        if ($amount < 0 || $amount > 999999999) {
            return ['error' => 'amount_cents out of range'];
        }
        if ($isMoney && $amount === 0) {
            return ['error' => 'amount_cents must be greater than zero'];
        }

        // Quantity (inventory kinds)
        $qty = array_key_exists('qty', $input)
            ? $input['qty']
            : ($existing->qty ?? null);
        if ($isInv) {
            if ($qty === null || ! is_numeric($qty)) {
                return ['error' => 'qty is required for inventory entries'];
            }
            $qty = (float) $qty;
            if ($kind === 'inventory_adjust' ? $qty == 0.0 : $qty <= 0.0) {
                return ['error' => 'qty must be positive (nonzero for adjustments)'];
            }
        } else {
            $qty = null;
        }

        // Item name (inventory kinds)
        $itemName = trim((string) (array_key_exists('item', $input)
            ? $input['item']
            : ($existing->item ?? '')));
        if ($isInv && $itemName === '') {
            return ['error' => 'item is required for inventory entries'];
        }
        $itemName = mb_substr($itemName, 0, 100);

        $unit = mb_substr(trim((string) (array_key_exists('unit', $input)
            ? $input['unit']
            : ($existing->unit ?? ''))), 0, 20);

        $category = mb_substr(trim((string) (array_key_exists('category', $input)
            ? $input['category']
            : ($existing->category ?? ''))), 0, 60);

        $note = mb_substr((string) (array_key_exists('note', $input)
            ? $input['note']
            : ($existing->note ?? '')), 0, 500);

        $date = array_key_exists('entry_date', $input)
            ? (string) $input['entry_date']
            : (string) ($existing->entry_date ?? '');
        if ($date === '') {
            $date = date('Y-m-d');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return ['error' => 'entry_date must be YYYY-MM-DD'];
        }

        $flag = mb_substr(trim((string) (array_key_exists('flag', $input)
            ? $input['flag']
            : ($existing->flag ?? ''))), 0, 20);
        if ($flag !== '' && ! in_array($flag, self::LEDGER_FLAGS, true)) {
            return ['error' => 'flag must be one of: '.implode(', ', self::LEDGER_FLAGS)];
        }
        // Flags only make sense on money movement.
        if ($flag !== '' && ! $isMoney) {
            return ['error' => 'flag is only valid on money entries'];
        }

        // Optional subscriber link — money entries only; the slug must
        // reference a real subscriber record.
        $subscriber = mb_substr(trim((string) (array_key_exists('subscriber', $input)
            ? $input['subscriber']
            : ($existing->subscriber ?? ''))), 0, 80);
        if ($subscriber !== '' && ! $isMoney) {
            return ['error' => 'subscriber is only valid on money entries'];
        }
        if ($subscriber !== ''
            && $this->store->find(self::SUBSCRIBERS, $subscriber) === null) {
            return ['error' => 'subscriber not found'];
        }

        return ['data' => [
            'kind' => $kind,
            'category' => $category,
            'amount_cents' => $amount,
            'qty' => $qty,
            'item' => $itemName,
            'unit' => $unit,
            'note' => $note,
            'entry_date' => $date,
            'flag' => $flag,
            'subscriber' => $subscriber,
        ]];
    }

    /**
     * After a money entry links a subscriber, reflect the payment on
     * their record: clean income/contribution marks them active with
     * last_payment set; expenses and failed/refunded flags mark lapsed.
     *
     * @param  array<string, mixed>  $entry
     */
    private function touchSubscriberFromEntry(array $entry): void
    {
        $subSlug = trim((string) ($entry['subscriber'] ?? ''));
        if ($subSlug === '') {
            return;
        }
        $sub = $this->store->find(self::SUBSCRIBERS, $subSlug);
        if ($sub === null) {
            return;
        }
        $data = json_decode(json_encode($sub), true);
        if (! is_array($data)) {
            return;
        }
        $kind = (string) ($entry['kind'] ?? '');
        $flag = (string) ($entry['flag'] ?? '');
        $paid = in_array($kind, ['income', 'contribution'], true)
            && ! in_array($flag, ['failed', 'refunded'], true);
        if ($paid) {
            $data['sub_status'] = 'active';
            $data['last_payment'] = (string) ($entry['entry_date'] ?? '');
        } else {
            $data['sub_status'] = 'lapsed';
        }
        unset($data['status'], $data['position'], $data['updated_at'], $data['created_at']);
        $data['status'] = self::STATUS;
        $this->store->upsert(self::SUBSCRIBERS, $data, $subSlug);
    }

    /**
     * Batch import (CSV migration path). Each entry goes through the
     * same ledgerValidate as single creates; valid rows import, invalid
     * rows are reported by index. Capped at 500 per call.
     */
    private function ledgerImport(string $method, array $input, array $actor): array
    {
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        $entries = $input['entries'] ?? null;
        if (! is_array($entries) || $entries === []) {
            return $this->error('entries must be a non-empty array', 422);
        }
        if (count($entries) > 500) {
            return $this->error('too many entries — max 500 per import', 422);
        }

        $uid = (int) $actor['user_id'];
        $created = 0;
        $errors = [];
        foreach (array_values($entries) as $i => $raw) {
            if (! is_array($raw)) {
                $errors[] = ['index' => $i, 'error' => 'entry must be an object'];

                continue;
            }
            $clean = $this->ledgerValidate($raw);
            if (isset($clean['error'])) {
                $errors[] = ['index' => $i, 'error' => $clean['error']];

                continue;
            }
            $item = $clean['data'] + [
                'created_by' => $uid,
                'created_by_name' => (string) ($actor['name'] ?? ''),
                'status' => self::STATUS,
            ];
            $slug = $this->slugFor('led', $uid);
            $this->store->upsert(self::LEDGER, $item, $slug);
            $created++;
        }

        return $this->ok(['created' => $created, 'errors' => $errors]);
    }

    /** Totals + per-category breakdown + inventory stock levels. */
    private function ledgerSummary(string $method): array
    {
        if ($method !== 'GET') {
            return $this->error('Method not allowed', 405);
        }

        $income = $expense = $contrib = 0;
        $byCat = [];
        $stock = [];
        foreach ($this->store->all(self::LEDGER) as $e) {
            $kind = (string) ($e->kind ?? '');
            $cat = (string) ($e->category ?? '') ?: 'uncategorized';
            $amount = (int) ($e->amount_cents ?? 0);
            $byCat[$cat] ??= ['income' => 0, 'expense' => 0];
            if ($kind === 'income') {
                $income += $amount;
                $byCat[$cat]['income'] += $amount;
            } elseif ($kind === 'expense') {
                $expense += $amount;
                $byCat[$cat]['expense'] += $amount;
            } elseif ($kind === 'contribution') {
                $contrib += $amount;
                $byCat[$cat]['income'] += $amount; // counts toward funds in
            } elseif (str_starts_with($kind, 'inventory_')) {
                // inventory_in also counts as money out (restock cost)
                if ($kind === 'inventory_in' && $amount > 0) {
                    $expense += $amount;
                    $byCat[$cat]['expense'] += $amount;
                }
                $item = (string) ($e->item ?? '');
                if ($item !== '') {
                    $qty = (float) ($e->qty ?? 0);
                    $stock[$item] ??= ['on_hand' => 0.0, 'unit' => (string) ($e->unit ?? '')];
                    $stock[$item]['on_hand'] += match ($kind) {
                        'inventory_in' => $qty,
                        'inventory_out' => -$qty,
                        default => $qty, // adjust carries signed delta
                    };
                    if (($e->unit ?? '') !== '') {
                        $stock[$item]['unit'] = (string) $e->unit;
                    }
                }
            }
        }

        return $this->ok([
            'income_cents' => $income,
            'expense_cents' => $expense,
            'contribution_cents' => $contrib,
            'net_cents' => $income + $contrib - $expense,
            // (object) casts keep empty maps encoding as {} not [] —
            // clients cast these to Map and an empty ledger broke them.
            'by_category' => (object) $byCat,
            'inventory' => (object) array_map(
                static fn ($s) => [
                    'on_hand' => $s['on_hand'] == (int) $s['on_hand']
                        ? (int) $s['on_hand']
                        : round($s['on_hand'], 2),
                    'unit' => $s['unit'],
                ],
                $stock,
            ),
        ]);
    }

    /** @return array<string, mixed> */
    private static function ledgerOut(object $item): array
    {
        return [
            'slug' => (string) ($item->slug ?? ''),
            'kind' => (string) ($item->kind ?? ''),
            'category' => (string) ($item->category ?? ''),
            'amount_cents' => (int) ($item->amount_cents ?? 0),
            'qty' => $item->qty ?? null,
            'item' => (string) ($item->item ?? ''),
            'unit' => (string) ($item->unit ?? ''),
            'note' => (string) ($item->note ?? ''),
            'entry_date' => (string) ($item->entry_date ?? ''),
            'flag' => (string) ($item->flag ?? ''),
            'subscriber' => (string) ($item->subscriber ?? ''),
            'external_ref' => (string) ($item->external_ref ?? ''),
            'created_by' => (int) ($item->created_by ?? 0),
            'created_by_name' => (string) ($item->created_by_name ?? ''),
            'updated_at' => (string) ($item->updated_at ?? ''),
            'created_at' => (string) ($item->created_at ?? ''),
        ];
    }

    /**
     * Post a site-commerce event (merch sale, donation) into the
     * communal ledger. CommerceApi calls this when a sale or donation
     * reaches a settled status. The external_ref doubles as the item
     * slug, so re-posting the same ref updates in place rather than
     * duplicating — and deleteSiteLedgerEntry can reverse it.
     *
     * @param array{kind?: string, category?: string, amount_cents?: int,
     *     qty?: float|int|null, item?: string, unit?: string,
     *     note?: string, entry_date?: string, external_ref: string} $entry
     */
    public function recordSiteLedgerEntry(array $entry): void
    {
        $ref = trim((string) ($entry['external_ref'] ?? ''));
        if ($ref === '') {
            return;
        }
        $this->store->upsert(self::LEDGER, [
            'kind' => (string) ($entry['kind'] ?? 'income'),
            'category' => mb_substr((string) ($entry['category'] ?? ''), 0, 50),
            'amount_cents' => max(0, (int) ($entry['amount_cents'] ?? 0)),
            'qty' => $entry['qty'] ?? null,
            'item' => mb_substr((string) ($entry['item'] ?? ''), 0, 100),
            'unit' => mb_substr((string) ($entry['unit'] ?? ''), 0, 20),
            'note' => mb_substr((string) ($entry['note'] ?? ''), 0, 500),
            'entry_date' => mb_substr((string) ($entry['entry_date'] ?? ''), 0, 10),
            'flag' => '',
            'subscriber' => '',
            'external_ref' => $ref,
            'created_by' => 0,
            'created_by_name' => 'Site',
            'status' => self::STATUS,
        ], self::siteLedgerSlug($ref));
    }

    /** Reverse a site-posted ledger entry (e.g. sale refunded). */
    public function deleteSiteLedgerEntry(string $externalRef): void
    {
        $slug = self::siteLedgerSlug($externalRef);
        if ($this->store->find(self::LEDGER, $slug) !== null) {
            $this->store->delete(self::LEDGER, $slug);
        }
    }

    private static function siteLedgerSlug(string $externalRef): string
    {
        return 'site-'.preg_replace('/[^a-z0-9]+/', '-', strtolower($externalRef));
    }

    // ------------------------------------------------ subscribers (mailing list)

    private const SUBSCRIBER_STATUSES = ['active', 'lapsed'];

    private function subscribers(string $method, array $query, array $input, array $actor): array
    {
        if ($method === 'GET') {
            $status = (string) ($query['status'] ?? '');
            $items = array_values(array_filter(
                $this->store->all(self::SUBSCRIBERS),
                static fn ($s) => $status === ''
                    || self::subscriberEffectiveStatus($s) === $status,
            ));
            usort($items, static fn ($a, $b) => strcasecmp(
                (string) ($a->name ?? ''), (string) ($b->name ?? '')));

            [$page, $meta] = self::capList($items, $query);

            return $this->ok($meta + ['items' => array_map(
                static fn ($i) => self::subscriberOut($i), $page)]);
        }
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }

        $uid = (int) $actor['user_id'];
        $clean = $this->subscriberValidate($input);
        if (isset($clean['error'])) {
            return $this->error($clean['error'], 422);
        }
        $item = $clean['data'] + [
            'created_by' => $uid,
            'created_by_name' => (string) ($actor['name'] ?? ''),
            'status' => self::STATUS,
        ];
        $slug = $this->slugFor('sub', $uid);
        $this->store->upsert(self::SUBSCRIBERS, $item, $slug);

        return ['status' => 201, 'body' => ['subscriber' => self::subscriberOut(
            $this->fetchItem(self::SUBSCRIBERS, $slug))]];
    }

    private function subscriberItem(string $method, string $slug, array $input, array $actor): array
    {
        $item = $this->fetchItem(self::SUBSCRIBERS, $slug);
        if ($item === null) {
            return $this->error('Not found', 404);
        }
        if ($method === 'GET') {
            return $this->ok(['subscriber' => self::subscriberOut($item)]);
        }
        if ($method === 'PUT') {
            $clean = $this->subscriberValidate($input, $item);
            if (isset($clean['error'])) {
                return $this->error($clean['error'], 422);
            }
            $data = get_object_vars($item);
            unset($data['status'], $data['position'], $data['updated_at'], $data['created_at']);
            $data = array_merge($data, $clean['data']);
            $data['status'] = self::STATUS;
            $this->store->upsert(self::SUBSCRIBERS, $data, $slug);

            return $this->ok(['subscriber' => self::subscriberOut(
                $this->fetchItem(self::SUBSCRIBERS, $slug))]);
        }
        if ($method === 'DELETE') {
            // Packed records matter less here, but deletes stay creator/admin.
            if (! $this->isAdmin($actor)
                && (int) ($item->created_by ?? 0) !== (int) $actor['user_id']) {
                return $this->error('Forbidden', 403);
            }
            $this->store->delete(self::SUBSCRIBERS, $slug);

            return $this->ok(['ok' => true]);
        }

        return $this->error('Method not allowed', 405);
    }

    private function subscriberImport(string $method, array $input, array $actor): array
    {
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        $entries = $input['entries'] ?? null;
        if (! is_array($entries) || $entries === []) {
            return $this->error('entries must be a non-empty array', 422);
        }
        if (count($entries) > 1000) {
            return $this->error('too many entries — max 1000 per import', 422);
        }

        $uid = (int) $actor['user_id'];
        $created = 0;
        $errors = [];
        foreach (array_values($entries) as $i => $raw) {
            if (! is_array($raw)) {
                $errors[] = ['index' => $i, 'error' => 'entry must be an object'];

                continue;
            }
            $clean = $this->subscriberValidate($raw);
            if (isset($clean['error'])) {
                $errors[] = ['index' => $i, 'error' => $clean['error']];

                continue;
            }
            $item = $clean['data'] + [
                'created_by' => $uid,
                'created_by_name' => (string) ($actor['name'] ?? ''),
                'status' => self::STATUS,
            ];
            $this->store->upsert(self::SUBSCRIBERS, $item, $this->slugFor('sub', $uid));
            $created++;
        }

        return $this->ok(['created' => $created, 'errors' => $errors]);
    }

    /** @return array<string, mixed> */
    private function subscriberValidate(array $input, ?object $existing = null): array
    {
        $name = mb_substr(trim((string) (array_key_exists('name', $input)
            ? $input['name']
            : ($existing->name ?? ''))), 0, 120);
        if ($name === '') {
            return ['error' => 'name is required'];
        }

        $status = array_key_exists('sub_status', $input)
            ? (string) $input['sub_status']
            : (string) ($existing->sub_status ?? 'active');
        // 'status' collides with the row lifecycle field — subscribers use 'sub_status'.
        if (! in_array($status, self::SUBSCRIBER_STATUSES, true)) {
            return ['error' => 'sub_status must be active or lapsed'];
        }

        $email = mb_substr(trim((string) (array_key_exists('email', $input)
            ? $input['email']
            : ($existing->email ?? ''))), 0, 160);
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return ['error' => 'email is not valid'];
        }

        $text = static function (string $key, int $max) use ($input, $existing): string {
            return mb_substr(trim((string) (array_key_exists($key, $input)
                ? $input[$key]
                : ($existing->{$key} ?? ''))), 0, $max);
        };
        $since = $text('since', 10);
        if ($since !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $since) !== 1) {
            return ['error' => 'since must be YYYY-MM-DD'];
        }
        $expires = $text('expires', 10);
        if ($expires !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $expires) !== 1) {
            return ['error' => 'expires must be YYYY-MM-DD'];
        }

        return ['data' => [
            'name' => $name,
            'email' => $email,
            'addr1' => $text('addr1', 160),
            'addr2' => $text('addr2', 160),
            'city' => $text('city', 80),
            'state' => $text('state', 40),
            'zip' => $text('zip', 20),
            'sub_status' => $status,
            'since' => $since,
            'expires' => $expires,
            'note' => $text('note', 300),
        ]];
    }

    /**
     * A subscriber whose expires date has passed counts as lapsed
     * everywhere, without rewriting the stored sub_status.
     */
    private static function subscriberExpired(object $item): bool
    {
        $expires = trim((string) ($item->expires ?? ''));

        return $expires !== '' && $expires < date('Y-m-d');
    }

    private static function subscriberEffectiveStatus(object $item): string
    {
        return self::subscriberExpired($item)
            ? 'lapsed'
            : (string) ($item->sub_status ?? 'active');
    }

    /** @return array<string, mixed> */
    private static function subscriberOut(object $item): array
    {
        return [
            'slug' => (string) ($item->slug ?? ''),
            'name' => (string) ($item->name ?? ''),
            'email' => (string) ($item->email ?? ''),
            'addr1' => (string) ($item->addr1 ?? ''),
            'addr2' => (string) ($item->addr2 ?? ''),
            'city' => (string) ($item->city ?? ''),
            'state' => (string) ($item->state ?? ''),
            'zip' => (string) ($item->zip ?? ''),
            'sub_status' => (string) ($item->sub_status ?? 'active'),
            'since' => (string) ($item->since ?? ''),
            'expires' => (string) ($item->expires ?? ''),
            'expired' => self::subscriberExpired($item),
            'last_payment' => (string) ($item->last_payment ?? ''),
            'note' => (string) ($item->note ?? ''),
            'created_by' => (int) ($item->created_by ?? 0),
            'created_by_name' => (string) ($item->created_by_name ?? ''),
            'updated_at' => (string) ($item->updated_at ?? ''),
            'created_at' => (string) ($item->created_at ?? ''),
        ];
    }

    // ------------------------------------------------ shipments (fulfillment)

    private function shipments(string $method, array $query, array $input, array $actor): array
    {
        if ($method === 'GET') {
            $status = (string) ($query['status'] ?? 'open');
            $items = array_values(array_filter(
                $this->store->all(self::SHIPMENTS),
                // Lifecycle lives in shipment_status — ->status is the
                // content_items column ('private') on every row.
                static fn ($s) => $status === 'all'
                    || (string) ($s->shipment_status ?? 'open') === $status,
            ));
            usort($items, static fn ($a, $b) => strcmp((string) ($b->created_at ?? ''), (string) ($a->created_at ?? '')));

            [$page, $meta] = self::capList($items, $query);

            return $this->ok($meta + ['items' => array_map(
                static fn ($i) => self::shipmentOut($i), $page)]);
        }
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }

        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '') {
            return $this->error('title is required', 422);
        }
        $orders = self::normalizeOrderLabels($input['orders'] ?? []);
        if ($orders === null) {
            return $this->error('orders must be a list of label strings', 422);
        }
        // Auto-enroll: include every active subscriber as an order.
        if (! empty($input['include_subscribers'])) {
            foreach ($this->store->all(self::SUBSCRIBERS) as $sub) {
                if (self::subscriberEffectiveStatus($sub) === 'lapsed') {
                    continue;
                }
                $label = self::subscriberShippingLabel(
                    json_decode(json_encode($sub), true) ?: []);
                if ($label !== '' && count($orders) < 500) {
                    $orders[] = $label;
                }
            }
        }
        $consumables = self::normalizeConsumables($input['consumables'] ?? []);
        if ($consumables === null) {
            return $this->error('consumables must be [{item, qty, unit?}]', 422);
        }

        $uid = (int) $actor['user_id'];
        $orderRows = array_map(
            static fn ($label) => [
                'id' => 'o-'.bin2hex(random_bytes(3)),
                'label' => $label,
                'status' => 'pending',
                'packed_by' => null,
                'packed_by_name' => null,
                'packed_at' => null,
                'shipped_by' => null,
                'shipped_by_name' => null,
                'shipped_at' => null,
                'consumables_posted' => false,
            ],
            $orders,
        );
        $item = [
            'title' => mb_substr($title, 0, 200),
            // 'status' feeds the content_items column (always private);
            // the shipment lifecycle lives in 'shipment_status' because
            // all() overwrites ->status with the column value.
            'status' => self::STATUS,
            'shipment_status' => 'open',
            'issue_ref' => mb_substr(trim((string) ($input['issue_ref'] ?? '')), 0, 100),
            'consumables' => $consumables,
            'orders' => $orderRows,
            'created_by' => $uid,
            'created_by_name' => (string) ($actor['name'] ?? ''),
        ];

        $slug = $this->slugFor('ship', $uid);
        $this->store->upsert(self::SHIPMENTS, $item, $slug);

        return ['status' => 201, 'body' => ['shipment' => self::shipmentOut(
            $this->fetchItem(self::SHIPMENTS, $slug))]];
    }

    private function shipmentRoute(string $method, string $rest, array $input, array $actor): array
    {
        // shipments/{slug}/orders/{oid}/transition
        if (preg_match('#^([^/]+)/orders/([^/]+)/transition$#', $rest, $m) === 1) {
            return $this->shipmentTransition($method, $m[1], $m[2], $input, $actor);
        }
        // shipments/{slug}/orders/{oid}
        if (preg_match('#^([^/]+)/orders/([^/]+)$#', $rest, $m) === 1) {
            return $this->shipmentOrderItem($method, $m[1], $m[2], $input, $actor);
        }
        // shipments/{slug}/orders
        if (preg_match('#^([^/]+)/orders$#', $rest, $m) === 1) {
            return $this->shipmentOrderAdd($method, $m[1], $input, $actor);
        }

        return $this->shipmentItem($method, $rest, $input, $actor);
    }

    private function shipmentItem(string $method, string $slug, array $input, array $actor): array
    {
        $item = $this->fetchItem(self::SHIPMENTS, $slug);
        if ($item === null) {
            return $this->error('Not found', 404);
        }
        if ($method === 'GET') {
            return $this->ok(['shipment' => self::shipmentOut($item)]);
        }
        if ($method === 'DELETE') {
            if (! $this->isAdmin($actor)
                && (int) ($item->created_by ?? 0) !== (int) $actor['user_id']) {
                return $this->error('Not found', 404);
            }
            $this->store->delete(self::SHIPMENTS, $slug);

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
            if (! in_array($status, ['open', 'done', 'cancelled'], true)) {
                return $this->error('status must be open|done|cancelled', 422);
            }
            $data['shipment_status'] = $status;
        }
        $this->store->upsert(self::SHIPMENTS, $data, $slug);

        return $this->ok(['shipment' => self::shipmentOut(
            $this->fetchItem(self::SHIPMENTS, $slug))]);
    }

    private function shipmentData(string $slug): ?array
    {
        $item = $this->fetchItem(self::SHIPMENTS, $slug);
        if ($item === null) {
            return null;
        }
        $data = get_object_vars($item);
        // Nested JSON decodes to stdClass — normalize to arrays so the
        // mutation helpers can use array access.
        $data['orders'] = array_values(array_map(
            static fn ($o) => is_object($o) ? get_object_vars($o) : (array) $o,
            (array) ($data['orders'] ?? []),
        ));
        $data['consumables'] = array_values(array_map(
            static fn ($c) => is_object($c) ? get_object_vars($c) : (array) $c,
            (array) ($data['consumables'] ?? []),
        ));

        return $data;
    }

    private function shipmentSave(string $slug, array $data): void
    {
        unset($data['status'], $data['position'], $data['updated_at'], $data['created_at']);
        $data['status'] = self::STATUS;
        $this->store->upsert(self::SHIPMENTS, $data, $slug);
    }

    private function shipmentOrderAdd(string $method, string $slug, array $input, array $actor): array
    {
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        $data = $this->shipmentData($slug);
        if ($data === null) {
            return $this->error('Not found', 404);
        }
        // Accept {label} or {labels: […]} for bulk adds (e.g. subscriber fill).
        $labels = [];
        if (isset($input['labels']) && is_array($input['labels'])) {
            $labels = $input['labels'];
        } elseif (isset($input['label'])) {
            $labels = [$input['label']];
        } else {
            return $this->error('label is required (max 300 chars)', 422);
        }
        $orders = $data['orders'] ?? [];
        $before = count($orders);
        foreach ($labels as $raw) {
            if (! is_string($raw)) {
                return $this->error('labels must be strings', 422);
            }
            $label = trim($raw);
            if ($label === '') {
                continue;
            }
            if (strlen($label) > 300) {
                return $this->error('label exceeds 300 chars', 422);
            }
            if (count($orders) >= 500) {
                return $this->error('shipment is full (500 orders)', 422);
            }
            $orders[] = [
                'id' => 'o-'.bin2hex(random_bytes(3)),
                'label' => $label,
                'status' => 'pending',
                'packed_by' => null,
                'packed_by_name' => null,
                'packed_at' => null,
                'shipped_by' => null,
                'shipped_by_name' => null,
                'shipped_at' => null,
                'consumables_posted' => false,
            ];
        }
        if (count($orders) === $before) {
            return $this->error('label is required (max 300 chars)', 422);
        }
        $data['orders'] = $orders;
        // A new pending order reopens a finished batch.
        if (($data['shipment_status'] ?? 'open') === 'done') {
            $data['shipment_status'] = 'open';
        }
        $this->shipmentSave($slug, $data);

        return $this->ok(['shipment' => self::shipmentOut(
            $this->fetchItem(self::SHIPMENTS, $slug))]);
    }

    private function shipmentOrderItem(string $method, string $slug, string $oid, array $input, array $actor): array
    {
        if ($method !== 'DELETE') {
            return $this->error('Method not allowed', 405);
        }
        $data = $this->shipmentData($slug);
        if ($data === null) {
            return $this->error('Not found', 404);
        }
        $orders = $data['orders'] ?? [];
        $idx = $this->findOrder($orders, $oid);
        if ($idx === null) {
            return $this->error('Not found', 404);
        }
        // Packed/shipped orders are records — creator/admin only.
        $packed = in_array($orders[$idx]['status'] ?? '', ['packed', 'shipped'], true);
        if ($packed
            && ! $this->isAdmin($actor)
            && (int) ($data['created_by'] ?? 0) !== (int) $actor['user_id']) {
            return $this->error('Not found', 404);
        }
        array_splice($orders, $idx, 1);
        $data['orders'] = array_values($orders);
        $this->shipmentSave($slug, $data);

        return $this->ok(['shipment' => self::shipmentOut(
            $this->fetchItem(self::SHIPMENTS, $slug))]);
    }

    private function shipmentTransition(string $method, string $slug, string $oid, array $input, array $actor): array
    {
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        $data = $this->shipmentData($slug);
        if ($data === null) {
            return $this->error('Not found', 404);
        }
        if ((string) ($data['shipment_status'] ?? 'open') === 'cancelled') {
            return $this->error('Shipment is cancelled', 422);
        }
        $orders = $data['orders'] ?? [];
        $idx = $this->findOrder($orders, $oid);
        if ($idx === null) {
            return $this->error('Not found', 404);
        }
        $to = (string) ($input['to'] ?? '');
        if (! in_array($to, ['pending', 'packed', 'shipped'], true)) {
            return $this->error('to must be pending|packed|shipped', 422);
        }

        $uid = (int) $actor['user_id'];
        $name = (string) ($actor['name'] ?? '');
        $now = date('Y-m-d H:i:s');
        $order = $orders[$idx];
        $from = (string) ($order['status'] ?? 'pending');

        // Legal moves: pending→packed→shipped, anything→pending (reopen).
        $legal = match ($to) {
            'packed' => $from === 'pending',
            'shipped' => $from === 'packed',
            'pending' => $from !== 'pending',
            default => false,
        };
        if (! $legal) {
            return $this->error("Cannot move order from {$from} to {$to}", 422);
        }

        $order['status'] = $to;
        if ($to === 'packed') {
            $order['packed_by'] = $uid;
            $order['packed_by_name'] = $name;
            $order['packed_at'] = $now;
            // First pack posts consumable usage to the ledger — once.
            if (! ($order['consumables_posted'] ?? false)) {
                $this->postFulfillmentUsage($data, $order, $actor);
                $order['consumables_posted'] = true;
            }
        } elseif ($to === 'shipped') {
            $order['shipped_by'] = $uid;
            $order['shipped_by_name'] = $name;
            $order['shipped_at'] = $now;
        } else {
            // Reopen — consumables stay consumed (fix via ledger adjust).
            $order['packed_by'] = null;
            $order['packed_by_name'] = null;
            $order['packed_at'] = null;
            $order['shipped_by'] = null;
            $order['shipped_by_name'] = null;
            $order['shipped_at'] = null;
        }
        $orders[$idx] = $order;
        $data['orders'] = $orders;

        // Auto-complete when every order has shipped.
        $allShipped = $orders !== [] && ! array_filter(
            $orders, static fn ($o) => ($o['status'] ?? '') !== 'shipped');
        if ($allShipped && ($data['shipment_status'] ?? 'open') === 'open') {
            $data['shipment_status'] = 'done';
        } elseif (! $allShipped && ($data['shipment_status'] ?? '') === 'done') {
            $data['shipment_status'] = 'open';
        }

        $this->shipmentSave($slug, $data);

        return $this->ok(['shipment' => self::shipmentOut(
            $this->fetchItem(self::SHIPMENTS, $slug))]);
    }

    /** Write one inventory_out ledger entry per consumable. */
    private function postFulfillmentUsage(array $shipment, array $order, array $actor): void
    {
        $consumables = $shipment['consumables'] ?? [];
        if (! is_array($consumables)) {
            return;
        }
        $uid = (int) $actor['user_id'];
        $note = 'Fulfillment · '.(string) ($shipment['title'] ?? '')
            .' · '.(string) ($order['label'] ?? '');
        foreach ($consumables as $c) {
            if (! is_array($c) || ($c['item'] ?? '') === '') {
                continue;
            }
            $this->store->upsert(self::LEDGER, [
                'kind' => 'inventory_out',
                'category' => 'fulfillment',
                'amount_cents' => 0,
                'qty' => (float) ($c['qty'] ?? 0),
                'item' => (string) $c['item'],
                'unit' => (string) ($c['unit'] ?? ''),
                'note' => $note,
                'entry_date' => date('Y-m-d'),
                'created_by' => $uid,
                'created_by_name' => (string) ($actor['name'] ?? ''),
                'status' => self::STATUS,
            ], $this->slugFor('led', $uid));
        }
    }

    /** @return list<string>|null */
    /**
     * Multi-line shipping label for a subscriber record — mirrors the
     * office app's _subShippingLabel so auto-enroll and manual fill
     * produce identical order labels.
     *
     * @param  array<string, mixed>  $s
     */
    private static function subscriberShippingLabel(array $s): string
    {
        $lines = [trim((string) ($s['name'] ?? ''))];
        foreach (['addr1', 'addr2'] as $k) {
            $v = trim((string) ($s[$k] ?? ''));
            if ($v !== '') {
                $lines[] = $v;
            }
        }
        $cityLine = trim(implode(', ', array_filter([
            trim((string) ($s['city'] ?? '')),
            trim(implode(' ', array_filter([
                trim((string) ($s['state'] ?? '')),
                trim((string) ($s['zip'] ?? '')),
            ]))),
        ])));
        if ($cityLine !== '') {
            $lines[] = $cityLine;
        }
        if (count($lines) === 1) {
            $email = trim((string) ($s['email'] ?? ''));
            $lines[] = $email !== '' ? $email : '(no address on file)';
        }

        return implode("\n", array_filter($lines, 'strlen'));
    }

    private static function normalizeOrderLabels(mixed $orders): ?array
    {
        if (! is_array($orders)) {
            return null;
        }
        $out = [];
        foreach ($orders as $label) {
            if (! is_string($label)) {
                return null;
            }
            $label = trim($label);
            if ($label !== '') {
                $out[] = mb_substr($label, 0, 300);
            }
        }
        if (count($out) > 500) {
            return null;
        }

        return $out;
    }

    /** @return list<array{item: string, qty: float, unit: string}>|null */
    private static function normalizeConsumables(mixed $consumables): ?array
    {
        if (! is_array($consumables)) {
            return null;
        }
        $out = [];
        foreach ($consumables as $c) {
            if (! is_array($c)) {
                return null;
            }
            $item = trim((string) ($c['item'] ?? ''));
            $qty = $c['qty'] ?? null;
            if ($item === '' || ! is_numeric($qty) || (float) $qty <= 0) {
                return null;
            }
            $out[] = [
                'item' => mb_substr($item, 0, 100),
                'qty' => (float) $qty,
                'unit' => mb_substr(trim((string) ($c['unit'] ?? '')), 0, 20),
            ];
        }

        return $out;
    }

    /** @param list<array<string, mixed>> $orders */
    private function findOrder(array $orders, string $oid): ?int
    {
        foreach ($orders as $i => $o) {
            if (($o['id'] ?? '') === $oid) {
                return $i;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private static function shipmentOut(object $item): array
    {
        $orders = [];
        $packed = $shipped = 0;
        foreach ((array) ($item->orders ?? []) as $o) {
            if (! is_array($o) && ! is_object($o)) {
                continue;
            }
            $o = is_object($o) ? get_object_vars($o) : $o;
            $status = (string) ($o['status'] ?? 'pending');
            if ($status === 'packed') {
                $packed++;
            } elseif ($status === 'shipped') {
                $shipped++;
            }
            $orders[] = [
                'id' => (string) ($o['id'] ?? ''),
                'label' => (string) ($o['label'] ?? ''),
                'status' => $status,
                'packed_by_name' => $o['packed_by_name'] ?? null,
                'packed_at' => $o['packed_at'] ?? null,
                'shipped_by_name' => $o['shipped_by_name'] ?? null,
                'shipped_at' => $o['shipped_at'] ?? null,
            ];
        }

        return [
            'slug' => (string) ($item->slug ?? ''),
            'title' => (string) ($item->title ?? ''),
            'status' => (string) ($item->shipment_status ?? 'open'),
            'issue_ref' => (string) ($item->issue_ref ?? ''),
            'consumables' => array_values(array_map(
                static fn ($c) => is_object($c) ? get_object_vars($c) : (array) $c,
                (array) ($item->consumables ?? []),
            )),
            'orders' => $orders,
            'progress' => [
                'total' => count($orders),
                'packed' => $packed,
                'shipped' => $shipped,
            ],
            'created_by' => (int) ($item->created_by ?? 0),
            'created_by_name' => (string) ($item->created_by_name ?? ''),
            'updated_at' => (string) ($item->updated_at ?? ''),
            'created_at' => (string) ($item->created_at ?? ''),
        ];
    }

    // ------------------------------------------------ events

    private function events(string $method, array $query, array $input, array $actor): array
    {
        if ($method === 'GET') {
            $scope = (string) ($query['scope'] ?? 'upcoming');
            $today = date('Y-m-d');
            $items = array_values(array_filter(
                $this->store->all(self::EVENTS),
                static function ($e) use ($scope, $today) {
                    $status = (string) ($e->stage ?? 'planning');
                    if ($status === 'cancelled' && $scope !== 'all') {
                        return false;
                    }
                    $date = (string) ($e->event_date ?? '');
                    $past = $date !== '' && $date < $today;

                    return match ($scope) {
                        'past' => $past || $status === 'done',
                        'all' => true,
                        default => ! $past && $status !== 'done',
                    };
                },
            ));
            usort($items, static fn ($a, $b) => strcmp((string) ($a->event_date ?? ''), (string) ($b->event_date ?? ''))
                ?: strcmp((string) ($a->start_time ?? ''), (string) ($b->start_time ?? '')));

            [$page, $meta] = self::capList($items, $query);

            return $this->ok($meta + [
                'items' => array_map(
                    fn ($i) => $this->eventOut($i), $page),
                'site_events' => $this->siteEvents(),
            ]);
        }
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }

        $clean = $this->eventValidate($input);
        if (isset($clean['error'])) {
            return $this->error($clean['error'], 422);
        }

        $uid = (int) $actor['user_id'];
        $item = $clean['data'] + [
            'created_by' => $uid,
            'created_by_name' => (string) ($actor['name'] ?? ''),
            'status' => self::STATUS,
        ];
        $slug = $this->slugFor('evt', $uid);
        $this->store->upsert(self::EVENTS, $item, $slug);

        return ['status' => 201, 'body' => ['event' => $this->eventOut(
            $this->fetchItem(self::EVENTS, $slug))]];
    }

    private function eventItem(string $method, string $slug, array $input, array $actor): array
    {
        $item = $this->fetchItem(self::EVENTS, $slug);
        if ($item === null) {
            return $this->error('Not found', 404);
        }
        if ($method === 'GET') {
            return $this->ok(['event' => $this->eventOut($item)]);
        }
        if ($method === 'DELETE') {
            if (! $this->isAdmin($actor)
                && (int) ($item->created_by ?? 0) !== (int) $actor['user_id']) {
                return $this->error('Not found', 404);
            }
            $this->store->delete(self::EVENTS, $slug);

            return $this->ok(['deleted' => true]);
        }
        if ($method !== 'PUT') {
            return $this->error('Method not allowed', 405);
        }

        $clean = $this->eventValidate($input, $item);
        if (isset($clean['error'])) {
            return $this->error($clean['error'], 422);
        }
        $data = get_object_vars($item);
        unset($data['status'], $data['position'], $data['updated_at'], $data['created_at']);
        $data = array_merge($data, $clean['data']);
        $data['status'] = self::STATUS;
        $this->store->upsert(self::EVENTS, $data, $slug);

        return $this->ok(['event' => $this->eventOut(
            $this->fetchItem(self::EVENTS, $slug))]);
    }

    /**
     * @return array{data?: array<string, mixed>, error?: string}
     */
    private function eventValidate(array $input, ?object $existing = null): array
    {
        $title = array_key_exists('title', $input)
            ? trim((string) $input['title'])
            : trim((string) ($existing->title ?? ''));
        if ($title === '') {
            return ['error' => 'title is required'];
        }

        $date = array_key_exists('event_date', $input)
            ? (string) $input['event_date']
            : (string) ($existing->event_date ?? '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return ['error' => 'event_date must be YYYY-MM-DD'];
        }

        $status = array_key_exists('status', $input)
            ? (string) $input['status']
            : (string) ($existing->stage ?? 'planning');
        // Accept 'status' as the lifecycle key name in the payload; it
        // maps to 'stage' internally (status column is the store flag).
        if (array_key_exists('stage', $input)) {
            $status = (string) $input['stage'];
        }
        if (! in_array($status, self::EVENT_STATUSES, true)) {
            return ['error' => 'status must be planning|confirmed|done|cancelled'];
        }

        foreach (['start_time', 'end_time'] as $t) {
            $v = array_key_exists($t, $input)
                ? (string) $input[$t]
                : (string) ($existing->{$t} ?? '');
            if ($v !== '' && preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $v) !== 1) {
                return ['error' => "{$t} must be HH:MM"];
            }
        }

        $expected = array_key_exists('expected_cents', $input)
            ? $input['expected_cents']
            : ($existing->expected_cents ?? null);
        if ($expected === null || $expected === '') {
            $expected = null;
        } elseif (! is_int($expected)
            && ! (is_float($expected) && floor($expected) === $expected)
            && ! (is_string($expected) && ctype_digit($expected))) {
            return ['error' => 'expected_cents must be a non-negative integer or null'];
        } else {
            $expected = (int) $expected;
            if ($expected < 0) {
                return ['error' => 'expected_cents out of range'];
            }
        }

        $venueSlug = array_key_exists('venue_slug', $input)
            ? trim((string) $input['venue_slug'])
            : trim((string) ($existing->venue_slug ?? ''));
        if ($venueSlug !== '') {
            $v = $this->store->findVenueBySlug($venueSlug);
            if ($v === null || ($v['status'] ?? '') === 'archived') {
                return ['error' => 'venue_slug must name an existing venue'];
            }
        }

        return ['data' => [
            'title' => mb_substr($title, 0, 200),
            'event_date' => $date,
            'start_time' => mb_substr((string) (array_key_exists('start_time', $input)
                ? $input['start_time'] : ($existing->start_time ?? '')), 0, 8),
            'end_time' => mb_substr((string) (array_key_exists('end_time', $input)
                ? $input['end_time'] : ($existing->end_time ?? '')), 0, 8),
            'location' => mb_substr((string) (array_key_exists('location', $input)
                ? $input['location'] : ($existing->location ?? '')), 0, 200),
            'venue_slug' => mb_substr($venueSlug, 0, 120),
            'stage' => $status,
            'notes' => mb_substr((string) (array_key_exists('notes', $input)
                ? $input['notes'] : ($existing->notes ?? '')), 0, 50000),
            'expected_cents' => $expected,
        ]];
    }

    /** @return array<string, mixed> */
    private function eventOut(object $item): array
    {
        $venueSlug = (string) ($item->venue_slug ?? '');

        return [
            'slug' => (string) ($item->slug ?? ''),
            'title' => (string) ($item->title ?? ''),
            'event_date' => (string) ($item->event_date ?? ''),
            'start_time' => (string) ($item->start_time ?? ''),
            'end_time' => (string) ($item->end_time ?? ''),
            'location' => (string) ($item->location ?? ''),
            'venue_slug' => $venueSlug,
            'venue' => $this->venueSummary($venueSlug),
            'status' => (string) ($item->stage ?? 'planning'),
            'notes' => (string) ($item->notes ?? ''),
            'expected_cents' => $item->expected_cents ?? null,
            'created_by' => (int) ($item->created_by ?? 0),
            'created_by_name' => (string) ($item->created_by_name ?? ''),
            'updated_at' => (string) ($item->updated_at ?? ''),
            'created_at' => (string) ($item->created_at ?? ''),
        ];
    }

    // ------------------------------------------------ venues

    /** Active venues with community rating stats — feeds the office
     *  event venue picker and the Venues tab. Any member can add a
     *  venue; archiving stays admin-only. */
    private function venues(string $method, array $input, array $actor): array
    {
        if ($method === 'POST') {
            $name = trim((string) ($input['name'] ?? ''));
            if ($name === '') {
                return $this->error('name is required', 422);
            }
            if (! $this->isAdmin($actor)) {
                unset($input['status']);
            }
            $venue = $this->store->createVenue($input);

            return $this->ok([
                'ok' => true,
                'venue' => $this->venueOut($venue, (int) $actor['user_id']),
            ], 201);
        }
        if ($method !== 'GET') {
            return $this->error('Method not allowed', 405);
        }
        $uid = (int) $actor['user_id'];
        $page = $this->store->venuesPage(['status' => 'active', 'per_page' => 200]);

        return $this->ok(['items' => array_map(
            fn (array $v) => $this->venueOut($v, $uid), $page['data'])]);
    }

    /** GET /venues/{slug} detail, POST /venues/{slug}/rate. */
    private function venueRoute(string $method, string $rest, array $input, array $actor): array
    {
        $isRate = str_ends_with($rest, '/rate');
        $slug = $isRate ? substr($rest, 0, -5) : $rest;
        if (preg_match('/^[a-z0-9][a-z0-9-]*$/', $slug) !== 1) {
            return $this->error('Not found', 404);
        }
        $venue = $this->store->findVenueBySlug($slug);
        if ($venue === null || ($venue['status'] ?? '') === 'archived') {
            return $this->error('Not found', 404);
        }

        if ($isRate) {
            if ($method !== 'POST') {
                return $this->error('Method not allowed', 405);
            }

            return $this->rateVenue($venue, $input, $actor);
        }
        if ($method === 'PUT') {
            // Member edit — venue details are community-maintained;
            // status (archive) stays admin-only.
            if (! $this->isAdmin($actor)) {
                unset($input['status']);
            }
            if (! $this->store->updateVenue((int) $venue['id'], $input)) {
                return $this->error('Venue not found', 404);
            }
            $fresh = $this->store->findVenue((int) $venue['id']);

            return $this->ok([
                'ok' => true,
                'venue' => $this->venueOut($fresh ?? $venue, (int) $actor['user_id']),
            ]);
        }
        if ($method !== 'GET') {
            return $this->error('Method not allowed', 405);
        }

        $uid = (int) $actor['user_id'];
        $out = $this->venueOut($venue, $uid);
        $out['ratings'] = array_map(
            static fn (array $r) => [
                'user_name' => (string) ($r['user_name'] ?? ''),
                'rating' => (int) $r['rating'],
                'note' => (string) ($r['note'] ?? ''),
                'updated_at' => (string) ($r['updated_at'] ?? ''),
            ],
            $this->store->venueRatings((int) $venue['id']));

        return $this->ok(['venue' => $out]);
    }

    /** @param array<string, mixed> $venue */
    private function rateVenue(array $venue, array $input, array $actor): array
    {
        $rating = $input['rating'] ?? null;
        if (! is_int($rating) && ! (is_string($rating) && ctype_digit($rating))) {
            return $this->error('rating must be an integer 1-5', 422);
        }
        $rating = (int) $rating;
        if ($rating < 1 || $rating > 5) {
            return $this->error('rating must be an integer 1-5', 422);
        }
        $note = isset($input['note']) ? mb_substr(trim((string) $input['note']), 0, 500) : null;
        if ($note === '') {
            $note = null;
        }

        $this->store->rateVenue(
            (int) $venue['id'],
            (int) $actor['user_id'],
            (string) ($actor['name'] ?? ''),
            $rating,
            $note);

        $stats = $this->store->venueRatingStats((int) $venue['id'], (int) $actor['user_id']);

        return $this->ok(['venue' => $this->venueOut($venue, (int) $actor['user_id'])] + $stats);
    }

    /**
     * @param  array<string, mixed>  $venue
     * @return array<string, mixed>
     */
    private function venueOut(array $venue, int $userId): array
    {
        $stats = $this->store->venueRatingStats((int) $venue['id'], $userId);

        return [
            'id' => (int) $venue['id'],
            'slug' => (string) ($venue['slug'] ?? ''),
            'name' => (string) ($venue['name'] ?? ''),
            'location' => (string) ($venue['location'] ?? ''),
            'address' => (string) ($venue['address'] ?? ''),
            'contact' => (string) ($venue['contact'] ?? ''),
            'contact_name' => (string) ($venue['contact_name'] ?? ''),
            'contact_email' => (string) ($venue['contact_email'] ?? ''),
            'contact_phone' => (string) ($venue['contact_phone'] ?? ''),
            'capacity' => $venue['capacity'] !== null ? (int) $venue['capacity'] : null,
            'has_bar' => (bool) ($venue['has_bar'] ?? false),
            'has_kitchen' => (bool) ($venue['has_kitchen'] ?? false),
            'has_stage' => (bool) ($venue['has_stage'] ?? false),
            'has_pa' => (bool) ($venue['has_pa'] ?? false),
            'website' => (string) ($venue['website'] ?? ''),
            'social_media' => self::jsonStringList($venue['social_media'] ?? null),
            'floor_plan' => (string) ($venue['floor_plan'] ?? ''),
            'cover_image' => (string) ($venue['cover_image'] ?? ''),
            'interior_images' => self::jsonStringList($venue['interior_images'] ?? null),
            'notes' => (string) ($venue['notes'] ?? ''),
            'rating' => $venue['rating'] !== null ? (int) $venue['rating'] : null,
            'rating_avg' => $stats['avg'],
            'rating_count' => $stats['count'],
            'my_rating' => $stats['my_rating'],
            'setup_notes' => (string) ($venue['setup_notes'] ?? ''),
            'accessibility_notes' => (string) ($venue['accessibility_notes'] ?? ''),
            'status' => (string) ($venue['status'] ?? 'active'),
        ];
    }

    /** Decode a JSON-array TEXT column to a string list (empty when unset). */
    private static function jsonStringList(mixed $raw): array
    {
        if (! is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded)
            ? array_values(array_map('strval', $decoded))
            : [];
    }

    /** Resolve a venue_slug to a compact summary for embedding in
     *  event payloads (null when unset or dangling). */
    private function venueSummary(string $slug): ?array
    {
        if ($slug === '') {
            return null;
        }
        $venue = $this->store->findVenueBySlug($slug);
        if ($venue === null || ($venue['status'] ?? '') === 'archived') {
            return null;
        }
        $stats = $this->store->venueRatingStats((int) $venue['id']);

        return [
            'slug' => (string) $venue['slug'],
            'name' => (string) $venue['name'],
            'location' => (string) ($venue['location'] ?? ''),
            'address' => (string) ($venue['address'] ?? ''),
            'rating_avg' => $stats['avg'],
            'rating_count' => $stats['count'],
        ];
    }

    // ------------------------------------------------ projects

    /**
     * Owner-scoped project containers — "my projects and series".
     * Links point at studio items (task/note/meeting/event) and
     * pencraft docs; the detail endpoint resolves them server-side so
     * the client doesn't need every dataset loaded.
     */
    private function projects(string $method, array $query, array $input, array $actor): array
    {
        if ($method === 'GET') {
            $scope = (string) ($query['scope'] ?? 'active');
            $items = array_values(array_filter(
                $this->visible(self::PROJECTS, $actor),
                static fn ($p) => $scope === 'all'
                    || (string) ($p->stage ?? 'active') === $scope,
            ));
            usort($items, static fn ($a, $b) => strcmp(
                (string) ($b->updated_at ?? ''), (string) ($a->updated_at ?? '')));

            [$page, $meta] = self::capList($items, $query);

            return $this->ok($meta + [
                'items' => array_map(
                    static fn ($i) => self::projectOut($i), $page),
                'site_projects' => $this->siteProjects(),
            ]);
        }
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }

        $clean = $this->projectValidate($input);
        if (isset($clean['error'])) {
            return $this->error($clean['error'], 422);
        }

        $uid = (int) $actor['user_id'];
        $item = $clean['data'] + [
            'owner' => $uid,
            'status' => self::STATUS,
        ];
        $slug = $this->slugFor('proj', $uid);
        $this->store->upsert(self::PROJECTS, $item, $slug);

        return ['status' => 201, 'body' => ['project' => self::projectOut(
            $this->fetchItem(self::PROJECTS, $slug))]];
    }

    private function projectItem(string $method, string $slug, array $input, array $actor): array
    {
        $item = $this->owned(self::PROJECTS, $slug, $actor);
        if ($item === null) {
            return $this->error('Not found', 404);
        }

        if ($method === 'GET') {
            $out = self::projectOut($item);
            $out['items'] = $this->resolveLinks(
                (array) ($item->links ?? []), $actor);

            return $this->ok(['project' => $out]);
        }
        if ($method === 'DELETE') {
            $this->store->delete(self::PROJECTS, $slug);

            return $this->ok(['deleted' => true]);
        }
        if ($method !== 'PUT') {
            return $this->error('Method not allowed', 405);
        }

        $clean = $this->projectValidate($input, $item);
        if (isset($clean['error'])) {
            return $this->error($clean['error'], 422);
        }
        $data = get_object_vars($item);
        unset($data['status'], $data['position'], $data['updated_at'], $data['created_at']);
        $data = array_merge($data, $clean['data']);
        $data['status'] = self::STATUS;
        $this->store->upsert(self::PROJECTS, $data, $slug);

        return $this->ok(['project' => self::projectOut(
            $this->fetchItem(self::PROJECTS, $slug))]);
    }

    /**
     * Validate project fields. On update, absent keys keep existing
     * values; `links` replaces the whole set when present.
     *
     * @return array{error?: string, data?: array<string, mixed>}
     */
    private function projectValidate(array $input, ?object $existing = null): array
    {
        $out = [];

        if ($existing === null || array_key_exists('title', $input)) {
            $title = trim((string) ($input['title'] ?? ''));
            if ($title === '') {
                return ['error' => 'title is required'];
            }
            $out['title'] = mb_substr($title, 0, 200);
        }
        if ($existing === null || array_key_exists('body', $input)) {
            $out['body'] = mb_substr((string) ($input['body'] ?? ''), 0, 50000);
        }
        if ($existing === null || array_key_exists('stage', $input)) {
            $stage = (string) ($input['stage'] ?? 'active');
            if (! in_array($stage, self::PROJECT_STAGES, true)) {
                return ['error' => 'stage must be one of: '.implode(', ', self::PROJECT_STAGES)];
            }
            $out['stage'] = $stage;
        }
        if ($existing === null || array_key_exists('series', $input)) {
            $out['series'] = mb_substr(trim((string) ($input['series'] ?? '')), 0, 80);
        }
        if ($existing === null || array_key_exists('due_date', $input)) {
            $due = trim((string) ($input['due_date'] ?? ''));
            if ($due !== '' && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $due)) {
                return ['error' => 'due_date must be YYYY-MM-DD or empty'];
            }
            $out['due_date'] = $due === '' ? null : $due;
        }
        if (array_key_exists('links', $input)) {
            $links = [];
            $seen = [];
            foreach ((array) $input['links'] as $l) {
                if (! is_array($l)) {
                    continue;
                }
                $type = (string) ($l['type'] ?? '');
                $slug = trim((string) ($l['slug'] ?? ''));
                $valid = in_array($type, self::LINK_TYPES, true) && $slug !== '';
                if ($valid && $type === 'content') {
                    $valid = $this->contentLinkSlug($slug) !== null;
                }
                if (! $valid) {
                    return ['error' => 'links must be {type: task|note|meeting|event|doc|content, slug} (content slug: collection/item)'];
                }
                $key = "$type:$slug";
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $links[] = ['type' => $type, 'slug' => $slug];
                if (count($links) > 50) {
                    return ['error' => 'too many links (max 50)'];
                }
            }
            $out['links'] = $links;
        }

        return ['data' => $out];
    }

    /**
     * Resolve stored {type, slug} links into display items. Private
     * collections (task/note) only resolve the owner's own items;
     * communal ones (meeting/event/doc) resolve for any member.
     *
     * @param  array<int, array{type: string, slug: string}>  $links
     * @return array<int, array<string, mixed>>
     */
    private function resolveLinks(array $links, array $actor): array
    {
        $uid = (int) $actor['user_id'];
        $admin = $this->isAdmin($actor);
        $collections = [
            'task' => self::TASKS,
            'note' => self::NOTES,
            'meeting' => self::MEETINGS,
            'event' => self::EVENTS,
            'doc' => self::DOCS,
        ];

        $out = [];
        foreach ($links as $l) {
            $l = (array) $l; // stored links decode as stdClass
            $type = (string) ($l['type'] ?? '');
            $slug = (string) ($l['slug'] ?? '');

            // Public site content: slug is `collection/item-slug`.
            if ($type === 'content') {
                $resolved = $this->resolveContentLink($slug, $actor);
                if ($resolved !== null) {
                    $out[] = $resolved;
                }

                continue;
            }

            $collection = $collections[$type] ?? null;
            if ($collection === null || $slug === '') {
                continue;
            }
            $item = $this->fetchItem($collection, $slug);
            if ($item === null) {
                continue;
            }
            // Private collections: don't leak someone else's item title.
            if (in_array($type, ['task', 'note'], true)
                && ! $admin && (int) ($item->owner ?? 0) !== $uid) {
                continue;
            }
            $out[] = [
                'type' => $type,
                'slug' => $slug,
                'title' => (string) ($item->title ?? $item->text ?? '(untitled)'),
                'sub' => $this->linkSub($type, $item),
            ];
        }

        return $out;
    }

    /**
     * Split a `collection/item-slug` content link. Returns null when
     * the collection isn't linkable or the shape is wrong.
     *
     * @return array{0: string, 1: string}|null
     */
    private function contentLinkSlug(string $slug): ?array
    {
        $parts = explode('/', $slug, 2);
        if (count($parts) !== 2
            || ! in_array($parts[0], self::CONTENT_LINK_COLLECTIONS, true)
            || ! preg_match('/^[a-z0-9][a-z0-9-]*$/', $parts[1])) {
            return null;
        }

        return [$parts[0], $parts[1]];
    }

    /**
     * Resolve a `collection/item-slug` link to a display row. Drafts
     * and private-flagged items only resolve for admins — members see
     * published content only.
     *
     * @return array<string, mixed>|null
     */
    private function resolveContentLink(string $slug, array $actor): ?array
    {
        $pair = $this->contentLinkSlug($slug);
        if ($pair === null) {
            return null;
        }
        [$collection, $itemSlug] = $pair;

        // fetchItem (not store->find) — it merges the authoritative
        // status column into the payload, which the draft check needs.
        $item = $this->fetchItem($collection, $itemSlug);
        if ($item === null) {
            return null;
        }
        $isPublic = filter_var($item->is_public ?? true, FILTER_VALIDATE_BOOLEAN)
            && ($item->status ?? 'published') === 'published';
        if (! $isPublic && ! $this->isAdmin($actor)) {
            return null;
        }

        return [
            'type' => 'content',
            'slug' => $slug,
            'title' => (string) ($item->title ?? '(untitled)'),
            'sub' => $collection.' · '.(string) ($item->status ?? 'published'),
            'url' => '/'.$collection.'/'.$itemSlug,
        ];
    }

    /**
     * The public `projects` collection as office-visible cards — the
     * site's real projects alongside studio work containers.
     *
     * @return array<int, array<string, mixed>>
     */
    private function siteProjects(): array
    {
        $out = [];
        foreach ($this->store->all('projects') as $p) {
            $public = filter_var($p->is_public ?? true, FILTER_VALIDATE_BOOLEAN)
                && ($p->status ?? 'published') === 'published';
            if (! $public) {
                continue;
            }
            $slug = (string) ($p->slug ?? '');
            if ($slug === '') {
                continue;
            }
            $out[] = [
                'slug' => $slug,
                'title' => (string) ($p->title ?? '(untitled)'),
                'excerpt' => (string) ($p->excerpt ?? ''),
                'projectType' => (string) ($p->projectType ?? ''),
                'url' => '/projects/'.$slug,
            ];
        }

        return $out;
    }

    /**
     * The public `events` collection as office-visible cards — the
     * site's real listings alongside studio planning events.
     * eventDate/startTime are normalized to the studio event form's
     * YYYY-MM-DD / HH:MM so "Track" can prefill directly.
     *
     * @return array<int, array<string, mixed>>
     */
    private function siteEvents(): array
    {
        $out = [];
        foreach ($this->store->all('events') as $e) {
            $public = filter_var($e->is_public ?? true, FILTER_VALIDATE_BOOLEAN)
                && ($e->status ?? 'published') === 'published';
            if (! $public) {
                continue;
            }
            $slug = (string) ($e->slug ?? '');
            if ($slug === '') {
                continue;
            }
            $startRaw = (string) ($e->startAt ?? $e->start_at ?? '');
            $dateRaw = (string) ($e->date ?? '');
            $ts = strtotime($startRaw !== '' ? $startRaw : $dateRaw);
            $venue = $e->venue ?? null;
            if (is_object($venue)) {
                $venue = get_object_vars($venue);
            }
            $out[] = [
                'slug' => $slug,
                'title' => (string) ($e->title ?? $e->name ?? '(untitled)'),
                'eventDate' => $ts === false ? '' : date('Y-m-d', $ts),
                'startTime' => $ts !== false && $startRaw !== ''
                    ? date('H:i', $ts) : '',
                'venue' => is_array($venue)
                    ? (string) ($venue['name'] ?? '') : (string) ($venue ?? ''),
                'location' => (string) ($e->location ?? ''),
                'eventType' => (string) ($e->eventType ?? ''),
                'ticketUrl' => (string) ($e->ticketUrl ?? ''),
                'url' => '/events/'.$slug,
            ];
        }
        usort($out, static fn ($a, $b) => strcmp(
            (string) $a['eventDate'], (string) $b['eventDate']));

        return $out;
    }

    private function linkSub(string $type, object $item): string
    {
        return match ($type) {
            'task' => ! empty($item->done) ? 'done' : 'open',
            'meeting' => (string) ($item->stage ?? 'planning')
                .(isset($item->scheduled_start) && $item->scheduled_start
                    ? ' · '.(string) $item->scheduled_start : ''),
            'event' => (string) ($item->event_date ?? '')
                .' · '.(string) ($item->stage ?? 'planning'),
            'doc' => (string) ($item->kind ?? 'doc')
                .' · '.(string) ($item->status ?? ''),
            default => 'note',
        };
    }

    /** @return array<string, mixed> */
    private static function projectOut(object $item): array
    {
        return [
            'slug' => (string) ($item->slug ?? ''),
            'title' => (string) ($item->title ?? ''),
            'body' => (string) ($item->body ?? ''),
            'stage' => (string) ($item->stage ?? 'active'),
            'series' => (string) ($item->series ?? ''),
            'due_date' => $item->due_date ?? null,
            'links' => array_values((array) ($item->links ?? [])),
            'owner' => (int) ($item->owner ?? 0),
            'updated_at' => (string) ($item->updated_at ?? ''),
            'created_at' => (string) ($item->created_at ?? ''),
        ];
    }
}
