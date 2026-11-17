<?php

declare(strict_types=1);

namespace Trellis\Node\Api;

use Trellis\Node\Content\ContentStore;

/**
 * Music API — ported from PerilRavine's Song/SongTrack/Milestone models.
 *
 * Songs remain content_items in the `songs` collection; this API enriches
 * them with first-class `song_tracks` rows (stem/mixdown/master/alternate),
 * `song_projects` links (single/b-side/demo roles), project `milestones`,
 * and `series_items` membership. Song↔series uses the generic series
 * mechanism, so no separate song_series table is needed.
 *
 * Public surface:
 *   GET /api/songs[?search]
 *   GET /api/songs/{slug}          — payload + tracks + projects + series
 *   GET /api/milestones?project_slug=
 *
 * Admin surface (role admin|superAdmin):
 *   GET    /api/admin/song-tracks[?song_slug&track_type&status]
 *   POST   /api/admin/song-tracks
 *   PUT    /api/admin/song-tracks/{id}
 *   DELETE /api/admin/song-tracks/{id}
 *   GET    /api/admin/milestones[?project_slug&status]
 *   POST   /api/admin/milestones
 *   PUT    /api/admin/milestones/{id}
 *   DELETE /api/admin/milestones/{id}
 *   GET    /api/admin/song-projects[?song_slug=] — omit slug to list all links
 *   POST   /api/admin/song-projects        {song_slug, project_slug, role?, sort_order?}
 *   DELETE /api/admin/song-projects?song_slug=&project_slug=
 */
final class MusicApi
{
    private const MILESTONE_STATUSES = ['pending', 'in_progress', 'complete'];

    private const TRACK_TYPES = ['stem', 'mixdown', 'master', 'alternate'];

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
    public function songs(array $query): array
    {
        // Songs use all(): their lifecycle status (draft/in_progress/
        // completed/released) lives in the payload and doubles as the
        // content_items status column, so published() would hide
        // 'released' songs. Visibility is decided by songIsPublic().
        $items = $this->store->all('songs');
        $search = strtolower(trim((string) ($query['search'] ?? '')));

        $songs = [];
        foreach ($items as $item) {
            $payload = json_decode(json_encode($item), true);
            if (! is_array($payload) || ! $this->songIsPublic($payload)) {
                continue;
            }
            if ($search !== ''
                && ! str_contains(strtolower((string) ($payload['title'] ?? $payload['name'] ?? '')), $search)) {
                continue;
            }
            $songs[] = $payload;
        }

        return $this->ok(['data' => $songs, 'total' => count($songs)]);
    }

    public function song(string $slug): array
    {
        $item = $this->store->find('songs', $slug);
        $payload = $item === null ? null : json_decode(json_encode($item), true);
        if (! is_array($payload) || ! $this->songIsPublic($payload)) {
            return $this->error('Song not found', 404);
        }

        $payload['tracks'] = array_map(
            fn (array $t) => $this->publicTrack($t),
            $this->store->songTracksForSong($slug)
        );
        $payload['projects'] = $this->songProjects($slug);
        $payload['series'] = array_map(
            fn (array $s) => [
                'id' => (int) $s['id'],
                'slug' => $s['slug'],
                'title' => $s['title'],
                'kind' => $s['kind'],
            ],
            $this->store->seriesForContentItem('songs', $slug)
        );

        return $this->ok(['song' => $payload]);
    }

    /** @param array<string, mixed> $query */
    public function milestones(array $query): array
    {
        $projectSlug = trim((string) ($query['project_slug'] ?? ''));
        if ($projectSlug === '') {
            return $this->error('project_slug is required', 422);
        }
        $rows = $this->store->milestonesForProject($projectSlug);

        return $this->ok([
            'data' => array_map(fn (array $m) => $this->publicMilestone($m), $rows),
            'total' => count($rows),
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

        return match (true) {
            $method === 'GET' && $path === '/api/admin/song-tracks' => $this->ok($this->store->songTracksPage($query)),
            $method === 'POST' && $path === '/api/admin/song-tracks' => $this->createTrack($input),
            $method === 'PUT' && preg_match('#^/api/admin/song-tracks/(\d+)$#', $path, $m) === 1 => $this->updateTrack((int) $m[1], $input),
            $method === 'DELETE' && preg_match('#^/api/admin/song-tracks/(\d+)$#', $path, $m) === 1 => $this->deleteTrack((int) $m[1]),
            $method === 'GET' && $path === '/api/admin/milestones' => $this->ok($this->store->milestonesPage($query)),
            $method === 'POST' && $path === '/api/admin/milestones' => $this->createMilestone($input),
            $method === 'PUT' && preg_match('#^/api/admin/milestones/(\d+)$#', $path, $m) === 1 => $this->updateMilestone((int) $m[1], $input),
            $method === 'DELETE' && preg_match('#^/api/admin/milestones/(\d+)$#', $path, $m) === 1 => $this->deleteMilestone((int) $m[1]),
            $method === 'GET' && $path === '/api/admin/song-projects' => $this->songProjectsList($query),
            $method === 'POST' && $path === '/api/admin/song-projects' => $this->linkProject($input),
            $method === 'DELETE' && $path === '/api/admin/song-projects' => $this->unlinkProject($query),
            default => null,
        };
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    /** @param array<string, mixed> $payload */
    private function songIsPublic(array $payload): bool
    {
        if (($payload['is_public'] ?? true) === false || ($payload['is_public'] ?? true) === 0) {
            return false;
        }
        $status = (string) ($payload['status'] ?? '');

        return ! in_array($status, ['draft', 'archived'], true);
    }

    /** @param array<string, mixed> $input */
    private function createTrack(array $input): array
    {
        $songSlug = trim((string) ($input['song_slug'] ?? ''));
        $filePath = trim((string) ($input['file_path'] ?? $input['url'] ?? ''));
        if ($songSlug === '' || $filePath === '') {
            return $this->error('song_slug and file_path are required', 422);
        }
        $trackType = trim((string) ($input['track_type'] ?? '')) ?: 'master';
        if (! in_array($trackType, self::TRACK_TYPES, true)) {
            return $this->error('track_type must be one of: '.implode(', ', self::TRACK_TYPES), 422);
        }
        // Server-driven templates can't split a combined "meta" field —
        // accept "duration,bpm,key" and expand it here.
        if (isset($input['meta']) && is_string($input['meta'])) {
            $parts = array_map('trim', explode(',', $input['meta']));
            $input += [
                'duration' => $parts[0] ?? null,
                'bpm' => isset($parts[1]) && is_numeric($parts[1]) ? (float) $parts[1] : null,
                'key' => $parts[2] ?? null,
            ];
            unset($input['meta']);
        }
        $track = $this->store->createSongTrack($input);

        return $this->ok(['ok' => true, 'track' => $this->publicTrack($track)], 201);
    }

    /** @param array<string, mixed> $input */
    private function updateTrack(int $id, array $input): array
    {
        if ($this->store->findSongTrack($id) === null) {
            return $this->error('Track not found', 404);
        }
        if (isset($input['track_type']) && ! in_array($input['track_type'], self::TRACK_TYPES, true)) {
            return $this->error('track_type must be one of: '.implode(', ', self::TRACK_TYPES), 422);
        }
        $this->store->updateSongTrack($id, $input);

        return $this->ok(['ok' => true, 'track' => $this->publicTrack($this->store->findSongTrack($id))]);
    }

    private function deleteTrack(int $id): array
    {
        if (! $this->store->deleteSongTrack($id)) {
            return $this->error('Track not found', 404);
        }

        return $this->ok(['ok' => true]);
    }

    /** @param array<string, mixed> $input */
    private function createMilestone(array $input): array
    {
        $projectSlug = trim((string) ($input['project_slug'] ?? ''));
        $title = trim((string) ($input['title'] ?? ''));
        if ($projectSlug === '' || $title === '') {
            return $this->error('project_slug and title are required', 422);
        }
        if (($input['due_date'] ?? null) === '') {
            $input['due_date'] = null;
        }
        $status = (string) ($input['status'] ?? 'pending');
        if (! in_array($status, self::MILESTONE_STATUSES, true)) {
            return $this->error('status must be one of: '.implode(', ', self::MILESTONE_STATUSES), 422);
        }
        $milestone = $this->store->createMilestone($input);

        return $this->ok(['ok' => true, 'milestone' => $this->publicMilestone($milestone)], 201);
    }

    /** @param array<string, mixed> $input */
    private function updateMilestone(int $id, array $input): array
    {
        if ($this->store->findMilestone($id) === null) {
            return $this->error('Milestone not found', 404);
        }
        if (isset($input['status']) && ! in_array($input['status'], self::MILESTONE_STATUSES, true)) {
            return $this->error('status must be one of: '.implode(', ', self::MILESTONE_STATUSES), 422);
        }
        $this->store->updateMilestone($id, $input);

        return $this->ok(['ok' => true, 'milestone' => $this->publicMilestone($this->store->findMilestone($id))]);
    }

    private function deleteMilestone(int $id): array
    {
        if (! $this->store->deleteMilestone($id)) {
            return $this->error('Milestone not found', 404);
        }

        return $this->ok(['ok' => true]);
    }

    /** @param array<string, mixed> $query */
    private function songProjectsList(array $query): array
    {
        $songSlug = trim((string) ($query['song_slug'] ?? ''));

        if ($songSlug === '') {
            // No slug → list every link (dashboard widget overview).
            $links = [];
            foreach ($this->store->allSongProjects() as $link) {
                $links[] = $this->songProjectRow($link);
            }

            return $this->ok(['data' => $links]);
        }

        return $this->ok(['data' => $this->songProjects($songSlug)]);
    }

    /** @param array<string, mixed> $input */
    private function linkProject(array $input): array
    {
        $songSlug = trim((string) ($input['song_slug'] ?? ''));
        $projectSlug = trim((string) ($input['project_slug'] ?? ''));
        if ($songSlug === '' || $projectSlug === '') {
            return $this->error('song_slug and project_slug are required', 422);
        }
        $this->store->linkSongProject(
            $songSlug, $projectSlug,
            isset($input['role']) ? (string) $input['role'] : null,
            (int) ($input['sort_order'] ?? 0)
        );

        return $this->ok(['ok' => true], 201);
    }

    /** @param array<string, mixed> $query */
    private function unlinkProject(array $query): array
    {
        $songSlug = trim((string) ($query['song_slug'] ?? ''));
        $projectSlug = trim((string) ($query['project_slug'] ?? ''));
        if ($songSlug === '' || $projectSlug === '') {
            return $this->error('song_slug and project_slug are required', 422);
        }
        if (! $this->store->unlinkSongProject($songSlug, $projectSlug)) {
            return $this->error('Link not found', 404);
        }

        return $this->ok(['ok' => true]);
    }

    /**
     * Song→project links resolved to live project payloads.
     *
     * @return array<int, array<string, mixed>>
     */
    private function songProjects(string $songSlug): array
    {
        return array_map(
            fn (array $link) => $this->songProjectRow($link),
            $this->store->songProjectsForSong($songSlug)
        );
    }

    /**
     * @param  array<string, mixed>  $link  Raw song_projects row.
     * @return array<string, mixed>
     */
    private function songProjectRow(array $link): array
    {
        $project = $this->store->find('projects', (string) $link['project_slug']);
        $payload = $project === null ? null : json_decode(json_encode($project), true);

        return [
            'song_slug' => $link['song_slug'],
            'project_slug' => $link['project_slug'],
            'role' => $link['role'],
            'sort_order' => (int) $link['sort_order'],
            'project' => is_array($payload) ? $payload : null,
        ];
    }

    /** @param array<string, mixed> $t */
    private function publicTrack(array $t): array
    {
        return [
            'id' => (int) $t['id'],
            'song_slug' => $t['song_slug'],
            'track_type' => $t['track_type'],
            'title' => $t['title'],
            'file_path' => $t['file_path'],
            'duration' => $t['duration'] !== null ? (int) $t['duration'] : null,
            'bpm' => $t['bpm'] !== null ? (int) $t['bpm'] : null,
            'musical_key' => $t['musical_key'],
            'time_signature' => $t['time_signature'],
            'sample_rate' => $t['sample_rate'] !== null ? (int) $t['sample_rate'] : null,
            'bit_depth' => $t['bit_depth'] !== null ? (int) $t['bit_depth'] : null,
            'waveform_data' => isset($t['waveform_data']) ? json_decode((string) $t['waveform_data'], true) : null,
            'position' => (int) $t['position'],
            'status' => $t['status'],
        ];
    }

    /** @param array<string, mixed> $m */
    private function publicMilestone(array $m): array
    {
        return [
            'id' => (int) $m['id'],
            'project_slug' => $m['project_slug'],
            'title' => $m['title'],
            'description' => $m['description'],
            'due_date' => $m['due_date'],
            'status' => $m['status'],
            'position' => (int) $m['position'],
        ];
    }
}
