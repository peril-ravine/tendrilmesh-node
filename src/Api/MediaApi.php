<?php

declare(strict_types=1);

namespace Trellis\Node\Api;

use Trellis\Node\Content\ContentStore;

/**
 * Rich media registry + timestamped review markers (H.3 primitive 11).
 *
 * Media files themselves are served through the existing asset/user-
 * asset pipeline; this API registers metadata (kind, duration, mime)
 * and hosts timestamped comments for video/audio review. Expiring
 * share links come from the generic /api/vault share-link table —
 * create one with resource_type 'media'.
 *
 * Routes (all under /api/media):
 *   GET    /assets[?kind]            list published media
 *   POST   /assets                   register {title,kind,path,...} (auth)
 *   GET    /assets/{id}              detail + markers
 *   GET    /assets/{id}/markers      markers (?unresolved=1)
 *   POST   /assets/{id}/markers      {timestamp_sec, body} (auth)
 *   PATCH  /markers/{id}             {resolved?} (owner/admin/marker author)
 *   DELETE /markers/{id}             remove marker (same rights)
 */
final class MediaApi
{
    public function __construct(private readonly ContentStore $store) {}

    /** @return array{status: int, body: mixed} */
    public function handle(string $method, string $path, array $query, array $input, ?array $actor): array
    {
        $rest = substr($path, strlen('/api/media'));
        $rest = $rest === '' ? '/' : $rest;

        if ($rest === '/assets' && $method === 'GET') {
            return $this->ok(['assets' => $this->store->mediaAssets($query['kind'] ?? null)]);
        }
        if ($rest === '/assets' && $method === 'POST') {
            return $this->createAsset($actor, $input);
        }
        if (preg_match('#^/assets/(\d+)$#', $rest, $m) === 1 && $method === 'GET') {
            return $this->assetDetail((int) $m[1]);
        }
        if (preg_match('#^/assets/(\d+)/markers$#', $rest, $m) === 1 && $method === 'GET') {
            $media = $this->store->findMediaAsset((int) $m[1]);
            if ($media === null) {
                return $this->error('Media not found.', 404);
            }

            return $this->ok(['markers' => $this->store->mediaMarkers((int) $m[1], ! isset($query['unresolved']))]);
        }
        if (preg_match('#^/assets/(\d+)/markers$#', $rest, $m) === 1 && $method === 'POST') {
            return $this->createMarker($actor, (int) $m[1], $input);
        }
        if (preg_match('#^/markers/(\d+)$#', $rest, $m) === 1 && $method === 'PATCH') {
            return $this->updateMarker($actor, (int) $m[1], $input);
        }
        if (preg_match('#^/markers/(\d+)$#', $rest, $m) === 1 && $method === 'DELETE') {
            return $this->deleteMarker($actor, (int) $m[1]);
        }

        return $this->error('Not found.', 404);
    }

    private function isAdmin(array $actor): bool
    {
        return in_array($actor['role'] ?? '', ['admin', 'superAdmin'], true);
    }

    /** @param  array<string, mixed>|null  $actor  @param  array<string, mixed>  $input */
    private function createAsset(?array $actor, array $input): array
    {
        if ($actor === null) {
            return $this->error('Authentication required.', 401);
        }
        if (($input['path'] ?? '') === '') {
            return $this->error('path is required.', 422);
        }
        $kind = (string) ($input['kind'] ?? 'video');
        if (! in_array($kind, ['video', 'audio', 'image', 'document'], true)) {
            return $this->error('kind must be video|audio|image|document.', 422);
        }
        $id = $this->store->createMediaAsset($input, (int) $actor['user_id']);

        return $this->ok(['asset' => $this->store->findMediaAsset($id)], 201);
    }

    private function assetDetail(int $id): array
    {
        $asset = $this->store->findMediaAsset($id);
        if ($asset === null) {
            return $this->error('Media not found.', 404);
        }

        return $this->ok(['asset' => $asset, 'markers' => $this->store->mediaMarkers($id)]);
    }

    /** @param  array<string, mixed>|null  $actor  @param  array<string, mixed>  $input */
    private function createMarker(?array $actor, int $mediaId, array $input): array
    {
        if ($actor === null) {
            return $this->error('Authentication required.', 401);
        }
        $media = $this->store->findMediaAsset($mediaId);
        if ($media === null) {
            return $this->error('Media not found.', 404);
        }
        $ts = (int) ($input['timestamp_sec'] ?? -1);
        $body = trim((string) ($input['body'] ?? ''));
        if ($ts < 0 || $body === '') {
            return $this->error('timestamp_sec and body are required.', 422);
        }
        $id = $this->store->createMediaMarker($mediaId, (int) $actor['user_id'], $ts, $body);

        return $this->ok(['marker' => $this->store->findMediaMarker($id)], 201);
    }

    /** @param  array<string, mixed>|null  $actor  @param  array<string, mixed>  $input */
    private function updateMarker(?array $actor, int $id, array $input): array
    {
        $marker = $this->thisMarker($actor, $id);
        if ($marker === null) {
            return $this->error('Marker not found.', 404);
        }
        if (array_key_exists('resolved', $input)) {
            $this->store->setMediaMarkerResolved($id, (bool) $input['resolved']);
        }

        return $this->ok(['marker' => $this->store->findMediaMarker($id)]);
    }

    /** @param  array<string, mixed>|null  $actor */
    private function deleteMarker(?array $actor, int $id): array
    {
        $marker = $this->thisMarker($actor, $id);
        if ($marker === null) {
            return $this->error('Marker not found.', 404);
        }
        $this->store->db()->prepare('DELETE FROM media_markers WHERE id = :id')->execute(['id' => $id]);

        return $this->ok(['deleted' => $id]);
    }

    /** Marker visible to actor: own marker, media owner, or admin. */
    private function thisMarker(?array $actor, int $id): ?array
    {
        $marker = $this->store->findMediaMarker($id);
        if ($marker === null) {
            return null;
        }
        if ($actor === null) {
            return null;
        }
        $media = $this->store->findMediaAsset((int) $marker['media_id']);
        $isAuthor = (int) ($marker['user_id'] ?? 0) === (int) $actor['user_id'];
        $isOwner = $media !== null && (int) ($media['owner_id'] ?? 0) === (int) $actor['user_id'];
        if (! $isAuthor && ! $isOwner && ! $this->isAdmin($actor)) {
            return null;
        }

        return $marker;
    }

    /** @return array{status: int, body: mixed} */
    private function ok(mixed $body): array
    {
        return ['status' => 200, 'body' => $body];
    }

    private function error(string $message, int $status = 400): array
    {
        return ['status' => $status, 'body' => ['error' => $message]];
    }
}
