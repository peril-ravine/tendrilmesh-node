<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Api;

use TendrilMesh\Node\Content\ContentStore;
use TendrilMesh\Node\Org\OrgTiers;

/**
 * Pencraft — group publishing workflow for editorial boards.
 *
 * Documents live in the `pencraft_docs` collection and move through
 * draft → in_review → approved → published. Publishing is print-gated:
 * approved docs go live automatically when their issue is locked, and
 * published docs are immutable (corrections are new retraction pieces).
 * Issues live in
 * `pencraft_issues` and hold an ordered list of document slugs —
 * the "what goes in this edition" assembly step before layout
 * (e.g. Canva) and print.
 *
 * Deliberately generic: any node can run an editorial board; the
 * BMH newspaper is the first consumer. The public face stays clean —
 * these endpoints are board-only; nothing here is exposed without
 * authentication.
 *
 * Routes (all require a bearer token):
 *   GET    /api/pencraft/board[?status&kind]        docs grouped by status
 *   GET    /api/pencraft/docs[?status&kind&q]
 *   POST   /api/pencraft/docs                      {title, kind?, body?, assigned_to?}
 *   GET    /api/pencraft/docs/{slug}
 *   PUT    /api/pencraft/docs/{slug}               edit fields (not status)
 *   DELETE /api/pencraft/docs/{slug}               author while draft, admin any
 *   POST   /api/pencraft/docs/{slug}/submit        draft → in_review (author|admin)
 *   POST   /api/pencraft/docs/{slug}/approve       in_review → approved (admin)
 *   POST   /api/pencraft/docs/{slug}/publish       approved → published (admin; issue must be locked)
 *   POST   /api/pencraft/docs/{slug}/request-changes  → draft + revision note (admin)
 *   POST   /api/pencraft/docs/{slug}/unapprove        approved → draft, optional note (author|admin)
 *   POST   /api/pencraft/docs/{slug}/notes            {note} → review comment (author|admin)
 *   GET    /api/pencraft/issues
 *   POST   /api/pencraft/issues                    {title, release_date?, submissions_due?, edition?, notes?}
 *   GET    /api/pencraft/issues/{slug}             issue + resolved items
 *   PUT    /api/pencraft/issues/{slug}             {title?, release_date?, submissions_due?, edition?, notes?, items?: [slugs], status?}
 *   GET    /api/pencraft/issues/{slug}/flatplan    page-layout document (or default)
 *   PUT    /api/pencraft/issues/{slug}/flatplan    replace flatplan {size, pages:[{id, frames:[…]}]}
 *   GET    /api/pencraft/flatplan-templates        saved layout templates
 *   POST   /api/pencraft/flatplan-templates        {name, flatplan} → save a template
 *   GET    /api/pencraft/flatplan-templates/{slug} template detail
 *   PUT    /api/pencraft/flatplan-templates/{slug} {name?, flatplan?}
 *   DELETE /api/pencraft/flatplan-templates/{slug}
 *   GET    /api/pencraft/brand-kits                named style presets
 *   POST   /api/pencraft/brand-kits                {name, color?, bg?, font?, size?, align?}
 *   GET    /api/pencraft/brand-kits/{slug}
 *   PUT    /api/pencraft/brand-kits/{slug}         update fields
 *   DELETE /api/pencraft/brand-kits/{slug}         (admin)
 *   DELETE /api/pencraft/issues/{slug}             (admin)
 *
 * Flatplan frames reference content, never duplicate it:
 *   {type:"doc", ref:"<doc-slug>"}   pencraft document (article, artwork, ad…)
 *   {type:"asset", ref:"/media/…"}   raw media URL
 *   {type:"text", text:"…", caption?}  free text block
 * Geometry is percentages of the page (x,y,w,h ∈ 0–100) so layouts are
 * resolution-independent; renderers map them to px at any size.
 */
final class PencraftApi
{
    use ApiResponses;

    private const DOC_STATUSES = ['draft', 'in_review', 'approved', 'published'];

    private const KINDS = ['article', 'artwork', 'letter', 'photo', 'column',
        'want_ad', 'crossword', 'doodle', 'retraction', 'other'];

    private const ISSUE_STATUSES = ['planning', 'assembling', 'locked', 'released'];

    private const DOCS = 'pencraft_docs';

    private const ISSUES = 'pencraft_issues';

    private const TEMPLATES = 'pencraft_flatplan_templates';

    private const BRAND_KITS = 'pencraft_brand_kits';

    private const TRANSITIONS = [
        'submit' => ['from' => 'draft', 'to' => 'in_review', 'roles' => ['author', 'admin']],
        'approve' => ['from' => 'in_review', 'to' => 'approved', 'roles' => ['admin', 'management']],
        'publish' => ['from' => 'approved', 'to' => 'published', 'roles' => ['admin', 'management']],
        'request-changes' => ['from' => 'in_review', 'to' => 'draft', 'roles' => ['admin', 'management']],
        'unapprove' => ['from' => 'approved', 'to' => 'draft', 'roles' => ['author', 'admin']],
    ];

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
        $rest = substr($path, strlen('/api/pencraft'));
        $rest = $rest === '' ? '/' : $rest;

        if ($actor === null) {
            return in_array($method, ['GET', 'POST', 'PUT', 'DELETE'], true) && $rest !== '/'
                ? ['status' => 401, 'body' => ['error' => 'Authentication required.']]
                : null;
        }

        return match (true) {
            $rest === '/board' && $method === 'GET' => $this->board($query),
            $rest === '/docs' && $method === 'GET' => $this->docs($query),
            $rest === '/docs' && $method === 'POST' => $this->createDoc($input, $actor),
            $rest === '/issues' && $method === 'GET' => $this->issues(),
            $rest === '/issues' && $method === 'POST' => $this->createIssue($input),
            preg_match('#^/docs/([a-z0-9][a-z0-9-]*)$#', $rest, $m) === 1 && $method === 'GET' => $this->doc($m[1]),
            preg_match('#^/docs/([a-z0-9][a-z0-9-]*)$#', $rest, $m) === 1 && $method === 'PUT' => $this->updateDoc($m[1], $input, $actor),
            preg_match('#^/docs/([a-z0-9][a-z0-9-]*)$#', $rest, $m) === 1 && $method === 'DELETE' => $this->deleteDoc($m[1], $actor),
            preg_match('#^/docs/([a-z0-9][a-z0-9-]*)/(submit|approve|publish|request-changes|unapprove)$#', $rest, $m) === 1 && $method === 'POST' => $this->transition($m[1], $m[2], $input, $actor),
            preg_match('#^/docs/([a-z0-9][a-z0-9-]*)/notes$#', $rest, $m) === 1 && $method === 'POST' => $this->addNote($m[1], $input, $actor),
            preg_match('#^/issues/([a-z0-9][a-z0-9-]*)$#', $rest, $m) === 1 && $method === 'GET' => $this->issue($m[1]),
            preg_match('#^/issues/([a-z0-9][a-z0-9-]*)$#', $rest, $m) === 1 && $method === 'PUT' => $this->updateIssue($m[1], $input, $actor),
            preg_match('#^/issues/([a-z0-9][a-z0-9-]*)/items$#', $rest, $m) === 1 && $method === 'POST' => $this->issueItemAdd($m[1], $input),
            preg_match('#^/issues/([a-z0-9][a-z0-9-]*)/items/([a-z0-9][a-z0-9-]*)$#', $rest, $m) === 1 && $method === 'DELETE' => $this->issueItemRemove($m[1], $m[2]),
            preg_match('#^/issues/([a-z0-9][a-z0-9-]*)/flatplan$#', $rest, $m) === 1 && $method === 'GET' => $this->flatplan($m[1]),
            preg_match('#^/issues/([a-z0-9][a-z0-9-]*)/flatplan$#', $rest, $m) === 1 && $method === 'PUT' => $this->saveFlatplan($m[1], $input),
            $rest === '/flatplan-templates' && $method === 'GET' => $this->flatplanTemplates(),
            $rest === '/flatplan-templates' && $method === 'POST' => $this->createFlatplanTemplate($input),
            preg_match('#^/flatplan-templates/([a-z0-9][a-z0-9-]*)$#', $rest, $m) === 1 && $method === 'GET' => $this->flatplanTemplate($m[1]),
            preg_match('#^/flatplan-templates/([a-z0-9][a-z0-9-]*)$#', $rest, $m) === 1 && $method === 'PUT' => $this->updateFlatplanTemplate($m[1], $input),
            preg_match('#^/flatplan-templates/([a-z0-9][a-z0-9-]*)$#', $rest, $m) === 1 && $method === 'DELETE' => $this->deleteFlatplanTemplate($m[1], $actor),
            $rest === '/brand-kits' && $method === 'GET' => $this->brandKits(),
            $rest === '/brand-kits' && $method === 'POST' => $this->createBrandKit($input),
            preg_match('#^/brand-kits/([a-z0-9][a-z0-9-]*)$#', $rest, $m) === 1 && $method === 'GET' => $this->brandKit($m[1]),
            preg_match('#^/brand-kits/([a-z0-9][a-z0-9-]*)$#', $rest, $m) === 1 && $method === 'PUT' => $this->updateBrandKit($m[1], $input),
            preg_match('#^/brand-kits/([a-z0-9][a-z0-9-]*)$#', $rest, $m) === 1 && $method === 'DELETE' => $this->deleteBrandKit($m[1], $actor),
            preg_match('#^/issues/([a-z0-9][a-z0-9-]*)$#', $rest, $m) === 1 && $method === 'DELETE' => $this->deleteIssue($m[1], $actor),
            default => null,
        };
    }

    /** @return array<int, stdClass> */
    private function docsFiltered(array $query): array
    {
        $statuses = array_filter(array_map('trim', explode(',', (string) ($query['status'] ?? ''))));
        $kind = (string) ($query['kind'] ?? '');
        $q = strtolower(trim((string) ($query['q'] ?? '')));

        $docs = $this->store->all(self::DOCS);

        return array_values(array_filter($docs, function ($d) use ($statuses, $kind, $q) {
            if ($statuses !== [] && ! in_array($d->status ?? '', $statuses, true)) {
                return false;
            }
            if ($kind !== '' && ($d->kind ?? 'other') !== $kind) {
                return false;
            }
            if ($q !== '') {
                $hay = strtolower(($d->title ?? '').' '.($d->body ?? ''));
                if (! str_contains($hay, $q)) {
                    return false;
                }
            }

            return true;
        }));
    }

    private function board(array $query): array
    {
        $groups = array_fill_keys(self::DOC_STATUSES, []);
        foreach ($this->docsFiltered($query) as $doc) {
            $status = (string) ($doc->status ?? 'draft');
            if (isset($groups[$status])) {
                $groups[$status][] = $doc;
            }
        }

        return $this->ok($groups + ['statuses' => self::DOC_STATUSES, 'kinds' => self::KINDS]);
    }

    private function docs(array $query): array
    {
        return $this->ok(['docs' => $this->docsFiltered($query)]);
    }

    private function doc(string $slug): array
    {
        $doc = $this->store->find(self::DOCS, $slug);
        if ($doc === null) {
            return $this->err('Not found.', 404);
        }

        return $this->ok(['doc' => $doc]);
    }

    private function createDoc(array $input, array $actor): array
    {
        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '') {
            return $this->err('title is required.');
        }

        $kind = (string) ($input['kind'] ?? 'article');
        if (! in_array($kind, self::KINDS, true)) {
            $kind = 'other';
        }

        $body = (string) ($input['body'] ?? '');
        $item = [
            'title' => $title,
            'kind' => $kind,
            'body' => $body,
            'word_count' => str_word_count(strip_tags($body)),
            'status' => 'draft',
            'assigned_to' => trim((string) ($input['assigned_to'] ?? '')),
            'tags' => self::cleanTags($input['tags'] ?? []),
            'media' => self::cleanStringList($input['media'] ?? [], 20, 500),
            'revision_notes' => [],
            'by' => (int) ($actor['user_id'] ?? 0),
            'by_name' => (string) ($actor['name'] ?? ''),
        ];

        $slug = $this->store->upsert(self::DOCS, $item);
        $doc = $this->store->find(self::DOCS, $slug);

        return $this->ok(['doc' => $doc], 201);
    }

    private function updateDoc(string $slug, array $input, array $actor): array
    {
        $doc = $this->store->find(self::DOCS, $slug);
        if ($doc === null) {
            return $this->err('Not found.', 404);
        }

        // Published documents are immutable — corrections go out as a
        // new retraction article, never an edit to print.
        if (($doc->status ?? '') === 'published') {
            return $this->err(
                'Published documents cannot be edited — file a retraction instead.',
                409
            );
        }

        $data = json_decode(json_encode($doc), true);
        if (! is_array($data)) {
            return $this->err('Corrupt document.', 500);
        }

        foreach (['title', 'kind', 'body', 'assigned_to'] as $field) {
            if (array_key_exists($field, $input)) {
                $data[$field] = is_string($input[$field]) ? trim($input[$field]) : $input[$field];
            }
        }
        if (isset($input['kind']) && ! in_array($data['kind'], self::KINDS, true)) {
            $data['kind'] = 'other';
        }
        if (array_key_exists('body', $input)) {
            $data['word_count'] = str_word_count(strip_tags((string) $data['body']));
        }
        if (array_key_exists('tags', $input)) {
            $data['tags'] = self::cleanTags($input['tags']);
        }
        if (array_key_exists('media', $input)) {
            $data['media'] = self::cleanStringList($input['media'], 20, 500);
        }
        // Status is workflow-owned — edits never move a document.
        $data['status'] = $doc->status ?? 'draft';

        $newSlug = $this->store->upsert(self::DOCS, $data, $slug);

        return $this->ok(['doc' => $this->store->find(self::DOCS, $newSlug)]);
    }

    // Normalize a list of strings (media URLs etc): trimmed, deduped,
    // capped by count and length. Accepts array or comma string.
    private static function cleanStringList(mixed $raw, int $maxItems, int $maxLen): array
    {
        $list = is_string($raw) ? explode(',', $raw) : (is_array($raw) ? $raw : []);
        $out = [];
        foreach ($list as $t) {
            $t = trim((string) $t);
            if ($t === '' || mb_strlen($t) > $maxLen) {
                continue;
            }
            if (! in_array($t, $out, true)) {
                $out[] = $t;
            }
            if (count($out) >= $maxItems) {
                break;
            }
        }

        return $out;
    }

    // / Normalize tags from either a comma-separated string or an array:
    // / trimmed, deduped, capped at 12 × 40 chars.
    private static function cleanTags(mixed $raw): array
    {
        $list = is_string($raw) ? explode(',', $raw) : (is_array($raw) ? $raw : []);
        $out = [];
        foreach ($list as $t) {
            $t = trim((string) $t);
            if ($t === '' || mb_strlen($t) > 40) {
                continue;
            }
            if (! in_array($t, $out, true)) {
                $out[] = $t;
            }
            if (count($out) >= 12) {
                break;
            }
        }

        return $out;
    }

    private function deleteDoc(string $slug, array $actor): array
    {
        $doc = $this->store->find(self::DOCS, $slug);
        if ($doc === null) {
            return $this->err('Not found.', 404);
        }

        $author = (int) ($doc->by ?? 0);
        $mine = $author !== 0 && $author === (int) ($actor['user_id'] ?? 0);
        if (! $this->isAdmin($actor) && ! ($mine && ($doc->status ?? '') === 'draft')) {
            return $this->err('Only the author (while drafting) or an admin can delete.', 403);
        }

        $this->store->delete(self::DOCS, $slug);

        return $this->ok(['ok' => true]);
    }

    private function transition(string $slug, string $action, array $input, array $actor): array
    {
        $rule = self::TRANSITIONS[$action] ?? null;
        if ($rule === null) {
            return $this->err('Unknown action.', 404);
        }

        $doc = $this->store->find(self::DOCS, $slug);
        if ($doc === null) {
            return $this->err('Not found.', 404);
        }

        $status = (string) ($doc->status ?? 'draft');
        if ($status !== $rule['from']) {
            return $this->err("Cannot {$action} from status '{$status}'.", 409);
        }

        $allowed = false;
        foreach ($rule['roles'] as $role) {
            if ($role === 'admin' && $this->isAdmin($actor)) {
                $allowed = true;
            }
            if ($role === 'management' && $this->orgTierAtLeast($actor, OrgTiers::MANAGEMENT)) {
                $allowed = true;
            }
            if ($role === 'author' && (int) ($doc->by ?? 0) === (int) ($actor['user_id'] ?? 0)) {
                $allowed = true;
            }
        }
        if (! $allowed) {
            return $this->err('Not permitted for your role.', 403);
        }

        // Publish is print-gated: a document only goes live when the
        // issue containing it is locked (sent to the printer). Locking
        // the issue auto-publishes its approved docs; this manual path
        // exists for stragglers added after the lock.
        if ($action === 'publish') {
            $issue = $this->issueContaining($slug);
            $istatus = $issue === null ? '' : (string) ($issue->status ?? '');
            if (! in_array($istatus, ['locked', 'released'], true)) {
                return $this->err(
                    'Documents publish when their issue is locked — '
                    .'slot it into the issue or place it on the flatplan, then lock.',
                    409
                );
            }
        }

        $data = json_decode(json_encode($doc), true);
        if (! is_array($data)) {
            return $this->err('Corrupt document.', 500);
        }

        $data['status'] = $rule['to'];
        if ($action === 'approve') {
            $data['reviewed_by'] = (string) ($actor['name'] ?? '');
            $data['reviewed_at'] = gmdate('c');
        }
        if ($action === 'request-changes' || $action === 'unapprove') {
            $note = trim((string) ($input['note'] ?? ''));
            // request-changes always records a note; unapprove only when
            // the caller explains why it went back.
            if ($note !== '' || $action === 'request-changes') {
                $notes = is_array($data['revision_notes'] ?? null) ? $data['revision_notes'] : [];
                $notes[] = [
                    'at' => gmdate('c'),
                    'by' => (string) ($actor['name'] ?? ''),
                    'kind' => 'changes',
                    'note' => $note !== ''
                        ? $note
                        : ($action === 'unapprove' ? 'Returned to draft' : 'Changes requested'),
                ];
                $data['revision_notes'] = $notes;
            }
        }

        $this->store->upsert(self::DOCS, $data, $slug);

        return $this->ok(['doc' => $this->store->find(self::DOCS, $slug)]);
    }

    // / Standalone review comment — doesn't move the doc through the
    // / pipeline. Author or admin; notes accumulate on revision_notes.
    private function addNote(string $slug, array $input, array $actor): array
    {
        $doc = $this->store->find(self::DOCS, $slug);
        if ($doc === null) {
            return $this->err('Not found.', 404);
        }

        $isAuthor = (int) ($doc->by ?? 0) === (int) ($actor['user_id'] ?? 0);
        if (! $isAuthor && ! $this->isAdmin($actor)) {
            return $this->err('Not permitted for your role.', 403);
        }

        $note = trim((string) ($input['note'] ?? ''));
        if ($note === '') {
            return $this->err('note is required.');
        }
        if (mb_strlen($note) > 2000) {
            return $this->err('note is too long (2000 chars max).');
        }

        $data = json_decode(json_encode($doc), true);
        if (! is_array($data)) {
            return $this->err('Corrupt document.', 500);
        }
        $notes = is_array($data['revision_notes'] ?? null) ? $data['revision_notes'] : [];
        $notes[] = [
            'at' => gmdate('c'),
            'by' => (string) ($actor['name'] ?? ''),
            'kind' => 'comment',
            'note' => $note,
        ];
        $data['revision_notes'] = $notes;

        $this->store->upsert(self::DOCS, $data, $slug);

        return $this->ok(['doc' => $this->store->find(self::DOCS, $slug)], 201);
    }

    private function createIssue(array $input): array
    {
        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '') {
            return $this->err('title is required.');
        }

        $item = [
            'title' => $title,
            'release_date' => trim((string) ($input['release_date'] ?? '')),
            'submissions_due' => trim((string) ($input['submissions_due'] ?? '')),
            'edition' => trim((string) ($input['edition'] ?? '')),
            'notes' => trim((string) ($input['notes'] ?? '')),
            'items' => [],
            'status' => 'planning',
        ];

        $slug = $this->store->upsert(self::ISSUES, $item);

        return $this->ok(['issue' => $this->store->find(self::ISSUES, $slug)], 201);
    }

    private function issues(): array
    {
        // Picker candidates: approved docs not already slotted into an
        // issue — published pieces are already live and can't be re-slotted.
        $candidates = $this->docsFiltered(['status' => 'approved']);

        $out = [];
        foreach ($this->store->all(self::ISSUES) as $issue) {
            $data = json_decode(json_encode($issue), true);
            if (! is_array($data)) {
                continue;
            }
            $data['resolved'] = $this->resolveItems($data, (string) ($issue->slug ?? ''));
            $inIssue = array_map('strval', (array) ($data['items'] ?? []));
            $data['available'] = array_values(array_map(
                fn ($d) => (object) ['slug' => $d->slug ?? '', 'title' => $d->title ?? '', 'kind' => $d->kind ?? 'other'],
                array_filter($candidates, fn ($d) => ! in_array((string) ($d->slug ?? ''), $inIssue, true))
            ));
            $out[] = (object) $data;
        }

        return $this->ok(['issues' => $out]);
    }

    /**
     * Ordered doc objects for an issue's slug list. Each entry carries
     * `issue_slug` so nested template loops can still address the
     * parent issue (the renderer has no ../ scope operator).
     *
     * @param  array<string, mixed>  $issueData
     * @return array<int, object>
     */
    private function resolveItems(array $issueData, string $issueSlug): array
    {
        $resolved = [];
        foreach ((array) ($issueData['items'] ?? []) as $docSlug) {
            $doc = $this->store->find(self::DOCS, (string) $docSlug);
            if ($doc === null) {
                continue;
            }
            $entry = json_decode(json_encode($doc), true);
            if (is_array($entry)) {
                $entry['issue_slug'] = $issueSlug;
                $resolved[] = (object) $entry;
            }
        }

        return $resolved;
    }

    private function issue(string $slug): array
    {
        $issue = $this->store->find(self::ISSUES, $slug);
        if ($issue === null) {
            return $this->err('Not found.', 404);
        }

        $data = json_decode(json_encode($issue), true);
        $data['resolved'] = $this->resolveItems($data, $slug);
        $data['available'] = $this->availableDocs($data);

        return $this->ok(['issue' => (object) $data]);
    }

    /**
     * Approved docs not already in the issue's items — the assembly
     * picker's candidate list. Published docs are excluded: they're
     * already live and can't be slotted into a new issue.
     *
     * @param  array<string, mixed>  $issueData
     * @return array<int, object>
     */
    private function availableDocs(array $issueData): array
    {
        $candidates = $this->docsFiltered(['status' => 'approved']);
        $inIssue = array_map('strval', (array) ($issueData['items'] ?? []));

        return array_values(array_map(
            fn ($d) => (object) ['slug' => $d->slug ?? '', 'title' => $d->title ?? '', 'kind' => $d->kind ?? 'other'],
            array_filter($candidates, fn ($d) => ! in_array((string) ($d->slug ?? ''), $inIssue, true))
        ));
    }

    private function issueItemAdd(string $slug, array $input): array
    {
        $issue = $this->store->find(self::ISSUES, $slug);
        if ($issue === null) {
            return $this->err('Not found.', 404);
        }
        $docSlug = trim((string) ($input['doc'] ?? ''));
        $doc = $docSlug === '' ? null : $this->store->find(self::DOCS, $docSlug);
        if ($doc === null) {
            return $this->err('doc must name an existing pencraft document.', 422);
        }
        if (($doc->status ?? '') === 'published') {
            return $this->err('Published documents cannot be added to an issue.', 409);
        }

        $data = json_decode(json_encode($issue), true);
        $items = array_values(array_unique(array_merge(
            (array) ($data['items'] ?? []), [$docSlug]
        )));
        $data['items'] = $items;
        $this->store->upsert(self::ISSUES, $data, $slug);

        return $this->ok(['issue' => $this->store->find(self::ISSUES, $slug)]);
    }

    private function issueItemRemove(string $slug, string $docSlug): array
    {
        $issue = $this->store->find(self::ISSUES, $slug);
        if ($issue === null) {
            return $this->err('Not found.', 404);
        }

        $data = json_decode(json_encode($issue), true);
        $data['items'] = array_values(array_filter(
            (array) ($data['items'] ?? []),
            fn ($s) => (string) $s !== $docSlug
        ));
        $this->store->upsert(self::ISSUES, $data, $slug);

        return $this->ok(['issue' => $this->store->find(self::ISSUES, $slug)]);
    }

    /** Default shape for an issue that has no flatplan yet — BMH's
     *  17″×23″ fold sheet (two 8.5×11 pages per side). */
    private const FLATPLAN_DEFAULT = [
        'size' => 'bmh_fold',
        'sheet' => ['w' => 17.0, 'h' => 23.0, 'unit' => 'in', 'label' => 'BMH fold'],
        'pages' => [],
    ];

    private const FLATPLAN_FRAME_TYPES = ['doc', 'asset', 'text', 'shape'];

    private function flatplan(string $slug): array
    {
        $issue = $this->store->find(self::ISSUES, $slug);
        if ($issue === null) {
            return $this->err('Not found.', 404);
        }

        return $this->ok(['flatplan' => $this->flatplanData($issue)]);
    }

    private function saveFlatplan(string $slug, array $input): array
    {
        $issue = $this->store->find(self::ISSUES, $slug);
        if ($issue === null) {
            return $this->err('Not found.', 404);
        }

        $clean = $this->flatplanValidate($input);
        if (isset($clean['error'])) {
            return $this->err($clean['error'], 422);
        }

        $data = json_decode(json_encode($issue), true);
        $data['flatplan'] = $clean['data'];
        $this->store->upsert(self::ISSUES, $data, $slug);

        return $this->ok(['flatplan' => $clean['data']]);
    }

    /** @return array<string, mixed> */
    private function flatplanData(object $issue): array
    {
        $fp = json_decode(json_encode($issue->flatplan ?? null), true);

        return is_array($fp) ? $fp : self::FLATPLAN_DEFAULT;
    }

    /** @return array{status: int, body: mixed} */
    private function flatplanTemplates(): array
    {
        $out = [];
        foreach ($this->store->all(self::TEMPLATES) as $t) {
            $out[] = [
                'slug' => (string) ($t->slug ?? ''),
                'name' => (string) ($t->name ?? ''),
                'flatplan' => is_array($t->flatplan ?? null) ? $t->flatplan : null,
                'updated_at' => $t->updated_at ?? null,
            ];
        }

        return $this->ok(['templates' => $out]);
    }

    private function flatplanTemplate(string $slug): array
    {
        $t = $this->store->find(self::TEMPLATES, $slug);
        if ($t === null) {
            return $this->err('Not found.', 404);
        }

        return $this->ok(['template' => $t]);
    }

    private function createFlatplanTemplate(array $input): array
    {
        $name = mb_substr(trim((string) ($input['name'] ?? '')), 0, 80);
        if ($name === '') {
            return $this->err('name is required.');
        }
        $clean = $this->flatplanValidate((array) ($input['flatplan'] ?? []));
        if (isset($clean['error'])) {
            return $this->err($clean['error'], 422);
        }

        $slug = $this->store->upsert(self::TEMPLATES, [
            'name' => $name,
            'flatplan' => $clean['data'],
        ]);

        return $this->ok(['template' => $this->store->find(self::TEMPLATES, $slug)], 201);
    }

    private function updateFlatplanTemplate(string $slug, array $input): array
    {
        $t = $this->store->find(self::TEMPLATES, $slug);
        if ($t === null) {
            return $this->err('Not found.', 404);
        }
        $data = json_decode(json_encode($t), true);

        if (isset($input['name'])) {
            $name = mb_substr(trim((string) $input['name']), 0, 80);
            if ($name === '') {
                return $this->err('name cannot be empty.');
            }
            $data['name'] = $name;
        }
        if (isset($input['flatplan'])) {
            $clean = $this->flatplanValidate((array) $input['flatplan']);
            if (isset($clean['error'])) {
                return $this->err($clean['error'], 422);
            }
            $data['flatplan'] = $clean['data'];
        }

        $this->store->upsert(self::TEMPLATES, $data, $slug);

        return $this->ok(['template' => $this->store->find(self::TEMPLATES, $slug)]);
    }

    private function deleteFlatplanTemplate(string $slug, array $actor): array
    {
        if (($actor['role'] ?? '') !== 'admin') {
            return $this->err('Admin only.', 403);
        }
        if (! $this->store->delete(self::TEMPLATES, $slug)) {
            return $this->err('Not found.', 404);
        }

        return $this->ok(['deleted' => true]);
    }

    /** @return array{status: int, body: mixed} */
    private function brandKits(): array
    {
        $out = [];
        foreach ($this->store->all(self::BRAND_KITS) as $k) {
            $out[] = [
                'slug' => (string) ($k->slug ?? ''),
                'name' => (string) ($k->name ?? ''),
                'style' => is_array($k->style ?? null) ? $k->style : new \stdClass,
                'updated_at' => $k->updated_at ?? null,
            ];
        }

        return $this->ok(['brand_kits' => $out]);
    }

    private function brandKit(string $slug): array
    {
        $k = $this->store->find(self::BRAND_KITS, $slug);
        if ($k === null) {
            return $this->err('Not found.', 404);
        }

        return $this->ok(['brand_kit' => $k]);
    }

    /**
     * Brand-kit style fields mirror the flatplan frame style keys.
     *
     * @return array{error?: string, style?: array<string, mixed>}
     */
    private function brandKitStyle(array $input): array
    {
        $style = [];
        foreach (['color', 'bg', 'font'] as $k) {
            $v = trim((string) ($input[$k] ?? ''));
            if ($v === '') {
                continue;
            }
            if (mb_strlen($v) > 80) {
                return ['error' => "style.$k too long (max 80)"];
            }
            if (in_array($k, ['color', 'bg'], true)
                && preg_match('/^#[0-9a-fA-F]{3,8}$|^[a-zA-Z]{3,20}$|^(rgb|hsl)a?\([^)]{1,60}\)$/', $v) !== 1) {
                return ['error' => "style.$k must be a CSS color"];
            }
            $style[$k] = $v;
        }
        if (isset($input['size']) && is_numeric($input['size'])) {
            $style['size'] = max(4.0, min(200.0, (float) $input['size']));
        }
        if (isset($input['align'])) {
            if (! in_array($input['align'], ['left', 'center', 'right', 'justify'], true)) {
                return ['error' => 'style.align must be left, center, right or justify'];
            }
            $style['align'] = $input['align'];
        }

        return ['style' => $style];
    }

    private function createBrandKit(array $input): array
    {
        $name = mb_substr(trim((string) ($input['name'] ?? '')), 0, 80);
        if ($name === '') {
            return $this->err('name is required.');
        }
        $clean = $this->brandKitStyle((array) ($input['style'] ?? []));
        if (isset($clean['error'])) {
            return $this->err($clean['error'], 422);
        }

        $slug = $this->store->upsert(self::BRAND_KITS, [
            'name' => $name,
            'style' => (object) $clean['style'],
        ]);

        return $this->ok(['brand_kit' => $this->store->find(self::BRAND_KITS, $slug)], 201);
    }

    private function updateBrandKit(string $slug, array $input): array
    {
        $k = $this->store->find(self::BRAND_KITS, $slug);
        if ($k === null) {
            return $this->err('Not found.', 404);
        }
        $data = json_decode(json_encode($k), true);

        if (isset($input['name'])) {
            $name = mb_substr(trim((string) $input['name']), 0, 80);
            if ($name === '') {
                return $this->err('name cannot be empty.');
            }
            $data['name'] = $name;
        }
        if (isset($input['style'])) {
            $clean = $this->brandKitStyle((array) $input['style']);
            if (isset($clean['error'])) {
                return $this->err($clean['error'], 422);
            }
            $data['style'] = (object) $clean['style'];
        }

        $this->store->upsert(self::BRAND_KITS, $data, $slug);

        return $this->ok(['brand_kit' => $this->store->find(self::BRAND_KITS, $slug)]);
    }

    private function deleteBrandKit(string $slug, array $actor): array
    {
        if (($actor['role'] ?? '') !== 'admin') {
            return $this->err('Admin only.', 403);
        }
        if (! $this->store->delete(self::BRAND_KITS, $slug)) {
            return $this->err('Not found.', 404);
        }

        return $this->ok(['deleted' => true]);
    }

    /**
     * Validate + normalize a flatplan document. Frames are whitelisted
     * to {id,type,ref,x,y,w,h,caption,text,columns,from,to,color,bg,font,size,align}; geometry is page-percent.
     *
     * @return array{error?: string, data?: array<string, mixed>}
     */
    private function flatplanValidate(array $input): array
    {
        $size = mb_substr(trim((string) ($input['size'] ?? 'bmh_fold')), 0, 20);
        if ($size === '') {
            $size = 'bmh_fold';
        }

        // Optional physical sheet descriptor — {w,h,unit,label} in any
        // supported unit; renderers convert to inches/px as needed.
        $sheet = null;
        if (isset($input['sheet'])) {
            if (! is_array($input['sheet'])) {
                return ['error' => 'sheet must be an object {w,h,unit,label}'];
            }
            $w = $input['sheet']['w'] ?? null;
            $h = $input['sheet']['h'] ?? null;
            if (! is_numeric($w) || ! is_numeric($h)
                || (float) $w <= 0 || (float) $h <= 0
                || (float) $w > 2000 || (float) $h > 2000) {
                return ['error' => 'sheet w/h must be numbers in 0–2000'];
            }
            $unit = (string) ($input['sheet']['unit'] ?? 'in');
            if (! in_array($unit, ['in', 'mm', 'cm', 'pt', 'px'], true)) {
                $unit = 'in';
            }
            $sheet = [
                'w' => (float) $w,
                'h' => (float) $h,
                'unit' => $unit,
                'label' => mb_substr(trim((string) ($input['sheet']['label'] ?? '')), 0, 60),
            ];
        }

        $pagesIn = (array) ($input['pages'] ?? []);
        if (count($pagesIn) > 100) {
            return ['error' => 'too many pages (max 100)'];
        }

        $pages = [];
        $pageIds = [];
        $totalFrames = 0;
        $totalText = 0;
        foreach ($pagesIn as $pi => $p) {
            if (! is_array($p)) {
                continue;
            }
            $pageId = mb_substr(trim((string) ($p['id'] ?? '')), 0, 40) ?: 'p'.($pi + 1);
            if (isset($pageIds[$pageId])) {
                return ['error' => "duplicate page id '$pageId'"];
            }
            $pageIds[$pageId] = true;
            $framesIn = (array) ($p['frames'] ?? []);
            if (count($framesIn) > 100) {
                return ['error' => 'too many frames on a page (max 100)'];
            }
            $frames = [];
            $frameIds = [];
            foreach ($framesIn as $fi => $f) {
                if (! is_array($f)) {
                    continue;
                }
                $frameId = mb_substr(trim((string) ($f['id'] ?? '')), 0, 40) ?: 'f'.($fi + 1);
                if (isset($frameIds[$frameId])) {
                    return ['error' => "duplicate frame id '$frameId' on page '$pageId'"];
                }
                $frameIds[$frameId] = true;
                $type = (string) ($f['type'] ?? 'doc');
                if (! in_array($type, self::FLATPLAN_FRAME_TYPES, true)) {
                    return ['error' => 'frame type must be one of: '.implode(', ', self::FLATPLAN_FRAME_TYPES)];
                }
                $geo = [];
                foreach (['x', 'y', 'w', 'h'] as $k) {
                    $v = $f[$k] ?? null;
                    if (! is_numeric($v)) {
                        return ['error' => "frame $k must be a number (page percent)"];
                    }
                    $geo[$k] = (float) $v;
                }
                // Frames may bleed past the sheet edge (print bleed) but
                // not absurdly — keeps the document renderable.
                if ($geo['x'] < -25 || $geo['x'] > 125 || $geo['y'] < -25 || $geo['y'] > 125
                    || $geo['w'] <= 0 || $geo['h'] <= 0 || $geo['w'] > 150 || $geo['h'] > 150) {
                    return ['error' => 'frame geometry out of range (x/y -25–125, w/h 0–150 percent)'];
                }
                $frame = [
                    'id' => $frameId,
                    'type' => $type,
                    'x' => $geo['x'],
                    'y' => $geo['y'],
                    'w' => $geo['w'],
                    'h' => $geo['h'],
                ];
                if ($type === 'shape') {
                    $kind = (string) ($f['shape'] ?? 'rect');
                    if (! in_array($kind, ['rect', 'ellipse'], true)) {
                        return ['error' => 'shape must be rect or ellipse'];
                    }
                    $frame['shape'] = $kind;
                }
                if (! in_array($type, ['text', 'shape'], true)) {
                    $ref = trim((string) ($f['ref'] ?? ''));
                    if ($ref === '' || mb_strlen($ref) > 500) {
                        return ['error' => 'doc/asset frames require a ref (≤500 chars)'];
                    }
                    $frame['ref'] = $ref;
                }
                foreach (['caption', 'text'] as $k) {
                    $v = trim((string) ($f[$k] ?? ''));
                    if ($v !== '') {
                        $frame[$k] = mb_substr($v, 0, 4000);
                        $totalText += mb_strlen($v);
                    }
                }
                // Optional column count for doc frames (text flow).
                if (isset($f['columns']) && is_numeric($f['columns'])) {
                    $frame['columns'] = max(1, min(6, (int) $f['columns']));
                }
                // Optional top-level block range for doc frames —
                // manual text continuation across frames.
                foreach (['from', 'to'] as $k) {
                    if (isset($f[$k]) && is_numeric($f[$k])) {
                        $frame[$k] = max(0, (int) $f[$k]);
                    }
                }
                // Optional styling — bg tints the cell; color/font/size/
                // align style text content (doc titles + bodies too).
                foreach (['color', 'bg', 'font'] as $k) {
                    $v = trim((string) ($f[$k] ?? ''));
                    if ($v === '') {
                        continue;
                    }
                    if (mb_strlen($v) > 80) {
                        return ['error' => "frame $k too long (max 80)"];
                    }
                    if (in_array($k, ['color', 'bg'], true)
                        && preg_match('/^#[0-9a-fA-F]{3,8}$|^[a-zA-Z]{3,20}$|^(rgb|hsl)a?\([^)]{1,60}\)$/', $v) !== 1) {
                        return ['error' => "frame $k must be a CSS color"];
                    }
                    // font is injected into style.cssText — restrict to
                    // font-family characters so it can't smuggle other
                    // CSS declarations (no ; : { } ( ) < >).
                    if ($k === 'font'
                        && preg_match('/^[a-zA-Z0-9 ,.\'"_\-]+$/', $v) !== 1) {
                        return ['error' => 'frame font may only contain font-family characters'];
                    }
                    $frame[$k] = $v;
                }
                if (isset($f['size']) && is_numeric($f['size'])) {
                    $frame['size'] = max(4.0, min(200.0, (float) $f['size']));
                }
                // Optional group id — frames sharing it move together.
                $grp = trim((string) ($f['group'] ?? ''));
                if ($grp !== '') {
                    $frame['group'] = mb_substr($grp, 0, 40);
                }
                if (isset($f['align'])) {
                    if (! in_array($f['align'], ['left', 'center', 'right', 'justify'], true)) {
                        return ['error' => 'frame align must be left, center, right or justify'];
                    }
                    $frame['align'] = $f['align'];
                }
                // Opt-in headline — the renderer prints the doc title
                // above the body only when the frame asks for it.
                if (($f['headline'] ?? null) === true) {
                    $frame['headline'] = true;
                }
                $frames[] = $frame;
                $totalFrames++;
                if ($totalFrames > 500 || $totalText > 200000) {
                    return ['error' => 'flatplan too large (max 500 frames / 200k chars of text)'];
                }
            }
            $pages[] = [
                'id' => $pageId,
                'frames' => $frames,
            ];
        }

        $data = ['size' => $size, 'pages' => $pages];
        if ($sheet !== null) {
            $data['sheet'] = $sheet;
        }

        return ['data' => $data];
    }

    private function updateIssue(string $slug, array $input, array $actor): array
    {
        $issue = $this->store->find(self::ISSUES, $slug);
        if ($issue === null) {
            return $this->err('Not found.', 404);
        }

        $data = json_decode(json_encode($issue), true);
        if (! is_array($data)) {
            return $this->err('Corrupt issue.', 500);
        }

        foreach (['title', 'release_date', 'submissions_due', 'edition', 'notes'] as $field) {
            if (array_key_exists($field, $input)) {
                $data[$field] = is_string($input[$field]) ? trim($input[$field]) : $input[$field];
            }
        }
        if (isset($input['status']) && in_array($input['status'], self::ISSUE_STATUSES, true)) {
            $data['status'] = $input['status'];
        }
        if (array_key_exists('items', $input)) {
            // Ordered slug list — accepts an array or a comma-separated
            // string (the dashboard template edits it as text).
            $raw = $input['items'];
            $slugs = is_array($raw) ? $raw : explode(',', (string) $raw);
            $data['items'] = array_values(array_unique(array_filter(array_map(
                fn ($s) => trim((string) $s), $slugs
            ))));
            foreach ($data['items'] as $itemSlug) {
                $itemDoc = $this->store->find(self::DOCS, (string) $itemSlug);
                if ($itemDoc !== null && ($itemDoc->status ?? '') === 'published') {
                    return $this->err("'{$itemSlug}' is already published and can't be added to an issue.", 409);
                }
            }
        }

        // Locking sends the issue to print and auto-publishes its
        // approved docs; releasing un-sends it. Both are org-tier
        // gated (Management+) — planning edits stay open to members.
        $newStatus = $data['status'] ?? null;
        if (in_array($newStatus, ['locked', 'released'], true)
            && ($issue->status ?? '') !== $newStatus
            && ! $this->orgTierAtLeast($actor, OrgTiers::MANAGEMENT)) {
            return $this->err(
                'Locking or releasing an issue requires the Management org tier.', 403);
        }

        // Locking an issue is the print moment: every approved document
        // in it — slotted into items or placed on the flatplan — goes
        // live as 'published' in one pass.
        $wasLocked = ($issue->status ?? '') === 'locked';
        if (isset($input['status']) && $data['status'] === 'locked' && ! $wasLocked) {
            foreach ($this->issueDocSlugs($issue, (array) ($data['items'] ?? [])) as $docSlug) {
                $docItem = $this->store->find(self::DOCS, (string) $docSlug);
                if ($docItem !== null && ($docItem->status ?? '') === 'approved') {
                    $dd = json_decode(json_encode($docItem), true);
                    if (is_array($dd)) {
                        $dd['status'] = 'published';
                        $this->store->upsert(self::DOCS, $dd, (string) $docSlug);
                    }
                }
            }
        }

        $this->store->upsert(self::ISSUES, $data, $slug);

        return $this->ok(['issue' => $this->store->find(self::ISSUES, $slug)]);
    }

    /** First issue containing the doc — via items or a flatplan doc frame. */
    private function issueContaining(string $docSlug): ?object
    {
        foreach ($this->store->all(self::ISSUES) as $issue) {
            if (in_array(
                $docSlug,
                $this->issueDocSlugs($issue, (array) ($issue->items ?? [])),
                true
            )) {
                return $issue;
            }
        }

        return null;
    }

    /**
     * Doc slugs an issue publishes: the ordered items list plus every
     * doc frame placed on its flatplan.
     *
     * @return list<string>
     */
    private function issueDocSlugs(object $issue, array $items): array
    {
        $slugs = array_map('strval', $items);
        $fp = json_decode(json_encode($issue->flatplan ?? null), true);
        foreach ((array) ($fp['pages'] ?? []) as $page) {
            foreach ((array) ($page['frames'] ?? []) as $f) {
                if (! is_array($f)) {
                    continue;
                }
                if (($f['type'] ?? '') === 'doc') {
                    $ref = trim((string) ($f['ref'] ?? ''));
                    if ($ref !== '') {
                        $slugs[] = $ref;
                    }
                }
            }
        }

        return array_values(array_unique($slugs));
    }

    private function deleteIssue(string $slug, array $actor): array
    {
        if (! $this->isAdmin($actor)) {
            return $this->err('Admin only.', 403);
        }
        $this->store->delete(self::ISSUES, $slug);

        return $this->ok(['ok' => true]);
    }
}
