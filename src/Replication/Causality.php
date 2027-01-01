<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Replication;

/**
 * Causality stamp for replicated records (W.4): a hybrid logical
 * clock for a total display order plus a vector clock for true
 * happens-before/concurrency detection.
 *
 * - hlc "<physical_ms>.<logical>": monotonic per node, persisted
 *   across restarts via ReplicationStore meta.
 * - vclock {peer_id: counter}: element-wise merge; A dominates B iff
 *   every entry >= and at least one >. Incomparable = concurrent —
 *   the merge policy decides, and unresolvable cases are surfaced,
 *   never silently won (MeshRuntime / roadmap W.4).
 */
final class Causality
{
    /** @param array<string, int> $vclock */
    private function __construct(
        public readonly int $physical,
        public readonly int $logical,
        public readonly array $vclock,
    ) {}

    public static function fromArray(array $data): self
    {
        $hlc = (string) ($data['hlc'] ?? '0.0');
        [$physical, $logical] = array_pad(explode('.', $hlc, 2), 2, '0');
        $vclock = [];
        foreach ((array) ($data['vclock'] ?? []) as $peer => $counter) {
            if (is_string($peer) && is_numeric($counter)) {
                $vclock[$peer] = (int) $counter;
            }
        }

        return new self((int) $physical, (int) $logical, $vclock);
    }

    /** @return array{hlc: string, vclock: array<string, int>} */
    public function toArray(): array
    {
        return [
            'hlc' => $this->physical.'.'.$this->logical,
            'vclock' => $this->vclock,
        ];
    }

    /**
     * Mint a fresh stamp for a local write by $peerId.
     *
     * @param  array<string, int>  $baseVclock  the record's current vector
     *                                          clock (empty for new records)
     * @return array{stamp: self, physical: int, logical: int}
     */
    public static function tick(string $peerId, int $lastPhysical, int $lastLogical, array $baseVclock = [], ?self $observe = null): array
    {
        $now = (int) (microtime(true) * 1000);
        $physical = $lastPhysical;
        $logical = $lastLogical;

        if ($observe !== null) {
            // HLC observe: absorb the remote clock, then tick past it.
            $physical = max($physical, $observe->physical);
            $logical = max($logical, $observe->logical);
        }

        if ($now > $physical) {
            $physical = $now;
            $logical = 0;
        } else {
            $logical++;
        }

        return [
            'stamp' => new self($physical, $logical, self::increment($baseVclock, $peerId)),
            'physical' => $physical,
            'logical' => $logical,
        ];
    }

    /** @param array<string, int> $vclock */
    public static function increment(array $vclock, string $peerId): array
    {
        $vclock[$peerId] = ($vclock[$peerId] ?? 0) + 1;
        ksort($vclock);

        return $vclock;
    }

    /** Element-wise max merge of two vector clocks. */
    public static function mergeVectors(array $a, array $b): array
    {
        $out = $a;
        foreach ($b as $peer => $counter) {
            $out[$peer] = max($out[$peer] ?? 0, (int) $counter);
        }
        ksort($out);

        return $out;
    }

    /**
     * Compare this stamp against another.
     *
     * @return 'dominates'|'dominated'|'concurrent'|'equal'
     */
    public function compare(self $other): string
    {
        $cmp = $this->compareVectors($this->vclock, $other->vclock);
        if ($cmp !== 'concurrent' && $cmp !== 'equal') {
            return $cmp;
        }
        if ($cmp === 'equal' && $this->physical === $other->physical && $this->logical === $other->logical) {
            return 'equal';
        }

        return $cmp === 'equal' ? 'concurrent' : $cmp;
    }

    /** @return 'dominates'|'dominated'|'concurrent'|'equal' */
    private function compareVectors(array $a, array $b): string
    {
        $aGreater = false;
        $bGreater = false;
        foreach (array_unique(array_merge(array_keys($a), array_keys($b))) as $peer) {
            $av = $a[$peer] ?? 0;
            $bv = $b[$peer] ?? 0;
            if ($av > $bv) {
                $aGreater = true;
            } elseif ($bv > $av) {
                $bGreater = true;
            }
        }

        if ($aGreater && ! $bGreater) {
            return 'dominates';
        }
        if ($bGreater && ! $aGreater) {
            return 'dominated';
        }
        if (! $aGreater && ! $bGreater) {
            return 'equal';
        }

        return 'concurrent';
    }

    /** Deterministic total order for LWW tie-breaks: hlc then vclock then peer. */
    public function compareHlc(self $other): int
    {
        if ($this->physical !== $other->physical) {
            return $this->physical <=> $other->physical;
        }
        if ($this->logical !== $other->logical) {
            return $this->logical <=> $other->logical;
        }

        return strcmp(json_encode($this->vclock), json_encode($other->vclock));
    }
}
