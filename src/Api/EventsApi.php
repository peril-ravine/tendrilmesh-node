<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Api;

use TendrilMesh\Node\Content\ContentStore;

/**
 * Events & Venues API — ported from PerilRavine's Event/Venue models.
 *
 * Events remain content_items in the `events` collection (JSON payload:
 * title, slug, start_at, end_at, location, event_type, ...). A payload may
 * carry `venue_slug`, which the read endpoints resolve to a full venue row.
 * Venues are first-class rows ported from the original schema (name,
 * location, address, notes, rating, setup/accessibility notes).
 *
 * Public surface:
 *   GET /api/venues[?search&per_page]
 *   GET /api/venues/{slug}
 *   GET /api/events[?upcoming=1]
 *   GET /api/events/{slug}
 *
 * Admin surface (role admin|superAdmin):
 *   GET    /api/admin/venues[?status&search]
 *   POST   /api/admin/venues
 *   PUT    /api/admin/venues/{id}
 *   DELETE /api/admin/venues/{id}
 */
final class EventsApi
{
    use ApiResponses;

    public function __construct(
        private readonly ContentStore $store,
    ) {}

    // ------------------------------------------------------------------
    // Public endpoints
    // ------------------------------------------------------------------

    /** @param array<string, mixed> $query */
    public function venues(array $query): array
    {
        $page = $this->store->venuesPage($query);

        return $this->ok([
            'data' => array_map(fn (array $v) => $this->publicVenue($v), $page['data']),
            'total' => $page['total'],
        ]);
    }

    public function venue(string $slug): array
    {
        $venue = $this->store->findVenueBySlug($slug);
        if ($venue === null || ($venue['status'] ?? '') === 'archived') {
            return $this->error('Venue not found', 404);
        }

        return $this->ok(['venue' => $this->publicVenue($venue)]);
    }

    /** @param array<string, mixed> $query */
    public function events(array $query): array
    {
        $items = $this->store->published('events');
        $upcomingOnly = ! empty($query['upcoming']);
        $now = date('Y-m-d H:i:s');

        $events = [];
        foreach ($items as $item) {
            $payload = json_decode(json_encode($item), true);
            if (! is_array($payload)) {
                continue;
            }
            if ($upcomingOnly) {
                $start = (string) ($payload['start_at'] ?? $payload['date'] ?? '');
                if ($start !== '' && $start < $now) {
                    continue;
                }
            }
            $payload['venue'] = $this->resolveVenue($payload) ?? $payload['venue'] ?? null;
            $events[] = $payload;
        }

        return $this->ok(['data' => $events, 'total' => count($events)]);
    }

    public function event(string $slug): array
    {
        $item = $this->store->find('events', $slug);
        if ($item === null) {
            return $this->error('Event not found', 404);
        }
        $payload = json_decode(json_encode($item), true);
        if (! is_array($payload)) {
            return $this->error('Event not found', 404);
        }
        // find() ignores the content_items status column — honor a status
        // field inside the payload so drafts don't leak publicly.
        $status = $payload['status'] ?? 'published';
        if ($status !== 'published') {
            return $this->error('Event not found', 404);
        }
        $payload['venue'] = $this->resolveVenue($payload) ?? $payload['venue'] ?? null;

        return $this->ok(['event' => $payload]);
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
            $method === 'GET' && $path === '/api/admin/venues' => $this->ok($this->store->venuesPage($query)),
            $method === 'POST' && $path === '/api/admin/venues' => $this->createVenue($input),
            $method === 'PUT' && preg_match('#^/api/admin/venues/(\d+)$#', $path, $m) === 1 => $this->updateVenue((int) $m[1], $input),
            $method === 'DELETE' && preg_match('#^/api/admin/venues/(\d+)$#', $path, $m) === 1 => $this->deleteVenue((int) $m[1]),
            default => null,
        };
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    /** @param array<string, mixed> $input */
    private function createVenue(array $input): array
    {
        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '') {
            return $this->error('name is required', 422);
        }
        $venue = $this->store->createVenue($input);

        return $this->ok(['ok' => true, 'venue' => $this->publicVenue($venue)], 201);
    }

    /** @param array<string, mixed> $input */
    private function updateVenue(int $id, array $input): array
    {
        if ($this->store->findVenue($id) === null) {
            return $this->error('Venue not found', 404);
        }
        $this->store->updateVenue($id, $input);

        return $this->ok(['ok' => true, 'venue' => $this->publicVenue($this->store->findVenue($id))]);
    }

    private function deleteVenue(int $id): array
    {
        if (! $this->store->deleteVenue($id)) {
            return $this->error('Venue not found', 404);
        }

        return $this->ok(['ok' => true]);
    }

    /**
     * Resolve an event payload's `venue_slug` to a venue row.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    private function resolveVenue(array $payload): ?array
    {
        $slug = $payload['venue_slug'] ?? $payload['venue'] ?? null;
        if (! is_string($slug) || $slug === '') {
            return null;
        }
        $venue = $this->store->findVenueBySlug($slug);

        return $venue === null ? null : $this->publicVenue($venue);
    }

    /** @param array<string, mixed> $venue */
    private function publicVenue(array $venue): array
    {
        $stats = $this->store->venueRatingStats((int) $venue['id']);

        return [
            'id' => (int) $venue['id'],
            'slug' => $venue['slug'],
            'name' => $venue['name'],
            'location' => $venue['location'],
            'address' => $venue['address'],
            'contact' => $venue['contact'] ?? null,
            'contact_name' => $venue['contact_name'] ?? null,
            'contact_email' => $venue['contact_email'] ?? null,
            'contact_phone' => $venue['contact_phone'] ?? null,
            'capacity' => $venue['capacity'] !== null ? (int) $venue['capacity'] : null,
            'has_bar' => (bool) ($venue['has_bar'] ?? false),
            'has_kitchen' => (bool) ($venue['has_kitchen'] ?? false),
            'has_stage' => (bool) ($venue['has_stage'] ?? false),
            'has_pa' => (bool) ($venue['has_pa'] ?? false),
            'website' => $venue['website'] ?? null,
            'social_media' => self::jsonList($venue['social_media'] ?? null),
            'floor_plan' => $venue['floor_plan'] ?? null,
            'cover_image' => $venue['cover_image'] ?? null,
            'interior_images' => self::jsonList($venue['interior_images'] ?? null),
            'notes' => $venue['notes'],
            'rating' => $venue['rating'] !== null ? (int) $venue['rating'] : null,
            'rating_avg' => $stats['avg'],
            'rating_count' => $stats['count'],
            'setup_notes' => $venue['setup_notes'],
            'accessibility_notes' => $venue['accessibility_notes'],
            'status' => $venue['status'],
        ];
    }

    /** Decode a JSON-array TEXT column to a list (empty when unset). */
    private static function jsonList(mixed $raw): array
    {
        if (! is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? array_values($decoded) : [];
    }
}
