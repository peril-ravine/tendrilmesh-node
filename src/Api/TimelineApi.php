<?php

declare(strict_types=1);

namespace Trellis\Node\Api;

use Trellis\Node\Content\ContentStore;

/**
 * Timeline API — ported from PerilRavine's TimelineEntry model and
 * TimelineController (/api/timeline). Entries are first-class rows
 * describing portfolio/work history (era, tech stack, dates, featured).
 *
 * Public surface:
 *   GET /api/timeline[?era&featured&search]
 *   GET /api/timeline/{slug}
 *
 * Admin surface (role admin|superAdmin):
 *   GET    /api/admin/timeline-entries[?status&era&featured&search]
 *   POST   /api/admin/timeline-entries
 *   PUT    /api/admin/timeline-entries/{id}
 *   DELETE /api/admin/timeline-entries/{id}
 */
final class TimelineApi
{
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

    /** @param array<string, mixed> $query */
    public function index(array $query): array
    {
        $entries = $this->store->timelineEntries([
            'era' => $query['era'] ?? null,
            'featured' => isset($query['featured']),
            'search' => $query['search'] ?? null,
        ]);

        // Only published entries are public.
        $entries = array_values(array_filter(
            $entries,
            fn (array $e) => ($e['status'] ?? '') === 'published',
        ));

        return $this->ok(['data' => array_map(fn (array $e) => $this->publicEntry($e), $entries)]);
    }

    public function show(string $slug): array
    {
        $entry = $this->store->findTimelineEntryBySlug($slug);
        if ($entry === null || ($entry['status'] ?? '') !== 'published') {
            return $this->error('Timeline entry not found', 404);
        }

        return $this->ok(['entry' => $this->publicEntry($entry)]);
    }

    // ------------------------------------------------------------------
    // Admin endpoints
    // ------------------------------------------------------------------

    /** @param array<string, mixed> $actor @param array<string, mixed> $query */
    public function adminIndex(array $actor, array $query): array
    {
        if (! $this->isAdmin($actor)) {
            return $this->error('Forbidden', 403);
        }

        // Admin rows get display-ready labels — templates can't join
        // the tech_stack list into a string.
        $rows = array_map(function (array $e): array {
            $e['tech_label'] = implode(', ', $e['tech_stack'] ?? []);
            $e['era_label'] = implode(' · ', array_filter(
                [$e['era'] ?? null, $e['start_date'] ?? null],
                fn ($v) => $v !== null && $v !== ''
            ));
            $e['meta_label'] = implode(' · ', array_filter(
                [$e['company_or_project'] ?? null, $e['role'] ?? null,
                    $e['status'] ?? null, ($e['featured'] ?? false) ? '★ featured' : null],
                fn ($v) => $v !== null && $v !== ''
            ));

            return $e;
        }, $this->store->timelineEntries($query));

        return $this->ok(['data' => $rows]);
    }

    /**
     * Template-collected bodies send tech_stack/tags as comma strings —
     * normalize to the arrays the store encodes as JSON.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function normalizeListFields(array $input): array
    {
        foreach (['tech_stack', 'tags'] as $key) {
            if (isset($input[$key]) && is_string($input[$key])) {
                $input[$key] = array_values(array_filter(array_map(
                    'trim', explode(',', $input[$key])
                ), fn (string $v) => $v !== ''));
            }
        }

        return $input;
    }

    /** @param array<string, mixed> $actor @param array<string, mixed> $input */
    public function adminStore(array $actor, array $input): array
    {
        if (! $this->isAdmin($actor)) {
            return $this->error('Forbidden', 403);
        }
        if (trim((string) ($input['title'] ?? '')) === '') {
            return $this->error('title is required');
        }

        $entry = $this->store->createTimelineEntry($this->normalizeListFields($input));

        return $this->ok(['entry' => $entry], 201);
    }

    /** @param array<string, mixed> $actor @param array<string, mixed> $input */
    public function adminUpdate(array $actor, int $id, array $input): array
    {
        if (! $this->isAdmin($actor)) {
            return $this->error('Forbidden', 403);
        }
        if ($this->store->findTimelineEntry($id) === null) {
            return $this->error('Timeline entry not found', 404);
        }

        $this->store->updateTimelineEntry($id, $this->normalizeListFields($input));

        return $this->ok(['entry' => $this->store->findTimelineEntry($id)]);
    }

    /** @param array<string, mixed> $actor */
    public function adminDelete(array $actor, int $id): array
    {
        if (! $this->isAdmin($actor)) {
            return $this->error('Forbidden', 403);
        }
        if (! $this->store->deleteTimelineEntry($id)) {
            return $this->error('Timeline entry not found', 404);
        }

        return $this->ok(['deleted' => true]);
    }

    // ------------------------------------------------------------------
    // Admin dispatcher — /api/admin/timeline-entries[/{id}]
    // ------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $actor
     * @return array{status: int, body: mixed}|null
     */
    public function admin(string $method, string $path, array $query, array $input, array $actor): ?array
    {
        if (! str_starts_with($path, '/api/admin/timeline-entries')) {
            return null;
        }

        if ($method === 'GET' && $path === '/api/admin/timeline-entries') {
            return $this->adminIndex($actor, $query);
        }
        if ($method === 'POST' && $path === '/api/admin/timeline-entries') {
            return $this->adminStore($actor, $input);
        }
        if (preg_match('#^/api/admin/timeline-entries/(\d+)$#', $path, $m) === 1) {
            $id = (int) $m[1];
            if ($method === 'PUT' || $method === 'PATCH') {
                return $this->adminUpdate($actor, $id, $input);
            }
            if ($method === 'DELETE') {
                return $this->adminDelete($actor, $id);
            }
        }

        return $this->error('Not found', 404);
    }

    // ------------------------------------------------------------------

    /** @param array<string, mixed> $entry @return array<string, mixed> */
    private function publicEntry(array $entry): array
    {
        // Public payload mirrors the original JSON shape (camelCase aliases
        // for client_or_company / featured_image / tech_stack).
        return [
            'id' => $entry['id'],
            'slug' => $entry['slug'],
            'title' => $entry['title'],
            'company_or_project' => $entry['company_or_project'],
            'client_or_company' => $entry['company_or_project'],
            'role' => $entry['role'],
            'era' => $entry['era'],
            'tagline' => $entry['tagline'],
            'description' => $entry['description'],
            'tech_stack' => $entry['tech_stack'],
            'tags' => $entry['tags'],
            'featured_image' => $entry['featured_image'],
            'metadata' => ['image' => $entry['featured_image']],
            'featured' => $entry['featured'],
            'start_date' => $entry['start_date'],
            'end_date' => $entry['end_date'],
            'sort_order' => $entry['sort_order'],
        ];
    }
}
