<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Org;

use TendrilMesh\Node\Content\ContentStore;

/**
 * Organization tiers — per-node role levels, independent of the
 * system-level users.role (admin/user/superAdmin).
 *
 * Each node is an organization; members carry an integer `org_tier`
 * on their user row. Gates compare the integer, never a name, so orgs
 * can rename tiers or insert intermediate levels without code changes.
 * Level numbers are deliberately spaced (100 apart) to leave room.
 *
 * Tier *labels* are presentation-only — orgs may override them via
 * site-def `org.tiers`; enforcement only ever sees the integer.
 */
final class OrgTiers
{
    /** Baseline every member holds — read shared collections. */
    public const MEMBER = 100;

    /** Runs the books: ledger, shipments, subscribers writes. */
    public const MANAGEMENT = 200;

    /** Top tier — full org authority short of system admin. */
    public const EXECUTIVE = 300;

    /**
     * Default tier definitions (level → label). Orgs can redefine or
     * extend this set in site-def; gates reference the level ints.
     *
     * @var array<int, string>
     */
    public const DEFAULTS = [
        self::MEMBER => 'Staff',
        self::MANAGEMENT => 'Management',
        self::EXECUTIVE => 'Executive',
    ];

    /** Highest defined default level. */
    public const TOP = self::EXECUTIVE;

    /** KV key holding an org's custom tier map (JSON int→label). */
    private const KV_KEY = 'org:tiers';

    /**
     * Tier definitions for this node: the org's KV override when set,
     * else DEFAULTS. Stored as a JSON object of level→label so orgs can
     * rename tiers or insert levels (e.g. 150 "Senior Staff") without
     * code changes. Enforcement only ever compares the integers.
     *
     * @return array<int, string> level → label, ascending
     */
    public static function forStore(ContentStore $store): array
    {
        $raw = $store->kvGet(self::KV_KEY);
        if ($raw !== null && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $tiers = [];
                foreach ($decoded as $level => $label) {
                    if (is_numeric($level) && is_string($label) && $label !== '') {
                        $tiers[(int) $level] = $label;
                    }
                }
                if ($tiers !== []) {
                    ksort($tiers);

                    return $tiers;
                }
            }
        }

        return self::DEFAULTS;
    }

    /**
     * Persist an org's custom tier map (level → label).
     *
     * @param  array<int, string>  $tiers
     */
    public static function saveForStore(ContentStore $store, array $tiers): void
    {
        ksort($tiers);
        $store->kvSet(self::KV_KEY, json_encode($tiers, JSON_THROW_ON_ERROR));
    }

    /**
     * Label for a tier level — exact match, else the nearest defined
     * level at or below it, else 'Member'.
     */
    public static function labelFor(int $tier, ?array $tiers = null): string
    {
        $tiers ??= self::DEFAULTS;
        if (isset($tiers[$tier])) {
            return $tiers[$tier];
        }
        $best = 0;
        foreach (array_keys($tiers) as $level) {
            if ($level <= $tier && $level > $best) {
                $best = $level;
            }
        }

        return $best > 0 ? $tiers[$best] : 'Member';
    }
}
