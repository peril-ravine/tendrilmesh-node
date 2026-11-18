<?php

declare(strict_types=1);

namespace Trellis\Node\Api;

use Trellis\Node\Content\ContentStore;
use Trellis\Node\Geo\GeoMath;

/**
 * Geospatial content + zone matching (H.3 primitive 8, server half).
 *
 * geo_features stores GeoJSON (Point/LineString/Polygon/Multi*) with
 * arbitrary properties — watersheds, pickup zones, dispatch areas,
 * venue pins. /api/geo/near answers "which features cover or are near
 * this coordinate" using haversine distance for points and ray-cast
 * point-in-polygon for areas. The client-side offline outbox lives in
 * trellis-frontend packages/shared.
 *
 * Routes (all under /api/geo):
 *   GET    /features?collection=    list (public)
 *   POST   /features                create (auth)
 *   PATCH  /features/{id}           update geometry/properties (creator or admin)
 *   DELETE /features/{id}           remove (creator or admin)
 *   GET    /near?lat&lng&radius_km&collection=  zone + radius match
 */
final class GeoApi
{
    public function __construct(private readonly ContentStore $store) {}

    /** @return array{status: int, body: mixed} */
    public function handle(string $method, string $path, array $query, array $input, ?array $actor): array
    {
        $rest = substr($path, strlen('/api/geo'));
        $rest = $rest === '' ? '/' : $rest;

        if ($rest === '/features' && $method === 'GET') {
            return $this->ok(['features' => $this->store->geoFeatures($query['collection'] ?? null)]);
        }
        if ($rest === '/features' && $method === 'POST') {
            return $this->create($actor, $input);
        }
        if (preg_match('#^/features/(\d+)$#', $rest, $m) === 1 && $method === 'PATCH') {
            return $this->update($actor, (int) $m[1], $input);
        }
        if (preg_match('#^/features/(\d+)$#', $rest, $m) === 1 && $method === 'DELETE') {
            return $this->remove($actor, (int) $m[1]);
        }
        if ($rest === '/near' && $method === 'GET') {
            return $this->near($query);
        }

        return $this->error('Not found.', 404);
    }

    private function isAdmin(?array $actor): bool
    {
        return $actor !== null && in_array($actor['role'] ?? '', ['admin', 'superAdmin'], true);
    }

    /** @param  array<string, mixed>|null  $actor  @param  array<string, mixed>  $input */
    private function create(?array $actor, array $input): array
    {
        if ($actor === null) {
            return $this->error('Authentication required.', 401);
        }
        $geojson = $input['geojson'] ?? null;
        $type = is_array($geojson) ? ($geojson['type'] ?? null) : null;
        if (! in_array($type, ['Point', 'LineString', 'Polygon', 'MultiPoint', 'MultiLineString', 'MultiPolygon'], true)) {
            return $this->error('geojson.type must be a supported GeoJSON geometry.', 422);
        }
        $kind = (string) ($input['kind'] ?? $type);
        $props = $input['properties'] ?? [];
        $id = $this->store->createGeoFeature(
            (string) ($input['collection'] ?? 'default'),
            $kind,
            $geojson,
            is_array($props) ? $props : [],
            $actor['user_id'] ?? null
        );

        return $this->ok(['feature' => $this->store->findGeoFeature($id)], 201);
    }

    /** @param  array<string, mixed>|null  $actor */
    private function remove(?array $actor, int $id): array
    {
        $feature = $this->store->findGeoFeature($id);
        if ($feature === null) {
            return $this->error('Feature not found.', 404);
        }
        $isOwner = $actor !== null
            && ($actor['user_id'] ?? null) !== null
            && (int) $feature['created_by'] === (int) $actor['user_id'];
        if (! $isOwner && ! $this->isAdmin($actor)) {
            return $this->error('Only the creator or an admin can delete.', 403);
        }
        $this->store->deleteGeoFeature($id);

        return $this->ok(['deleted' => $id]);
    }

    /**
     * Live-update a feature — position fixes from field devices, status
     * flips on dispatch pins, housekeeping state on cabin markers.
     * `properties` merges shallowly (null deletes a key).
     *
     * @param  array<string, mixed>|null  $actor  @param  array<string, mixed>  $input
     */
    private function update(?array $actor, int $id, array $input): array
    {
        if ($actor === null) {
            return $this->error('Authentication required.', 401);
        }
        $feature = $this->store->findGeoFeature($id);
        if ($feature === null) {
            return $this->error('Feature not found.', 404);
        }
        $isOwner = $actor !== null
            && ($actor['user_id'] ?? null) !== null
            && (int) $feature['created_by'] === (int) $actor['user_id'];
        if (! $isOwner && ! $this->isAdmin($actor)) {
            return $this->error('Only the creator or an admin can update.', 403);
        }
        $geojson = $input['geojson'] ?? null;
        if ($geojson !== null) {
            $type = is_array($geojson) ? ($geojson['type'] ?? null) : null;
            if (! in_array($type, ['Point', 'LineString', 'Polygon', 'MultiPoint', 'MultiLineString', 'MultiPolygon'], true)) {
                return $this->error('geojson.type must be a supported GeoJSON geometry.', 422);
            }
        }
        $properties = $input['properties'] ?? null;
        $this->store->updateGeoFeature(
            $id,
            is_array($geojson) ? $geojson : null,
            is_array($properties) ? $properties : null,
        );

        return $this->ok(['feature' => $this->store->findGeoFeature($id)]);
    }

    /** Zone containment + haversine proximity. */
    private function near(array $query): array
    {
        if (! isset($query['lat'], $query['lng'])
            || ! is_numeric($query['lat']) || ! is_numeric($query['lng'])) {
            return $this->error('lat and lng are required and must be numeric.', 422);
        }
        $lat = (float) $query['lat'];
        $lng = (float) $query['lng'];
        $radiusKm = max(0.0, (float) ($query['radius_km'] ?? '5'));
        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
            return $this->error('lat and lng are required and must be valid.', 422);
        }
        $matches = [];
        foreach ($this->store->geoFeatures($query['collection'] ?? null) as $f) {
            $hit = $this->featureMatch($f, $lat, $lng, $radiusKm);
            if ($hit !== null) {
                $f['match'] = $hit;
                $matches[] = $f;
            }
        }

        return $this->ok(['features' => $matches]);
    }

    /**
     * @param  array<string, mixed>  $feature
     * @return array{distance_km: float, relation: string}|null
     */
    private function featureMatch(array $feature, float $lat, float $lng, float $radiusKm): ?array
    {
        $geo = $feature['geojson'] ?? [];
        $type = $geo['type'] ?? '';
        $coords = $geo['coordinates'] ?? null;

        // Polygon containment wins regardless of radius.
        if (in_array($type, ['Polygon', 'MultiPolygon'], true)
            && $this->pointInPolygon($lat, $lng, $coords, $type)) {
            return ['distance_km' => 0.0, 'relation' => 'contains'];
        }

        // Distance to nearest vertex/point.
        $points = $this->samplePoints($geo);
        $min = null;
        foreach ($points as [$plat, $plng]) {
            $d = $this->haversineKm($lat, $lng, $plat, $plng);
            $min = $min === null ? $d : min($min, $d);
        }
        if ($min !== null && $min <= $radiusKm) {
            return ['distance_km' => round($min, 3), 'relation' => 'near'];
        }

        return null;
    }

    /** Flatten a geometry to [lat,lng] sample points. */
    private function samplePoints(array $geo): array
    {
        $out = [];
        $walk = function ($node) use (&$walk, &$out): void {
            if (! is_array($node)) {
                return;
            }
            if (isset($node[0]) && is_numeric($node[0]) && isset($node[1]) && is_numeric($node[1])
                && ! is_array($node[0])) {
                $out[] = [(float) $node[1], (float) $node[0]]; // GeoJSON is [lng,lat]

                return;
            }
            foreach ($node as $child) {
                $walk($child);
            }
        };
        $walk($geo['coordinates'] ?? []);

        return $out;
    }

    /** Ray-casting point-in-polygon for Polygon/MultiPolygon. */
    private function pointInPolygon(float $lat, float $lng, mixed $coords, string $type): bool
    {
        $polys = $type === 'Polygon' ? [$coords] : (is_array($coords) ? $coords : []);
        foreach ($polys as $poly) {
            // $poly = [exteriorRing, hole1, ...]; inside exterior and outside all holes
            if (! $this->inRing($lat, $lng, $poly[0] ?? [])) {
                continue;
            }
            $inHole = false;
            for ($i = 1; $i < count($poly); $i++) {
                if ($this->inRing($lat, $lng, $poly[$i])) {
                    $inHole = true;
                    break;
                }
            }
            if (! $inHole) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<int, array{0: float, 1: float}>  $ring  GeoJSON [lng,lat] pairs */
    private function inRing(float $lat, float $lng, array $ring): bool
    {
        $inside = false;
        $n = count($ring);
        for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
            $xi = (float) $ring[$i][0];
            $yi = (float) $ring[$i][1];
            $xj = (float) $ring[$j][0];
            $yj = (float) $ring[$j][1];
            if ((($yi > $lat) !== ($yj > $lat))
                && ($lng < ($xj - $xi) * ($lat - $yi) / ($yj - $yi) + $xi)) {
                $inside = ! $inside;
            }
        }

        return $inside;
    }

    private function haversineKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        return GeoMath::haversineKm($lat1, $lng1, $lat2, $lng2);
    }

    /** @return array{status: int, body: mixed} */
    private function ok(mixed $body, int $status = 200): array
    {
        return ['status' => $status, 'body' => $body];
    }

    private function error(string $message, int $status = 400): array
    {
        return ['status' => $status, 'body' => ['error' => $message]];
    }
}
