<?php

declare(strict_types=1);

namespace Trellis\Node\Api;

use Trellis\Node\Content\ContentStore;

/**
 * Public site search (H.3 primitive 12, node half).
 *
 * GET /api/search?q=… returns grouped hits across the node's public
 * surfaces: published content items, store catalog, geo features, and
 * media assets. Control's federated search calls this per online node
 * and merges results — nodes never federate with each other directly.
 */
final class SearchApi
{
    public function __construct(private readonly ContentStore $store) {}

    /** @return array{status: int, body: mixed} */
    public function handle(string $method, string $path, array $query, array $input, ?array $actor): array
    {
        if ($method !== 'GET' || $path !== '/api/search') {
            return $this->error('Not found.', 404);
        }
        $q = trim((string) ($query['q'] ?? ''));
        if (mb_strlen($q) < 2) {
            return $this->error('q must be at least 2 characters.', 422);
        }
        $per = max(1, min(50, (int) ($query['per_group'] ?? 10)));

        return $this->ok([
            'q' => $q,
            'content' => $this->store->searchContentItems($q, $per),
            'catalog' => $this->store->searchCatalogItems($q, $per),
            'geo' => $this->store->searchGeoFeatures($q, $per),
            'media' => $this->store->searchMediaAssets($q, $per),
        ]);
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
