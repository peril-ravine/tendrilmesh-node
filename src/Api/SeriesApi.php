<?php

declare(strict_types=1);

namespace Trellis\Node\Api;

use Trellis\Node\Content\ContentStore;

/**
 * Series API — ordered, sectioned collections of content items.
 *
 * Ported from PerilRavine's Series/SeriesSection/SeriesItem models. A
 * series groups content_items (by collection + slug) into ordered sections
 * — galleries, events, music, blog collections.
 *
 * Public surface:
 *   GET /api/series[?kind&search&per_page]   — published series list
 *   GET /api/series/{slug}                   — series + sections + resolved items
 *
 * Admin surface (role admin|superAdmin):
 *   GET    /api/admin/series[?status&kind&search]
 *   POST   /api/admin/series
 *   PUT    /api/admin/series/{id}
 *   DELETE /api/admin/series/{id}
 *   POST   /api/admin/series/{id}/sections
 *   PUT    /api/admin/series-sections/{id}
 *   DELETE /api/admin/series-sections/{id}
 *   POST   /api/admin/series/{id}/items      — {collection, slug, section_id?, position?}
 *   PUT    /api/admin/series-items/{id}      — {section_id?, position?}
 *   DELETE /api/admin/series-items/{id}
 */
final class SeriesApi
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
    public function list(array $query): array
    {
        $page = $this->store->seriesPage($query, publishedOnly: true);

        return $this->ok([
            'data' => array_map(fn (array $s) => $this->publicSeries($s), $page['data']),
            'total' => $page['total'],
        ]);
    }

    public function detail(string $slug): array
    {
        $series = $this->store->findSeriesBySlug($slug);
        if ($series === null
            || ($series['status'] ?? '') !== 'published'
            || ! $this->isReleased($series['publish_at'] ?? null)) {
            return $this->error('Series not found', 404);
        }

        // Staged release: sections whose publish_at is still in the
        // future are hidden entirely — their items go with them.
        // Unsectioned items always ride the series' own release.
        $now = gmdate('Y-m-d H:i:s');
        $sections = array_values(array_filter(
            $this->store->seriesSections((int) $series['id']),
            fn (array $sec) => $this->isReleased($sec['publish_at'] ?? null, $now)
        ));
        $visibleSectionIds = array_map(
            fn (array $sec) => (int) $sec['id'], $sections
        );

        $items = array_values(array_filter(
            $this->store->seriesItems((int) $series['id']),
            function (array $item) use ($visibleSectionIds) {
                $sid = $item['section_id'] ?? null;

                return $sid === null || in_array((int) $sid, $visibleSectionIds, true);
            }
        ));

        // Resolve each series item to its content payload when available.
        $resolved = array_map(function (array $item) {
            $content = $this->store->find((string) $item['collection'], (string) $item['slug']);
            $item['item'] = $content === null ? null : json_decode(json_encode($content), true);

            return $item;
        }, $items);

        return $this->ok([
            'series' => $this->publicSeries($series),
            'sections' => $sections,
            'items' => $resolved,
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
                $method === 'GET' && $path === '/api/admin/series' => $this->ok($this->store->seriesPage($query)),
                $method === 'GET' && preg_match('#^/api/admin/series/(\d+)/detail$#', $path, $m) === 1 => $this->adminDetail((int) $m[1]),
                $method === 'POST' && $path === '/api/admin/series' => $this->createSeries($input),
                $method === 'PUT' && preg_match('#^/api/admin/series/(\d+)$#', $path, $m) === 1 => $this->updateSeries((int) $m[1], $input),
                $method === 'DELETE' && preg_match('#^/api/admin/series/(\d+)$#', $path, $m) === 1 => $this->deleteSeries((int) $m[1]),
                $method === 'POST' && preg_match('#^/api/admin/series/(\d+)/sections$#', $path, $m) === 1 => $this->createSection((int) $m[1], $input),
                $method === 'PUT' && preg_match('#^/api/admin/series-sections/(\d+)$#', $path, $m) === 1 => $this->updateSection((int) $m[1], $input),
                $method === 'DELETE' && preg_match('#^/api/admin/series-sections/(\d+)$#', $path, $m) === 1 => $this->deleteSection((int) $m[1]),
                $method === 'POST' && preg_match('#^/api/admin/series/(\d+)/items$#', $path, $m) === 1 => $this->addItem((int) $m[1], $input),
                $method === 'PUT' && preg_match('#^/api/admin/series-items/(\d+)$#', $path, $m) === 1 => $this->updateItem((int) $m[1], $input),
                $method === 'DELETE' && preg_match('#^/api/admin/series-items/(\d+)$#', $path, $m) === 1 => $this->deleteItem((int) $m[1]),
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
    /** Admin view of a series — ALL sections (including unreleased)
     *  and ALL items, with resolved content payloads. */
    private function adminDetail(int $id): array
    {
        $series = $this->store->findSeries($id);
        if ($series === null) {
            return $this->error('Series not found', 404);
        }
        $items = array_map(function (array $item) {
            $content = $this->store->find((string) $item['collection'], (string) $item['slug']);
            $item['item'] = $content === null ? null : json_decode(json_encode($content), true);

            return $item;
        }, $this->store->seriesItems($id));

        return $this->ok([
            'series' => $series,
            'sections' => $this->store->seriesSections($id),
            'items' => $items,
        ]);
    }

    private function createSeries(array $input): array
    {
        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '') {
            return $this->error('title is required', 422);
        }
        $input['publish_at'] = $this->normalizePublishAt($input['publish_at'] ?? null);
        $series = $this->store->createSeries($input);

        return $this->ok(['ok' => true, 'series' => $this->publicSeries($series)], 201);
    }

    /** @param array<string, mixed> $input */
    private function updateSeries(int $id, array $input): array
    {
        if ($this->store->findSeries($id) === null) {
            return $this->error('Series not found', 404);
        }
        if (array_key_exists('publish_at', $input)) {
            $input['publish_at'] = $this->normalizePublishAt($input['publish_at']);
        }
        $this->store->updateSeries($id, $input);

        return $this->ok(['ok' => true, 'series' => $this->publicSeries($this->store->findSeries($id))]);
    }

    private function deleteSeries(int $id): array
    {
        if (! $this->store->deleteSeries($id)) {
            return $this->error('Series not found', 404);
        }

        return $this->ok(['ok' => true]);
    }

    /** @param array<string, mixed> $input */
    private function createSection(int $seriesId, array $input): array
    {
        if ($this->store->findSeries($seriesId) === null) {
            return $this->error('Series not found', 404);
        }
        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '') {
            return $this->error('title is required', 422);
        }
        $input['publish_at'] = $this->normalizePublishAt($input['publish_at'] ?? null);
        $section = $this->store->createSeriesSection($seriesId, $input);

        return $this->ok(['ok' => true, 'section' => $section], 201);
    }

    /** @param array<string, mixed> $input */
    private function updateSection(int $id, array $input): array
    {
        if (array_key_exists('publish_at', $input)) {
            $input['publish_at'] = $this->normalizePublishAt($input['publish_at']);
        }
        if (! $this->store->updateSeriesSection($id, $input)) {
            return $this->error('Section not found', 404);
        }

        return $this->ok(['ok' => true]);
    }

    private function deleteSection(int $id): array
    {
        if (! $this->store->deleteSeriesSection($id)) {
            return $this->error('Section not found', 404);
        }

        return $this->ok(['ok' => true]);
    }

    /** @param array<string, mixed> $input */
    private function addItem(int $seriesId, array $input): array
    {
        if ($this->store->findSeries($seriesId) === null) {
            return $this->error('Series not found', 404);
        }
        $collection = trim((string) ($input['collection'] ?? ''));
        $slug = trim((string) ($input['slug'] ?? ''));
        if ($collection === '' || $slug === '') {
            return $this->error('collection and slug are required', 422);
        }
        if ($this->store->find($collection, $slug) === null) {
            return $this->error("Content item {$collection}/{$slug} not found", 404);
        }
        if (! empty($input['section_id'])
            && $this->sectionBelongs((int) $input['section_id'], $seriesId) === false) {
            return $this->error('section_id does not belong to this series', 422);
        }

        $item = $this->store->addSeriesItem($seriesId, $input);

        return $this->ok(['ok' => true, 'item' => $item], 201);
    }

    /** @param array<string, mixed> $input */
    private function updateItem(int $id, array $input): array
    {
        $item = $this->store->seriesItem($id);
        if ($item === null) {
            return $this->error('Item not found', 404);
        }
        if (array_key_exists('section_id', $input)
            && $input['section_id'] !== null
            && $input['section_id'] !== ''
            && $this->sectionBelongs((int) $input['section_id'], (int) $item['series_id']) === false) {
            return $this->error('section_id does not belong to this series', 422);
        }
        if (! $this->store->updateSeriesItem($id, $input)) {
            return $this->error('Item not found', 404);
        }

        return $this->ok(['ok' => true]);
    }

    private function deleteItem(int $id): array
    {
        if (! $this->store->deleteSeriesItem($id)) {
            return $this->error('Item not found', 404);
        }

        return $this->ok(['ok' => true]);
    }

    /**
     * A null publish_at means "released with the series". Stored values
     * are normalized to 'Y-m-d H:i:s' UTC so string comparison against
     * datetime('now') is safe.
     */
    private function isReleased(?string $publishAt, ?string $now = null): bool
    {
        if ($publishAt === null || trim($publishAt) === '') {
            return true;
        }
        $now ??= gmdate('Y-m-d H:i:s');

        return $publishAt <= $now;
    }

    /**
     * Normalize an admin-supplied publish date/datetime to the store's
     * UTC 'Y-m-d H:i:s' format. Accepts 'Y-m-d', ISO-8601, and common
     * variants; returns null for empty input.
     */
    private function normalizePublishAt(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $v = trim((string) $value);
        if ($v === '') {
            return null;
        }
        $ts = strtotime($v);
        if ($ts === false) {
            return null;
        }

        return gmdate('Y-m-d H:i:s', $ts);
    }

    private function sectionBelongs(int $sectionId, int $seriesId): bool
    {
        foreach ($this->store->seriesSections($seriesId) as $section) {
            if ((int) $section['id'] === $sectionId) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $series */
    private function publicSeries(array $series): array
    {
        return [
            'id' => (int) $series['id'],
            'slug' => $series['slug'],
            'title' => $series['title'],
            'kind' => $series['kind'],
            'description' => $series['description'],
            'featured_image' => $series['featured_image'],
            'status' => $series['status'],
            'publish_at' => $series['publish_at'] ?? null,
            'presentation' => $series['presentation'] ?? 'page',
            'theme' => $series['theme'] ?? null,
            'position' => (int) $series['position'],
            'created_at' => $series['created_at'],
        ];
    }
}
