<?php

declare(strict_types=1);

namespace TendrilMesh\Node\World;

use TendrilMesh\Node\Content\ContentStore;

/**
 * The hub-maintained world map: a seeded terrain grid every village
 * node renders identically — hills, forests, marshes, deserts, rivers.
 *
 * Generated once and persisted in the content store; regenerated only
 * when missing or when the seed changes. Villages claim atlas cells
 * around this geography, so features line up across the whole mesh.
 */
final class WorldMap
{
    public const SEED = 20260214;

    /** Grid radius in atlas cells — the map grows via expandTo(). */
    public const RADIUS = 8;

    /**
     * Cluster-spiral world structure: the atlas is tiled by clusters
     * of ~13-cell diameter (a village plus its countryside). Clusters
     * sit on a hex spiral outward from the centre; the world starts
     * with [INITIAL_CLUSTERS] and gains [CLUSTERS_PER_VILLAGE] fresh
     * rim clusters each time a village is hosted, so there is always
     * room to randomize where the next settlement lands.
     */
    public const INITIAL_CLUSTERS = 15;

    public const CLUSTERS_PER_VILLAGE = 5;

    /** Chebyshev radius of a cluster — 2×6+1 = 13-cell diameter. */
    public const CLUSTER_RADIUS = 6;

    /** Atlas-cell spacing between neighbouring cluster centres. */
    private const CLUSTER_STEP_X = 13.0;

    private const CLUSTER_STEP_Y = 11.0;

    private const KV_KEY = 'village_world_v1';

    /** @var array<string, string>|null */
    private ?array $cells = null;

    /** @var array<int, array{x: int, y: int, ring: int}>|null */
    private ?array $clusters = null;

    private int $radius = self::RADIUS;

    /** Active terrain seed — SEED by default, replaced on regenerate(). */
    private int $seed = self::SEED;

    public function __construct(private readonly ContentStore $store) {}

    /**
     * Full world payload: terrain cells keyed 'gx,gy', bounds, seed.
     *
     * @return array{seed: int, radius: int, cells: array<string, string>, min_x: int, max_x: int, min_y: int, max_y: int}
     */
    public function data(): array
    {
        $cells = $this->cells();
        $r = $this->radius();

        return [
            'seed' => $this->seed,
            'radius' => $r,
            'cells' => $cells,
            'min_x' => -$r - 2,
            'max_x' => $r + 2,
            'min_y' => -$r - 2,
            'max_y' => $r + 2,
        ];
    }

    /** Active terrain seed — restores from the saved map on first read. */
    public function seed(): int
    {
        $this->cells();

        return $this->seed;
    }

    /** Current terrain radius in atlas cells. */
    public function radius(): int
    {
        $this->cells();

        return $this->radius;
    }

    /**
     * Regenerate the whole map under a fresh seed (random when none is
     * given) at base radius. Existing cells are discarded — callers
     * repositioning villages must do so explicitly afterwards.
     */
    public function regenerate(?int $seed = null): int
    {
        $this->seed = $seed ?? random_int(1, 2_000_000_000);
        $this->radius = self::RADIUS;
        $this->cells = null;
        $this->clusters = null;
        $this->generate();

        return $this->seed;
    }

    /** Terrain id for an atlas cell ('meadow' off-grid). */
    public function terrainAt(int $gx, int $gy): string
    {
        return $this->cells()[$gx.','.$gy] ?? 'meadow';
    }

    /** True when the cell is inside generated terrain (not off-map). */
    public function hasCell(int $gx, int $gy): bool
    {
        return isset($this->cells()[$gx.','.$gy]);
    }

    /**
     * Grow the map so atlas cell (gx, gy) plus [margin] cells around it
     * are covered by terrain. Existing cells are never rewritten —
     * new cells get noise-classified biomes and any rivers reaching
     * the old edge continue downhill into the new territory.
     */
    public function ensureCoverage(int $gx, int $gy, int $margin = 2): void
    {
        $need = max(abs($gx), abs($gy)) + $margin;
        $r = $this->radius();
        if ($need <= $r) {
            return;
        }
        $oldR = $r;
        $this->radius = $need;
        $cells = $this->cells();

        // Classify every new cell from the same noise fields.
        $elev = [];
        $moist = [];
        for ($x = -$need; $x <= $need; $x++) {
            for ($y = -$need; $y <= $need; $y++) {
                $k = $x.','.$y;
                if (isset($cells[$k])) {
                    continue;
                }
                $elev[$k] = $this->elevation($x, $y);
                $moist[$k] = $this->moisture($x, $y);
                $cells[$k] = $this->classify($elev[$k], $moist[$k]);
            }
        }

        // Continue rivers: each river cell on the old boundary seeds a
        // downhill walk into the new territory.
        $starts = [];
        foreach ($cells as $k => $t) {
            if ($t !== 'river' || ! $this->onOldBoundary($k, $oldR)) {
                continue;
            }
            $starts[] = $k;
        }
        foreach (array_slice($starts, 0, 8) as $sk) {
            [$x, $y] = array_map('intval', explode(',', $sk));
            $guard = 0;
            while ($guard++ < 100) {
                if (max(abs($x), abs($y)) >= $need) {
                    break;
                }
                // Only carve into cells that were newly added.
                $k = $x.','.$y;
                if (! isset($elev[$k])) {
                    break;
                }
                $cells[$k] = 'river';
                // Step downhill.
                $best = null;
                $bestE = INF;
                foreach ([[1, 0], [-1, 0], [0, 1], [0, -1]] as $d) {
                    $nx = $x + $d[0];
                    $ny = $y + $d[1];
                    $nk = $nx.','.$ny;
                    if (max(abs($nx), abs($ny)) > $need) {
                        continue;
                    }
                    // Never carve into pre-existing cells — rivers
                    // only extend into newly generated territory.
                    if (! isset($elev[$nk]) || $cells[$nk] === 'river') {
                        continue;
                    }
                    $score = $this->elevation($nx, $ny)
                        + $this->hash($nx, $ny, $this->seed + 9) * 0.02;
                    if ($score < $bestE) {
                        $bestE = $score;
                        $best = [$nx, $ny];
                    }
                }
                if ($best === null) {
                    break;
                }
                [$x, $y] = $best;
            }
        }

        $this->cells = $cells;
        $this->persist();
    }

    /** True when cell key sits on the edge of the previous radius. */
    private function onOldBoundary(string $key, int $oldR): bool
    {
        [$x, $y] = array_map('intval', explode(',', $key));
        if (max(abs($x), abs($y)) !== $oldR) {
            return false;
        }
        foreach ([[1, 0], [-1, 0], [0, 1], [0, -1]] as $d) {
            $nx = $x + $d[0];
            $ny = $y + $d[1];
            if (max(abs($nx), abs($ny)) > $oldR) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, string> */
    private function cells(): array
    {
        if ($this->cells !== null) {
            return $this->cells;
        }
        $raw = $this->store->kvGet(self::KV_KEY);
        $saved = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        if (is_array($saved) && is_int($saved['seed'] ?? null) && is_array($saved['cells'] ?? null)) {
            $this->seed = (int) $saved['seed'];
            $this->radius = max(self::RADIUS, (int) ($saved['radius'] ?? self::RADIUS));
            $this->clusters = is_array($saved['clusters'] ?? null)
                ? $saved['clusters']
                : null;

            return $this->cells = $saved['cells'];
        }

        return $this->cells = $this->generate();
    }

    /**
     * The world's settlement clusters in spiral order — each entry is
     * a candidate village site: {x, y} atlas-cell centre and its spiral
     * `ring` (0 = world heart). Lazily backfilled to
     * [INITIAL_CLUSTERS] for worlds saved before clusters existed.
     *
     * @return array<int, array{x: int, y: int, ring: int}>
     */
    public function clusters(): array
    {
        $this->cells();
        if ($this->clusters !== null && $this->clusters !== []) {
            return $this->clusters;
        }
        $this->clusters = $this->spiralClusters(self::INITIAL_CLUSTERS);
        $this->persist();

        return $this->clusters;
    }

    /**
     * Append [n] fresh clusters on the outer rim — the world grows five
     * sites each time a village is hosted, keeping placement choices
     * ahead of settlement. Returns the new cluster count.
     */
    public function expandClusters(int $n = self::CLUSTERS_PER_VILLAGE): int
    {
        $this->cells();
        $have = $this->clusters === null ? 0 : count($this->clusters);
        if ($have === 0) {
            $this->clusters();
            $have = count($this->clusters ?? []);
        }
        $fresh = array_slice($this->spiralClusterList($have + $n), $have);
        foreach ($fresh as $f) {
            $this->clusters[] = $f;
        }
        $this->persist();

        return count($this->clusters ?? []);
    }

    /**
     * The first [count] cluster centres of the hex spiral, mapped into
     * atlas cells. The whole lattice is rotated/reflected by the world
     * seed so each world deals a different spiral orientation.
     *
     * @return array<int, array{x: int, y: int, ring: int}>
     */
    private function spiralClusters(int $count): array
    {
        return array_slice($this->spiralClusterList($count), 0, $count);
    }

    /**
     * @return array<int, array{x: int, y: int, ring: int}>
     */
    private function spiralClusterList(int $count): array
    {
        $axial = $this->spiralAxial($count);
        $rot = $this->seed % 6;
        $mirror = $this->hash(0, 0, $this->seed + 77) > 0.5;
        $out = [];
        foreach ($axial as $i => [$q, $r]) {
            // Cube coords (x=q, z=r) → seed rotation + optional mirror.
            $cx = $q;
            $cz = $r;
            $cy = -$cx - $cz;
            if ($mirror) {
                [$cx, $cz] = [$cz, $cx];
                $cy = -$cx - $cz;
            }
            for ($k = 0; $k < $rot; $k++) {
                [$cx, $cy, $cz] = [-$cz, -$cx, -$cy];
            }
            $ring = $this->axialRing($q, $r);
            $out[] = [
                'x' => (int) round(self::CLUSTER_STEP_X * ($cx + $cz / 2.0)),
                'y' => (int) round(self::CLUSTER_STEP_Y * $cz),
                'ring' => $ring,
            ];
        }

        return $out;
    }

    /** Spiral ring index for an axial coordinate (Chebyshev-in-hex). */
    private function axialRing(int $q, int $r): int
    {
        $s = -$q - $r;

        return max(abs($q), abs($r), abs($s));
    }

    /**
     * Hex spiral of axial (q, r) coordinates, centre-first: ring k
     * contributes 6k cells, so the first 15 are the centre, its six
     * neighbours, and eight cells of the next ring.
     *
     * @return array<int, array{0: int, 1: int}>
     */
    private function spiralAxial(int $count): array
    {
        $out = [[0, 0]];
        // Cube neighbour directions, ordered so walking each side of a
        // ring traces its perimeter without revisiting cells.
        $dirs = [[1, -1, 0], [1, 0, -1], [0, 1, -1],
            [-1, 1, 0], [-1, 0, 1], [0, -1, 1]];
        for ($ring = 1; count($out) < $count; $ring++) {
            // Ring starts at cube (-ring, 0, ring) → axial (q=-ring, r=ring).
            $x = -$ring;
            $y = 0;
            $z = $ring;
            for ($side = 0; $side < 6 && count($out) < $count; $side++) {
                for ($step = 0; $step < $ring && count($out) < $count; $step++) {
                    $out[] = [$x, $z];
                    $x += $dirs[$side][0];
                    $y += $dirs[$side][1];
                    $z += $dirs[$side][2];
                }
            }
        }

        return $out;
    }

    private function persist(): void
    {
        $this->store->kvSet(self::KV_KEY, json_encode([
            'seed' => $this->seed,
            'radius' => $this->radius,
            'cells' => $this->cells,
            'clusters' => $this->clusters ?? [],
        ]));
    }

    /**
     * Seeded generation: value-noise elevation + moisture pick a base
     * biome per cell, then rivers carve downhill walks to the edge.
     *
     * @return array<string, string>
     */
    private function generate(): array
    {
        $r = self::RADIUS;
        $elev = [];
        $moist = [];
        foreach (range(-$r, $r) as $x) {
            foreach (range(-$r, $r) as $y) {
                $elev[$x.','.$y] = $this->elevation($x, $y);
                $moist[$x.','.$y] = $this->moisture($x, $y);
            }
        }

        $cells = [];
        foreach ($elev as $k => $e) {
            $cells[$k] = $this->classify($e, $moist[$k]);
        }

        // Rivers: start high, walk downhill to the map edge.
        $starts = [];
        foreach ($elev as $k => $e) {
            if ($e > 0.7) {
                $starts[$k] = $e;
            }
        }
        arsort($starts);
        foreach (array_slice(array_keys($starts), 0, 3, true) as $sk) {
            [$x, $y] = array_map('intval', explode(',', $sk));
            $guard = 0;
            while ($guard++ < 60) {
                $cells[$x.','.$y] = 'river';
                if (abs($x) >= $r || abs($y) >= $r) {
                    break;
                }
                // Step to the lowest-elevation neighbour (hash tiebreak).
                $best = null;
                $bestE = INF;
                foreach ([[1, 0], [-1, 0], [0, 1], [0, -1]] as $d) {
                    $nx = $x + $d[0];
                    $ny = $y + $d[1];
                    $nk = $nx.','.$ny;
                    if (! isset($elev[$nk]) || $cells[$nk] === 'river') {
                        continue;
                    }
                    $score = $elev[$nk] + $this->hash($nx, $ny, $this->seed + 9) * 0.02;
                    if ($score < $bestE) {
                        $bestE = $score;
                        $best = [$nx, $ny];
                    }
                }
                if ($best === null) {
                    break;
                }
                [$x, $y] = $best;
            }
        }

        $this->cells = $cells;
        $this->persist();

        return $cells;
    }

    /** Combined elevation noise in [0,1]. */
    private function elevation(int $x, int $y): float
    {
        return $this->vnoise($x, $y, $this->seed, 5.0) * 0.65
            + $this->vnoise($x, $y, $this->seed + 1, 2.5) * 0.35;
    }

    /** Combined moisture noise in [0,1]. */
    private function moisture(int $x, int $y): float
    {
        return $this->vnoise($x, $y, $this->seed + 2, 5.0) * 0.6
            + $this->vnoise($x, $y, $this->seed + 3, 2.5) * 0.4;
    }

    /** Biome classification from elevation + moisture. */
    private function classify(float $e, float $m): string
    {
        return match (true) {
            $e > 0.74 => 'mountain',
            $e > 0.62 => 'hill',
            $m > 0.68 && $e < 0.5 => 'marsh',
            $m < 0.3 && $e < 0.55 => 'desert',
            $m > 0.56 => 'forest',
            default => 'meadow',
        };
    }

    /** Smooth value noise in [0,1] from hashed lattice corners. */
    private function vnoise(int $x, int $y, int $seed, float $scale): float
    {
        $fx = $x / $scale;
        $fy = $y / $scale;
        $x0 = (int) floor($fx);
        $y0 = (int) floor($fy);
        $tx = $fx - $x0;
        $ty = $fy - $y0;
        $sx = $tx * $tx * (3 - 2 * $tx);
        $sy = $ty * $ty * (3 - 2 * $ty);
        $a = $this->hash($x0, $y0, $seed);
        $b = $this->hash($x0 + 1, $y0, $seed);
        $c = $this->hash($x0, $y0 + 1, $seed);
        $d = $this->hash($x0 + 1, $y0 + 1, $seed);

        return $a + ($b - $a) * $sx + ($c - $a) * $sy + ($a - $b - $c + $d) * $sx * $sy;
    }

    /** Deterministic hash → [0,1). */
    private function hash(int $x, int $y, int $seed): float
    {
        $h = ($x * 0x8DA6B343) ^ ($y * 0xD8163841) ^ ($seed * 0x9E3779B9);
        $h &= 0xFFFFFFFF;
        $h = (($h ^ ($h >> 16)) * 0x45D9F3B) & 0xFFFFFFFF;
        $h = (($h ^ ($h >> 16)) * 0x45D9F3B) & 0xFFFFFFFF;
        $h ^= $h >> 16;

        return ($h & 0x7FFFFFFF) / 0x7FFFFFFF;
    }
}
