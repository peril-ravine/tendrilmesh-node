<?php

declare(strict_types=1);

namespace Trellis\Node\Api;

use Trellis\Node\Content\ContentStore;

/**
 * Project workspace API — the creative-project hub. A "project" is a
 * `projects` content item; this API aggregates everything that belongs
 * to it:
 *
 *   - settings: has_blog, is_public, outcomes (stored on the project
 *     payload — private projects hide ALL linked content publicly)
 *   - blog/gallery: content items tagged `project_slug` in their data
 *   - milestones: the shared milestones table (project_slug keyed)
 *   - songs: song_projects links resolved to song payloads
 *   - links: project_links rows (outcome → content item) resolved to
 *     payloads — outcomes add tools/tabs in the OPA workspace
 *
 * Admin surface:
 *   GET    /api/admin/projects/{slug}/workspace
 *   POST   /api/admin/projects/{slug}/items   — {collection, slug?, data?}
 *                                               create/link a content item
 *                                               to this project (sets
 *                                               project_slug in its data)
 *   DELETE /api/admin/projects/{slug}/items?collection=&slug=
 *                                             — unlink (clears project_slug)
 *   POST   /api/admin/projects/{slug}/links   — {outcome, collection, slug}
 *   PUT    /api/admin/project-links/{id}      — {outcome?, position?}
 *   DELETE /api/admin/project-links/{id}
 */
final class ProjectsApi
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
    // Admin dispatch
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

        return match (true) {
            $method === 'GET'
                && preg_match('#^/api/admin/projects/([a-z0-9][a-z0-9-]*)/workspace$#', $path, $m) === 1 => $this->workspace($m[1]),
            $method === 'POST'
                && preg_match('#^/api/admin/projects/([a-z0-9][a-z0-9-]*)/items$#', $path, $m) === 1 => $this->linkContentItem($m[1], $input),
            $method === 'DELETE'
                && preg_match('#^/api/admin/projects/([a-z0-9][a-z0-9-]*)/items$#', $path, $m) === 1 => $this->unlinkContentItem($m[1], $query),
            $method === 'POST'
                && preg_match('#^/api/admin/projects/([a-z0-9][a-z0-9-]*)/links$#', $path, $m) === 1 => $this->addLink($m[1], $input),
            $method === 'PUT'
                && preg_match('#^/api/admin/project-links/(\d+)$#', $path, $m) === 1 => $this->updateLink((int) $m[1], $input),
            $method === 'DELETE'
                && preg_match('#^/api/admin/project-links/(\d+)$#', $path, $m) === 1 => $this->deleteLink((int) $m[1]),
            default => null,
        };
    }

    // ------------------------------------------------------------------
    // Workspace
    // ------------------------------------------------------------------

    private function workspace(string $slug): array
    {
        $project = $this->store->find('projects', $slug);
        if ($project === null) {
            return $this->error('Project not found', 404);
        }
        $payload = json_decode(json_encode($project), true);
        if (! is_array($payload)) {
            $payload = [];
        }

        $settings = [
            'has_blog' => $this->boolish($payload['has_blog'] ?? false),
            'is_public' => $this->boolish($payload['is_public'] ?? true),
            'outcomes' => is_array($payload['outcomes'] ?? null)
                ? array_values(array_map('strval', $payload['outcomes']))
                : [],
        ];

        // Blog + gallery = content items carrying project_slug.
        $blog = array_map(
            fn ($item) => json_decode(json_encode($item), true),
            $this->store->itemsForProject('blog', $slug)
        );
        $gallery = array_map(
            fn ($item) => json_decode(json_encode($item), true),
            $this->store->itemsForProject('gallery', $slug)
        );

        // Milestones (shared table).
        $milestones = $this->store->milestonesForProject($slug);

        // Songs linked through song_projects, resolved to payloads.
        $songs = array_map(function (array $link) {
            $song = $this->store->find('songs', (string) $link['song_slug']);
            $link['song'] = $song === null ? null : json_decode(json_encode($song), true);

            return $link;
        }, $this->store->songProjectsForProject($slug));

        // Outcome links resolved to content/series payloads.
        $links = array_map(function (array $link) {
            $item = $this->resolveLinkItem((string) $link['collection'], (string) $link['slug']);
            $link['item'] = $item === null ? null : json_decode(json_encode($item), true);

            return $link;
        }, $this->store->projectLinks($slug));

        return $this->ok([
            'project' => $payload,
            'settings' => $settings,
            'blog' => $blog,
            'gallery' => $gallery,
            'milestones' => $milestones,
            'songs' => $songs,
            'links' => $links,
        ]);
    }

    // ------------------------------------------------------------------
    // Public project page
    // ------------------------------------------------------------------

    /**
     * Public project detail — the project's artifact surface. Private
     * projects 404; public projects expose published content only:
     * staged series links stay hidden until release, drafts and
     * item-private content are filtered out.
     */
    public function show(string $slug): array
    {
        $project = $this->store->find('projects', $slug);
        if ($project === null
            || ! filter_var($project->is_public ?? true, FILTER_VALIDATE_BOOLEAN)) {
            return $this->error('Project not found', 404);
        }
        $payload = json_decode(json_encode($project), true);
        if (! is_array($payload)) {
            $payload = [];
        }

        $settings = [
            'has_blog' => $this->boolish($payload['has_blog'] ?? false),
            'is_public' => $this->boolish($payload['is_public'] ?? true),
            'outcomes' => is_array($payload['outcomes'] ?? null)
                ? array_values(array_map('strval', $payload['outcomes']))
                : [],
        ];

        $visible = fn (\stdClass $item): bool => filter_var(
            $item->is_public ?? true, FILTER_VALIDATE_BOOLEAN
        );

        $blog = array_values(array_map(
            fn ($item) => json_decode(json_encode($item), true),
            array_filter($this->store->itemsForProject('blog', $slug, publishedOnly: true), $visible)
        ));
        $gallery = array_values(array_map(
            fn ($item) => json_decode(json_encode($item), true),
            array_filter($this->store->itemsForProject('gallery', $slug, publishedOnly: true), $visible)
        ));

        $milestones = $this->store->milestonesForProject($slug);

        $songs = array_values(array_map(function (array $link) {
            $song = $this->store->find('songs', (string) $link['song_slug']);
            if ($song !== null
                && ! filter_var($song->is_public ?? true, FILTER_VALIDATE_BOOLEAN)) {
                $song = null;
            }
            $link['song'] = $song === null ? null : json_decode(json_encode($song), true);

            return $link;
        }, $this->store->songProjectsForProject($slug)));
        $songs = array_values(array_filter($songs, fn (array $l) => $l['song'] !== null));

        // Outcome links — only publicly visible targets survive.
        $links = [];
        foreach ($this->store->projectLinks($slug) as $link) {
            $item = $this->publicLinkItem((string) $link['collection'], (string) $link['slug']);
            if ($item === null) {
                continue;
            }
            $link['item'] = $item;
            $links[] = $link;
        }

        return $this->ok([
            'project' => $payload,
            'settings' => $settings,
            'blog' => $blog,
            'gallery' => $gallery,
            'milestones' => $milestones,
            'songs' => $songs,
            'links' => $links,
        ]);
    }

    /**
     * Resolve a link target for the public surface — null when the
     * target is a draft, item-private, or an unreleased series.
     *
     * @return array<string, mixed>|null
     */
    private function publicLinkItem(string $collection, string $slug): ?array
    {
        if ($collection === 'series') {
            $series = $this->store->findSeriesBySlug($slug);
            if ($series === null
                || ($series['status'] ?? '') !== 'published'
                || ! $this->isReleased($series['publish_at'] ?? null)) {
                return null;
            }

            return [
                'id' => (int) $series['id'],
                'slug' => $series['slug'],
                'title' => $series['title'],
                'kind' => $series['kind'],
                'description' => $series['description'],
                'featured_image' => $series['featured_image'],
                'presentation' => $series['presentation'] ?? 'page',
                'theme' => $series['theme'] ?? null,
            ];
        }

        $item = $this->store->find($collection, $slug);
        if ($item === null) {
            return null;
        }
        $arr = json_decode(json_encode($item), true);
        if (! is_array($arr)) {
            return null;
        }
        $status = (string) ($arr['status'] ?? 'published');
        if ($status !== 'published'
            || ! filter_var($arr['is_public'] ?? true, FILTER_VALIDATE_BOOLEAN)) {
            return null;
        }

        return $arr;
    }

    /** Mirrors SeriesApi's staged-release rule. */
    private function isReleased(?string $publishAt): bool
    {
        if ($publishAt === null || trim($publishAt) === '') {
            return true;
        }

        return $publishAt <= gmdate('Y-m-d H:i:s');
    }

    // ------------------------------------------------------------------
    // Project-scoped content items (blog posts, gallery media, ...)
    // ------------------------------------------------------------------

    /** @param array<string, mixed> $input */
    private function linkContentItem(string $projectSlug, array $input): array
    {
        if ($this->store->find('projects', $projectSlug) === null) {
            return $this->error('Project not found', 404);
        }
        $collection = trim((string) ($input['collection'] ?? ''));
        if ($collection === '' || $collection === 'projects') {
            return $this->error('collection is required (not "projects")', 422);
        }
        $itemSlug = trim((string) ($input['slug'] ?? ''));
        $data = $input['data'] ?? null;

        if ($itemSlug !== '' && ! is_array($data)) {
            // Link an existing item: stamp project_slug into its payload.
            $existing = $this->store->find($collection, $itemSlug);
            if ($existing === null) {
                return $this->error("Content item {$collection}/{$itemSlug} not found", 404);
            }
            $arr = json_decode(json_encode($existing), true);
            if (! is_array($arr)) {
                $arr = [];
            }
            $arr['project_slug'] = $projectSlug;
            $this->store->upsert($collection, $arr, $itemSlug);

            return $this->ok(['ok' => true, 'collection' => $collection, 'slug' => $itemSlug]);
        }

        // Create (or update) an item carrying project_slug.
        $arr = is_array($data) ? $data : [];
        // Flat-field convenience: {collection, slug, title, ...}
        foreach ($input as $k => $v) {
            if (! in_array($k, ['collection', 'slug', 'data'], true)) {
                $arr[$k] = $v;
            }
        }
        $arr['project_slug'] = $projectSlug;
        $resolved = $this->store->upsert($collection, $arr, $itemSlug !== '' ? $itemSlug : null);

        return $this->ok(['ok' => true, 'collection' => $collection, 'slug' => $resolved], 201);
    }

    /** @param array<string, mixed> $query */
    private function unlinkContentItem(string $projectSlug, array $query): array
    {
        $collection = trim((string) ($query['collection'] ?? ''));
        $itemSlug = trim((string) ($query['slug'] ?? ''));
        if ($collection === '' || $itemSlug === '') {
            return $this->error('collection and slug are required', 422);
        }
        $existing = $this->store->find($collection, $itemSlug);
        if ($existing === null) {
            return $this->error('Content item not found', 404);
        }
        $arr = json_decode(json_encode($existing), true);
        if (! is_array($arr) || (string) ($arr['project_slug'] ?? '') !== $projectSlug) {
            return $this->error('Item is not linked to this project', 404);
        }
        unset($arr['project_slug']);
        $this->store->upsert($collection, $arr, $itemSlug);

        return $this->ok(['ok' => true]);
    }

    // ------------------------------------------------------------------
    // Outcome links (project_links)
    // ------------------------------------------------------------------

    /** @param array<string, mixed> $input */
    private function addLink(string $projectSlug, array $input): array
    {
        if ($this->store->find('projects', $projectSlug) === null) {
            return $this->error('Project not found', 404);
        }
        $outcome = trim((string) ($input['outcome'] ?? ''));
        $collection = trim((string) ($input['collection'] ?? ''));
        $slug = trim((string) ($input['slug'] ?? ''));
        if ($outcome === '' || $collection === '' || $slug === '') {
            return $this->error('outcome, collection and slug are required', 422);
        }
        if ($this->resolveLinkItem($collection, $slug) === null) {
            return $this->error("Linked item {$collection}/{$slug} not found", 404);
        }
        $id = $this->store->linkProjectItem(
            $projectSlug, $outcome, $collection, $slug,
            (int) ($input['position'] ?? 0)
        );

        return $this->ok(['ok' => true, 'id' => $id], 201);
    }

    /** @param array<string, mixed> $input */
    private function updateLink(int $id, array $input): array
    {
        if ($this->store->projectLink($id) === null) {
            return $this->error('Link not found', 404);
        }
        $this->store->updateProjectLink($id, $input);

        return $this->ok(['ok' => true]);
    }

    private function deleteLink(int $id): array
    {
        if (! $this->store->unlinkProjectLink($id)) {
            return $this->error('Link not found', 404);
        }

        return $this->ok(['ok' => true]);
    }

    /**
     * Resolve a project_links target. 'series' is a pseudo-collection —
     * series live in their own table, not content_items.
     */
    private function resolveLinkItem(string $collection, string $slug): mixed
    {
        if ($collection === 'series') {
            return $this->store->findSeriesBySlug($slug);
        }

        return $this->store->find($collection, $slug);
    }

    private function boolish(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }
}
