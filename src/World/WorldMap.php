<?php

declare(strict_types=1);

namespace Trellis\Node\World;

use Trellis\Node\Content\ContentStore;

/**
 * The hub-maintained world map: a seeded terrain grid every village
 * node renders identically — hills, forests, marshes, deserts, rivers.
 *
 * Generated once and persisted in the content store; regenerated only
 * when missing or when the seed changes. Villages claim atlas cells
 * around this geography, so features line up across the whole mesh.
 */
class WorldMap
{
    public const SEED = 20260214;

    /** Grid radius in atlas cells — the map grows by bumping this. */
    public const RADIUS = 8;

    private const KV_KEY = 'village_world_v1';

    /** @var array<string, string>|null */
    private ?array $cells = null;

    public function __construct(private readonly ContentStore $store) {}

    /**
     * Full world payload: terrain cells keyed 'gx,gy', bounds, seed.
     *
     * @return array{seed: int, radius: int, cells: array<string, string>, min_x: int, max_x: int, min_y: int, max_y: int}
     */
    public function data(): array
    {
        $cells = $this->cells();
        $r = self::RADIUS;

        return [
            'seed' => self::SEED,
            'radius' => $r,
            'cells' => $cells,
            'min_x' => -$r - 2,
            'max_x' => $r + 2,
            'min_y' => -$r - 2,
            'max_y' => $r + 2,
        ];
    }

    /** Terrain id for an atlas cell ('meadow' off-grid). */
    public function terrainAt(int $gx, int $gy): string
    {
        return $this->cells()[$gx.','.$gy] ?? 'meadow';
    }

    /** @return array<string, string> */
    private function cells(): array
    {
        if ($this->cells !== null) {
            return $this->cells;
        }
        $raw = $this->store->kvGet(self::KV_KEY);
        $saved = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        if (is_array($saved) && ($saved['seed'] ?? null) === self::SEED && is_array($saved['cells'] ?? null)) {
            return $this->cells = $saved['cells'];
        }

        return $this->cells = $this->generate();
    }

    private function persist(): void
    {
        $this->store->kvSet(self::KV_KEY, json_encode([
            'seed' => self::SEED,
            'cells' => $this->cells,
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
                // Two octaves of value noise → coherent regions.
                $e = $this->vnoise($x, $y, self::SEED, 5.0) * 0.65
                    + $this->vnoise($x, $y, self::SEED + 1, 2.5) * 0.35;
                $m = $this->vnoise($x, $y, self::SEED + 2, 5.0) * 0.6
                    + $this->vnoise($x, $y, self::SEED + 3, 2.5) * 0.4;
                $elev[$x.','.$y] = $e;
                $moist[$x.','.$y] = $m;
            }
        }

        $cells = [];
        foreach ($elev as $k => $e) {
            $m = $moist[$k];
            $cells[$k] = match (true) {
                $e > 0.74 => 'mountain',
                $e > 0.62 => 'hill',
                $m > 0.68 && $e < 0.5 => 'marsh',
                $m < 0.3 && $e < 0.55 => 'desert',
                $m > 0.56 => 'forest',
                default => 'meadow',
            };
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
                    $score = $elev[$nk] + $this->hash($nx, $ny, self::SEED + 9) * 0.02;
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

        $this->persist();

        return $cells;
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
