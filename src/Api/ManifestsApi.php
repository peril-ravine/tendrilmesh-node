<?php

declare(strict_types=1);

namespace Trellis\Node\Api;

use Trellis\Node\Content\ContentStore;

/**
 * Load manifests — generic weight-and-balance for aircraft, vehicles,
 * vessels, or any payload-limited conveyance (wildcard aviation /
 * hospitality / freight pillar).
 *
 * A manifest names a conveyance with `max_payload_kg` (and optionally
 * `max_entries` seats/slots). Entries are weighed cargo or passengers,
 * optionally carrying a `moment_arm` so the summary can report a
 * centroid. Payload/seat limits are enforced at add time — an
 * over-limit entry is rejected rather than silently overflowing.
 *
 * Routes (admin unless noted):
 *   GET    /api/manifests                      list (public — ops boards)
 *   GET    /api/manifests/{id}                 detail + entries + summary
 *   POST   /api/manifests                      {name, kind?, max_payload_kg, max_entries?, metadata?}
 *   POST   /api/manifests/{id}/entries         {label, kind?, weight_kg, moment_arm?, position?}
 *   DELETE /api/manifests/{id}/entries/{eid}
 *   POST   /api/manifests/{id}/status          {status: open|locked|departed|closed}
 */
final class ManifestsApi
{
    private const KINDS = ['aircraft', 'vehicle', 'vessel', 'other'];

    private const STATUSES = ['open', 'locked', 'departed', 'closed'];

    public function __construct(
        private readonly ContentStore $store,
    ) {}

    /** @return array{status: int, body: mixed} */
    public function handle(string $method, string $path, array $query, array $input, ?array $actor): array
    {
        if ($path === '/api/manifests' || str_starts_with($path, '/api/manifests/')) {
            return $this->route($method, $path, $input, $actor);
        }

        return $this->error('Not found.', 404);
    }

    /** @return array{status: int, body: mixed} */
    private function route(string $method, string $path, array $input, ?array $actor): array
    {
        $isAdmin = $actor !== null && in_array($actor['role'] ?? '', ['admin', 'superAdmin'], true);

        if ($path === '/api/manifests' && $method === 'GET') {
            return $this->ok(['manifests' => array_map(
                fn ($m) => $this->present($m),
                $this->store->manifests(isset($query['status']) ? (string) $query['status'] : null),
            )]);
        }
        if ($path === '/api/manifests' && $method === 'POST') {
            if (! $isAdmin) {
                return $this->error('Admin role required.', 403);
            }

            return $this->create($input, $actor);
        }

        if (preg_match('#^/api/manifests/(\d+)$#', $path, $m) === 1 && $method === 'GET') {
            return $this->show((int) $m[1]);
        }

        if (! $isAdmin) {
            return $this->error('Admin role required.', 403);
        }

        if (preg_match('#^/api/manifests/(\d+)/entries$#', $path, $m) === 1 && $method === 'POST') {
            return $this->addEntry((int) $m[1], $input);
        }
        if (preg_match('#^/api/manifests/(\d+)/entries/(\d+)$#', $path, $m) === 1 && $method === 'DELETE') {
            $this->store->removeManifestEntry((int) $m[2]);

            return $this->ok(['deleted' => true]);
        }
        if (preg_match('#^/api/manifests/(\d+)/status$#', $path, $m) === 1 && $method === 'POST') {
            return $this->setStatus((int) $m[1], $input);
        }

        return $this->error('Not found.', 404);
    }

    private function create(array $input, ?array $actor): array
    {
        $name = trim((string) ($input['name'] ?? ''));
        $max = (float) ($input['max_payload_kg'] ?? -1);
        if ($name === '' || $max <= 0) {
            return $this->error('name and a positive max_payload_kg are required.', 422);
        }
        $kind = (string) ($input['kind'] ?? 'aircraft');
        if (! in_array($kind, self::KINDS, true)) {
            return $this->error('kind must be one of: '.implode(', ', self::KINDS), 422);
        }
        $id = $this->store->createManifest([
            'name' => $name,
            'kind' => $kind,
            'max_payload_kg' => $max,
            'max_entries' => (int) ($input['max_entries'] ?? 0),
            'metadata' => is_array($input['metadata'] ?? null) ? $input['metadata'] : null,
            'created_by' => $actor['user_id'] ?? null,
        ]);

        return $this->ok(['manifest' => $this->store->findManifest($id)], 201);
    }

    private function show(int $id): array
    {
        $manifest = $this->store->findManifest($id);
        if ($manifest === null) {
            return $this->error('Manifest not found.', 404);
        }
        $entries = $this->store->manifestEntries($id);

        return $this->ok([
            'manifest' => $this->present($manifest),
            'entries' => $entries,
            'summary' => $this->store->manifestSummary($manifest, $entries),
        ]);
    }

    private function addEntry(int $manifestId, array $input): array
    {
        $manifest = $this->store->findManifest($manifestId);
        if ($manifest === null) {
            return $this->error('Manifest not found.', 404);
        }
        if (($manifest['status'] ?? 'open') !== 'open') {
            return $this->error('Manifest is '.$manifest['status'].' — entries are locked.', 409);
        }
        $label = trim((string) ($input['label'] ?? ''));
        $weight = (float) ($input['weight_kg'] ?? -1);
        if ($label === '' || $weight <= 0) {
            return $this->error('label and a positive weight_kg are required.', 422);
        }
        $entries = $this->store->manifestEntries($manifestId);
        $maxEntries = (int) ($manifest['max_entries'] ?? 0);
        if ($maxEntries > 0 && count($entries) >= $maxEntries) {
            return $this->error("Manifest is full ({$maxEntries} entries).", 409);
        }
        $current = array_sum(array_map(fn ($e) => (float) $e['weight_kg'], $entries));
        if ($current + $weight > (float) $manifest['max_payload_kg']) {
            return $this->error(sprintf(
                'Over payload: %.1f + %.1f kg exceeds %.1f kg max.',
                $current, $weight, (float) $manifest['max_payload_kg'],
            ), 422);
        }
        $entryId = $this->store->addManifestEntry($manifestId, [
            'label' => $label,
            'kind' => (string) ($input['kind'] ?? 'cargo'),
            'weight_kg' => $weight,
            'moment_arm' => isset($input['moment_arm']) ? (float) $input['moment_arm'] : null,
            'position' => isset($input['position']) ? (string) $input['position'] : null,
        ]);

        $entries = $this->store->manifestEntries($manifestId);
        $entry = null;
        foreach ($entries as $e) {
            if ((int) $e['id'] === $entryId) {
                $entry = $e;
                break;
            }
        }

        return $this->ok([
            'entry' => $entry,
            'summary' => $this->store->manifestSummary($manifest, $entries),
        ], 201);
    }

    private function setStatus(int $id, array $input): array
    {
        $status = (string) ($input['status'] ?? '');
        if (! in_array($status, self::STATUSES, true)) {
            return $this->error('status must be one of: '.implode(', ', self::STATUSES), 422);
        }
        if ($this->store->findManifest($id) === null) {
            return $this->error('Manifest not found.', 404);
        }
        $this->store->setManifestStatus($id, $status);

        return $this->ok(['id' => $id, 'status' => $status]);
    }

    /** @param  array<string, mixed>  $m */
    private function present(array $m): array
    {
        $m['metadata'] = isset($m['metadata']) ? json_decode((string) $m['metadata'], true) : null;

        return $m;
    }

    /** @return array{status: int, body: mixed} */
    private function ok(mixed $body, int $status = 200): array
    {
        return ['status' => $status, 'body' => $body];
    }

    /** @return array{status: int, body: mixed} */
    private function error(string $message, int $status): array
    {
        return ['status' => $status, 'body' => ['error' => $message]];
    }
}
