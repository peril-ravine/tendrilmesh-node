<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Api;

use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Content\ContentStore;
use TendrilMesh\Node\Realtime\ReverbBroadcaster;
use TendrilMesh\Node\Reporting\ControlClient;
use TendrilMesh\Node\Site\SiteConfigStore;
use TendrilMesh\Node\World\WorldMap;

/**
 * The Village API — trust-based community domain.
 *
 * Implements the role/vouch/reputation model from
 * docs/planning/TheVillage.md: strangers are vouched into sojourners by
 * denizens, earn contextual village reputation through participation, and
 * rise through denizen → steward → elder → reeve.
 *
 * Reputation here is *contextual* — it lives on the membership row, not
 * the global users.reputation_score (which remains the integrity baseline
 * used by reputation tokens and the mesh).
 */
final class VillageApi
{
    use ApiResponses;
    use ResolvesProxyActors;

    /** Role ordering — higher rank implies the lower roles' privileges. */
    private const ROLE_RANK = [
        'stranger' => 0,
        'sojourner' => 1,
        'denizen' => 2,
        'steward' => 3,
        'elder' => 4,
        'mayor' => 5,
        'reeve' => 6,
    ];

    /** Contextual village reputation needed for each auto role. */
    private const DENIZEN_REP = 25.0;

    private const STEWARD_REP = 50.0;

    /** Vouch economics: stake is deducted on creation; fulfilled pays +20%. */
    private const VOUCH_DEFAULT_AMOUNT = 5.0;

    private const VOUCH_MAX_AMOUNT = 20.0;

    private const VOUCH_BONUS = 0.20;

    /** Betrayal penalty applied to the voucher's village reputation. */
    private const BETRAYAL_PENALTY = 10.0;

    /** Reputation awarded for community participation. */
    private const REP_POST = 2.0;

    private const REP_RESOURCE = 3.0;

    private const REP_GUILD = 3.0;

    /** Presence entries older than this are pruned. */
    private const PRESENCE_TTL_SECONDS = 45;

    private const SAY_TTL_SECONDS = 12;

    private const SAY_MIN_INTERVAL_SECONDS = 2;

    private const SAY_MAX_LENGTH = 140;

    private const VOUCH_STATUSES = ['pending', 'fulfilled', 'failed', 'breached', 'betrayed'];

    private ?string $requestHost = null;

    private readonly CircleApi $circle;

    public function __construct(
        private readonly ContentStore $store,
        private readonly NodeConfig $config,
        private readonly ?ReverbBroadcaster $realtime = null,
        private readonly ?ControlClient $control = null,
        private readonly ?SiteConfigStore $sites = null,
        ?CircleApi $circle = null,
    ) {
        $this->circle = $circle ?? new CircleApi($store, $config);
    }

    /**
     * @param  array{name: string, user_id: int|null, role: string, kind: string}|null  $actor
     * @return array{status: int, body: mixed}|null null when the path is not ours
     */
    public function handle(
        string $method,
        string $path,
        array $query,
        array $input,
        ?array $actor,
        ?array $proxyClaims = null,
        ?string $host = null,
    ): ?array {
        $this->requestHost = $host;
        $actor ??= $this->actorFromProxyClaims($proxyClaims);
        $rest = substr($path, strlen('/api/village/'));
        $this->maybeDecayReputations();
        $this->maybeFlushVillageEvents();

        // Circle restorative cases live under the same opt-in gate
        // (J.2) — delegated to CircleApi before the village match.
        if (str_starts_with($rest, 'circle')) {
            $circle = $this->circle->handle(
                $method, substr($rest, strlen('circle')), $query, $input, $actor);
            if ($circle !== null) {
                return $circle;
            }
        }

        return match (true) {
            $rest === 'info' => $this->info($method, $query),
            $rest === 'overview' => $this->overview($method, $query),
            $rest === 'members' => $this->members($method, $query),
            $rest === 'me' => $this->me($method, $query, $actor),
            $rest === 'join' => $this->join($method, $input, $actor),
            $rest === 'petitions' => $this->petitions($method, $query, $actor),
            preg_match('#^petitions/(\d+)/(approve|deny)$#', $rest, $m) === 1 => $this->resolvePetition($method, (int) $m[1], $m[2], $actor),
            $rest === 'posts' => $this->posts($method, $query, $input, $actor),
            $rest === 'referrals' => $this->referrals($method, $query, $input, $actor),
            preg_match('#^referrals/(\d+)$#', $rest, $m) === 1 => $this->referralAction($method, (int) $m[1], $query, $input, $actor),
            $rest === 'events' => $this->events($method, $query, $input, $actor),
            $rest === 'news' => $this->news($method, $query, $actor),
            $rest === 'resources' => $this->resources($method, $query, $input, $actor),
            preg_match('#^resources/(\d+)/(claim|release|remove)$#', $rest, $m) === 1 => $this->resourceAction($method, (int) $m[1], $m[2], $query, $actor),
            $rest === 'market' => $this->market($method, $query, $input, $actor),
            preg_match('#^market/(\d+)/inquire$#', $rest, $m) === 1 => $this->marketInquire($method, (int) $m[1], $query, $input, $actor),
            preg_match('#^market/(\d+)$#', $rest, $m) === 1 => $this->marketDelete($method, (int) $m[1], $query, $actor),
            $rest === 'guild' => $this->guild($method, $query, $input, $actor),
            $rest === 'guilds' => $this->guilds($method, $query, $input, $actor),
            $rest === 'guild-fund' => $this->guildFund($method, $query, $input, $actor),
            $rest === 'guild-quest' => $this->guildQuest($method, $query, $input, $actor),
            preg_match('#^guilds/(\d+)/posts(?:/(\d+))?$#', $rest, $m) === 1 => $this->guildPosts($method, (int) $m[1], ($m[2] ?? '') !== '' ? (int) $m[2] : null, $query, $input, $actor),
            preg_match('#^guilds/(\d+)/(accept|decline|invite|leave|rules)$#', $rest, $m) === 1 => $this->guildAction($method, (int) $m[1], $m[2], $query, $input, $actor),
            $rest === 'vouches' || $rest === 'vouch' => $this->vouches($method, $rest, $query, $input, $actor),
            $rest === 'presence' => $this->presence($method, $query, $input, $actor),
            $rest === 'config' => $this->config($method, $query, $input, $actor),
            $rest === 'host' => $this->host($method, $query, $input, $actor),
            $rest === 'invite' => $this->invite($method, $query, $input, $actor),
            $rest === 'prefs' => $this->prefs($method, $query, $input, $actor),
            $rest === 'password' => $this->password($method, $input, $actor),
            $rest === 'gaps' => $this->gaps($method, $query, $input, $actor),
            $rest === 'atlas' => $this->atlas($method, $query),
            $rest === 'scene' => $this->scene($method, $input, $actor),
            $rest === 'world' => $this->world($method, $query),
            $rest === 'positions' => $this->positions($method, $query, $input, $actor),
            $rest === 'vitals' => $this->vitals($method, $query, $input, $actor),
            $rest === 'provision' => $this->provision($method, $query, $input, $actor),
            $rest === 'explored' => $this->explored($method, $query, $input, $actor),
            $rest === 'trade' => $this->trade($method, $query, $input, $actor),
            $rest === 'trade-policy' => $this->tradePolicy($method, $query, $input, $actor),
            $rest === 'aid' => $this->aid($method, $query, $input, $actor),
            $rest === 'trust' => $this->trust($method, $query, $actor),
            preg_match('#^trade/(\d+)/(accept|deny)$#', $rest, $m) === 1 => $this->resolveTrade($method, (int) $m[1], $m[2], $query, $input, $actor),
            $rest === 'roads' => $this->roads($method, $query, $input, $actor),
            $rest === 'nodes' => $this->nodes($method, $query),
            $rest === 'nodes/harvest' => $this->nodeHarvest($method, $input, $actor),
            $rest === 'satchel' => $this->satchel($method, $query, $input, $actor),
            preg_match('#^satchel/items/(\d+)/drop$#', $rest, $m) === 1 => $this->satchelDrop($method, (int) $m[1], $query, $input, $actor),
            $rest === 'reset' => $this->resetWorld($method, $input, $actor),
            $rest === 'reseed' => $this->reseedWorld($method, $input, $actor, $proxyClaims),
            $rest === 'layout-reset' => $this->layoutReset($method, $input, $actor),
            $rest === 'world-reset' => $this->worldReset($method, $input, $actor),
            $rest === 'geo' => $this->geoReport($method, $input, $actor),
            $rest === 'tavern' => $this->tavern($method, $query),
            $rest === 'tavern-presence' => $this->tavernPresence($method, $query),
            preg_match('#^vouches/(\d+)/resolve$#', $rest, $m) === 1 => $this->resolveVouch($method, (int) $m[1], $input, $actor),
            preg_match('#^role/(\d+)$#', $rest, $m) === 1 => $this->setRole($method, (int) $m[1], $input, $actor),
            default => ['status' => 404, 'body' => ['error' => 'Not found']],
        };
    }

    // ------------------------------------------------------------------
    // Villages & membership
    // ------------------------------------------------------------------

    /**
     * Time-based reputation erosion, throttled to at most one sweep per
     * hour per node. `bin/node village:decay` can also be scheduled.
     */
    private function maybeDecayReputations(): void
    {
        $last = $this->store->kvGet('village_decay_last');
        if ($last !== null && time() - strtotime($last) < 3600) {
            return;
        }
        $this->store->kvSet('village_decay_last', gmdate('Y-m-d H:i:s'));
        $this->store->decayVillageReputations();
    }

    /**
     * Opportunistic village maintenance — reputation decay and pending
     * event flush. Both sub-ticks self-gate, so this is safe to call on
     * every housekeeping pass (and from artisan `village:decay`).
     */
    public function tick(): void
    {
        $this->maybeDecayReputations();
        $this->maybeFlushVillageEvents();
    }

    /** Resolve ?village=slug or default to this node's home village. */
    private function village(array $query): ?array
    {
        $slug = isset($query['village']) && is_string($query['village']) && $query['village'] !== ''
            ? $query['village']
            : $this->defaultSlug();

        $village = $this->store->villageBySlug($slug);
        if ($village === null) {
            // First touch auto-provisions the home village so a fresh node
            // is usable without a seed step.
            if ($slug === $this->defaultSlug()) {
                $this->store->createVillage(
                    $slug,
                    'The Village',
                    'A trust-based community built on reputation and neighborly vouching.',
                    "Be honest. Honor your word. Uplift your neighbors.\nBad faith is remembered; trust is earned."
                );
                // A village that nobody has chosen to host yet is
                // dormant — it springs to life when an admin flips the
                // hosting toggle (which also makes them mayor).
                $cfg = $this->villageConfig($slug);
                if (! isset($cfg['hosted'])) {
                    $cfg['hosted'] = false;
                    $this->store->kvSet('village_cfg_'.$slug, json_encode($cfg));
                }
                $village = $this->store->villageBySlug($slug);
                assert($village !== null);

                return $village;
            }

            return null;
        }

        return $village;
    }

    private function defaultSlug(): string
    {
        // thevillage.com → the-village; fall back to a stable slug.
        $domain = (string) ($this->config->defaultSite ?? '');
        $slug = preg_replace('/[^a-z0-9]+/', '-', strtolower($domain)) ?? '';
        $slug = trim($slug, '-');

        return $slug !== '' ? $slug : 'the-village';
    }

    /** @return array{status: int, body: mixed} */
    private function info(string $method, array $query): array
    {
        if ($method !== 'GET') {
            return $this->error('Method not allowed', 405);
        }

        $village = $this->village($query);
        if ($village === null) {
            return $this->error('Village not found', 404);
        }

        $members = $this->store->villageMembers((int) $village['id']);
        $counts = ['stranger' => 0, 'sojourner' => 0, 'denizen' => 0, 'steward' => 0, 'elder' => 0, 'mayor' => 0, 'reeve' => 0];
        foreach ($members as $m) {
            $role = (string) $m['role'];
            $counts[$role] = ($counts[$role] ?? 0) + 1;
        }

        $cfg = $this->villageConfig((string) $village['slug']);

        return $this->ok([
            'village' => $village,
            'theme' => $cfg['theme'] ?? 'meadow',
            'geo' => ['x' => (int) ($cfg['geo_x'] ?? 0), 'y' => (int) ($cfg['geo_y'] ?? 0)],
            // Public-safe: the atlas already exposes hosted state, and
            // dashboards/widgets use it to hide village surfaces while
            // the settlement is dormant.
            'hosted' => $this->villageHosted((string) $village['slug']),
            'member_count' => count($members),
            'population' => $this->residentPopulation(
                (string) $village['slug'], count($members)),
            // Node businesses on The Market — any active listing opens
            // the village's Market building ahead of the member curve.
            'market' => count($this->marketListings()['listings'] ?? []),
            // Published guild listings stand in for guilds until real
            // guild entities land — the Guild Hall only appears once
            // the village actually has a guild presence.
            'guild_count' => count($this->store->guildListings((int) $village['id']))
                + $this->store->countActiveGuilds((int) $village['id']),
            'construction' => $this->unfinishedConstruction((string) $village['slug']),
            // Snapshot (no tick) so peer nodes can render this
            // village's want — same sanitized shape geo reports carry.
            'vitals' => $this->sanitizeVitals(
                $this->vitalsState((string) $village['slug'])),
            'roles' => $counts,
            'spaces' => ['bulletin_board', 'hall', 'commons', 'guild_hall'],
        ]);
    }

    /**
     * Public village-world digest for visitors without an account: every
     * known village (name, theme, geo, members, live population), the
     * road network, and construction in progress. No member identities
     * or private state — safe to show on the public map and tavern.
     */
    private function overview(string $method, array $query): array
    {
        if ($method !== 'GET') {
            return $this->error('Method not allowed', 405);
        }

        $village = $this->village($query);
        if ($village === null) {
            return $this->error('Village not found', 404);
        }
        $slug = (string) $village['slug'];

        $cacheKey = 'village_overview_'.$slug;
        $raw = $this->store->kvGet($cacheKey);
        $cached = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        if (is_array($cached) && isset($cached['villages'])
            && time() - (int) ($cached['ts'] ?? 0) < 60) {
            unset($cached['ts']);

            return $this->ok($cached);
        }

        $cfg = $this->villageConfig($slug);
        $villages = [];
        $seen = [];

        $members = $this->store->villageMembers((int) $village['id']);
        $villages[] = [
            'slug' => $slug,
            'name' => (string) $village['name'],
            'theme' => (string) ($cfg['theme'] ?? 'meadow'),
            'geo' => ['x' => (int) ($cfg['geo_x'] ?? 0), 'y' => (int) ($cfg['geo_y'] ?? 0)],
            'member_count' => count($members),
            'market' => count($this->marketListings()['listings'] ?? []),
            'guild_count' => count($this->store->guildListings((int) $village['id']))
                + $this->store->countActiveGuilds((int) $village['id']),
            'population' => $this->residentPopulation($slug, count($members)),
            'out' => count($this->readPresence($slug)),
            'construction' => $this->unfinishedConstruction($slug),
            'hosted' => $this->villageHosted($slug),
            'self' => true,
        ];
        $seen[$slug] = true;

        // Remote villages ride in on geo reports — already the public,
        // sanitized shape (no member identities).
        $remotePresence = 0;
        foreach ($this->geoReportVillages() as $g) {
            $gslug = (string) ($g['slug'] ?? '');
            if ($gslug === '' || isset($seen[$gslug])) {
                continue;
            }
            $seen[$gslug] = true;
            $pop = null;
            if ($remotePresence < 8
                && (string) ($g['address'] ?? '') !== ''
                && $this->control !== null) {
                $pop = $this->tavernPopulation($g);
                $remotePresence++;
            }
            $villages[] = [
                'slug' => $gslug,
                'name' => (string) ($g['name'] ?? 'Village'),
                'theme' => (string) ($g['theme'] ?? 'meadow'),
                'geo' => is_array($g['geo'] ?? null) ? $g['geo'] : ['x' => 0, 'y' => 0],
                'member_count' => (int) ($g['member_count'] ?? 0),
                'population' => max((int) ($g['population'] ?? 0),
                    (int) ($g['member_count'] ?? 0)),
                'market' => (int) ($g['market'] ?? 0),
                'guild_count' => (int) ($g['guild_count'] ?? 0),
                'out' => $pop,
                'construction' => [],
                'self' => false,
            ];
        }

        $roads = [];
        $completed = 0;
        foreach ($this->readRoads() as $r) {
            $progress = (float) ($r['progress'] ?? 0);
            if ($progress >= 1.0) {
                $completed++;
            }
            $va = $this->villageAtGeo((int) ($r['a']['x'] ?? 0), (int) ($r['a']['y'] ?? 0));
            $vb = $this->villageAtGeo((int) ($r['b']['x'] ?? 0), (int) ($r['b']['y'] ?? 0));
            $roads[] = [
                'a' => $va['name'] ?? 'the wilds',
                'b' => $vb['name'] ?? 'the wilds',
                'progress' => round($progress, 3),
            ];
        }

        $body = [
            'villages' => $villages,
            'roads' => $roads,
            'roads_completed' => $completed,
            'totals' => [
                'villages' => count($villages),
                'members' => array_sum(array_map(
                    static fn (array $v) => (int) $v['member_count'], $villages)),
                'people_now' => array_sum(array_map(
                    static fn (array $v) => (int) ($v['out'] ?? 0), $villages)),
            ],
        ];
        $this->store->kvSet($cacheKey,
            json_encode(['ts' => time()] + $body));

        return $this->ok($body);
    }

    /** @return array{status: int, body: mixed} */
    private function members(string $method, array $query): array
    {
        if ($method !== 'GET') {
            return $this->error('Method not allowed', 405);
        }

        $village = $this->village($query);
        if ($village === null) {
            return $this->error('Village not found', 404);
        }

        return $this->ok([
            'village' => $village['slug'],
            'members' => $this->store->villageMembers((int) $village['id']),
        ]);
    }

    /** @return array{status: int, body: mixed} */
    private function me(string $method, array $query, ?array $actor): array
    {
        if ($method !== 'GET') {
            return $this->error('Method not allowed', 405);
        }
        if ($actor === null || $actor['user_id'] === null) {
            return $this->error('Unauthenticated', 401);
        }

        $village = $this->village($query);
        if ($village === null) {
            return $this->error('Village not found', 404);
        }

        $membership = $this->store->villageMembership((int) $village['id'], (int) $actor['user_id']);

        // Node admins own their village — seat them as mayor on first
        // contact instead of showing a Join petition they would only
        // approve themselves. Proxy actors are Control-side identities:
        // they must not gain mayor seats on every village they view,
        // but on the hub node (The Village) the Control superadmin IS
        // the village's mayor — seat them exclusively there.
        $kind = $actor['kind'] ?? '';
        $hubProxy = $kind === 'proxy' && $this->isHub();
        if ($membership === null && $this->isAdmin($actor)
            && ($kind === 'access' || $hubProxy)) {
            $role = $this->adminVillageRole($actor);
            $membership = $this->adminMembership($village, $actor,
                $role === 'mayor' && $this->isHub(), $role);
            $this->broadcastVillageUpdate('membership', [
                'village' => $village['slug'],
                'user_id' => $actor['user_id'],
                'role' => $membership['role'],
            ]);
            $this->recordNews((string) $village['slug'], 'member',
                ($actor['name'] ?? 'The mayor')
                .' became '.($membership['role'] ?? 'a member').' of the village.');
        }

        return $this->ok([
            'village' => $village['slug'],
            'member' => $membership === null ? null : $membership + [
                'email' => $actor['email'] ?? null,
                'name' => $actor['name'] ?? $membership['name'] ?? null,
            ],
            'role_rank' => $membership !== null ? self::ROLE_RANK[$membership['role']] ?? 0 : 0,
            'petition' => $membership === null
                ? $this->store->petitionForUser((int) $village['id'], (int) $actor['user_id'])
                : null,
        ]);
    }

    /** @param array<string, mixed> $input @return array{status: int, body: mixed} */
    private function join(string $method, array $input, ?array $actor): array
    {
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        if ($actor === null || $actor['user_id'] === null) {
            return $this->error('Unauthenticated', 401);
        }

        $query = ['village' => $input['village'] ?? null];
        $village = $this->village($query);
        if ($village === null) {
            return $this->error('Village not found', 404);
        }

        $membership = $this->store->villageMembership((int) $village['id'], (int) $actor['user_id']);
        if ($membership !== null) {
            // Already a villager — idempotent join. Admins re-claim
            // their auto role on re-join (mayor on their own village,
            // elder on the hub where the seat belongs to Control).
            $role = $this->adminVillageRole($actor);
            if ($this->isAdmin($actor)
                && ($membership['role'] ?? '') !== $role) {
                $membership = $this->adminMembership($village, $actor,
                    $role === 'mayor' && $this->isHub(), $role);
                $this->broadcastVillageUpdate('membership', [
                    'village' => $village['slug'],
                    'user_id' => $actor['user_id'],
                    'role' => $membership['role'],
                ]);
            }

            return $this->ok(['member' => $membership]);
        }

        // The node owner (admin) is always the Mayor of their own village.
        // On the hub, a Control superadmin proxy joins as the exclusive
        // mayor — the seat belongs to Control, not to node accounts;
        // local node admins there join as elders instead.
        if ($this->isAdmin($actor)) {
            $role = $this->adminVillageRole($actor);
            $membership = $this->adminMembership($village, $actor,
                $role === 'mayor' && $this->isHub(), $role);
            $this->broadcastVillageUpdate('membership', [
                'village' => $village['slug'],
                'user_id' => $actor['user_id'],
                'role' => $membership['role'],
            ]);
            $this->recordNews((string) $village['slug'], 'member',
                ($actor['name'] ?? 'The mayor')
                .($role === 'mayor'
                    ? ' became mayor of the village.'
                    : ' joined the village as '.$role.'.'));

            return $this->ok(['member' => $membership], 201);
        }

        // Everyone else petitions the village; an elder/reeve must approve.
        $existing = $this->store->petitionForUser(
            (int) $village['id'], (int) $actor['user_id'], 'pending'
        );
        $petition = $existing ?? $this->store->createPetition(
            (int) $village['id'],
            (int) $actor['user_id'],
            isset($input['message']) && is_string($input['message'])
                ? trim($input['message']) : null
        );
        if ($existing === null) {
            // Petitions are hall business — pin them to the notice
            // wall so villagers see who wants in without polling.
            $this->store->createVillageEvent((int) $village['id'],
                (int) $actor['user_id'],
                ($actor['name'] ?? 'A stranger').' petitions to join',
                'Waiting on an elder\'s answer at the hall.',
                'hall', null);
        }
        $this->broadcastVillageUpdate('petition', [
            'village' => $village['slug'],
            'petition' => $petition,
        ]);

        return $this->ok(['petition' => $petition], $existing === null ? 201 : 200);
    }

    /**
     * Join petitions: GET lists pending petitions (plus the caller's own
     * latest petition for status display). Approval is elder/reeve/admin.
     *
     * @return array{status: int, body: mixed}
     */
    private function petitions(string $method, array $query, ?array $actor): array
    {
        if ($method !== 'GET') {
            return $this->error('Method not allowed', 405);
        }
        if ($actor === null || $actor['user_id'] === null) {
            return $this->error('Unauthenticated', 401);
        }
        $village = $this->village($query);
        if ($village === null) {
            return $this->error('Village not found', 404);
        }
        $villageId = (int) $village['id'];

        return $this->ok([
            'village' => $village['slug'],
            'petitions' => $this->store->pendingPetitions($villageId),
            'mine' => $this->store->petitionForUser($villageId, (int) $actor['user_id']),
        ]);
    }

    /**
     * Approve or deny a join petition. Elders, reeves, and node admins may
     * resolve; approval creates the membership as a stranger.
     *
     * @return array{status: int, body: mixed}
     */
    private function resolvePetition(string $method, int $id, string $action, ?array $actor): array
    {
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        if ($actor === null || $actor['user_id'] === null) {
            return $this->error('Unauthenticated', 401);
        }
        $petition = $this->store->findPetition($id);
        if ($petition === null) {
            return $this->error('Petition not found', 404);
        }
        if (($petition['status'] ?? '') !== 'pending') {
            return $this->error('Petition already resolved.', 409);
        }

        $villageId = (int) $petition['village_id'];
        $allowed = $this->isAdmin($actor);
        if (! $allowed) {
            $membership = $this->store->villageMembership($villageId, (int) $actor['user_id']);
            $rank = $membership !== null ? (self::ROLE_RANK[$membership['role']] ?? 0) : 0;
            $allowed = $rank >= self::ROLE_RANK['elder'];
        }
        if (! $allowed) {
            return $this->error('Only elders may decide petitions.', 403);
        }

        $status = $action === 'approve' ? 'approved' : 'denied';
        $this->store->resolvePetition($id, $status, (int) $actor['user_id']);

        $member = null;
        $slug = (string) ($this->store->villageById($villageId)['slug'] ?? '');
        $petitioner = $this->store->findUser((int) $petition['user_id']);
        $who = (string) ($petitioner['name'] ?? 'A petitioner');
        if ($action === 'approve') {
            $member = $this->store->joinVillage($villageId, (int) $petition['user_id']);
            $this->broadcastVillageUpdate('membership', [
                'village' => $slug,
                'user_id' => $petition['user_id'],
                'role' => $member['role'],
            ]);
            $this->recordNews($slug, 'member', "$who joined the village.");
            $this->store->createVillageEvent($villageId, (int) $actor['user_id'],
                "$who joins the village",
                'The petition was approved — welcome, neighbour.',
                'hall', null);
        } else {
            $this->recordNews($slug, 'petition',
                "$who's petition to join was denied.");
            $this->store->createVillageEvent($villageId, (int) $actor['user_id'],
                "$who's petition was denied",
                'The village closed its doors to this petitioner.',
                'hall', null);
        }
        $this->broadcastVillageUpdate('petition_resolved', [
            'village' => $slug,
            'petition_id' => $id,
            'status' => $status,
            'resolved_by' => $actor['user_id'],
        ]);

        return $this->ok([
            'petition' => $this->store->findPetition($id),
            'member' => $member,
        ]);
    }

    // ------------------------------------------------------------------
    // Spaces: bulletin board, hall, commons, guild hall
    // ------------------------------------------------------------------

    /** @return array{status: int, body: mixed} */
    private function posts(string $method, array $query, array $input, ?array $actor): array
    {
        $village = $this->village($query);
        if ($village === null) {
            return $this->error('Village not found', 404);
        }
        $villageId = (int) $village['id'];

        if ($method === 'GET') {
            return $this->ok([
                'village' => $village['slug'],
                'posts' => $this->store->villagePosts($villageId, $this->isAdmin($actor) ? null : 'published'),
            ]);
        }

        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }

        $gate = $this->requireRole($actor, $villageId, 'sojourner', 'Only sojourners and denizens may post to the bulletin board.');
        if ($gate !== null) {
            return $gate;
        }

        $title = trim((string) ($input['title'] ?? ''));
        $body = trim((string) ($input['body'] ?? ''));
        if ($title === '' || $body === '') {
            return $this->error('title and body are required', 422);
        }

        $post = $this->store->createVillagePost($villageId, (int) $actor['user_id'], $title, $body);
        $this->awardRep($villageId, (int) $actor['user_id'], self::REP_POST);
        $this->broadcastVillageUpdate('post', ['village' => $village['slug'], 'post' => $post]);

        return $this->ok(['post' => $post], 201);
    }

    /**
     * Referral board — villagers post "seeking" (looking for a
     * specialist/service) or "offering" (can take referrals) cards.
     * Public read; posting needs sojourner+ like the bulletin board.
     *
     * @return array{status: int, body: mixed}
     */
    private function referrals(string $method, array $query, array $input, ?array $actor): array
    {
        $village = $this->village($query);
        if ($village === null) {
            return $this->error('Village not found', 404);
        }
        $villageId = (int) $village['id'];

        if ($method === 'GET') {
            $status = isset($query['status']) && $query['status'] !== ''
                ? (string) $query['status'] : null;
            if ($status !== null && ! in_array($status, ['open', 'filled', 'closed'], true)) {
                return $this->error('status must be one of: open, filled, closed.', 422);
            }

            return $this->ok([
                'village' => $village['slug'],
                'referrals' => $this->store->villageReferrals($villageId, $status),
            ]);
        }

        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }

        $gate = $this->requireRole($actor, $villageId, 'sojourner', 'Only sojourners and denizens may post to the referral board.');
        if ($gate !== null) {
            return $gate;
        }

        $kind = (string) ($input['kind'] ?? 'seeking');
        if (! in_array($kind, ['seeking', 'offering'], true)) {
            return $this->error('kind must be one of: seeking, offering.', 422);
        }
        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 200) {
            return $this->error('title is required (max 200 characters).', 422);
        }
        $body = trim((string) ($input['body'] ?? ''));
        $contact = trim((string) ($input['contact'] ?? ''));

        $referral = $this->store->createVillageReferral(
            $villageId, (int) $actor['user_id'], $kind, $title, $body,
            $contact !== '' ? $contact : null
        );
        $this->awardRep($villageId, (int) $actor['user_id'], self::REP_POST);
        $this->broadcastVillageUpdate('referral', ['village' => $village['slug'], 'referral' => $referral]);

        return $this->ok(['referral' => $referral], 201);
    }

    /**
     * PATCH / DELETE /api/village/referrals/{id} — author edits or
     * removes their own card; status changes (filled/closed/reopen)
     * are also allowed for stewards and up.
     *
     * @return array{status: int, body: mixed}
     */
    private function referralAction(string $method, int $id, array $query, array $input, ?array $actor): array
    {
        $village = $this->village($query);
        if ($village === null) {
            return $this->error('Village not found', 404);
        }
        $referral = $this->store->findVillageReferral($id);
        if ($referral === null || (int) $referral['village_id'] !== (int) $village['id']) {
            return $this->error('Referral not found', 404);
        }
        $isAuthor = $actor !== null && (int) ($actor['user_id'] ?? 0) === (int) $referral['author_user_id'];

        if ($method === 'DELETE') {
            if (! $isAuthor) {
                return $this->error('Only the author may delete a referral.', 403);
            }
            $this->store->deleteVillageReferral($id);
            $this->broadcastVillageUpdate('referral', ['village' => $village['slug'], 'deleted' => $id]);

            return $this->ok(['deleted' => $id]);
        }

        if ($method !== 'PATCH') {
            return $this->error('Method not allowed', 405);
        }

        $status = $input['status'] ?? null;
        if ($status !== null) {
            if (! in_array($status, ['open', 'filled', 'closed'], true)) {
                return $this->error('status must be one of: open, filled, closed.', 422);
            }
            // Status transitions are community business — author or steward+.
            if (! $isAuthor) {
                $gate = $this->requireRole($actor, (int) $village['id'], 'steward', 'Only the author or a steward may change a referral\'s status.');
                if ($gate !== null) {
                    return $gate;
                }
            }
            $this->store->updateVillageReferral($id, ['status' => $status]);
            $this->broadcastVillageUpdate('referral', ['village' => $village['slug'], 'referral' => $this->store->findVillageReferral($id)]);

            return $this->ok(['referral' => $this->store->findVillageReferral($id)]);
        }

        // Content edits — author only.
        if (! $isAuthor) {
            return $this->error('Only the author may edit a referral.', 403);
        }
        $patch = [];
        foreach (['kind', 'title', 'body', 'contact'] as $col) {
            if (array_key_exists($col, $input)) {
                $patch[$col] = is_string($input[$col]) ? trim((string) $input[$col]) : $input[$col];
            }
        }
        if (isset($patch['kind']) && ! in_array($patch['kind'], ['seeking', 'offering'], true)) {
            return $this->error('kind must be one of: seeking, offering.', 422);
        }
        if (isset($patch['title']) && ($patch['title'] === '' || mb_strlen((string) $patch['title']) > 200)) {
            return $this->error('title is required (max 200 characters).', 422);
        }
        $this->store->updateVillageReferral($id, $patch);
        $this->broadcastVillageUpdate('referral', ['village' => $village['slug'], 'referral' => $this->store->findVillageReferral($id)]);

        return $this->ok(['referral' => $this->store->findVillageReferral($id)]);
    }

    /** @return array{status: int, body: mixed} */
    private function events(string $method, array $query, array $input, ?array $actor): array
    {
        $village = $this->village($query);
        if ($village === null) {
            return $this->error('Village not found', 404);
        }
        $villageId = (int) $village['id'];

        if ($method === 'GET') {
            return $this->ok([
                'village' => $village['slug'],
                'events' => $this->store->villageEvents($villageId, $this->isAdmin($actor) ? null : 'published'),
            ]);
        }

        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }

        $gate = $this->requireRole($actor, $villageId, 'steward', 'Only stewards and elders may announce village events.');
        if ($gate !== null) {
            return $gate;
        }

        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '') {
            return $this->error('title is required', 422);
        }

        $event = $this->store->createVillageEvent(
            $villageId,
            $actor['user_id'] !== null ? (int) $actor['user_id'] : null,
            $title,
            isset($input['body']) ? (string) $input['body'] : null,
            isset($input['location']) ? (string) $input['location'] : null,
            isset($input['starts_at']) ? (string) $input['starts_at'] : null,
        );
        $this->broadcastVillageUpdate('event', ['village' => $village['slug'], 'event' => $event]);

        return $this->ok(['event' => $event], 201);
    }

    /** @return array{status: int, body: mixed} */
    private function resources(string $method, array $query, array $input, ?array $actor): array
    {
        $village = $this->village($query);
        $villageId = $village !== null ? (int) $village['id'] : null;

        if ($method === 'GET') {
            // Members see the whole commons — claimed listings stay
            // visible so nobody double-books a shared item. Anonymous
            // readers only get the open shelf.
            $rows = $this->store->villageResources($villageId, null);
            if ($actor === null) {
                $rows = array_values(array_filter($rows,
                    static fn (array $r) => ($r['status'] ?? '') === 'published'));
            } else {
                $rows = array_values(array_filter($rows,
                    static fn (array $r) => ($r['status'] ?? '') !== 'removed'));
            }

            return $this->ok([
                'village' => $village['slug'] ?? null,
                'resources' => $rows,
            ]);
        }

        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }

        if ($actor === null || $actor['user_id'] === null) {
            return $this->error('Unauthenticated', 401);
        }

        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '') {
            return $this->error('title is required', 422);
        }

        // Commons entries may be village-scoped or global (village_id null).
        $resourceVillageId = $villageId;
        if (isset($input['scope']) && $input['scope'] === 'global') {
            $resourceVillageId = null;
        } elseif ($villageId !== null) {
            $gate = $this->requireRole($actor, $villageId, 'sojourner', 'Only sojourners and denizens may share commons resources.');
            if ($gate !== null) {
                return $gate;
            }
        }

        $kind = trim((string) ($input['kind'] ?? 'link'));
        $resource = $this->store->createVillageResource(
            $resourceVillageId,
            (int) $actor['user_id'],
            $title,
            isset($input['description']) ? (string) $input['description'] : null,
            $kind !== '' ? $kind : 'link',
            isset($input['url']) ? (string) $input['url'] : null,
        );
        if ($resourceVillageId !== null) {
            $this->awardRep($resourceVillageId, (int) $actor['user_id'], self::REP_RESOURCE);
        }
        $this->broadcastVillageUpdate('resource', ['resource' => $resource]);

        return $this->ok(['resource' => $resource], 201);
    }

    /**
     * Commons lifecycle: claim marks a listing taken (first come,
     * first served — the shelf shows who holds it), release returns
     * it, remove pulls it (author or elder+).
     */
    private function resourceAction(string $method, int $id, string $action,
        array $query, ?array $actor): array
    {
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        $village = $this->village($query);
        if ($village === null) {
            return $this->error('Village not found', 404);
        }
        $vid = (int) $village['id'];
        if ($actor === null || $actor['user_id'] === null) {
            return $this->error('Unauthenticated', 401);
        }
        $resource = $this->store->villageResource($id);
        if ($resource === null
            || ($resource['status'] ?? '') === 'removed') {
            return $this->error('Listing not found', 404);
        }
        // Village-scoped listings answer to their village; global
        // commons listings are open to any signed-in user.
        $resVillage = $resource['village_id'] ?? null;
        if ($resVillage !== null && (int) $resVillage !== $vid) {
            return $this->error('Listing belongs to another village.', 403);
        }
        $membership = $this->store->villageMembership($vid, (int) $actor['user_id']);
        $isAuthor = (int) ($resource['author_user_id'] ?? 0) === (int) $actor['user_id'];
        $isAdmin = $this->isAdmin($actor);

        return match ($action) {
            'claim' => $this->commonsClaim($id, $actor, $membership, $isAuthor, $isAdmin, $resource),
            'release' => $this->commonsRelease($id, $actor, $membership, $isAuthor, $isAdmin, $resource),
            'remove' => $this->commonsRemove($id, $actor, $membership, $isAuthor, $isAdmin),
            default => $this->error('Unknown action.', 422),
        };
    }

    private function commonsClaim(int $id, ?array $actor, ?array $membership,
        bool $isAuthor, bool $isAdmin, array $resource): array
    {
        if (($resource['status'] ?? '') !== 'published') {
            return $this->error('Already claimed.', 422);
        }
        if ($membership === null && ! $isAdmin) {
            return $this->error('Only villagers may claim commons listings.', 403);
        }
        if ($isAuthor) {
            return $this->error('You posted this — it is already yours.', 422);
        }
        $user = $this->store->findUser((int) $actor['user_id']);
        $name = (string) ($user['name'] ?? $actor['name'] ?? 'A villager');
        $updated = $this->store->claimVillageResource($id, (int) $actor['user_id'], $name);
        $this->broadcastVillageUpdate('resource', ['resource' => $updated]);

        return $this->ok(['resource' => $updated]);
    }

    private function commonsRelease(int $id, ?array $actor, ?array $membership,
        bool $isAuthor, bool $isAdmin, array $resource): array
    {
        $claimer = (int) ($resource['claimed_by_user_id'] ?? 0);
        if (($resource['status'] ?? '') !== 'claimed'
            || ($claimer !== (int) $actor['user_id'] && ! $isAuthor && ! $isAdmin)) {
            return $this->error('Only the holder, author, or an admin may release this.', 403);
        }
        $updated = $this->store->releaseVillageResource($id);
        $this->broadcastVillageUpdate('resource', ['resource' => $updated]);

        return $this->ok(['resource' => $updated]);
    }

    private function commonsRemove(int $id, ?array $actor, ?array $membership,
        bool $isAuthor, bool $isAdmin): array
    {
        $rank = self::ROLE_RANK[$membership['role'] ?? ''] ?? 0;
        $canRemove = $isAuthor || $isAdmin || $rank >= self::ROLE_RANK['elder'];
        if (! $canRemove) {
            return $this->error('Only the author or village leadership may remove listings.', 403);
        }
        $updated = $this->store->removeVillageResource($id);
        $this->broadcastVillageUpdate('resource', ['resource' => $updated]);

        return $this->ok(['resource' => $updated]);
    }

    /** @return array{status: int, body: mixed} */
    private function guild(string $method, array $query, array $input, ?array $actor): array
    {
        $village = $this->village($query);
        if ($village === null) {
            return $this->error('Village not found', 404);
        }
        $villageId = (int) $village['id'];

        if ($method === 'GET') {
            return $this->ok([
                'village' => $village['slug'],
                'listings' => $this->store->guildListings($villageId, $this->isAdmin($actor) ? null : 'published'),
            ]);
        }

        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        if ($actor === null || $actor['user_id'] === null) {
            return $this->error('Unauthenticated', 401);
        }

        // A `guild` param files the listing as that guild's classified —
        // joined members only, and it skips the denizen gate since a
        // guild is its own commons.
        $guildId = (int) ($input['guild'] ?? 0);
        $guild = null;
        if ($guildId > 0) {
            $guild = $this->store->guildById($guildId);
            if ($guild === null
                || (int) $guild['village_id'] !== $villageId) {
                return $this->error('Guild not found', 404);
            }
            if ($this->store->guildRole($guildId, (int) $actor['user_id']) === null) {
                return $this->error('Only guild members may post classifieds.', 403);
            }
        } else {
            $gate = $this->requireRole($actor, $villageId, 'denizen', 'The guild hall is for denizens and above.');
            if ($gate !== null) {
                return $gate;
            }
        }

        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '') {
            return $this->error('title is required', 422);
        }

        $listing = $this->store->createGuildListing(
            $villageId,
            (int) $actor['user_id'],
            $title,
            isset($input['description']) ? (string) $input['description'] : null,
            $guild !== null
                ? 'classified'
                : (trim((string) ($input['kind'] ?? 'showcase')) ?: 'showcase'),
            $guild !== null ? $guildId : null,
        );
        $this->awardRep($villageId, (int) $actor['user_id'], self::REP_GUILD);
        $this->broadcastVillageUpdate('guild', ['village' => $village['slug'], 'listing' => $listing]);

        return $this->ok(['listing' => $listing], 201);
    }

    // ------------------------------------------------------------------
    // The Market — node businesses and villagers advertise services and
    // products. Listings are node-level (kv `market_listings`), public
    // to read; villagers (any membership rank) and admins may post,
    // authors/leadership/admins may remove, and villagers may leave
    // purchase inquiries (contents visible to author + leadership).
    // Any active listing
    // opens the village's Market building ahead of the member curve.
    // ------------------------------------------------------------------

    /** @return array{listings: array<int, array<string, mixed>>} */
    private function marketListings(): array
    {
        // Brand opt-out closes the market everywhere it surfaces —
        // listings, overview/info counts, and stale-id mutations all
        // see an empty market.
        if (! $this->marketEnabled()) {
            return ['listings' => []];
        }
        $raw = $this->store->kvGet('market_listings');
        $data = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        $listings = is_array($data['listings'] ?? null) ? $data['listings'] : [];

        return ['listings' => array_values(array_filter(
            $listings, 'is_array'))];
    }

    private function marketSave(array $listings): void
    {
        $this->store->kvSet('market_listings',
            json_encode(['listings' => array_values($listings)]));
    }

    /**
     * Whether this node's brand opts in to selling in the Village Market
     * (`site.brand.market.enabled` in the site definition). Absent site
     * config context (tests, CLI) keeps the market open; a real request
     * without the flag treats it as disabled — selling is opt-in.
     */
    private function marketEnabled(): bool
    {
        if ($this->sites === null || $this->requestHost === null) {
            return true;
        }
        try {
            $config = $this->sites->forDomain($this->requestHost);
        } catch (\Throwable) {
            return true;
        }

        return ($config['site']['brand']['market']['enabled'] ?? null) === true;
    }

    /** @return array{status: int, body: mixed} */
    private function market(string $method, array $query, array $input,
        ?array $actor): array
    {
        if (! $this->marketEnabled()) {
            if ($method === 'GET') {
                return $this->ok(['listings' => [], 'enabled' => false]);
            }

            return $this->error('The Market is not enabled on this node.', 403);
        }
        if ($method === 'GET') {
            $data = $this->marketListings();
            // ?community=<slug> scopes the listing to one village or
            // topic community (node-local — community ids are
            // meaningless on peers). Without it, only unscoped
            // (global) listings show.
            $communitySlug = $query['community'] ?? null;
            if (is_string($communitySlug) && $communitySlug !== '') {
                $cv = $this->store->villageBySlug($communitySlug);
                if ($cv === null) {
                    return $this->error('Community not found', 404);
                }
                $cid = (int) $cv['id'];
                $data['listings'] = array_values(array_filter(
                    $data['listings'],
                    static fn (array $l) => (int) ($l['community_id'] ?? 0) === $cid));
                // Membership/permissions annotate against the
                // community, not the home village.
                $query['village'] = $communitySlug;
            } else {
                $data['listings'] = array_values(array_filter(
                    $data['listings'],
                    static fn (array $l) => ($l['community_id'] ?? null) === null));
                // Federated feed: peer nodes' listings merge in
                // (cached ~60s). ?federated=0 returns only local
                // listings — peer fetches use it so federation
                // never recurses.
                if (($query['federated'] ?? '1') !== '0') {
                    $data['listings'] = $this->marketFederated(
                        $data['listings']);
                }
            }
            $data['listings'] = $this->marketAnnotate(
                $data['listings'], $query, $actor);
            $mv = $this->village($query);
            $data['viewer_is_member'] = $mv !== null && $actor !== null
                && ($actor['user_id'] ?? null) !== null
                && $this->store->villageMembership(
                    (int) $mv['id'], (int) $actor['user_id']) !== null;
            $data['enabled'] = true;

            return $this->ok($data);
        }
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }

        // ?community=<slug> posts into that community's market;
        // otherwise the home village context applies.
        $communitySlug = $query['community'] ?? null;
        if (is_string($communitySlug) && $communitySlug !== '') {
            $query['village'] = $communitySlug;
        }

        // Members of this village (or node admins) may advertise.
        $village = $this->village($query);
        if ($village === null) {
            return $this->error('Village not found', 404);
        }
        $userId = $actor['user_id'] ?? null;
        $membership = $userId !== null
            ? $this->store->villageMembership((int) $village['id'], (int) $userId)
            : null;
        if (! $this->isAdmin($actor) && $membership === null) {
            return $this->error('Only villagers may post to The Market.', 403);
        }

        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '') {
            return $this->error('title is required', 422);
        }
        $data = $this->marketListings();
        $listings = $data['listings'];
        if ($userId !== null) {
            $mine = 0;
            foreach ($listings as $l) {
                if ((int) ($l['author_user_id'] ?? 0) === (int) $userId) {
                    $mine++;
                }
            }
            if ($mine >= 10) {
                return $this->error('Listing limit reached (10 per member).', 422);
            }
        }
        $maxId = 0;
        foreach ($listings as $l) {
            $maxId = max($maxId, (int) ($l['id'] ?? 0));
        }
        $id = $maxId + 1;
        $authorName = '';
        if ($userId !== null) {
            $authorName = (string) ($this->store->findUser((int) $userId)['name']
                ?? $actor['name'] ?? '');
        }
        $listing = [
            'id' => $id,
            'business' => trim((string) ($input['business'] ?? '')) ?: 'The village',
            'title' => mb_substr($title, 0, 140),
            'description' => trim((string) ($input['description'] ?? '')),
            'price' => trim((string) ($input['price'] ?? '')),
            'url' => trim((string) ($input['url'] ?? '')),
            'category' => trim((string) ($input['category'] ?? '')) ?: 'general',
            'author_user_id' => $userId !== null ? (int) $userId : null,
            'author_name' => $authorName,
            'community_id' => is_string($communitySlug) && $communitySlug !== ''
                ? (int) $village['id'] : null,
            'community_slug' => is_string($communitySlug) && $communitySlug !== ''
                ? (string) $village['slug'] : null,
            'created_at' => date('c'),
        ];
        $listings[] = $listing;
        $this->marketSave($listings);
        $this->broadcastVillageUpdate('market', ['listing' => $listing]);

        return $this->ok(['listing' => $listing], 201);
    }

    /** @return array{status: int, body: mixed} */
    private function marketDelete(string $method, int $id, array $query,
        ?array $actor): array
    {
        if ($method !== 'DELETE') {
            return $this->error('Method not allowed', 405);
        }
        $village = $this->village($query);
        if ($village === null) {
            return $this->error('Village not found', 404);
        }
        $userId = $actor['user_id'] ?? null;
        $membership = $userId !== null
            ? $this->store->villageMembership((int) $village['id'], (int) $userId)
            : null;
        $isAdmin = $this->isAdmin($actor);
        $rank = $membership !== null
            ? (self::ROLE_RANK[$membership['role']] ?? 0) : 0;

        $data = $this->marketListings();
        $listing = null;
        foreach ($data['listings'] as $l) {
            if ((int) ($l['id'] ?? 0) === $id) {
                $listing = $l;
                break;
            }
        }
        if ($listing === null) {
            return $this->error('Listing not found', 404);
        }
        $isAuthor = $userId !== null
            && (int) ($listing['author_user_id'] ?? 0) === (int) $userId;
        if (! $isAdmin && ! $isAuthor && $rank < self::ROLE_RANK['elder']) {
            return $this->error(
                'Only the author or village leadership may remove listings.', 403);
        }
        $kept = array_values(array_filter($data['listings'],
            static fn (array $l) => (int) ($l['id'] ?? 0) !== $id));
        $this->marketSave($kept);
        $this->broadcastVillageUpdate('market', ['id' => $id]);

        return $this->ok(['deleted' => true]);
    }

    /**
     * Purchase/booking interest: a villager inquires on a listing.
     * Inquiries live on the listing itself — the count is public, the
     * messages are visible to the author and village leadership.
     *
     * @return array{status: int, body: mixed}
     */
    private function marketInquire(string $method, int $id, array $query,
        array $input, ?array $actor): array
    {
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        if ($actor === null || $actor['user_id'] === null) {
            return $this->error('Unauthenticated', 401);
        }
        $village = $this->village($query);
        if ($village === null) {
            return $this->error('Village not found', 404);
        }
        $userId = (int) $actor['user_id'];
        $membership = $this->store->villageMembership((int) $village['id'], $userId);
        if (! $this->isAdmin($actor) && $membership === null) {
            return $this->error('Only villagers may inquire at The Market.', 403);
        }

        $data = $this->marketListings();
        $index = null;
        foreach ($data['listings'] as $i => $l) {
            if ((int) ($l['id'] ?? 0) === $id) {
                $index = $i;
                break;
            }
        }
        if ($index === null) {
            return $this->error('Listing not found', 404);
        }
        $listing = $data['listings'][$index];
        if ((int) ($listing['author_user_id'] ?? 0) === $userId) {
            return $this->error('That is your own listing.', 422);
        }
        $message = trim((string) ($input['message'] ?? ''));
        if ($message === '') {
            return $this->error('message is required', 422);
        }
        $inquiries = is_array($listing['inquiries'] ?? null)
            ? $listing['inquiries'] : [];
        foreach ($inquiries as $iq) {
            if ((int) ($iq['from_user_id'] ?? 0) === $userId) {
                return $this->error('You already inquired about this listing.', 422);
            }
        }
        if (count($inquiries) >= 50) {
            return $this->error('This listing has reached its inquiry limit.', 422);
        }
        $fromName = (string) ($this->store->findUser($userId)['name']
            ?? $actor['name'] ?? 'A villager');
        $inquiry = [
            'from_user_id' => $userId,
            'from_name' => $fromName,
            'message' => mb_substr($message, 0, 1000),
            'created_at' => date('c'),
        ];
        $inquiries[] = $inquiry;
        $data['listings'][$index]['inquiries'] = $inquiries;
        $this->marketSave($data['listings']);
        $this->broadcastVillageUpdate('market',
            ['id' => $id, 'inquiry' => true]);
        // Let the seller know — the notifications surface lives in
        // the messaging API.
        $authorId = (int) ($listing['author_user_id'] ?? 0);
        if ($authorId > 0 && $authorId !== $userId) {
            $this->store->createNotification($authorId, 'market.inquiry', [
                'listing_id' => $id,
                'title' => (string) ($listing['title'] ?? 'listing'),
                'from_user_id' => $userId,
                'from_name' => $fromName,
                'preview' => mb_substr($message, 0, 140),
            ]);
        }

        return $this->ok(['inquiry' => $inquiry], 201);
    }

    /**
     * Flag each listing with `can_delete` for the viewer: admins, the
     * listing's author, and elder+ members of this village may remove.
     * Remote (federated) listings never qualify — their ids are
     * namespaced strings the DELETE route can't match anyway.
     *
     * @param  array<int, array<string, mixed>>  $listings
     * @return array<int, array<string, mixed>>
     */
    private function marketAnnotate(array $listings, array $query,
        ?array $actor): array
    {
        if ($listings === []) {
            return $listings;
        }
        $userId = $actor['user_id'] ?? null;
        $isAdmin = $this->isAdmin($actor);
        $membership = null;
        if ($userId !== null && ! $isAdmin) {
            $village = $this->village($query);
            $membership = $village !== null
                ? $this->store->villageMembership((int) $village['id'], (int) $userId)
                : null;
        }
        $isMember = $isAdmin || $membership !== null;
        $elderPlus = $membership !== null
            && (self::ROLE_RANK[$membership['role']] ?? 0)
                >= self::ROLE_RANK['elder'];
        foreach ($listings as &$l) {
            // Federated ids are namespaced strings — never manageable
            // or inquireable through this node's routes.
            $local = is_int($l['id'] ?? null);
            $isAuthor = $userId !== null
                && (int) ($l['author_user_id'] ?? 0) === (int) $userId;
            $canManage = $local && ($isAdmin || $isAuthor || $elderPlus);
            $l['can_delete'] = $canManage;
            // Inquiries: the count is public; contents only for the
            // author and village leadership.
            $inquiries = is_array($l['inquiries'] ?? null)
                ? $l['inquiries'] : [];
            $l['inquiry_count'] = count($inquiries);
            if (! $canManage) {
                $alreadyInquired = false;
                foreach ($inquiries as $iq) {
                    if ((int) ($iq['from_user_id'] ?? 0) === (int) $userId) {
                        $alreadyInquired = true;
                        break;
                    }
                }
                $l['can_inquire'] = $local && $isMember && ! $isAuthor
                    && ! $alreadyInquired;
                unset($l['inquiries']);
            }
        }
        unset($l);

        return $listings;
    }

    /**
     * The Market across the mesh: this node's listings plus every
     * reachable peer's, each remote listing tagged with its origin
     * node. Cached ~60s in KV so browsers don't stampede peers;
     * best-effort — unreachable peers contribute nothing.
     *
     * @param  array<int, array<string, mixed>>  $local
     * @return array<int, array<string, mixed>>
     */
    private function marketFederated(array $local): array
    {
        if ($this->control === null) {
            return $local;
        }
        $cacheKey = 'market_mesh';
        $raw = $this->store->kvGet($cacheKey);
        $cached = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        if (is_array($cached) && time() - (int) ($cached['ts'] ?? 0) < 60) {
            return is_array($cached['remote'] ?? null)
                ? array_merge($local, $cached['remote'])
                : $local;
        }

        $self = rtrim((string) $this->config->address, '/');
        $selfPort = (int) (parse_url($self, PHP_URL_PORT) ?: $this->config->port);
        $remote = [];
        foreach (array_slice($this->control->fetchPeers(false), 0, 6) as $peer) {
            $address = $peer['address'] ?? null;
            if (! is_string($address) || $address === '') {
                continue;
            }
            // Skip self — exact address AND port, same guard as
            // remotePresence (localhost/127.0.0.1 aliases would
            // otherwise fetch our own endpoint and double-list).
            $peerPort = (int) (parse_url($address, PHP_URL_PORT) ?: 0);
            if (rtrim($address, '/') === $self
                || ($peerPort !== 0 && $peerPort === $selfPort)) {
                continue;
            }
            $origin = (string) ($peer['name'] ?? $peer['domain']
                ?? $peer['display_name']
                ?? parse_url($address, PHP_URL_HOST) ?? 'peer');
            $data = $this->control->fetchRemoteJson(
                $address.'/api/village/market?federated=0');
            foreach (is_array($data['listings'] ?? null)
                    ? $data['listings'] : [] as $l) {
                if (! is_array($l)) {
                    continue;
                }
                // Community-scoped listings never federate — a
                // peer's community_id is meaningless here.
                if (($l['community_id'] ?? null) !== null) {
                    continue;
                }
                // Remote ids collide with local ones — namespace them
                // so the admin delete route can never hit a peer's row.
                $l['id'] = 'remote:'.$origin.':'.($l['id'] ?? '?');
                $l['origin'] = $origin;
                $remote[] = $l;
            }
        }
        $remote = array_slice($remote, 0, 200);
        $this->store->kvSet($cacheKey,
            json_encode(['ts' => time(), 'remote' => $remote]));

        return array_merge($local, $remote);
    }

    // ------------------------------------------------------------------
    // Guilds — real guild entities. Two villagers who meet can form a
    // guild: one proposes (name + invitee), the other accepts, and the
    // guild activates. Officers can invite more villagers the same way.
    // ------------------------------------------------------------------

    /** @return array{status: int, body: mixed} */
    private function guilds(string $method, array $query, array $input, ?array $actor): array
    {
        $village = $this->village($query);
        if ($village === null) {
            return $this->error('Village not found', 404);
        }
        $villageId = (int) $village['id'];

        if ($method === 'GET') {
            $guilds = $this->store->villageGuilds($villageId);
            // Enrich each guild: the viewer's role, the members-only
            // discussion thread, and the guild's classifieds.
            $myId = $actor['user_id'] ?? null;
            foreach ($guilds as &$g) {
                $gid = (int) $g['id'];
                $role = $myId !== null
                    ? $this->store->guildRole($gid, (int) $myId) : null;
                $g['my_role'] = $role;
                $g['posts'] = $role !== null
                    ? $this->store->guildPosts($gid) : [];
                $g['classifieds'] = $this->store->guildListings(
                    $villageId, 'published', $gid);
                // Template-friendly flattening: member roll, and the
                // first three posts/classifieds as ready strings.
                $joined = array_values(array_filter(
                    (array) ($g['members'] ?? []),
                    static fn (array $m): bool => ($m['status'] ?? '') === 'joined'));
                $g['member_roll'] = implode(', ', array_map(
                    static fn (array $m): string => ($m['user_name'] ?? 'member')
                        .(($m['role'] ?? '') === 'founder' ? ' ★' : ''),
                    $joined));
                $g['member_count'] = count($joined);
                foreach (array_slice((array) $g['posts'], 0, 3) as $i => $post) {
                    $g["post_{$i}"] = ($post['user_name'] ?? 'member').': '.($post['body'] ?? '');
                    $g["post_{$i}_show"] = true;
                }
                foreach (array_slice((array) $g['classifieds'], 0, 3) as $i => $ad) {
                    $desc = trim((string) ($ad['description'] ?? ''));
                    $g["ad_{$i}"] = ($ad['title'] ?? '').($desc !== '' ? ' — '.$desc : '');
                    $g["ad_{$i}_show"] = true;
                }
            }
            unset($g);

            return $this->ok([
                'village' => $village['slug'],
                'guilds' => $guilds,
                'invitations' => $actor !== null && $actor['user_id'] !== null
                    ? $this->store->guildsInvitingUser($villageId, (int) $actor['user_id'])
                    : [],
            ]);
        }

        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }

        // Any villager can found a guild — strangers included; the
        // guild hall gate still applies to its other business.
        $gate = $this->requireRole($actor, $villageId, 'stranger', 'Only villagers may found guilds.');
        if ($gate !== null) {
            return $gate;
        }

        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '') {
            return $this->error('name is required', 422);
        }
        $inviteeId = (int) ($input['invitee_id'] ?? 0);
        if ($inviteeId <= 0 || $inviteeId === (int) $actor['user_id']) {
            return $this->error('invitee_id must be another villager', 422);
        }
        // The invitee must already belong to this village.
        if ($this->store->villageMembership($villageId, $inviteeId) === null) {
            return $this->error('invitee is not a villager', 422);
        }

        $guild = $this->store->createGuild($villageId, $name, (int) $actor['user_id']);
        $this->store->inviteGuildMember((int) $guild['id'], $inviteeId);
        $this->store->createNotification($inviteeId, 'guild.invite', [
            'guild_id' => (int) $guild['id'],
            'guild_name' => $name,
            'village' => (string) $village['slug'],
        ]);
        $this->broadcastVillageUpdate('guild', ['village' => $village['slug'], 'guild' => $guild]);

        return $this->ok(['guild' => $guild], 201);
    }

    /** @return array{status: int, body: mixed} */
    private function guildAction(string $method, int $guildId, string $action, array $query, array $input, ?array $actor): array
    {
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        $village = $this->village($query);
        if ($village === null) {
            return $this->error('Village not found', 404);
        }
        $villageId = (int) $village['id'];
        $guild = $this->store->guildById($guildId);
        if ($guild === null || (int) $guild['village_id'] !== $villageId) {
            return $this->error('Guild not found', 404);
        }
        if ($actor === null || $actor['user_id'] === null) {
            return $this->error('Unauthenticated', 401);
        }
        $userId = (int) $actor['user_id'];
        $slug = (string) $village['slug'];

        switch ($action) {
            case 'accept':
            case 'decline':
                $result = $this->store->respondGuildInvite($guildId, $userId, $action === 'accept');
                if ($result === 'missing') {
                    return $this->error('No pending invitation', 404);
                }
                if ($action === 'accept') {
                    $guild = $this->store->guildById($guildId);
                    if ($guild !== null && $guild['status'] === 'active') {
                        $this->recordNews($slug, 'guild',
                            "The {$guild['name']} guild was founded.");
                    }
                }
                $this->broadcastVillageUpdate('guild', ['village' => $slug, 'guild_id' => $guildId]);

                return $this->ok(['result' => $result]);

            case 'invite':
                $role = $this->store->guildRole($guildId, $userId);
                if ($role !== 'founder' && $role !== 'officer') {
                    return $this->error('Only guild founders and officers may invite', 403);
                }
                $targetId = (int) ($input['user_id'] ?? 0);
                if ($targetId <= 0 || $targetId === $userId) {
                    return $this->error('user_id must be another villager', 422);
                }
                if ($this->store->villageMembership($villageId, $targetId) === null) {
                    return $this->error('user is not a villager', 422);
                }
                if ($this->store->guildMemberRow($guildId, $targetId) !== null) {
                    return $this->error('user is already in this guild', 409);
                }
                $this->store->inviteGuildMember($guildId, $targetId);
                $this->store->createNotification($targetId, 'guild.invite', [
                    'guild_id' => $guildId,
                    'guild_name' => (string) ($guild['name'] ?? 'a guild'),
                    'village' => $slug,
                ]);
                $this->broadcastVillageUpdate('guild', ['village' => $slug, 'guild_id' => $guildId]);

                return $this->ok(['invited' => true], 201);

            case 'leave':
                if ($this->store->guildMemberRow($guildId, $userId) === null) {
                    return $this->error('Not a guild member', 404);
                }
                $this->store->leaveGuild($guildId, $userId);
                $this->broadcastVillageUpdate('guild', ['village' => $slug, 'guild_id' => $guildId]);

                return $this->ok(['left' => true]);

            case 'rules':
                $role = $this->store->guildRole($guildId, $userId);
                if ($role !== 'founder' && $role !== 'officer') {
                    return $this->error('Only guild founders and officers may edit the rules.', 403);
                }
                $this->store->setGuildRules($guildId,
                    trim((string) ($input['rules'] ?? '')));
                $this->broadcastVillageUpdate('guild', ['village' => $slug, 'guild_id' => $guildId]);

                return $this->ok(['rules' => $this->store->guildById($guildId)['rules'] ?? null]);
        }

        return $this->error('Unknown guild action', 404);
    }

    /**
     * Guild discussion thread — members-only. GET lists the thread,
     * POST appends, DELETE {postId} removes own posts (officers may
     * remove any).
     *
     * @return array{status: int, body: mixed}
     */
    private function guildPosts(string $method, int $guildId, ?int $postId,
        array $query, array $input, ?array $actor): array
    {
        $village = $this->village($query);
        if ($village === null) {
            return $this->error('Village not found', 404);
        }
        $guild = $this->store->guildById($guildId);
        if ($guild === null
            || (int) $guild['village_id'] !== (int) $village['id']) {
            return $this->error('Guild not found', 404);
        }
        if ($actor === null || $actor['user_id'] === null) {
            return $this->error('Unauthenticated', 401);
        }
        $userId = (int) $actor['user_id'];
        $role = $this->store->guildRole($guildId, $userId);
        if ($role === null) {
            return $this->error('Only guild members may read the discussion.', 403);
        }

        if ($method === 'GET') {
            return $this->ok(['posts' => $this->store->guildPosts($guildId)]);
        }
        if ($method === 'POST' && $postId === null) {
            $body = trim((string) ($input['body'] ?? ''));
            if ($body === '') {
                return $this->error('body is required', 422);
            }
            $post = $this->store->createGuildPost($guildId, $userId,
                mb_substr($body, 0, 2000));
            $this->broadcastVillageUpdate('guild',
                ['village' => $village['slug'], 'guild_id' => $guildId]);

            return $this->ok(['post' => $post], 201);
        }
        if ($method === 'DELETE' && $postId !== null) {
            $post = $this->store->guildPostById($postId);
            if ($post === null || (int) $post['guild_id'] !== $guildId) {
                return $this->error('Post not found', 404);
            }
            $officer = $role === 'founder' || $role === 'officer';
            if (! $officer && (int) $post['user_id'] !== $userId) {
                return $this->error('Only the author or an officer may delete', 403);
            }
            $this->store->deleteGuildPost($postId);
            $this->broadcastVillageUpdate('guild',
                ['village' => $village['slug'], 'guild_id' => $guildId]);

            return $this->ok(['deleted' => true]);
        }

        return $this->error('Method not allowed', 405);
    }

    // ------------------------------------------------------------------
    // Guild fund & quests — the guildhall's shared stockpile. Members
    // contribute village vitals resources into a per-guild fund;
    // founders/officers post quests the fund completes collectively.
    // ------------------------------------------------------------------

    /** @return array<string, array<string, float>> guildId => balances */
    private function guildFunds(string $slug): array
    {
        $raw = $this->store->kvGet('village_guild_fund_'.$slug);
        $data = is_string($raw) ? (json_decode($raw, true) ?: []) : [];

        return is_array($data) ? $data : [];
    }

    private function saveGuildFunds(string $slug, array $data): void
    {
        $this->store->kvSet('village_guild_fund_'.$slug, json_encode($data));
    }

    /** @return array{nextId?: int, quests?: array<int, array<string, mixed>>} */
    private function guildQuests(string $slug): array
    {
        $raw = $this->store->kvGet('village_guild_quests_'.$slug);
        $data = is_string($raw) ? (json_decode($raw, true) ?: []) : [];

        return is_array($data) ? $data : ['nextId' => 1, 'quests' => []];
    }

    private function saveGuildQuests(string $slug, array $data): void
    {
        $this->store->kvSet('village_guild_quests_'.$slug, json_encode($data));
    }

    /** Resolve `guild` param + enforce village membership and guild
     * membership. Returns [village, guild, role] or an error tuple. */
    private function guildFundContext(array $query, array $input,
        ?array $actor): array
    {
        $village = $this->village($query);
        if ($village === null) {
            return ['error' => $this->error('Village not found', 404)];
        }
        $guildId = (int) ($query['guild'] ?? $input['guild'] ?? 0);
        $guild = $this->store->guildById($guildId);
        if ($guild === null
            || (int) $guild['village_id'] !== (int) $village['id']) {
            return ['error' => $this->error('Guild not found', 404)];
        }
        if ($actor === null || $actor['user_id'] === null
            || $this->store->villageMembership((int) $village['id'],
                (int) $actor['user_id']) === null) {
            return ['error' => $this->error('Only villagers may use the guild fund.', 403)];
        }
        $role = $this->store->guildRole($guildId, (int) $actor['user_id']);
        if ($role === null) {
            return ['error' => $this->error('Only guild members may use the fund.', 403)];
        }

        return ['village' => $village, 'guild' => $guild, 'role' => $role];
    }

    /** Guild fund balances + quests for one guild. GET member-readable;
     * POST (any guild member) contributes vitals resources. */
    private function guildFund(string $method, array $query, array $input,
        ?array $actor): array
    {
        $ctx = $this->guildFundContext($query, $input, $actor);
        if (isset($ctx['error'])) {
            return $ctx['error'];
        }
        ['village' => $village, 'guild' => $guild, 'role' => $role] = $ctx;
        $slug = (string) $village['slug'];
        $guildId = (int) $guild['id'];

        if ($method === 'GET') {
            return $this->ok($this->guildFundView($slug, $guildId, $role));
        }
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }

        $resource = (string) ($input['resource'] ?? '');
        if (! in_array($resource, self::AID_RESOURCES, true)) {
            return $this->error('resource must be food, water, lumber or stone', 422);
        }
        $amount = min(200.0, max(1.0, (float) ($input['amount'] ?? 10)));

        // The fund is a sub-account of the village stockpile — the
        // gift must actually exist in the vitals.
        $state = $this->vitalsState($slug);
        $stock = (float) ($state[$resource] ?? 50);
        if ($amount > $stock + 0.001) {
            return $this->error(sprintf(
                'The village stockpile holds only %.0f %s.',
                max(0.0, $stock), $resource), 422);
        }
        $state[$resource] = round($stock - $amount, 2);
        $this->store->kvSet('village_vitals_'.$slug, json_encode($state));

        $funds = $this->guildFunds($slug);
        $funds[$guildId] ??= [];
        $funds[$guildId][$resource] =
            round((float) ($funds[$guildId][$resource] ?? 0) + $amount, 2);
        $this->saveGuildFunds($slug, $funds);

        $completed = $this->checkGuildQuests($slug, $guildId);
        $this->recordNews($slug, 'guild', sprintf(
            'The %s guild received %.0f %s into the common fund.',
            $guild['name'], $amount, $resource));
        $this->broadcastVillageUpdate('guild',
            ['village' => $slug, 'guild_id' => $guildId]);

        return $this->ok([
            'village' => $slug,
            'guild' => $guildId,
            'fund' => $funds[$guildId],
            'completed' => $completed,
        ]);
    }

    /** Complete any open quests the fund now covers; returns count. */
    private function checkGuildQuests(string $slug, int $guildId): int
    {
        $data = $this->guildQuests($slug);
        $quests = is_array($data['quests'] ?? null) ? $data['quests'] : [];
        $funds = $this->guildFunds($slug);
        $balances = is_array($funds[$guildId] ?? null) ? $funds[$guildId] : [];
        $guild = $this->store->guildById($guildId);
        $gname = (string) ($guild['name'] ?? 'the guild');
        $done = 0;
        foreach ($quests as $i => $q) {
            if ((int) ($q['guild'] ?? 0) !== $guildId
                || ($q['status'] ?? '') !== 'open') {
                continue;
            }
            $res = (string) ($q['resource'] ?? '');
            $target = (float) ($q['target'] ?? 0);
            if ($target <= 0
                || (float) ($balances[$res] ?? 0) < $target) {
                continue;
            }
            $quests[$i]['status'] = 'done';
            $quests[$i]['done_at'] = time();
            $done++;
            $this->recordNews($slug, 'guild', sprintf(
                'The %s quest is complete — %s reached its goal of %.0f %s.',
                $gname, (string) ($q['label'] ?? 'the drive'), $target, $res));
        }
        if ($done > 0) {
            $data['quests'] = $quests;
            $this->saveGuildQuests($slug, $data);
            // Shared endeavor lifts village spirit a little.
            $state = $this->vitalsState($slug);
            $state['morale'] = min(100.0,
                ((float) ($state['morale'] ?? 55)) + 3.0 * $done);
            $this->store->kvSet('village_vitals_'.$slug, json_encode($state));
        }

        return $done;
    }

    /** @return array<string, mixed> */
    private function guildFundView(string $slug, int $guildId, ?string $role): array
    {
        $funds = $this->guildFunds($slug);
        $quests = [];
        foreach (($this->guildQuests($slug)['quests'] ?? []) as $q) {
            if ((int) ($q['guild'] ?? 0) === $guildId) {
                $q['progress'] = min(1.0,
                    ((float) ($funds[$guildId][$q['resource'] ?? ''] ?? 0))
                        / max(1.0, (float) ($q['target'] ?? 1)));
                $quests[] = $q;
            }
        }

        return [
            'fund' => $funds[$guildId] ?? new \stdClass,
            'quests' => $quests,
            'role' => $role,
        ];
    }

    /** Officers post collective goals; the fund completes them. */
    private function guildQuest(string $method, array $query, array $input,
        ?array $actor): array
    {
        $ctx = $this->guildFundContext($query, $input, $actor);
        if (isset($ctx['error'])) {
            return $ctx['error'];
        }
        ['village' => $village, 'guild' => $guild, 'role' => $role] = $ctx;
        if ($role !== 'founder' && $role !== 'officer') {
            return $this->error('Only guild founders and officers may post quests.', 403);
        }
        $slug = (string) $village['slug'];
        $guildId = (int) $guild['id'];

        if ($method === 'GET') {
            return $this->ok($this->guildFundView($slug, $guildId, $role));
        }
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }

        $resource = (string) ($input['resource'] ?? '');
        if (! in_array($resource, self::AID_RESOURCES, true)) {
            return $this->error('resource must be food, water, lumber or stone', 422);
        }
        $target = (float) ($input['target'] ?? 0);
        if ($target < 5 || $target > 500) {
            return $this->error('target must be between 5 and 500', 422);
        }
        $label = mb_substr(trim((string) ($input['label'] ?? '')),
            0, 80);

        $data = $this->guildQuests($slug);
        $quest = [
            'id' => (int) ($data['nextId'] ?? 1),
            'guild' => $guildId,
            'resource' => $resource,
            'target' => $target,
            'label' => $label !== '' ? $label : 'the common good',
            'status' => 'open',
            'created_by' => (int) $actor['user_id'],
            'ts' => time(),
        ];
        $data['nextId'] = $quest['id'] + 1;
        $quests = is_array($data['quests'] ?? null) ? $data['quests'] : [];
        $quests[] = $quest;
        $data['quests'] = $quests;
        $this->saveGuildQuests($slug, $data);

        $this->recordNews($slug, 'guild', sprintf(
            'The %s guild posted a quest — %.0f %s for %s.',
            $guild['name'], $target, $resource, $quest['label']));
        $this->broadcastVillageUpdate('guild',
            ['village' => $slug, 'guild_id' => $guildId]);

        return $this->ok(['quest' => $quest], 201);
    }

    // ------------------------------------------------------------------
    // Vouching
    // ------------------------------------------------------------------

    /** @return array{status: int, body: mixed} */
    private function vouches(string $method, string $rest, array $query, array $input, ?array $actor): array
    {
        $village = $this->village($query);
        if ($village === null) {
            return $this->error('Village not found', 404);
        }
        $villageId = (int) $village['id'];

        if ($method === 'GET' && $rest === 'vouches') {
            return $this->ok([
                'village' => $village['slug'],
                'vouches' => $this->store->vouchesForVillage($villageId, isset($query['status']) ? (string) $query['status'] : null),
            ]);
        }

        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }

        if ($actor === null || $actor['user_id'] === null) {
            return $this->error('Unauthenticated', 401);
        }

        $gate = $this->requireRole($actor, $villageId, 'denizen', 'Only denizens and above may vouch for others.');
        if ($gate !== null) {
            return $gate;
        }

        $targetId = $input['user_id'] ?? null;
        if (! is_numeric($targetId)) {
            return $this->error('user_id is required', 422);
        }
        $targetId = (int) $targetId;
        if ($targetId === (int) $actor['user_id']) {
            return $this->error('Cannot vouch for yourself.', 422);
        }
        if ($this->store->findUser($targetId) === null) {
            return $this->error('User not found.', 404);
        }

        $voucherMembership = $this->store->villageMembership($villageId, (int) $actor['user_id']);
        $amount = isset($input['amount']) && is_numeric($input['amount'])
            ? (float) $input['amount']
            : self::VOUCH_DEFAULT_AMOUNT;
        $amount = max(1.0, min(self::VOUCH_MAX_AMOUNT, $amount));

        if ((float) $voucherMembership['reputation'] < $amount) {
            return $this->error('Insufficient village reputation to stake that amount.', 422);
        }

        // Stake: deduct from the voucher's contextual reputation up front.
        $this->store->adjustMembershipReputation((int) $voucherMembership['id'], -$amount);

        // Ensure the target has a membership row, then lift strangers to
        // sojourners — a vouch is what makes a stranger a sojourner.
        $targetMembership = $this->store->joinVillage($villageId, $targetId);
        if (self::ROLE_RANK[$targetMembership['role']] < self::ROLE_RANK['sojourner']) {
            $this->store->setMembershipRole((int) $targetMembership['id'], 'sojourner');
            $targetMembership = $this->store->villageMembership($villageId, $targetId);
        }

        $vouch = $this->store->createVouch($villageId, (int) $actor['user_id'], $targetId, $amount);
        $this->store->touchMembershipActivity((int) $voucherMembership['id']);
        $this->broadcastVillageUpdate('vouch', [
            'village' => $village['slug'],
            'vouch' => $vouch,
        ]);

        return $this->ok(['vouch' => $vouch], 201);
    }

    /** @param array<string, mixed> $input @return array{status: int, body: mixed} */
    private function resolveVouch(string $method, int $id, array $input, ?array $actor): array
    {
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        if ($actor === null || $actor['user_id'] === null) {
            return $this->error('Unauthenticated', 401);
        }

        $vouch = $this->store->findVouch($id);
        if ($vouch === null) {
            return $this->error('Vouch not found', 404);
        }
        if (! in_array($vouch['status'], ['pending', 'failed'], true)) {
            return $this->error('Vouch already resolved.', 409);
        }

        $status = (string) ($input['status'] ?? '');
        if (! in_array($status, ['fulfilled', 'failed', 'breached', 'betrayed'], true)) {
            return $this->error('status must be one of: fulfilled, failed, breached, betrayed', 422);
        }

        $isVoucher = $vouch['voucher_user_id'] === (int) $actor['user_id'];
        if (! $isVoucher && ! $this->isAdmin($actor)) {
            // Stewards+ of the same village may also resolve.
            $steward = $this->store->villageMembership((int) $vouch['village_id'], (int) $actor['user_id']);
            if ($steward === null || self::ROLE_RANK[$steward['role']] < self::ROLE_RANK['steward']) {
                return $this->error('Forbidden.', 403);
            }
        }

        $this->store->resolveVouch($id, $status);

        $voucherMembership = $this->store->villageMembership((int) $vouch['village_id'], (int) $vouch['voucher_user_id']);
        if ($voucherMembership !== null) {
            $amount = (float) $vouch['amount'];
            switch ($status) {
                case 'fulfilled':
                    // Baseline integrity reached — stake returns with bonus.
                    $this->store->adjustMembershipReputation((int) $voucherMembership['id'], $amount * (1 + self::VOUCH_BONUS));
                    break;
                case 'failed':
                    // No bonus, stake returned.
                    $this->store->adjustMembershipReputation((int) $voucherMembership['id'], $amount);
                    break;
                case 'betrayed':
                    // Stake lost plus a flat betrayal penalty.
                    $this->store->adjustMembershipReputation((int) $voucherMembership['id'], -self::BETRAYAL_PENALTY);
                    break;
                    // 'breached': stake stays lost, no extra penalty.
            }
            $this->reevaluateRole((int) $voucherMembership['id']);
        }

        $this->broadcastVillageUpdate('vouch_resolved', ['vouch_id' => $id, 'status' => $status]);

        return $this->ok(['vouch' => $this->store->findVouch($id)]);
    }

    /**
     * Admin/elder role override — needed for elder and reeve grants, which
     * are not purely reputation-derived.
     *
     * @param  array<string, mixed>  $input  @return array{status: int, body: mixed}
     */
    private function setRole(string $method, int $userId, array $input, ?array $actor): array
    {
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }

        $village = $this->village(['village' => $input['village'] ?? null]);
        if ($village === null) {
            return $this->error('Village not found', 404);
        }

        $role = (string) ($input['role'] ?? '');
        if (! isset(self::ROLE_RANK[$role])) {
            return $this->error('role must be one of: '.implode(', ', array_keys(self::ROLE_RANK)), 422);
        }

        // Elders+ may grant up to elder; mayor and reeve require a node
        // admin (the mayor's seat belongs to the node owner — on the
        // hub the leadership seats belong to the Control superadmin
        // proxy instead, so local admins can't outrank it).
        $grantRank = self::ROLE_RANK[$role];
        if ($grantRank >= self::ROLE_RANK['mayor'] && $this->isHub()
            && ($actor['kind'] ?? '') !== 'proxy') {
            return $this->error('On the hub village the mayor and reeve seats belong to Control.', 403);
        }
        if ($grantRank >= self::ROLE_RANK['mayor'] && ! $this->isAdmin($actor)) {
            return $this->error('Only a node admin may grant the mayor or reeve role.', 403);
        }
        if (! $this->isAdmin($actor)) {
            $membership = $this->store->villageMembership((int) $village['id'], (int) ($actor['user_id'] ?? 0));
            $actorRank = $membership !== null ? (self::ROLE_RANK[$membership['role']] ?? 0) : 0;
            if ($actorRank < self::ROLE_RANK['elder']) {
                return $this->error('Only elders and admins may set village roles.', 403);
            }
            if ($grantRank > $actorRank) {
                return $this->error('Cannot grant a role above your own.', 403);
            }
        }

        if ($role === 'mayor') {
            // Exactly one mayor — the grant supersedes any incumbent.
            foreach ($this->store->villageMembers((int) $village['id']) as $m) {
                if (($m['role'] ?? '') === 'mayor'
                    && (int) $m['user_id'] !== $userId) {
                    $this->store->setMembershipRole((int) $m['id'], 'elder');
                }
            }
        }
        $target = $this->store->joinVillage((int) $village['id'], $userId);
        $oldRole = (string) ($target['role'] ?? '');
        $this->store->setMembershipRole((int) $target['id'], $role);
        $this->broadcastVillageUpdate('role', [
            'village' => $village['slug'],
            'user_id' => $userId,
            'role' => $role,
        ]);
        if ($oldRole !== $role) {
            $name = 'A villager';
            foreach ($this->store->villageMembers((int) $village['id']) as $m) {
                if ((int) ($m['user_id'] ?? 0) === $userId) {
                    $name = (string) ($m['name'] ?? $name);
                    break;
                }
            }
            $this->recordNews((string) $village['slug'], 'role',
                "$name was made {$role} of the village.");
        }

        return $this->ok(['member' => $this->store->villageMembership((int) $village['id'], $userId)]);
    }

    // ------------------------------------------------------------------
    // Presence (ephemeral, node_kv-backed for php -S per-request boot)
    // ------------------------------------------------------------------

    /** @param array<string, mixed> $input @return array{status: int, body: mixed} */
    private function presence(string $method, array $query, array $input, ?array $actor): array
    {
        $village = $this->village($query);
        if ($village === null) {
            return $this->error('Village not found', 404);
        }
        $slug = (string) $village['slug'];

        if ($method === 'GET') {
            $local = array_values($this->readPresence($slug));
            // Federated view: merge presence from peer nodes' home
            // villages so avatars from other TendrilMesh sites appear as
            // visitors, tagged with their origin node.
            $federated = ($query['federated'] ?? '1') !== '0';
            $remote = $federated ? $this->remotePresence() : [];

            return $this->ok(['village' => $slug, 'presence' => array_merge($local, $remote)]);
        }

        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }

        $key = $actor !== null && $actor['user_id'] !== null
            ? 'u'.$actor['user_id']
            : 'guest-'.substr(md5((string) ($input['guest_id'] ?? 'anon')), 0, 12);

        // A guest's satchel follows them into their account — items
        // belong to the player, not the browser session.
        $guestId = (string) ($input['guest_id'] ?? '');
        if ($actor !== null && ($actor['user_id'] ?? null) !== null && $guestId !== '') {
            $guestKey = 'guest-'.substr(md5($guestId), 0, 12);
            if ($guestKey !== $key) {
                $this->store->mergeInventoryOwner(
                    (int) $village['id'], $guestKey, $key, (int) $actor['user_id']);
            }
        }

        // Avatar display name: an explicit name posted with presence wins
        // (players pick theme-flavoured names); otherwise fall back to the
        // account name, then 'Visitor'.
        $postedName = trim((string) ($input['name'] ?? ''));
        $name = 'Visitor';
        if ($postedName !== '') {
            $name = $postedName;
        } elseif ($actor !== null && $actor['user_id'] !== null) {
            $user = $this->store->findUser((int) $actor['user_id']);
            $name = (string) ($user['name'] ?? $actor['name']);
        } elseif ($actor !== null && $actor['name'] !== '') {
            $name = (string) $actor['name'];
        }

        $prefs = $this->readPrefs($key);
        $presence = $this->readPresence($slug);
        $previous = $presence[$key] ?? null;
        $now = time();

        // Speech bubbles ride presence: sticky for SAY_TTL_SECONDS so
        // the 5s presence cadence doesn't flicker them, rate-limited
        // per avatar, carried forward when a post omits 'say'.
        $say = null;
        $sayTs = null;
        $rawSay = $input['say'] ?? null;
        if (is_string($rawSay) && trim($rawSay) !== '') {
            $lastSay = (int) (is_array($previous) ? ($previous['say_ts'] ?? 0) : 0);
            if ($now - $lastSay >= self::SAY_MIN_INTERVAL_SECONDS) {
                $say = mb_substr(trim($rawSay), 0, self::SAY_MAX_LENGTH);
                $sayTs = $now;
            } else {
                $say = is_array($previous) ? ($previous['say'] ?? null) : null;
                $sayTs = $lastSay > 0 ? $lastSay : null;
            }
        } elseif (is_array($previous)
            && $now - (int) ($previous['say_ts'] ?? 0) < self::SAY_TTL_SECONDS) {
            $say = $previous['say'] ?? null;
            $sayTs = (int) $previous['say_ts'];
        }

        // Coordinates carry over when omitted — interiors (tavern chat,
        // heartbeats) post say/status without teleporting the avatar.
        // A coord-less FIRST post (e.g. the standalone tavern view)
        // would default to (0,0) — a river cell — and 422 forever, so
        // fall back to the village's own cell centre instead: land by
        // definition and roughly where the avatar's door is anyway.
        $vcfg = $this->villageConfig($slug);
        $defX = isset($vcfg['geo_x']) ? ((int) $vcfg['geo_x']) * 44 + 22 : 0.0;
        $defZ = isset($vcfg['geo_y']) ? ((int) $vcfg['geo_y']) * 44 + 22 : 0.0;
        $prev = static fn (string $k, float $d = 0.0): float => array_key_exists($k, $input)
                ? (float) $input[$k]
                : (float) (is_array($previous) ? ($previous[$k] ?? $d) : $d);

        $entry = [
            'key' => $key,
            'name' => $name,
            'user_id' => $actor['user_id'] ?? null,
            'appearance' => $prefs['appearance'] ?? null,
            'behaviour' => $prefs['behaviour'] ?? null,
            'x' => $prev('x', $defX),
            'y' => $prev('y'),
            'z' => $prev('z', $defZ),
            'ry' => $prev('ry'),
            'theme' => is_string($input['theme'] ?? null) ? $input['theme'] : null,
            // Interior location — set on the final post before an
            // avatar steps inside a building (lot = house address).
            'space' => is_string($input['space'] ?? null)
                ? mb_substr($input['space'], 0, 60) : null,
            'lot' => is_string($input['lot'] ?? null)
                ? mb_substr($input['lot'], 0, 40) : null,
            'say' => $say,
            'say_ts' => $sayTs,
            'ts' => $now,
        ];

        // Partial updates (interior chat, heartbeats) omit display
        // fields — carry them forward so a say-only post can't rename
        // the avatar or teleport it out of its building. Clients clear
        // a field by sending an explicit null.
        if (is_array($previous)) {
            if (trim((string) ($input['name'] ?? '')) === ''
                && isset($previous['name'])) {
                $entry['name'] = $previous['name'];
            }
            foreach (['space', 'lot', 'theme'] as $k) {
                if (! array_key_exists($k, $input)) {
                    $entry[$k] = $previous[$k] ?? null;
                }
            }
        }

        if ($this->atlasWaterAt((float) $entry['x'],
            (float) $entry['z'], $slug)) {
            return $this->error('Avatars cannot be on water', 422);
        }

        $presence[$key] = $entry;
        $this->writePresence($slug, $presence);

        $this->realtime?->broadcast('village-presence', [$this->presenceChannel()], [
            'village' => $slug,
            'presence' => array_values($presence),
        ]);

        return $this->ok(['presence' => $entry]);
    }

    /** @return array<string, array<string, mixed>> */
    private function readPresence(string $slug): array
    {
        $raw = $this->store->kvGet('village_presence');
        $all = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        $entries = $all[$slug] ?? [];
        $now = time();

        return array_filter(
            $entries,
            static fn (array $e) => ($now - (int) ($e['ts'] ?? 0)) < self::PRESENCE_TTL_SECONDS
        );
    }

    /** @param array<string, array<string, mixed>> $entries */
    private function writePresence(string $slug, array $entries): void
    {
        $raw = $this->store->kvGet('village_presence');
        $all = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        $all[$slug] = $entries;
        $this->store->kvSet('village_presence', json_encode($all));
    }

    /**
     * Presence federated from peer nodes' home villages. Cached briefly in
     * KV so a crowd of browsers doesn't stampede the mesh; best-effort —
     * unreachable peers simply contribute nothing.
     *
     * @return array<int, array<string, mixed>>
     */
    private function remotePresence(): array
    {
        if ($this->control === null) {
            return [];
        }
        $cacheKey = 'village_presence_mesh';
        $raw = $this->store->kvGet($cacheKey);
        $cached = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        if (is_array($cached) && time() - (int) ($cached['ts'] ?? 0) < 8) {
            return is_array($cached['entries'] ?? null) ? $cached['entries'] : [];
        }

        $self = rtrim((string) $this->config->address, '/');
        $selfPort = (int) (parse_url($self, PHP_URL_PORT) ?: $this->config->port);
        $entries = [];
        // Unscoped peer list — federation shouldn't miss peers that
        // never declared a geographic region.
        foreach (array_slice($this->control->fetchPeers(false), 0, 6) as $peer) {
            $address = $peer['address'] ?? null;
            if (! is_string($address) || $address === '') {
                continue;
            }
            // Skip self — by exact address AND by port, since aliases like
            // localhost vs 127.0.0.1 would otherwise deadlock: fetching our
            // own presence endpoint re-enters this code path.
            $peerPort = (int) (parse_url($address, PHP_URL_PORT) ?: 0);
            if (rtrim($address, '/') === $self || ($peerPort !== 0 && $peerPort === $selfPort)) {
                continue;
            }
            // Circuit breaker: a peer that just timed out is skipped for
            // a minute so one dead node can't stall every presence/atlas
            // request for the full per-peer timeout on each cold cache.
            $downKey = 'village_peer_down:'.sha1($address);
            $downRaw = $this->store->kvGet($downKey);
            if (is_string($downRaw) && time() - (int) $downRaw < 60) {
                continue;
            }
            $origin = (string) ($peer['name'] ?? $peer['domain'] ?? $peer['display_name'] ?? parse_url($address, PHP_URL_HOST) ?? 'peer');
            $remote = $this->control->fetchRemoteVillagePresence($address);
            if ($remote === null) {
                $this->store->kvSet($downKey, (string) time());

                continue;
            }
            foreach ($remote as $e) {
                if (! is_array($e)) {
                    continue;
                }
                $e['key'] = $origin.':'.($e['key'] ?? uniqid());
                $e['origin'] = $origin;
                $entries[] = $e;
            }
        }
        $entries = array_slice($entries, 0, 100);
        $this->store->kvSet($cacheKey, json_encode(['ts' => time(), 'entries' => $entries]));

        return $entries;
    }

    // ------------------------------------------------------------------
    // Reputation & roles
    // ------------------------------------------------------------------

    /**
     * Award contextual village reputation and re-evaluate the member's
     * role. Auto-eval can raise roles up to steward; elder/reeve are
     * manual grants via setRole.
     */
    private function awardRep(int $villageId, int $userId, float $delta): void
    {
        $membership = $this->store->villageMembership($villageId, $userId);
        if ($membership === null) {
            return;
        }

        $this->store->adjustMembershipReputation((int) $membership['id'], $delta);
        $this->reevaluateRole((int) $membership['id']);
        $this->fulfillEligibleVouches($villageId, $userId);
    }

    private function reevaluateRole(int $membershipId): void
    {
        $membership = $this->store->membershipById($membershipId);
        if ($membership === null) {
            return;
        }

        $current = self::ROLE_RANK[$membership['role']] ?? 0;
        // Elder and reeve are manual grants — reputation never auto-assigns
        // or auto-revokes them.
        if ($current >= self::ROLE_RANK['elder']) {
            return;
        }

        $rep = (float) $membership['reputation'];
        $eligible = 'stranger';
        if ($rep >= self::STEWARD_REP) {
            $eligible = 'steward';
        } elseif ($rep >= self::DENIZEN_REP) {
            $eligible = 'denizen';
        }

        // Only ever raise the auto-evaluated role — vouches, manual grants,
        // and prior promotions are never revoked by this path.
        if (self::ROLE_RANK[$eligible] > $current) {
            $this->store->setMembershipRole($membershipId, $eligible);
        }
    }

    /**
     * Fulfill pending vouches for a user who reached denizen-level
     * reputation — the staked integrity is returned with a 20% bonus.
     */
    private function fulfillEligibleVouches(int $villageId, int $userId): void
    {
        $membership = $this->store->villageMembership($villageId, $userId);
        if ($membership === null || (float) $membership['reputation'] < self::DENIZEN_REP) {
            return;
        }

        foreach ($this->store->pendingVouchesForUser($villageId, $userId) as $vouch) {
            $this->store->resolveVouch((int) $vouch['id'], 'fulfilled');

            $voucher = $this->store->villageMembership($villageId, (int) $vouch['voucher_user_id']);
            if ($voucher !== null) {
                $amount = (float) $vouch['amount'];
                $this->store->adjustMembershipReputation((int) $voucher['id'], $amount * (1 + self::VOUCH_BONUS));
                $this->reevaluateRole((int) $voucher['id']);
            }
        }
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /** @return array{status: int, body: mixed}|null null when the gate passes */
    private function requireRole(?array $actor, int $villageId, string $minRole, string $message): ?array
    {
        if ($actor === null || $actor['user_id'] === null) {
            return $this->error('Unauthenticated', 401);
        }

        // Role bypass requires a real user account — env-token admins have
        // no user_id and cannot author village content.
        if ($this->isAdmin($actor) && $actor['user_id'] !== null) {
            return null;
        }

        $membership = $this->store->villageMembership($villageId, (int) $actor['user_id']);
        $rank = $membership !== null ? (self::ROLE_RANK[$membership['role']] ?? 0) : 0;

        if ($rank < self::ROLE_RANK[$minRole]) {
            return $this->error($message, 403);
        }

        return null;
    }

    /**
     * Seat a node admin in [village] as mayor — join if needed, upgrade
     * legacy roles. Shared by the explicit join endpoint and the
     * first-contact auto-seat in me().
     *
     * @param  array<string, mixed>  $village
     * @param  array<string, mixed>  $actor
     * @return array<string, mixed>
     */
    /**
     * Village role a node admin auto-claims. On the hub the mayor seat
     * belongs to the Control superadmin proxy — local node admins join
     * as elders instead. Everywhere else the node owner is mayor.
     */
    private function adminVillageRole(array $actor): string
    {
        return $this->isHub() && ($actor['kind'] ?? '') !== 'proxy'
            ? 'elder'
            : 'mayor';
    }

    private function adminMembership(array $village, array $actor, bool $exclusive = false, string $role = 'mayor'): array
    {
        $vid = (int) $village['id'];
        if ($exclusive && $role === 'mayor') {
            // Exactly one mayor — the Control superadmin's seat on the
            // hub supersedes any incumbent (same rule as host toggle).
            foreach ($this->store->villageMembers($vid) as $m) {
                if (($m['role'] ?? '') === 'mayor'
                    && (int) $m['user_id'] !== (int) $actor['user_id']) {
                    $this->store->setMembershipRole((int) $m['id'], 'elder');
                }
            }
        }
        $membership = $this->store->villageMembership($vid, (int) $actor['user_id'])
            ?? $this->store->joinVillage($vid, (int) $actor['user_id']);
        if (($membership['role'] ?? '') !== $role) {
            $this->store->setMembershipRole((int) $membership['id'], $role);
            $membership['role'] = $role;
        }

        return $membership;
    }

    /** Village look-and-feel config: name + renderer theme. Admin-only writes. */
    private function config(string $method, array $query, array $input, ?array $actor): array
    {
        $village = $this->village($query);
        if ($village === null) {
            return $this->error('Village not found', 404);
        }
        $slug = (string) $village['slug'];

        if ($method === 'GET') {
            return $this->ok(['village' => $slug] + $this->villageConfig($slug));
        }
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        if (! $this->isAdmin($actor)) {
            return $this->error('Only a node admin may configure the village.', 403);
        }

        if (isset($input['name']) && is_string($input['name']) && trim($input['name']) !== '') {
            $this->store->renameVillage((int) $village['id'], trim($input['name']));
        }
        if (isset($input['theme']) && is_string($input['theme'])) {
            $cfg = $this->villageConfig($slug);
            $cfg['theme'] = $input['theme'];
            $this->store->kvSet('village_cfg_'.$slug, json_encode($cfg));
        }
        if (isset($input['geo_x']) || isset($input['geo_y'])) {
            $cfg = $this->villageConfig($slug);
            // Cluster-spiral worlds reach well past the old ±8 core —
            // allow claims anywhere the cluster lattice reaches.
            $cfg['geo_x'] = max(-64, min(64, (int) ($input['geo_x'] ?? $cfg['geo_x'] ?? 0)));
            $cfg['geo_y'] = max(-64, min(64, (int) ($input['geo_y'] ?? $cfg['geo_y'] ?? 0)));
            $this->store->kvSet('village_cfg_'.$slug, json_encode($cfg));
        }
        $this->broadcastVillageUpdate('config', ['village' => $slug]);

        return $this->ok(['village' => $slug] + $this->villageConfig($slug));
    }

    /**
     * The village atlas: this node's village plus every reachable peer
     * village with its grid position, so clients can render the world as
     * adjacent tiles. Cached briefly — peer info changes rarely.
     */
    /**
     * Published village scene model (G.2).
     *
     * The deterministic scene is generated client-side by the shared
     * Dart package (`domain/village_scene`); this endpoint stores and
     * serves the last published snapshot so external tools and other
     * clients can read/manipulate the same document the renderers use.
     *
     * GET    /api/village/scene  → stored document (404 when unpublished)
     * PUT    /api/village/scene  → publish a scene document (admin)
     * DELETE /api/village/scene  → unpublish (admin)
     */
    private function scene(string $method, array $input, ?array $actor): array
    {
        $key = 'village_scene_doc';

        return match ($method) {
            'GET' => $this->sceneGet($key),
            'PUT' => $this->scenePut($key, $input, $actor),
            'DELETE' => $this->sceneDelete($key, $actor),
            default => $this->error('Method not allowed', 405),
        };
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function sceneGet(string $key): array
    {
        $raw = $this->store->kvGet($key);
        $doc = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        if (! is_array($doc)) {
            return $this->error('No scene published', 404);
        }

        return $this->ok($doc);
    }

    /** @param array<string, mixed> $input
     * @param array{name: string, user_id: int|null, role: string, kind: string}|null $actor
     * @return array{status: int, body: array<string, mixed>} */
    private function scenePut(string $key, array $input, ?array $actor): array
    {
        if (! $this->isAdmin($actor)) {
            return $this->error('Only a node admin may publish the scene.', 403);
        }
        $version = $input['version'] ?? null;
        $tiles = $input['tiles'] ?? null;
        $custom = $input['custom'] ?? null;
        // Schema versions mirror VillageSceneModel.current in the
        // shared Dart package — bump both together on breaking changes.
        // v1 = static village tiles; v2 adds wild tiles, actors,
        // interiors and the `custom` editor overlay.
        if (! in_array($version, [1, 2], true) || ! is_array($tiles)) {
            return $this->error(
                'Scene document must be {"version":1|2,"tiles":[...]}', 422);
        }
        if ($custom !== null && ! is_array($custom)) {
            return $this->error('custom must be an object keyed "gx,gy"', 422);
        }
        $encoded = json_encode($input);
        if ($encoded === false || strlen($encoded) > 4 * 1024 * 1024) {
            return $this->error('Scene document too large (4MB max)', 413);
        }
        $doc = $input;
        $doc['published_at'] = gmdate('c');
        $this->store->kvSet($key, (string) json_encode($doc));

        return $this->ok(['published' => true, 'tiles' => count($tiles)]);
    }

    /** @param array{name: string, user_id: int|null, role: string, kind: string}|null $actor
     * @return array{status: int, body: array<string, mixed>} */
    private function sceneDelete(string $key, ?array $actor): array
    {
        if (! $this->isAdmin($actor)) {
            return $this->error('Only a node admin may unpublish the scene.', 403);
        }
        $this->store->kvSet($key, '');

        return $this->ok(['published' => false]);
    }

    private function atlas(string $method, array $query): array
    {
        if ($method !== 'GET') {
            return $this->error('Method not allowed', 405);
        }
        $village = $this->village($query);
        if ($village === null) {
            return $this->error('Village not found', 404);
        }
        $slug = (string) $village['slug'];
        $cfg = $this->villageConfig($slug);
        $memberCount = count($this->store->villageMembers((int) $village['id']));
        $self = [
            'slug' => $slug,
            'name' => (string) $village['name'],
            'theme' => (string) ($cfg['theme'] ?? 'meadow'),
            'geo' => ['x' => (int) ($cfg['geo_x'] ?? 0), 'y' => (int) ($cfg['geo_y'] ?? 0)],
            'member_count' => $memberCount,
            'population' => $this->residentPopulation($slug, $memberCount),
            'market' => count($this->marketListings()['listings'] ?? []),
            'guild_count' => count($this->store->guildListings((int) $village['id']))
                + $this->store->countActiveGuilds((int) $village['id']),
            'construction' => $this->unfinishedConstruction($slug),
            'hosted' => $this->villageHosted($slug),
            'self' => true,
        ];

        $villages = [$self];
        if ($this->control !== null) {
            $cacheKey = 'village_atlas_'.$slug;
            $raw = $this->store->kvGet($cacheKey);
            $cached = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
            $peers = is_array($cached) && time() - (int) ($cached['ts'] ?? 0) < 60
                ? ($cached['villages'] ?? [])
                : $this->fetchPeerVillages();
            if (! is_array($cached) || time() - (int) ($cached['ts'] ?? 0) >= 60) {
                $this->store->kvSet($cacheKey, json_encode(['ts' => time(), 'villages' => $peers]));
            }
            foreach ($peers as $p) {
                if (is_array($p) && ($p['slug'] ?? null) !== $slug) {
                    $villages[] = $p;
                }
            }
        }

        // Geo reports are the hub-authoritative village registry: a
        // village stays on the atlas even when Control's peer list is
        // empty (stale last_seen, region filters, mesh issues).
        $seenSlugs = [];
        foreach ($villages as $v) {
            $seenSlugs[(string) ($v['slug'] ?? '')] = true;
        }
        foreach ($this->geoReportVillages() as $g) {
            $gslug = (string) ($g['slug'] ?? '');
            if ($gslug === '' || $gslug === $slug || isset($seenSlugs[$gslug])) {
                continue;
            }
            $villages[] = $g;
            $seenSlugs[$gslug] = true;
        }

        // Keep village cells far enough apart that each has room for its
        // own village tile plus surrounding rural area — nudge self to
        // the nearest free cell when peers crowd it.
        $others = [];
        foreach ($villages as $i => $v) {
            if ($i === 0) {
                continue;
            }
            $g = $v['geo'] ?? [];
            $others[] = [(int) ($g['x'] ?? 0), (int) ($g['y'] ?? 0)];
        }
        // Unhosted villages hold no land — never persist a cell for
        // them, or every atlas poll would resurrect the claim the
        // host toggle just released.
        if ($self['hosted'] === true) {
            $free = $this->freeGeoCell((int) $self['geo']['x'], (int) $self['geo']['y'], $others);
            if ($free !== null) {
                $cfg['geo_x'] = $free[0];
                $cfg['geo_y'] = $free[1];
                $this->store->kvSet('village_cfg_'.$slug, json_encode($cfg));
                $self['geo'] = ['x' => $free[0], 'y' => $free[1]];
                $villages[0] = $self;
            }
        }

        // Report this village's atlas position to the hub (throttled)
        // so provisioning never calls peers synchronously.
        $this->reportGeoToHub(
            $slug,
            (string) $village['name'],
            (int) $self['geo']['x'],
            (int) $self['geo']['y'],
            [
                'theme' => (string) $self['theme'],
                'member_count' => $memberCount,
                'population' => $this->residentPopulation($slug, $memberCount),
                'market' => (int) ($self['market'] ?? 0),
                'address' => rtrim((string) $this->config->address, '/'),
                'vitals' => $this->sanitizeVitals($this->vitalsState($slug)),
            ]
        );

        // World bounds: village cells plus a rural margin on every side.
        $minX = PHP_INT_MAX;
        $maxX = PHP_INT_MIN;
        $minY = PHP_INT_MAX;
        $maxY = PHP_INT_MIN;
        foreach ($villages as $v) {
            $g = $v['geo'] ?? [];
            $minX = min($minX, (int) ($g['x'] ?? 0));
            $maxX = max($maxX, (int) ($g['x'] ?? 0));
            $minY = min($minY, (int) ($g['y'] ?? 0));
            $maxY = max($maxY, (int) ($g['y'] ?? 0));
        }

        return $this->ok([
            'village' => $slug,
            'villages' => $villages,
            'world' => [
                'min_x' => $minX - 2,
                'max_x' => $maxX + 2,
                'min_y' => $minY - 2,
                'max_y' => $maxY + 2,
            ],
        ]);
    }

    /**
     * Atlas cells in square-spiral order from the origin — the order
     * the world "grows" as villages join, so the map expands as a
     * compact spiral rather than a blocky ring scan.
     *
     * @return array<int, array{0: int, 1: int}>
     */
    private function spiralCells(int $maxRing = 14): array
    {
        $limit = (2 * $maxRing + 1) ** 2;
        $cells = [[0, 0]];
        $x = 0;
        $y = 0;
        // E, S, W, N — leg lengths grow 1,1,2,2,3,3,...
        $dirs = [[1, 0], [0, 1], [-1, 0], [0, -1]];
        $dir = 0;
        $step = 1;
        while (count($cells) < $limit) {
            for ($leg = 0; $leg < 2 && count($cells) < $limit; $leg++) {
                for ($s = 0; $s < $step && count($cells) < $limit; $s++) {
                    $x += $dirs[$dir][0];
                    $y += $dirs[$dir][1];
                    $cells[] = [$x, $y];
                }
                $dir = ($dir + 1) % 4;
            }
            $step++;
        }

        return $cells;
    }

    /**
     * First spiral-ordered cell at least 3 Chebyshev units from every
     * other village/claim, or null when the spiral is exhausted.
     *
     * @param  array<int, array{0: int, 1: int}>  $others
     * @return array{0: int, 1: int}|null
     */
    private function firstFreeSpiralCell(array $others, int $maxRing = 14): ?array
    {
        $world = $this->worldMap();
        foreach ($this->spiralCells($maxRing) as $c) {
            $clear = true;
            foreach ($others as $o) {
                if (max(abs($c[0] - $o[0]), abs($c[1] - $o[1])) < self::VILLAGE_MIN_GAP) {
                    $clear = false;
                    break;
                }
            }
            if ($clear && ! in_array($world->terrainAt($c[0], $c[1]), self::VILLAGE_WATER_TERRAINS, true)) {
                return $c;
            }
        }

        return null;
    }

    /**
     * Nearest atlas cell at least VILLAGE_MIN_GAP Chebyshev units from
     * every other village on dry land, or null when the current cell
     * already qualifies. Searches a spiral outward from the village's
     * own cell — position-dependent, so two crowded villages can't
     * lockstep onto the same escape cell the way a shared global
     * ordering would.
     *
     * @param  array<int, array{0: int, 1: int}>  $others
     * @return array{0: int, 1: int}|null
     */
    /** Minimum Chebyshev gap between village settlements — they need
     *  room to grow. */
    private const VILLAGE_MIN_GAP = 6;

    /** Terrain cells villages may not claim. */
    private const VILLAGE_WATER_TERRAINS = ['river'];

    /**
     * A mostly-random free atlas cell: shuffled candidates across a wide
     * ring, keeping VILLAGE_MIN_GAP spacing from [others] and dry land.
     * Falls back to a tighter gap only when the map is genuinely crowded.
     *
     * @param  array<int, array{0: int, 1: int}>  $others
     * @return array{0: int, 1: int}|null
     */
    private function freeGeoCellRandom(array $others, int $gap = self::VILLAGE_MIN_GAP): ?array
    {
        $world = $this->worldMap();
        // Cluster-spiral placement first: villages settle inside
        // world clusters (village + countryside sites) rather than
        // anywhere on the map.
        $clusterCell = $this->freeClusterCell($others, $world);
        if ($clusterCell !== null) {
            return $clusterCell;
        }
        $candidates = $this->spiralCells(22);
        shuffle($candidates);
        foreach ([self::VILLAGE_MIN_GAP, 3] as $tryGap) {
            if ($tryGap > $gap) {
                continue;
            }
            foreach ($candidates as $c) {
                $clear = true;
                foreach ($others as $o) {
                    if (max(abs($c[0] - $o[0]), abs($c[1] - $o[1])) < $tryGap) {
                        $clear = false;
                        break;
                    }
                }
                if ($clear && ! in_array($world->terrainAt($c[0], $c[1]), self::VILLAGE_WATER_TERRAINS, true)) {
                    return $c;
                }
            }
        }

        return null;
    }

    /**
     * Pick a village site inside a free world cluster: shuffle the
     * cluster list, skip any cluster already holding a settlement,
     * grow terrain across the winner so placement sees real biomes,
     * then take the nearest-to-centre dry cell that keeps
     * VILLAGE_MIN_GAP from every other village. Returns null when no
     * cluster can host — callers fall back to open-map placement.
     *
     * @param  array<int, array{0: int, 1: int}>  $others
     * @return array{0: int, 1: int}|null
     */
    private function freeClusterCell(array $others, WorldMap $world): ?array
    {
        $clusters = $world->clusters();
        shuffle($clusters);
        foreach ($clusters as $cl) {
            $cx = (int) $cl['x'];
            $cy = (int) $cl['y'];
            $holds = false;
            foreach ($others as $o) {
                if (max(abs($o[0] - $cx), abs($o[1] - $cy))
                    <= WorldMap::CLUSTER_RADIUS) {
                    $holds = true;
                    break;
                }
            }
            if ($holds) {
                continue;
            }
            // Generate terrain across the whole cluster once so the
            // site pick respects real biomes instead of off-map meadow.
            $world->ensureCoverage(
                $cx, $cy, WorldMap::CLUSTER_RADIUS + 1);
            // Candidates jittered inside the village core (±5 of the
            // 13-cell cluster), nearest-to-centre first after a shuffle
            // so ties break randomly per placement.
            $cells = [];
            for ($dx = -5; $dx <= 5; $dx++) {
                for ($dy = -5; $dy <= 5; $dy++) {
                    $cells[] = [$cx + $dx, $cy + $dy];
                }
            }
            shuffle($cells);
            usort($cells, static fn (array $a, array $b) => max(abs($a[0] - $cx), abs($a[1] - $cy))
                <=> max(abs($b[0] - $cx), abs($b[1] - $cy)));
            foreach ($cells as $c) {
                if (in_array($world->terrainAt($c[0], $c[1]),
                    self::VILLAGE_WATER_TERRAINS, true)) {
                    continue;
                }
                $clear = true;
                foreach ($others as $o) {
                    if (max(abs($c[0] - $o[0]), abs($c[1] - $o[1]))
                        < self::VILLAGE_MIN_GAP) {
                        $clear = false;
                        break;
                    }
                }
                if ($clear) {
                    return $c;
                }
            }
        }

        return null;
    }

    private function freeGeoCell(int $x, int $y, array $others): ?array
    {
        $clear = function (int $cx, int $cy) use ($others): bool {
            foreach ($others as $o) {
                if (max(abs($cx - $o[0]), abs($cy - $o[1])) < self::VILLAGE_MIN_GAP) {
                    return false;
                }
            }

            return ! in_array(
                ($this->worldMap())->terrainAt($cx, $cy),
                self::VILLAGE_WATER_TERRAINS,
                true
            );
        };
        if ($clear($x, $y)) {
            return null;
        }
        foreach ($this->spiralCells(12) as $o) {
            $cx = $x + $o[0];
            $cy = $y + $o[1];
            if ($cx < -12 || $cx > 12 || $cy < -12 || $cy > 12) {
                continue;
            }
            if ($clear($cx, $cy)) {
                return [$cx, $cy];
            }
        }

        return null;
    }

    /**
     * Atlas cells already claimed by other known villages — used when
     * (re)hosting a village so it lands on free land.
     *
     * @return array<int, array{0: int, 1: int}>
     */
    private function occupiedGeoCells(string $excludeSlug): array
    {
        $out = [];
        foreach ($this->geoReportVillages() as $g) {
            if (($g['slug'] ?? '') === $excludeSlug) {
                continue;
            }
            $geo = $g['geo'] ?? [];
            $out[] = [(int) ($geo['x'] ?? 0), (int) ($geo['y'] ?? 0)];
        }
        foreach ($this->store->villages() as $lv) {
            $lslug = (string) ($lv['slug'] ?? '');
            if ($lslug === '' || $lslug === $excludeSlug) {
                continue;
            }
            $c = $this->villageConfig($lslug);
            if (isset($c['geo_x'], $c['geo_y'])) {
                $out[] = [(int) $c['geo_x'], (int) $c['geo_y']];
            }
        }

        return $out;
    }

    /**
     * The hub-maintained world map: terrain cells (hills, forests,
     * marshes, deserts, rivers) every village renders identically.
     * Nodes configured with TENDRILMESH_VILLAGE_HUB_URL proxy the hub's
     * map; the hub itself generates and persists it.
     */
    private function world(string $method, array $query): array
    {
        if ($method !== 'GET') {
            return $this->error('Method not allowed', 405);
        }
        $hub = $this->config->villageHubUrl;
        $selfAddr = rtrim((string) $this->config->address, '/');
        // A node pointing its hub URL at itself must serve the map
        // locally — proxying would deadlock the single-threaded server.
        if (is_string($hub) && $hub !== '' && $this->control !== null
            && rtrim($hub, '/') !== $selfAddr) {
            $cacheKey = 'village_world_remote';
            $raw = $this->store->kvGet($cacheKey);
            $cached = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
            if (is_array($cached) && isset($cached['data']) && time() - (int) ($cached['ts'] ?? 0) < 300) {
                return $this->ok($cached['data'] + ['hub' => true]);
            }
            try {
                $data = $this->control->fetchRemoteJson(rtrim($hub, '/').'/api/village/world');
            } catch (\Throwable) {
                $data = [];
            }
            if (isset($data['seed'], $data['cells']) && is_array($data['cells'])) {
                $payload = [
                    'seed' => (int) $data['seed'],
                    'radius' => (int) ($data['radius'] ?? 8),
                    'cells' => $data['cells'],
                    'min_x' => (int) ($data['min_x'] ?? -10),
                    'max_x' => (int) ($data['max_x'] ?? 10),
                    'min_y' => (int) ($data['min_y'] ?? -10),
                    'max_y' => (int) ($data['max_y'] ?? 10),
                ];
                $this->store->kvSet($cacheKey, json_encode(['ts' => time(), 'data' => $payload]));

                return $this->ok($payload + ['hub' => true]);
            }
        }

        return $this->ok(($this->worldMap())->data());
    }

    /**
     * Avatar position reports: every node forwards its wandering
     * avatars' last-known atlas positions here so the hub keeps the
     * consolidated picture of who is where across the whole geo map.
     * Entries older than 3 minutes are pruned on read.
     */
    private function positions(string $method, array $query, array $input, ?array $actor): array
    {
        $hub = $this->config->villageHubUrl;
        $selfAddr = rtrim((string) $this->config->address, '/');
        $isHub = ! is_string($hub) || $hub === '' || rtrim($hub, '/') === $selfAddr;

        if ($method === 'POST') {
            $name = mb_substr(trim((string) ($input['name'] ?? 'avatar')), 0, 60);
            if ($name === '') {
                return $this->error('name is required', 422);
            }
            $entry = [
                'name' => $name,
                'x' => (float) ($input['x'] ?? 0),
                'z' => (float) ($input['z'] ?? 0),
                'tile' => mb_substr((string) ($input['tile'] ?? ''), 0, 40),
                'origin' => mb_substr((string) ($input['origin'] ?? ''), 0, 60),
                'source' => mb_substr((string) ($input['source'] ?? 'local'), 0, 60),
                'ts' => time(),
            ];
            if ($this->atlasWaterAt((float) $entry['x'], (float) $entry['z'])) {
                return $this->error('Avatars cannot be on water', 422);
            }
            $key = md5($entry['source'].'|'.$name.'|'.$entry['origin']);
            $all = $this->readPositions();
            $all[$key] = $entry;
            // Cap the store — keep the freshest reports.
            if (count($all) > 300) {
                uasort($all, static fn (array $a, array $b) => ($b['ts'] ?? 0) <=> ($a['ts'] ?? 0));
                $all = array_slice($all, 0, 300, true);
            }
            $this->store->kvSet('village_positions', json_encode($all));

            if (! $isHub) {
                $this->control?->forwardVillagePosition($entry);
            }

            return $this->ok(['stored' => true]);
        }
        if ($method !== 'GET') {
            return $this->error('Method not allowed', 405);
        }

        if (! $isHub && $this->control !== null) {
            $cacheKey = 'village_positions_remote';
            $raw = $this->store->kvGet($cacheKey);
            $cached = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
            if (is_array($cached) && isset($cached['data']) && time() - (int) ($cached['ts'] ?? 0) < 8) {
                return $this->ok($cached['data'] + ['hub' => true]);
            }
            try {
                $data = $this->control->fetchRemoteJson(rtrim($hub, '/').'/api/village/positions');
            } catch (\Throwable) {
                $data = [];
            }
            if (isset($data['positions']) && is_array($data['positions'])) {
                $payload = ['positions' => $data['positions']];
                $this->store->kvSet($cacheKey, json_encode(['ts' => time(), 'data' => $payload]));

                return $this->ok($payload + ['hub' => true]);
            }
        }

        return $this->ok(['positions' => array_values($this->readPositions(true))]);
    }

    /**
     * Village provisioning: a new village asks the hub for a place to
     * start. The hub picks the first free atlas cell in spiral order
     * from the origin (room for the village plus its rural ring),
     * grows the world map to cover
     * it, and returns the coordinates plus the local geography. Peer
     * nodes proxy this to the hub.
     */
    private function provision(string $method, array $query, array $input, ?array $actor): array
    {
        $hub = $this->config->villageHubUrl;
        $selfAddr = rtrim((string) $this->config->address, '/');
        $isHub = ! is_string($hub) || $hub === '' || rtrim($hub, '/') === $selfAddr;

        if (! $isHub && $this->control !== null) {
            $url = rtrim($hub, '/').'/api/village/provision';
            if ($method === 'GET') {
                $data = $this->control->fetchRemoteJson($url);

                return isset($data['geo'])
                    ? $this->ok($data + ['hub' => true])
                    : $this->error('Village hub unavailable', 502);
            }
            if ($method === 'POST') {
                $data = $this->control->postRemoteJson($url, $input);

                return isset($data['geo'])
                    ? $this->ok($data + ['hub' => true])
                    : $this->error('Village hub unavailable', 502);
            }

            return $this->error('Method not allowed', 405);
        }

        if (! in_array($method, ['GET', 'POST'], true)) {
            return $this->error('Method not allowed', 405);
        }

        // Occupied cells: every known village (self + geo reports from
        // peers) plus outstanding provisioning claims. Geo reports are
        // pushed by nodes — no synchronous peer calls, which could
        // deadlock against single-threaded dev servers.
        $others = [];
        $village = $this->village($query);
        if ($village !== null) {
            $cfg = $this->villageConfig((string) $village['slug']);
            $others[] = [(int) ($cfg['geo_x'] ?? 0), (int) ($cfg['geo_y'] ?? 0)];
        }
        foreach ($this->readGeoReports() as $rep) {
            $others[] = [(int) $rep['x'], (int) $rep['y']];
        }
        $claims = $this->readClaims();
        foreach (array_keys($claims) as $ck) {
            $xy = array_map('intval', explode(',', $ck));
            if (count($xy) === 2) {
                $others[] = $xy;
            }
        }
        // Reseed assignments reserve cells until peers re-report.
        foreach ($this->readGeoAssignments() as $a) {
            if (isset($a['x'], $a['y'])) {
                $others[] = [(int) $a['x'], (int) $a['y']];
            }
        }

        // First spiral-ordered cell at least VILLAGE_MIN_GAP Chebyshev
        // units from every village/claim on dry land — the world grows
        // outward from the center in a spiral as villages join.
        $cell = $this->firstFreeSpiralCell($others);
        if ($cell === null) {
            return $this->error('No free atlas cells remain', 409);
        }
        [$gx, $gy] = $cell;

        // Grow the world map so the village tile plus its rural ring
        // are covered by authoritative terrain.
        ($this->worldMap())->ensureCoverage($gx, $gy, 2);
        $world = ($this->worldMap())->data();

        // Relevant geography: terrain within Chebyshev distance 2.
        $features = [];
        for ($dy = -2; $dy <= 2; $dy++) {
            for ($dx = -2; $dx <= 2; $dx++) {
                $features[($gx + $dx).','.(($gy + $dy))]
                    = ($this->worldMap())->terrainAt($gx + $dx, $gy + $dy);
            }
        }

        if ($method === 'POST') {
            $claims = $this->readClaims();
            $claims["$gx,$gy"] = [
                'name' => mb_substr((string) ($input['name'] ?? ''), 0, 80),
                'ts' => time(),
            ];
            $this->store->kvSet('village_claims', json_encode($claims));
        }

        return $this->ok([
            'geo' => ['x' => $gx, 'y' => $gy],
            'biome' => ($this->worldMap())->terrainAt($gx, $gy),
            'features' => $features,
            'world' => [
                'min_x' => $world['min_x'],
                'max_x' => $world['max_x'],
                'min_y' => $world['min_y'],
                'max_y' => $world['max_y'],
            ],
            'claimed' => $method === 'POST',
        ]);
    }

    /**
     * Geo reports: nodes push their village's atlas position to the hub
     * so provisioning never has to call peers synchronously. POST on a
     * peer forwards to the hub; the hub persists by slug.
     */
    private function geoReport(string $method, array $input, ?array $actor): array
    {
        if ($method === 'GET') {
            return $this->ok(['reports' => $this->readGeoReports()]);
        }
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }

        $slug = mb_substr((string) ($input['slug'] ?? ''), 0, 80);
        $gx = (int) ($input['geo']['x'] ?? $input['x'] ?? 0);
        $gy = (int) ($input['geo']['y'] ?? $input['y'] ?? 0);
        if ($slug === '') {
            return $this->error('slug is required', 422);
        }

        if (! $this->isHub() && $this->control !== null) {
            $hub = $this->config->villageHubUrl;
            $this->control->postRemoteJson(
                rtrim((string) $hub, '/').'/api/village/geo',
                ['slug' => $slug, 'name' => (string) ($input['name'] ?? ''),
                    'geo' => ['x' => $gx, 'y' => $gy],
                    'source' => (string) ($input['source'] ?? 'node'),
                    'theme' => mb_substr((string) ($input['theme'] ?? ''), 0, 40),
                    'member_count' => max(0, (int) ($input['member_count'] ?? 0)),
                    'population' => max(0, (int) ($input['population'] ?? 0)),
                    'market' => max(0, (int) ($input['market'] ?? 0)),
                    'guild_count' => max(0, (int) ($input['guild_count'] ?? 0)),
                    'address' => mb_substr((string) ($input['address'] ?? ''), 0, 300),
                    'vitals' => $this->sanitizeVitals($input['vitals'] ?? null),
                    'hosted' => (bool) ($input['hosted'] ?? true)], 4
            );

            return $this->ok(['forwarded' => true]);
        }

        // After a geomap reseed the hub's assignment is authoritative:
        // store the assigned cell and tell the node to relocate when
        // its reported position differs.
        $assign = $this->readGeoAssignments();
        $relocate = null;
        if (isset($assign[$slug]) && is_array($assign[$slug])) {
            $ax = (int) ($assign[$slug]['x'] ?? $gx);
            $ay = (int) ($assign[$slug]['y'] ?? $gy);
            if ($ax !== $gx || $ay !== $gy) {
                $relocate = ['x' => $ax, 'y' => $ay];
            }
            $gx = $ax;
            $gy = $ay;
        }

        $reports = $this->readGeoReportsRaw();
        $reports[$slug] = [
            'name' => mb_substr((string) ($input['name'] ?? ''), 0, 80),
            'x' => $gx,
            'y' => $gy,
            'theme' => mb_substr((string) ($input['theme'] ?? ''), 0, 40),
            'member_count' => max(0, (int) ($input['member_count'] ?? 0)),
            'population' => max(0, (int) ($input['population'] ?? 0)),
            'market' => max(0, (int) ($input['market'] ?? 0)),
            'guild_count' => max(0, (int) ($input['guild_count'] ?? 0)),
            'address' => mb_substr((string) ($input['address'] ?? ''), 0, 300),
            'vitals' => $this->sanitizeVitals($input['vitals'] ?? null),
            'hosted' => (bool) ($input['hosted'] ?? true),
            'ts' => time(),
        ];
        $this->store->kvSet('village_geo_reports', json_encode($reports));

        return $this->ok(['stored' => true,
            'world_seed' => $this->worldMap()->seed()]
            + ($relocate !== null ? ['relocate' => $relocate] : []));
    }

    /** Push this village's geo to the hub, at most every 5 minutes
     * unless the cell changed. Best-effort — never blocks atlas. */
    private function reportGeoToHub(string $slug, string $name, int $gx, int $gy, array $meta = []): void
    {
        if (! $this->villageHosted($slug)) {
            return;
        }
        if ($this->isHub() || $this->control === null) {
            return;
        }
        $hub = $this->config->villageHubUrl;
        if (! is_string($hub) || $hub === '') {
            return;
        }
        $cacheKey = 'village_geo_reported';
        $raw = $this->store->kvGet($cacheKey);
        $last = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        if (($last['x'] ?? null) === $gx && ($last['y'] ?? null) === $gy
            && time() - (int) ($last['ts'] ?? 0) < 300) {
            return;
        }
        $resp = $this->control->postRemoteJson(
            rtrim($hub, '/').'/api/village/geo',
            ['slug' => $slug, 'name' => $name,
                'geo' => ['x' => $gx, 'y' => $gy], 'source' => 'atlas'] + $meta,
            4
        );
        // The hub may answer with a reseed assignment — adopt it as
        // this village's new atlas cell. A changed world_seed is the
        // reseed signal: rebuild local terrain and drop explored fog.
        $wseed = (int) ($resp['world_seed'] ?? 0);
        if ($wseed > 0 && $wseed !== $this->worldMap()->seed()) {
            $this->adoptWorldSeed($wseed);
            $this->store->kvSet('village_world_remote', '');
        }
        $relocate = $resp['relocate'] ?? null;
        if (is_array($relocate)) {
            $rx = max(-12, min(12, (int) ($relocate['x'] ?? $gx)));
            $ry = max(-12, min(12, (int) ($relocate['y'] ?? $gy)));
            if ($rx !== $gx || $ry !== $gy) {
                $cfg = $this->villageConfig($slug);
                $cfg['geo_x'] = $rx;
                $cfg['geo_y'] = $ry;
                $this->store->kvSet('village_cfg_'.$slug, json_encode($cfg));
                // The terrain changed wholesale — the local explored
                // map is fog over a world that no longer exists here.
                $this->store->kvSet('village_explored_'.$slug, '');
                $gx = $rx;
                $gy = $ry;
                $this->broadcastVillageUpdate('config', ['village' => $slug]);
            }
        }
        if ($resp !== []) {
            $this->store->kvSet($cacheKey, json_encode(['x' => $gx, 'y' => $gy, 'ts' => time()]));
        }
    }

    /** True when this node IS the configured village hub. */
    private function isHub(): bool
    {
        $hub = $this->config->villageHubUrl;

        return ! is_string($hub) || $hub === ''
            || rtrim($hub, '/') === rtrim((string) $this->config->address, '/');
    }

    /** Fresh geo reports (under 30 days), values only. */
    private function readGeoReports(): array
    {
        $cut = time() - 30 * 86400;
        $out = [];
        foreach ($this->readGeoReportsRaw() as $slug => $rep) {
            if ((int) ($rep['ts'] ?? 0) > $cut) {
                $out[] = ['slug' => (string) $slug] + $rep;
            }
        }

        return $out;
    }

    /** @return array<string, array<string, mixed>> */
    private function readGeoReportsRaw(): array
    {
        $raw = $this->store->kvGet('village_geo_reports');
        $reports = is_string($raw) ? (json_decode($raw, true) ?: []) : [];

        return is_array($reports) ? $reports : [];
    }

    /**
     * Atlas-shaped village entries derived from geo reports — the
     * hub-authoritative registry. On the hub these come from local
     * storage; peers fetch the hub's report list (cached ~60s) so a
     * dead Control peer list can't make villages disappear.
     *
     * @return array<int, array<string, mixed>>
     */
    private function geoReportVillages(): array
    {
        $reports = $this->readGeoReports();
        if (! $this->isHub() && $this->control !== null) {
            $hub = $this->config->villageHubUrl;
            if (is_string($hub) && $hub !== '') {
                $cacheKey = 'village_geo_remote';
                $raw = $this->store->kvGet($cacheKey);
                $cached = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
                $remote = is_array($cached['reports'] ?? null)
                    && time() - (int) ($cached['ts'] ?? 0) < 60
                    ? $cached['reports']
                    : null;
                if ($remote === null) {
                    $data = $this->control->fetchRemoteJson(
                        rtrim($hub, '/').'/api/village/geo'
                    );
                    $remote = is_array($data['reports'] ?? null) ? $data['reports'] : [];
                    $this->store->kvSet($cacheKey, json_encode(['ts' => time(), 'reports' => $remote]));
                }
                // Hub reports are authoritative — they override any
                // stale local copies of the same slug.
                $bySlug = [];
                foreach (array_merge($reports, $remote) as $rep) {
                    $bySlug[(string) ($rep['slug'] ?? '')] = $rep;
                }
                $reports = array_values(array_filter($bySlug, static fn ($s) => $s !== ''));
            }
        }

        $out = [];
        $seen = [];
        foreach ($reports as $rep) {
            // Unhosted villages are off the mesh — the land is free.
            if (($rep['hosted'] ?? true) === false) {
                continue;
            }
            $rslug = (string) ($rep['slug'] ?? '');
            if ($rslug === '' || isset($seen[$rslug])) {
                continue;
            }
            $seen[$rslug] = true;
            $out[] = [
                'slug' => $rslug,
                'name' => (string) ($rep['name'] ?? 'Village'),
                'theme' => (string) ($rep['theme'] ?? 'meadow'),
                'geo' => ['x' => (int) ($rep['x'] ?? 0), 'y' => (int) ($rep['y'] ?? 0)],
                'member_count' => (int) ($rep['member_count'] ?? 0),
                'population' => max((int) ($rep['population'] ?? 0),
                    (int) ($rep['member_count'] ?? 0)),
                'market' => (int) ($rep['market'] ?? 0),
                'guild_count' => (int) ($rep['guild_count'] ?? 0),
                'address' => (string) ($rep['address'] ?? ''),
                'vitals' => is_array($rep['vitals'] ?? null) ? $rep['vitals'] : null,
            ];
        }

        return $out;
    }

    /** @return array<string, array{ts: int, name?: string}> */
    private function readClaims(): array
    {
        $raw = $this->store->kvGet('village_claims');
        $claims = is_string($raw) ? (json_decode($raw, true) ?: []) : [];

        return is_array($claims) ? $claims : [];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function readPositions(bool $prune = false): array
    {
        $raw = $this->store->kvGet('village_positions');
        $all = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        if (! is_array($all)) {
            return [];
        }
        if ($prune) {
            $cut = time() - 180;
            $all = array_filter(
                $all,
                static fn (array $p) => (int) ($p['ts'] ?? 0) > $cut
            );
            $this->store->kvSet('village_positions', json_encode($all));
        }

        return $all;
    }

    /** @return array<int, array<string, mixed>> */
    private function fetchPeerVillages(): array
    {
        $out = [];
        $self = rtrim((string) $this->config->address, '/');
        foreach (array_slice($this->control->fetchPeers(false), 0, 8) as $peer) {
            $address = $peer['address'] ?? null;
            if (! is_string($address) || $address === '' || rtrim($address, '/') === $self) {
                continue;
            }
            $info = $this->control->fetchRemoteJson(rtrim($address, '/').'/api/village/info');
            $v = $info['village'] ?? null;
            if (! is_array($v)) {
                continue;
            }
            $geo = $info['geo'] ?? [];
            $out[] = [
                'slug' => (string) ($v['slug'] ?? ''),
                'name' => (string) ($v['name'] ?? 'Village'),
                'theme' => (string) ($info['theme'] ?? 'meadow'),
                'geo' => ['x' => (int) ($geo['x'] ?? 0), 'y' => (int) ($geo['y'] ?? 0)],
                'member_count' => (int) ($info['member_count'] ?? 0),
                'population' => (int) ($info['population'] ?? 0),
                'market' => (int) ($info['market'] ?? 0),
                'guild_count' => (int) ($info['guild_count'] ?? 0),
                'construction' => is_array($info['construction'] ?? null)
                    ? $info['construction'] : [],
                'vitals' => is_array($info['vitals'] ?? null)
                    ? $info['vitals'] : null,
                'address' => rtrim($address, '/'),
            ];
        }

        return $out;
    }

    /**
     * Gateway tavern pick: choose a connected village whose tavern has a
     * lively-but-not-crowded population. Presence count is the proxy —
     * villagers gathered in the plaza are the tavern crowd. The pick is
     * cached so every visitor sees the same village for ~2 minutes, and
     * selection is deterministic within the window.
     */
    private function tavern(string $method, array $query): array
    {
        if ($method !== 'GET') {
            return $this->error('Method not allowed', 405);
        }
        $village = $this->village($query);
        if ($village === null) {
            return $this->error('Village not found', 404);
        }
        $slug = (string) $village['slug'];
        $cfg = $this->villageConfig($slug);

        $raw = $this->store->kvGet('village_tavern');
        $cached = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        if (is_array($cached) && isset($cached['pick']) && time() - (int) ($cached['ts'] ?? 0) < 120) {
            return $this->ok(['village' => $slug, 'tavern' => $cached['pick']]);
        }

        // Candidates: self + peer villages from the atlas.
        $candidates = [[
            'slug' => $slug,
            'name' => (string) $village['name'],
            'theme' => (string) ($cfg['theme'] ?? 'meadow'),
            'geo' => ['x' => (int) ($cfg['geo_x'] ?? 0), 'y' => (int) ($cfg['geo_y'] ?? 0)],
            'address' => rtrim((string) $this->config->address, '/'),
            'self' => true,
        ]];
        if ($this->control !== null) {
            foreach ($this->fetchPeerVillages() as $p) {
                if (($p['slug'] ?? '') !== $slug) {
                    $candidates[] = $p;
                }
            }
        }
        // Geo-report villages with a reachable address are valid tavern
        // candidates even when the Control peer list is empty.
        $have = [];
        foreach ($candidates as $c) {
            $have[(string) ($c['slug'] ?? '')] = true;
        }
        foreach ($this->geoReportVillages() as $g) {
            $gslug = (string) ($g['slug'] ?? '');
            if ($gslug !== '' && $gslug !== $slug && ! isset($have[$gslug])
                && (string) ($g['address'] ?? '') !== '') {
                $candidates[] = $g;
                $have[$gslug] = true;
            }
        }

        // Score by tavern population proxy — aim for busy, not packed.
        $scored = [];
        foreach ($candidates as $c) {
            $pop = $this->tavernPopulation($c);
            $c['population'] = $pop;
            // Weight curve: empty=2, 1-2=4, 3-12=6 (sweet spot), 13+=2.
            $weight = match (true) {
                $pop === 0 => 2,
                $pop <= 2 => 4,
                $pop <= 12 => 6,
                default => 2,
            };
            $scored[] = [$weight, $c];
        }
        $total = array_sum(array_column($scored, 0));
        $roll = crc32($slug.'|'.intdiv(time(), 120)) % max(1, $total);
        $pick = $scored[0][1];
        foreach ($scored as [$w, $c]) {
            if ($roll < $w) {
                $pick = $c;
                break;
            }
            $roll -= $w;
        }

        $this->store->kvSet('village_tavern', json_encode(['ts' => time(), 'pick' => $pick]));

        return $this->ok(['village' => $slug, 'tavern' => $pick]);
    }

    /** Presence count for a candidate village (local or remote). */
    private function tavernPopulation(array $candidate): int
    {
        if (($candidate['self'] ?? false) === true) {
            return count($this->readPresence((string) ($candidate['slug'] ?? '')));
        }
        $address = (string) ($candidate['address'] ?? '');
        if ($address === '' || $this->control === null) {
            return 0;
        }
        $data = $this->control->fetchRemoteJson($address.'/api/village/presence?federated=0');
        $presence = $data['presence'] ?? [];

        return is_array($presence) ? count($presence) : 0;
    }

    /**
     * Presence inside the picked tavern village — local entries for self,
     * proxied non-federated presence for peer villages. Coordinates are
     * the shared village layout (same template every node renders).
     */
    private function tavernPresence(string $method, array $query): array
    {
        if ($method !== 'GET') {
            return $this->error('Method not allowed', 405);
        }
        $village = $this->village($query);
        if ($village === null) {
            return $this->error('Village not found', 404);
        }
        $slug = (string) $village['slug'];
        $target = (string) ($query['village'] ?? '');
        if ($target === '') {
            $raw = $this->store->kvGet('village_tavern');
            $cached = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
            $target = (string) ($cached['pick']['slug'] ?? $slug);
        }

        if ($target === $slug) {
            return $this->ok(['village' => $slug, 'presence' => array_values($this->readPresence($slug))]);
        }

        // Peer village: find its address via the atlas peer list, then
        // fall back to geo reports when the peer list is unavailable.
        $address = null;
        foreach ($this->fetchPeerVillages() as $p) {
            if (($p['slug'] ?? '') === $target) {
                $address = (string) ($p['address'] ?? '');
                break;
            }
        }
        if (($address === null || $address === '') && $this->control !== null) {
            foreach ($this->geoReportVillages() as $g) {
                if (($g['slug'] ?? '') === $target) {
                    $address = (string) ($g['address'] ?? '');
                    break;
                }
            }
        }
        if (! is_string($address) || $address === '' || $this->control === null) {
            return $this->ok(['village' => $slug, 'presence' => []]);
        }

        $cacheKey = 'village_tavern_presence_'.md5($target);
        $raw = $this->store->kvGet($cacheKey);
        $cached = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        if (is_array($cached) && time() - (int) ($cached['ts'] ?? 0) < 8) {
            return $this->ok(['village' => $slug, 'presence' => $cached['entries'] ?? []]);
        }
        $data = $this->control->fetchRemoteJson($address.'/api/village/presence?federated=0');
        $entries = is_array($data['presence'] ?? null) ? $data['presence'] : [];
        $this->store->kvSet($cacheKey, json_encode(['ts' => time(), 'entries' => $entries]));

        return $this->ok(['village' => $slug, 'presence' => $entries]);
    }

    /** @return array{theme?: string} */
    private function villageConfig(string $slug): array
    {
        $raw = $this->store->kvGet('village_cfg_'.$slug);
        $cfg = is_string($raw) ? (json_decode($raw, true) ?: []) : [];

        return is_array($cfg) ? $cfg : [];
    }

    /**
     * Whether this node is actively hosting the village's settlement
     * simulation. Villages auto-provision dormant (`hosted: false`);
     * an admin flips the toggle to bring the village to life — or to
     * lay it to rest. Configs written before the flag existed count
     * as hosted so live villages don't go dark on upgrade.
     */
    private function villageHosted(string $slug): bool
    {
        return ($this->villageConfig($slug)['hosted'] ?? true) !== false;
    }

    /**
     * Whether this node actively hosts its own village settlement —
     * the runtime opt-in that surfaces /village and the dashboard tab.
     */
    public function isHosting(): bool
    {
        return $this->villageHosted($this->defaultSlug());
    }

    /**
     * Village hosting lifecycle — the master switch for the
     * settlement. GET reports state (admin-only); POST {hosted: bool}
     * creates/destroys the hosted village:
     *
     *  - enable: the toggling admin joins as mayor (the only mayor —
     *    any previous one is demoted), the village gets an atlas cell,
     *    and the management autopilots default on.
     *  - disable: every membership is dissolved (users become
     *    strangers again), settlement state is wiped, the atlas cell
     *    is released, and the hub is told the village is gone.
     *
     * The Village Management and Village widgets stay usable either
     * way — unhosted just means nobody's running the town.
     */
    private function host(string $method, array $query, array $input, ?array $actor): array
    {
        $village = $this->village($query);
        if ($village === null) {
            return $this->error('Village not found', 404);
        }
        $slug = (string) $village['slug'];
        $vid = (int) $village['id'];

        if ($method === 'GET') {
            if (! $this->isAdmin($actor)) {
                return $this->error('Only a node admin may view hosting state.', 403);
            }

            return $this->ok([
                'village' => $slug,
                'hosted' => $this->villageHosted($slug),
            ]);
        }
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        if (! $this->isAdmin($actor)) {
            return $this->error('Only a node admin may host the village.', 403);
        }
        if ($actor === null || $actor['user_id'] === null) {
            return $this->error('Unauthenticated', 401);
        }

        $hosted = (bool) ($input['hosted'] ?? false);
        $wasHosted = $this->villageHosted($slug);
        $cfg = $this->villageConfig($slug);
        $cfg['hosted'] = $hosted;
        $this->store->kvSet('village_cfg_'.$slug, json_encode($cfg));

        if ($hosted) {
            // Founding seat — the admin who chose to host the village
            // leads it (mayor on their own village, elder on the hub
            // where the seat belongs to Control). Exactly one mayor:
            // demote any incumbent first.
            $membership = $this->adminMembership($village, $actor, true,
                $this->adminVillageRole($actor));
            // Land: claim a mostly-random free atlas cell if the village
            // doesn't already hold one — 6-tile spacing, dry land only.
            if (! isset($cfg['geo_x']) || ! isset($cfg['geo_y'])) {
                $others = $this->occupiedGeoCells($slug);
                $free = $this->freeGeoCellRandom($others);
                if ($free !== null) {
                    $cfg['geo_x'] = $free[0];
                    $cfg['geo_y'] = $free[1];
                    $this->store->kvSet('village_cfg_'.$slug, json_encode($cfg));
                }
            }
            // Each newly hosted village extends the world: five fresh
            // clusters join the rim so settlement sites stay ahead of
            // growth. Re-hosting an already-hosted village doesn't
            // grow the map again.
            if (! $wasHosted) {
                ($this->worldMap())
                    ->expandClusters(WorldMap::CLUSTERS_PER_VILLAGE);
            }
            $this->recordNews($slug, 'member',
                ($actor['name'] ?? 'The host')
                .' founded the village and became its mayor.');
        } else {
            // Lay the village to rest: dissolve every membership so
            // all users are strangers again, wipe settlement state,
            // and release the atlas cell back to the world.
            foreach ($this->store->villageMembers($vid) as $m) {
                $this->store->removeVillageMembership((int) $m['id']);
            }
            foreach ([
                'village_vitals_'.$slug, 'village_trade_'.$slug,
                'village_trade_policy_'.$slug, 'village_aid_'.$slug,
                'village_aid_req_'.$slug, 'village_construct_'.$slug,
                self::BUILD_QUEUE_KV.$slug,
                'village_explored_'.$slug, 'village_news_'.$slug,
                'village_trust_'.$slug, 'village_geo_reported',
            ] as $key) {
                $this->store->kvSet($key, '');
            }
            unset($cfg['geo_x'], $cfg['geo_y']);
            $this->store->kvSet('village_cfg_'.$slug, json_encode($cfg));
            // Tell the hub the village is gone so peers drop it from
            // the atlas and its land is freed for reassignment.
            if ($this->isHub()) {
                $reports = $this->readGeoReportsRaw();
                unset($reports[$slug]);
                $this->store->kvSet('village_geo_reports', json_encode($reports));
            } elseif ($this->control !== null) {
                $this->control->postRemoteJson(
                    rtrim((string) $this->config->villageHubUrl, '/').'/api/village/geo',
                    ['slug' => $slug, 'name' => (string) $village['name'],
                        'geo' => ['x' => 0, 'y' => 0], 'hosted' => false,
                        'source' => 'unhost']
                );
            }
        }

        $this->broadcastVillageUpdate('config', ['village' => $slug]);

        return $this->ok([
            'village' => $slug,
            'hosted' => $hosted,
        ]);
    }

    /**
     * Invite a stranger into the village — elders+ (or the mayor)
     * pull a user straight to membership as a stranger, skipping the
     * petition queue. Accepts `email` or `user_id`.
     */
    private function invite(string $method, array $query, array $input, ?array $actor): array
    {
        $village = $this->village($query);
        if ($village === null) {
            return $this->error('Village not found', 404);
        }
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        $slug = (string) $village['slug'];
        $vid = (int) $village['id'];
        $gate = $this->requireRole($actor, $vid, 'elder',
            'Only the mayor, elders, or reeve may invite strangers.');
        if ($gate !== null) {
            return $gate;
        }

        $target = null;
        $uid = (int) ($input['user_id'] ?? 0);
        if ($uid > 0) {
            $target = $this->store->findUser($uid);
        } else {
            $email = trim((string) ($input['email'] ?? ''));
            if ($email !== '') {
                $target = $this->store->findUserByEmail($email);
            }
        }
        if ($target === null) {
            return $this->error('No such user — invite by account email.', 404);
        }
        $tid = (int) $target['id'];
        if ($this->store->villageMembership($vid, $tid) !== null) {
            return $this->error('User is already a villager.', 409);
        }
        $member = $this->store->joinVillage($vid, $tid);
        $name = (string) ($target['name'] ?? 'A stranger');
        $this->recordNews($slug, 'member', $name.' was invited to the village.');
        $this->broadcastVillageUpdate('membership', [
            'village' => $slug,
            'user_id' => $tid,
            'role' => $member['role'] ?? 'stranger',
        ]);

        return $this->ok(['member' => $member], 201);
    }

    /** Per-user avatar prefs: appearance (colors/body) + behaviour toggles. */
    private function prefs(string $method, array $query, array $input, ?array $actor): array
    {
        if ($actor === null || $actor['user_id'] === null) {
            return $this->error('Unauthenticated', 401);
        }
        $key = 'u'.$actor['user_id'];

        if ($method === 'GET') {
            return $this->ok(['prefs' => $this->readPrefs($key)]);
        }
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }

        $prefs = $this->readPrefs($key);
        foreach (['appearance', 'behaviour'] as $section) {
            if (isset($input[$section]) && is_array($input[$section])) {
                $prefs[$section] = array_merge(
                    $prefs[$section] ?? [],
                    array_intersect_key($input[$section], array_flip(
                        $section === 'appearance'
                            ? ['body', 'coat', 'skin', 'hat', 'accent', 'name']
                            : ['wander', 'sleepwalk']
                    ))
                );
            }
        }
        if (isset($input['name']) && is_string($input['name'])) {
            $prefs['name'] = trim($input['name']);
        }
        $this->store->kvSet('village_prefs_'.$key, json_encode($prefs));

        return $this->ok(['prefs' => $prefs]);
    }

    /**
     * Set the actor's node login password. Proxy shadow accounts —
     * created by Control's signed identity assertion with the '!proxy!'
     * placeholder hash — have no password yet; they set one here so
     * they can log in to this node directly (e.g. the village hub).
     * Real accounts must confirm with their current password.
     */
    private function password(string $method, array $input, ?array $actor): array
    {
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        if ($actor === null || $actor['user_id'] === null) {
            return $this->error('Unauthenticated', 401);
        }
        $password = (string) ($input['password'] ?? '');
        if (strlen($password) < 8) {
            return $this->error('Password must be at least 8 characters.', 422);
        }

        $user = $this->store->findUser((int) $actor['user_id']);
        if ($user === null) {
            return $this->error('User not found', 404);
        }
        $email = (string) ($user['email'] ?? '');
        $creds = $email !== '' ? $this->store->credentialsForEmail($email) : null;
        $hash = (string) ($creds['password_hash'] ?? '');
        if ($hash !== '!proxy!') {
            $current = (string) ($input['current_password'] ?? '');
            if ($current === '' || $creds === null
                || ! password_verify($current, $hash)) {
                return $this->error('Current password required.', 403);
            }
        }

        $this->store->updateUser((int) $actor['user_id'], [
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        ]);

        return $this->ok(['updated' => true]);
    }

    /** @return array{appearance?: array, behaviour?: array} */
    private function readPrefs(string $key): array
    {
        $raw = $this->store->kvGet('village_prefs_'.$key);
        $prefs = is_string($raw) ? (json_decode($raw, true) ?: []) : [];

        return is_array($prefs) ? $prefs : [];
    }

    /** World-gap reports from wandering avatars/NPCs — stored locally and
     * forwarded to the control plane for collation. */
    private function gaps(string $method, array $query, array $input, ?array $actor): array
    {
        $village = $this->village($query);
        if ($village === null) {
            return $this->error('Village not found', 404);
        }
        $slug = (string) $village['slug'];

        if ($method === 'GET') {
            if (! $this->isAdmin($actor)) {
                return $this->error('Only a node admin may read gap reports.', 403);
            }
            $raw = $this->store->kvGet('village_gaps_'.$slug);
            $reports = is_string($raw) ? (json_decode($raw, true) ?: []) : [];

            return $this->ok(['village' => $slug, 'gaps' => $reports]);
        }
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }

        $incoming = $input['reports'] ?? $input['report'] ?? null;
        $items = is_array($incoming) ? $incoming : [$incoming];
        $items = array_values(array_filter($items, 'is_string'));
        if ($items === []) {
            return $this->error('reports must be a non-empty list of strings', 422);
        }

        $raw = $this->store->kvGet('village_gaps_'.$slug);
        $all = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        $seen = array_flip(array_map(
            static fn (array $r) => (string) ($r['msg'] ?? ''), $all));
        $now = time();
        foreach ($items as $msg) {
            $msg = mb_substr(trim($msg), 0, 300);
            if ($msg === '' || isset($seen[$msg])) {
                continue;
            }
            $seen[$msg] = true;
            $all[] = [
                'msg' => $msg,
                'source' => (string) ($input['source'] ?? 'renderer'),
                'user_id' => $actor['user_id'] ?? null,
                'ts' => $now,
            ];
        }
        // Cap the store — oldest drop first.
        $all = array_slice($all, -500);
        $this->store->kvSet('village_gaps_'.$slug, json_encode($all));

        // Best-effort forward to the control plane for collation.
        $this->control?->reportVillageGaps($slug, array_slice($items, 0, 50));

        return $this->ok(['village' => $slug, 'stored' => count($items)]);
    }

    private function presenceChannel(): string
    {
        $domain = (string) ($this->config->defaultSite ?? 'village');

        return 'village-presence.'.$domain;
    }

    private function updatesChannel(): string
    {
        $domain = (string) ($this->config->defaultSite ?? 'village');

        return 'village-updates.'.$domain;
    }

    /** @param array<string, mixed> $data */
    private function broadcastVillageUpdate(string $kind, array $data): void
    {
        $this->realtime?->broadcast('village-updated', [$this->updatesChannel()], [
            'kind' => $kind,
            'data' => $data,
        ]);
        $this->queueVillageEvent($kind, $data);
    }

    /**
     * Queue a village-updated event for forwarding to the Control plane.
     * Control re-broadcasts it on its own Reverb so dashboard widgets
     * (which only hold a socket to Control) still get live updates.
     * Events are flushed opportunistically by [maybeFlushVillageEvents]
     * on later requests — never inline, so a down Control can't stall
     * the mutation that produced the event.
     *
     * @param  array<string, mixed>  $data
     */
    private function queueVillageEvent(string $kind, array $data): void
    {
        if ($this->control === null
            || ! is_string($this->config->controlUrl)
            || $this->config->controlUrl === '') {
            return;
        }
        $raw = $this->store->kvGet('village_evt_pending');
        $pending = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        $pending[] = ['kind' => $kind, 'data' => $data, 'ts' => time()];
        if (count($pending) > 50) {
            $pending = array_slice($pending, -50);
        }
        $this->store->kvSet('village_evt_pending', json_encode($pending));
    }

    /**
     * Remote geomap reset — admin only (Control's signed proxy actor
     * qualifies). Clears the persisted world map (it regenerates
     * deterministically from its seed at base radius), every village's
     * cumulative explored map and trade offers, roads, positions and
     * geo reports. Village configs, membership and geo claims stay.
     */
    private function resetWorld(string $method, array $input, ?array $actor): array
    {
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        if (! $this->isAdmin($actor)) {
            return $this->error('Only a node admin may reset the geomap.', 403);
        }
        if (($input['confirm'] ?? '') !== 'reset-geomap') {
            return $this->error('Confirmation required: send {"confirm":"reset-geomap"}', 422);
        }

        $cleared = ['world'];
        $this->store->kvSet('village_world_v1', '');
        $cleared = array_merge($cleared, $this->clearEphemeralWorldState());

        $this->broadcastVillageUpdate('config', [
            'village' => $this->defaultSlug(), 'reset' => true,
        ]);

        return $this->ok(['reset' => true, 'cleared' => $cleared]);
    }

    /**
     * Village-scoped layout reset — admin only. Clears this village's
     * cumulative explored map and construction tracking so the next
     * vitals tick rebuilds building progress from scratch (every
     * reported structure restarts its build clock; cottage sites are
     * re-derived from the NPC roster). Membership, config, vitals
     * economy and the world geomap are untouched — this is the
     * "regenerate my village" button, not the world reset.
     */
    private function layoutReset(string $method, array $input, ?array $actor): array
    {
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        if (! $this->isAdmin($actor)) {
            return $this->error('Only a node admin may reset the village layout.', 403);
        }
        if (($input['confirm'] ?? '') !== 'reset-layout') {
            return $this->error('Confirmation required: send {"confirm":"reset-layout"}', 422);
        }

        $slug = $this->defaultSlug();
        $cleared = [];
        foreach (['village_explored_'.$slug, 'village_construct_'.$slug,
            self::BUILD_QUEUE_KV.$slug] as $key) {
            if ($this->store->kvGet($key) !== null) {
                $this->store->kvSet($key, '');
                $cleared[] = $key;
            }
        }

        $this->broadcastVillageUpdate('config', [
            'village' => $slug, 'layout_reset' => true,
        ]);

        return $this->ok(['reset' => true, 'cleared' => $cleared]);
    }

    /**
     * Global world reset — admin only, the "everything from scratch"
     * button. Wipes every `village_*`/`world_*` kv row (geomap, roads,
     * resources, vitals, explored maps, construction, trade, news,
     * presence, geo reports/assignments, aid, guild state) and clears
     * all village tables (villages, memberships, vouches, petitions,
     * posts, events, resources, guilds). The default village
     * re-provisions dormant on the next request; hosted villages must
     * be re-hosted and everyone is a stranger again. User accounts,
     * node commerce listings and site config are untouched. Peers
     * keep their own state — propagate manually if needed.
     */
    private function worldReset(string $method, array $input, ?array $actor): array
    {
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        if (! $this->isAdmin($actor)) {
            return $this->error('Only a node admin may reset the world.', 403);
        }
        if (($input['confirm'] ?? '') !== 'reset-world') {
            return $this->error('Confirmation required: send {"confirm":"reset-world"}', 422);
        }

        $kvCleared = $this->store->kvDeletePrefix('village_')
            + $this->store->kvDeletePrefix('world_');
        $tablesCleared = $this->store->resetVillageWorld();

        $this->broadcastVillageUpdate('config', [
            'village' => $this->defaultSlug(), 'world_reset' => true,
        ]);

        return $this->ok([
            'reset' => true,
            'kv_cleared' => $kvCleared,
            'tables_cleared' => $tablesCleared,
        ]);
    }

    /**
     * Clear per-village explored maps/trade offers plus world-level
     * roads, positions and geo reports. Shared by [resetWorld] and
     * [reseedWorld]. Returns the kv keys that were cleared.
     *
     * @return array<int, string>
     */
    private function clearEphemeralWorldState(bool $preserveConstruction = false): array
    {
        $cleared = [];
        $prefixes = ['village_explored_', 'village_trade_',
            'village_news_', 'village_aid_',
            'village_aid_req_', 'village_gaps_', 'village_overview_',
            'village_atlas_', 'village_trust_', 'village_trade_policy_',
            'village_vitals_'];
        // A world reseed keeps the villages' buildings, worker houses
        // and build queues — only the map and explored ground reset.
        // The full world reset clears them too.
        if (! $preserveConstruction) {
            $prefixes[] = 'village_construct_';
            $prefixes[] = 'village_buildq_';
        }
        foreach ($this->store->villages() as $v) {
            $slug = (string) $v['slug'];
            foreach ($prefixes as $prefix) {
                $key = $prefix.$slug;
                if ($this->store->kvGet($key) !== null) {
                    $this->store->kvSet($key, '');
                    $cleared[] = $key;
                }
            }
        }
        foreach (['world_roads', 'village_roads_remote',
            'village_positions', 'village_positions_remote',
            'village_geo_reports', 'village_geo_reported',
            'village_presence', 'village_presence_mesh',
            'village_evt_pending', 'village_evt_flushed',
            'market_mesh', 'market_listings'] as $key) {
            if ($this->store->kvGet($key) !== null) {
                $this->store->kvSet($key, '');
                $cleared[] = $key;
            }
        }
        // Ephemeral presence prefixes (tavern guests etc.) — they
        // repopulate on the next heartbeat.
        foreach (['village_presence', 'village_tavern_presence_'] as $prefix) {
            $n = $this->store->kvDeletePrefix($prefix);
            if ($n > 0) {
                $cleared[] = $prefix.'* ('.$n.')';
            }
        }

        return $cleared;
    }

    /**
     * Regenerate the master geomap from scratch: a fresh terrain seed
     * and every known village repositioned onto a new deterministic
     * layout. Peer nodes adopt their assigned cell on their next geo
     * report (the hub answers with `relocate`). Also clears roads,
     * positions, explored maps and trade offers — a truly fresh map.
     * `bin/node village:reseed` wraps this for the hub operator.
     */
    private function reseedWorld(string $method, array $input, ?array $actor, ?array $proxyClaims = null): array
    {
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        if (! $this->isAdmin($actor)) {
            return $this->error('Only a node admin may reseed the geomap.', 403);
        }
        if (($input['confirm'] ?? '') !== 'reseed-world') {
            return $this->error('Confirmation required: send {"confirm":"reseed-world"}', 422);
        }

        if (! $this->isHub() && $this->control !== null) {
            $hub = $this->config->villageHubUrl;
            // Re-assert the caller's signed proxy identity at the hub —
            // its reseed endpoint applies the same admin check, and the
            // shared proxy secret is the trust boundary between nodes.
            $headers = [];
            $claims = $proxyClaims;
            if ($claims === null && isset($actor['email'], $actor['role'])
                && in_array($actor['role'], ['admin', 'superAdmin'], true)) {
                $claims = [
                    'uid' => $actor['user_id'] ?? null,
                    'email' => $actor['email'],
                    'name' => $actor['name'] ?? '',
                    'role' => $actor['role'],
                ];
            }
            if (is_array($claims) && $this->config->proxySecret !== null) {
                $encoded = base64_encode((string) json_encode($claims));
                $headers = [
                    'X-Village-Actor' => $encoded,
                    'X-Village-Sig' => hash_hmac('sha256', $encoded, $this->config->proxySecret),
                ];
            }
            $resp = $this->control->postRemoteJson(
                rtrim((string) $hub, '/').'/api/village/reseed', $input, 10, $headers);

            return $resp !== []
                ? $this->ok($resp + ['hub' => true])
                : $this->error('Village hub unavailable', 502);
        }

        $seedOpt = $input['seed'] ?? null;
        $world = $this->worldMap();
        $newSeed = $world->regenerate(is_numeric($seedOpt) ? (int) $seedOpt : null);

        // Every village the hub knows: itself plus geo reports pushed
        // by peers. Claims carry no slug and are released below.
        $villages = [];
        $selfSlug = $this->defaultSlug();
        $selfVillage = $this->store->villageBySlug($selfSlug);
        if ($selfVillage !== null) {
            $villages[$selfSlug] = (string) $selfVillage['name'];
        }
        foreach ($this->readGeoReportsRaw() as $slug => $rep) {
            $villages[(string) $slug] = (string) ($rep['name'] ?? $slug);
        }

        $assignments = $this->assignGeoCells(array_keys($villages), $newSeed);
        $placed = [];
        $map = [];
        foreach ($villages as $slug => $name) {
            [$x, $y] = $assignments[$slug];
            $placed[$slug] = ['x' => $x, 'y' => $y, 'name' => $name];
            $map[$slug] = ['x' => $x, 'y' => $y, 'name' => $name, 'ts' => time()];
        }
        $this->store->kvSet('village_geo_assignments', json_encode($map));

        // The hub's own village adopts its cell immediately; peers
        // adopt theirs via the relocate response to their next report.
        if ($selfVillage !== null && isset($assignments[$selfSlug])) {
            $cfg = $this->villageConfig($selfSlug);
            $cfg['geo_x'] = $assignments[$selfSlug][0];
            $cfg['geo_y'] = $assignments[$selfSlug][1];
            $this->store->kvSet('village_cfg_'.$selfSlug, json_encode($cfg));
        }

        $cleared = $this->clearEphemeralWorldState(true);
        foreach (['village_claims', 'village_world_remote'] as $key) {
            if ($this->store->kvGet($key) !== null) {
                $this->store->kvSet($key, '');
                $cleared[] = $key;
            }
        }
        // Fresh world, fresh notice boards: journals (posts), events,
        // petitions, resource claims and guild threads go with the old
        // map. Villages, memberships, guilds and accounts survive.
        foreach ($this->store->clearVillageCommunityContent() as $table => $n) {
            if ($n > 0) {
                $cleared[] = $table.' ('.$n.' rows)';
            }
        }

        $this->broadcastVillageUpdate('config', [
            'village' => $selfSlug, 'reset' => true, 'reseeded' => true,
        ]);

        return $this->ok([
            'reseeded' => true,
            'seed' => $newSeed,
            'radius' => $world->radius(),
            'villages' => $placed,
            'cleared' => $cleared,
        ]);
    }

    /**
     * Deterministic village layout for a reseed: slugs are shuffled by
     * the new world seed, then each takes the first atlas cell (scan
     * order from the origin) at least 4 Chebyshev units from every
     * already-placed village — roomy separation for rural rings.
     *
     * @param  array<int, string>  $slugs
     * @return array<string, array{0: int, 1: int}>
     */
    private function assignGeoCells(array $slugs, int $seed): array
    {
        usort($slugs, static fn (string $a, string $b) => $a <=> $b);
        mt_srand($seed);
        shuffle($slugs);

        // Mostly-random placement: shuffled candidates across a wide
        // ring (deterministic per seed via mt_srand), keeping the
        // VILLAGE_MIN_GAP spacing and dry land. Villages repopulate
        // scattered rather than as a compact spiral.
        $out = [];
        $taken = [];
        foreach ($slugs as $slug) {
            $cell = $this->freeGeoCellRandom($taken);
            $cell ??= [0, 0];
            $out[$slug] = $cell;
            $taken[] = $cell;
        }

        return $out;
    }

    /** @return array<string, array{x: int, y: int, name?: string, ts?: int}> */
    private function readGeoAssignments(): array
    {
        $raw = $this->store->kvGet('village_geo_assignments');
        $map = is_string($raw) ? (json_decode($raw, true) ?: []) : [];

        return is_array($map) ? $map : [];
    }

    /** Flush queued village events to Control at most every 10s. */
    private function maybeFlushVillageEvents(): void
    {
        if ($this->control === null
            || ! is_string($this->config->controlUrl)
            || $this->config->controlUrl === '') {
            return;
        }
        $raw = $this->store->kvGet('village_evt_pending');
        $pending = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        if ($pending === []) {
            return;
        }
        $last = (int) ($this->store->kvGet('village_evt_flushed') ?: '0');
        if (time() - $last < 10) {
            return;
        }
        $this->store->kvSet('village_evt_flushed', (string) time());
        $events = [];
        foreach (array_slice($pending, 0, 50) as $e) {
            if (! is_array($e) || ! isset($e['kind'])) {
                continue;
            }
            $events[] = [
                'kind' => (string) $e['kind'],
                'data' => is_array($e['data'] ?? null) ? $e['data'] : [],
            ];
        }
        if ($events === []) {
            $this->store->kvSet('village_evt_pending', '[]');

            return;
        }
        $this->control->postRemoteJson(
            rtrim($this->config->controlUrl, '/').'/api/village/events',
            ['domain' => (string) ($this->config->defaultSite ?? 'village'),
                'events' => $events],
            3,
        );
        // Drop what we sent; anything appended mid-flight stays queued.
        $remaining = array_slice($pending, count($events));
        $this->store->kvSet('village_evt_pending', json_encode(array_values($remaining)));
    }

    // ------------------------------------------------------------------
    // Village vitals — the settlement-management game. Needs (food,
    // water, shelter, morale) tick lazily on read using elapsed
    // time; members pitch in on village actions that boost them. Civic
    // building bonuses arrive as a `buildings` list (the client derives
    // unlocks deterministically from member_count).
    // ------------------------------------------------------------------

    /** @return array{status: int, body: mixed} */
    private function vitals(string $method, array $query, array $input, ?array $actor): array
    {
        $village = $this->village($query);
        if ($village === null) {
            return $this->error('Village not found', 404);
        }
        $slug = (string) $village['slug'];
        $vid = (int) $village['id'];
        $members = $this->store->villageMembers($vid);
        $m = max(1, count($members));

        if ($method === 'GET') {
            $reported = $this->vitalBuildings($query['buildings'] ?? '');
            // Storehouses queue themselves: once the stockpiles fill,
            // the village raises one without waiting for a member
            // request — and once queued it stays on the books until
            // the crew finishes it (done entries keep reporting so the
            // storage bonus survives).
            $mat = $this->vitalsState($slug);
            $stocked = (float) ($mat['lumber'] ?? 0)
                + (float) ($mat['stone'] ?? 0) + (float) ($mat['ore'] ?? 0)
                + (float) ($mat['fiber'] ?? 0) + (float) ($mat['grain'] ?? 0);
            $consRaw = $this->store->kvGet('village_construct_'.$slug);
            $consMap = is_string($consRaw)
                ? (json_decode($consRaw, true) ?: []) : [];
            if (isset($consMap['storehouse']) || $stocked >= 100.0) {
                $reported[] = 'storehouse';
            }
            // Cottage sites are injected after the NPC count is known,
            // so the first pass must not prune them.
            // Pass 1: legacy construction view (queue-managed ids are
            // excluded so the build queue owns their pacing).
            $managed = $this->buildQueueEnsure($slug, $reported, 0);
            $construction = $this->trackConstruction($slug, $reported, true, $managed);
            // Only finished buildings earn production bonuses — a
            // building under construction is a construction site, not
            // yet part of the economy. Worker cottages house NPCs;
            // they are not civic buildings.
            $built = ['tavern'];
            foreach ($construction as $id => $c) {
                if ($c['done']
                    && $this->constructionKind((string) $id) !== 'cottage') {
                    $built[] = $id;
                }
            }
            $npcPop = $this->npcPopulation($slug, $built);
            // Build queue: civic + worker-house demand becomes explicit
            // queue items; worker crews advance them (roads first —
            // buildings wait for a finished street).
            $managed = array_merge($managed,
                $this->buildQueueEnsure($slug, $reported, $npcPop));
            $this->buildQueueTick($slug);
            $managed = array_merge($managed, $this->buildQueueManagedIds($slug));
            $construction = $this->trackConstruction($slug, $reported, true, $managed);
            // Overlay pending queue items so the scene/status panel see
            // live progress for queued buildings and worker houses.
            foreach ($this->buildQueue($slug)['items'] as $it) {
                if (($it['status'] ?? '') === 'done' || $it['kind'] === 'road') {
                    continue;
                }
                if (! empty($construction[$it['ref']]['done'])) {
                    continue;
                }
                $kind = $this->constructionKind((string) $it['ref']);
                $duration = $it['kind'] === 'road' ? self::ROAD_SECONDS
                    : (self::CONSTRUCTION_SECONDS[$kind] ?? 900);
                $construction[$it['ref']] = [
                    'ready_at' => ($it['status'] ?? '') === 'active'
                        && isset($it['activated'])
                        ? (int) $it['activated'] + $duration : null,
                    'done' => false,
                    'progress' => (float) ($it['progress'] ?? 0),
                    'queued' => true,
                ];
            }
            $doneCottages = 0;
            $pendingCottages = 0;
            foreach ($construction as $id => $c) {
                if ($this->constructionKind((string) $id) === 'cottage') {
                    if ($c['done']) {
                        $doneCottages++;
                    } else {
                        $pendingCottages++;
                    }
                }
            }
            // Worker houses: each finished cottage sleeps 2 NPCs.
            // Founding NPCs need no houses — 2 live in the tavern,
            // 3 in the tent camp.
            $pre = $this->vitalsState($slug);
            $cottages = $doneCottages
                + (int) ($pre['bonusShelter'] ?? 0);
            // Housing gate: the implied roster is demand — only NPCs
            // with a tavern bunk, tent slot, or worker-house bed move
            // in. The surplus waits in the build-queue backlog.
            $npcPop = $this->housedNpcCount($m, $npcPop, $cottages);
            $tentCap = $this->tentCapacity($m + $npcPop);
            // One explored-map decode serves the vitals tick and the
            // extractable report — the payload can hold thousands of
            // cells, so don't parse it twice per read.
            $explored = $this->exploredSet($slug);
            $state = $this->tickVitals($slug, $vid, $m, $built, $npcPop, $cottages, $explored);
            // Materials + what the surrounding land can yield —
            // computed fresh per read so zero-elapsed ticks still
            // report them.
            $state['lumber'] = (float) ($state['lumber'] ?? 0.0);
            $state['stone'] = (float) ($state['stone'] ?? 0.0);
            $state['ore'] = (float) ($state['ore'] ?? 0.0);
            $state['fiber'] = (float) ($state['fiber'] ?? 0.0);
            $state['grain'] = (float) ($state['grain'] ?? 0.0);
            $state['extractable'] = $this->accessibleNodes($slug, $explored);
            $state['construction'] = $construction;
            $state['npcs'] = $npcPop;
            $state['npc_roles'] = $this->npcStaffing($npcPop, $state);
            // Housing + work roster for the status panel: founding
            // villagers each have a cottage; newcomers beyond the
            // roster sleep in tents until a worker raises a house.
            $state['cottages'] = $cottages;
            $state['tents'] = min($tentCap,
                max(0, $npcPop - 2 - 2 * $cottages));
            $state['build_queue'] = $this->buildQueueView($slug);
            $unfinished = array_filter($construction,
                static fn (array $c) => empty($c['done']));
            $nodes = $state['extractable'] ?? [];
            // The worker crew splits between the diggings — spare
            // hands roll to whichever ground the roster reaches.
            $crew = (int) ($state['workers'] ?? 3);
            $share = fn (string $k) => (int) round(
                $crew * (self::NODE_LABOR_SHARE[$k] ?? 0)
                / max(0.01, array_sum(self::NODE_LABOR_SHARE)));
            $state['work'] = [
                'scouting' => (int) ($state['explorers'] ?? 1),
                'tending' => 2,
                'felling' => min($share('lumber'), (int) ($nodes['lumber'] ?? 0)),
                'quarrying' => min($share('stone'), (int) ($nodes['stone'] ?? 0)),
                'mining' => min($share('ore'), (int) ($nodes['ore'] ?? 0)),
                'gathering' => min($share('fiber') + $share('grain'),
                    (int) ($nodes['fiber'] ?? 0) + (int) ($nodes['grain'] ?? 0)),
                'building' => count($unfinished),
            ];
            $state['population'] = $m + $npcPop;
            // Price/shortage signals: members see the same warnings
            // the autopilot responds to — critical wants, thin
            // stockpiles, worked-out diggings.
            $state['signals'] = $this->villageSignals($slug, $state, $nodes);
            $state['demographics'] = [
                'offset' => (int) ($state['demo_offset'] ?? 0),
                'events' => array_slice(
                    is_array($state['demo_events'] ?? null)
                        ? $state['demo_events'] : [], -5),
            ];

            return $this->ok($state);
        }

        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        if ($actor === null || $actor['user_id'] === null) {
            return $this->error('Unauthenticated', 401);
        }
        $membership = $this->store->villageMembership($vid, (int) $actor['user_id']);
        if ($membership === null) {
            return $this->error('Only villagers may manage the village.', 403);
        }

        $state = $this->vitalsState($slug);

        // Autopilot toggle — when on, each vitals tick auto-runs village
        // actions on cooldown, so villages run themselves.
        if (array_key_exists('autopilot', $input)) {
            $state['autopilot'] = (bool) $input['autopilot'];
            $state['lastTick'] = time();
            $this->store->kvSet('village_vitals_'.$slug, json_encode($state));
            $this->broadcastVillageUpdate('vitals', ['village' => $slug]);

            return $this->ok(['vitals' => $state]);
        }

        // Auto trade toggle — when on, each vitals tick accepts pending
        // trade offers automatically, so roads and caravans run
        // themselves.
        if (array_key_exists('auto_trade', $input)) {
            $state['autoTrade'] = (bool) $input['auto_trade'];
            $state['lastTick'] = time();
            $this->store->kvSet('village_vitals_'.$slug, json_encode($state));
            $this->broadcastVillageUpdate('vitals', ['village' => $slug]);

            return $this->ok(['vitals' => $state]);
        }

        // Auto mutual aid toggle — when on, each vitals tick checks
        // trade partners against their reported vitals and ships aid
        // to any partner below its configured aid threshold.
        if (array_key_exists('auto_aid', $input)) {
            $state['autoAid'] = (bool) $input['auto_aid'];
            $state['lastTick'] = time();
            $this->store->kvSet('village_vitals_'.$slug, json_encode($state));
            $this->broadcastVillageUpdate('vitals', ['village' => $slug]);

            return $this->ok(['vitals' => $state]);
        }

        if (isset($input['queue'])) {
            return $this->buildQueueCommand($slug, (array) $input['queue']);
        }

        $action = (string) ($input['action'] ?? '');
        if (! isset(self::ACTION_COOLDOWN[$action])) {
            return $this->error('Unknown action.', 422);
        }
        // Village actions are communal effort on a cooldown — the crew
        // needs time between a feast and the next one.
        $wait = ((int) ($state['cd_'.$action] ?? 0))
            + self::ACTION_COOLDOWN[$action] - time();
        if ($wait > 0) {
            return $this->error(
                'The village needs time — try again in '
                .max(1, (int) ceil($wait / 3600)).'h.', 429);
        }
        // A cottage is timber work — no lumber stockpile, no cottage.
        if ($action === 'cottage'
            && ((float) ($state['lumber'] ?? 0)) < 10) {
            return $this->error(
                'Not enough lumber — the village needs timber for a cottage.', 422);
        }
        $state['cd_'.$action] = time();
        if ($action === 'cottage') {
            $state['bonusShelter'] = ((int) ($state['bonusShelter'] ?? 0)) + 1;
            $state['lumber'] = round(
                max(0.0, ((float) ($state['lumber'] ?? 0)) - 10), 2);
        } else {
            foreach ($this->actionEffects($action) as $k => $v) {
                $state[$k] = min(100.0, ((float) ($state[$k] ?? 50)) + $v);
            }
        }
        $state['lastTick'] = time();
        $this->store->kvSet('village_vitals_'.$slug, json_encode($state));
        $this->broadcastVillageUpdate('vitals', ['village' => $slug]);

        return $this->ok(['vitals' => $state, 'action' => $action]);
    }

    /** Clamp a vitals summary to need + material stats, 0–100. */
    private function sanitizeVitals(mixed $raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }
        $out = [];
        foreach (['food', 'water', 'shelter', 'morale',
            'lumber', 'stone', 'ore', 'fiber', 'grain'] as $k) {
            if (isset($raw[$k]) && is_numeric($raw[$k])) {
                $out[$k] = round(max(0.0, min(100.0, (float) $raw[$k])), 1);
            }
        }

        return $out === [] ? null : $out;
    }

    /** Normalize a buildings param (csv string or list) to known ids. */
    private function vitalBuildings(mixed $raw): array
    {
        $list = is_array($raw) ? $raw : explode(',', (string) $raw);
        $known = ['tavern', 'smithy', 'mill', 'school', 'market', 'shop',
            'watchtower', 'chapel', 'storehouse'];

        return array_values(array_unique(array_intersect(
            $known, array_map('strval', $list))));
    }

    /**
     * Construction durations per civic building (seconds). Bigger
     * buildings take longer — workers build them slowly, and only
     * completed buildings count toward vitals production.
     */
    private const CONSTRUCTION_SECONDS = [
        'smithy' => 600, 'mill' => 900, 'school' => 1200,
        'market' => 1500, 'shop' => 1800, 'watchtower' => 2100,
        'chapel' => 2400, 'cottage' => 3600, 'storehouse' => 1350,
    ];

    /** Display names for civic buildings in news items. */
    private const CIVIC_LABELS = [
        'smithy' => 'The Smithy', 'mill' => 'The Windmill',
        'school' => 'The Schoolhouse', 'market' => 'The Market',
        'shop' => 'The Shop', 'watchtower' => 'The Watchtower',
        'chapel' => 'The Chapel', 'cottage' => 'A Cottage',
        'storehouse' => 'The Storehouse',
    ];

    /**
     * Village actions are communal effort, not purchases — each has a
     * cooldown (seconds) so the same boost can't be spammed every
     * tick. The crew needs time to prepare a feast or raise a cottage.
     */
    private const ACTION_COOLDOWN = [
        'feast' => 14400, 'festival' => 28800,
        'granary' => 21600, 'cottage' => 43200,
    ];

    /** Vital effects of a village action (cottage is handled apart —
     *  it costs lumber and grants shelter directly). */
    private function actionEffects(string $action): array
    {
        return match ($action) {
            'feast' => ['food' => 18.0, 'morale' => 8.0],
            'festival' => ['food' => 6.0, 'water' => 6.0, 'morale' => 15.0],
            'granary' => ['food' => 25.0],
            default => [],
        };
    }

    /** Worker housing sites are numbered cottage, cottage-2, … */
    private function constructionKind(string $id): string
    {
        return (string) preg_replace('/-\d+$/', '', $id);
    }

    /**
     * Track worker construction: the first time a building id appears
     * in the client's reported unlock set its start is recorded; it is
     * done once its duration elapses. Ids that disappear (member loss)
     * are forgotten. Returns id => {ready_at, done}.
     *
     * @param  array<int, string>  $reported
     * @param  bool  $keepCottages  worker cottage sites are managed
     *                              server-side — keep them until the housing pass prunes
     * @return array<string, array{ready_at: int, done: bool}>
     */
    private function trackConstruction(string $slug, array $reported, bool $keepCottages = false, array $managedIds = []): array
    {
        $key = 'village_construct_'.$slug;
        $raw = $this->store->kvGet($key);
        $map = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        $now = time();
        foreach ($reported as $id) {
            if ($id === 'tavern' || isset($map[$id])
                || in_array($id, $managedIds, true)) {
                continue;
            }
            $map[$id] = ['start' => $now];
        }
        foreach (array_keys($map) as $id) {
            if (in_array($id, $managedIds, true)) {
                continue;
            }
            if (! in_array($id, $reported, true)
                && ! ($keepCottages
                    && $this->constructionKind((string) $id) === 'cottage')) {
                unset($map[$id]);
            }
        }
        $out = [];
        $completed = [];
        // The worker crew sets the build pace — three founding workers
        // raise a cottage in about half the solo estimate, and each
        // additional hand shaves more off.
        $crew = 1.0 + ((float) ($this->vitalsState($slug)['workers'] ?? 3)) / 4.0;
        foreach ($map as $id => $rec) {
            $kind = $this->constructionKind($id);
            $ready = (int) ($rec['start'] ?? $now)
                + (int) round((self::CONSTRUCTION_SECONDS[$kind] ?? 900) / $crew);
            $done = $now >= $ready;
            if ($done && empty($rec['news'])) {
                $rec['news'] = true;
                $completed[] = $id;
            }
            $map[$id] = $rec;
            $start = (int) ($rec['start'] ?? $now);
            $span = max(1, $ready - $start);
            $out[$id] = [
                'ready_at' => $ready,
                'done' => $done,
                'progress' => $done ? 1.0
                    : round(max(0.0, min(0.99, ($now - $start) / $span)), 3),
            ];
        }
        $this->store->kvSet($key, json_encode($map));
        foreach ($completed as $id) {
            $kind = $this->constructionKind($id);
            $this->recordNews($slug, 'construction',
                (self::CIVIC_LABELS[$kind] ?? $id).' is complete.');
            // Raising a civic building consumes the village's
            // stockpile — soft drain so remote/world-gen builds
            // never fail for want of timber.
            $this->spendMaterials($slug, ['lumber' => 15.0, 'stone' => 10.0]);
        }

        return $out;
    }

    // ── Build queue ──────────────────────────────────────────────
    // Every non-founding project — civic buildings, worker houses,
    // and street segments — is an explicit queue item. Worker crews
    // (2 per project) advance items in order, roads before buildings;
    // buildings and cottages wait until a street is finished.

    private const BUILD_QUEUE_KV = 'village_buildq_';

    private const BUILD_CREW = 2;

    private const ROAD_SECONDS = 1800;

    private const ROAD_COST = ['lumber' => 8.0, 'stone' => 4.0];

    /** @return array{seq:int,last:int,items:array<string,array>} */
    private function buildQueue(string $slug): array
    {
        $raw = $this->store->kvGet(self::BUILD_QUEUE_KV.$slug);
        $q = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($q) || ! isset($q['items']) || ! is_array($q['items'])) {
            $q = ['seq' => 0, 'last' => time(), 'items' => []];
        }
        $q['seq'] = (int) ($q['seq'] ?? 0);
        $q['last'] = (int) ($q['last'] ?? time());

        return $q;
    }

    /** @param array{seq:int,last:int,items:array<string,array>} $q */
    private function saveBuildQueue(string $slug, array $q): void
    {
        $this->store->kvSet(self::BUILD_QUEUE_KV.$slug, json_encode($q));
    }

    private function queueAdd(array &$q, string $kind, string $ref, string $label): void
    {
        $id = $kind.':'.$ref;
        if (isset($q['items'][$id])) {
            return;
        }
        $q['seq']++;
        $q['items'][$id] = [
            'id' => $id, 'kind' => $kind, 'ref' => $ref, 'label' => $label,
            'status' => 'queued', 'progress' => 0.0, 'workers' => 0,
            'seq' => $q['seq'],
        ];
    }

    /** Building/cottage refs still awaiting crew assignment. */
    private function buildQueueManagedIds(string $slug): array
    {
        $out = [];
        foreach ($this->buildQueue($slug)['items'] as $it) {
            if (in_array($it['kind'], ['building', 'cottage'], true)
                && ! in_array($it['status'], ['done', 'cancelled'], true)) {
                $out[] = (string) $it['ref'];
            }
        }

        return $out;
    }

    /** @return array<int, array<string, mixed>> */
    private function buildQueueView(string $slug): array
    {
        $out = [];
        foreach ($this->buildQueue($slug)['items'] as $it) {
            if (($it['status'] ?? '') === 'cancelled') {
                continue;
            }
            $out[] = [
                'id' => $it['id'], 'kind' => $it['kind'], 'ref' => $it['ref'],
                'label' => $it['label'], 'status' => $it['status'],
                'progress' => (float) ($it['progress'] ?? 0),
                'workers' => (int) ($it['workers'] ?? 0),
            ];
        }

        return $out;
    }

    /** Smallest unused worker-house ref: cottage, cottage-2, … */
    private function nextCottageRef(string $slug, array $q): ?string
    {
        $cmRaw = $this->store->kvGet('village_construct_'.$slug);
        $cm = is_string($cmRaw) ? (json_decode($cmRaw, true) ?: []) : [];
        for ($i = 1; $i <= 40; $i++) {
            $ref = $i === 1 ? 'cottage' : 'cottage-'.$i;
            $taken = isset($cm[$ref])
                || isset($q['items']['cottage:'.$ref]);
            if (! $taken) {
                return $ref;
            }
        }

        return null;
    }

    /**
     * Convert village demand into queue items. Migrate any legacy
     * in-progress construction records into the queue so every
     * project shares one pacing model. Returns refs the construction
     * tracker must leave alone.
     *
     * @param  array<int, string>  $reported
     * @return array<int, string>
     */
    private function buildQueueEnsure(string $slug, array $reported, int $npcPop): array
    {
        $q = $this->buildQueue($slug);
        $key = 'village_construct_'.$slug;
        $cmRaw = $this->store->kvGet($key);
        $cm = is_string($cmRaw) ? (json_decode($cmRaw, true) ?: []) : [];
        $changed = false;

        // Migrate unfinished legacy sites into the queue. Legacy
        // records carry no done flag — completion is time-derived, so
        // a site whose full solo duration has elapsed is finished.
        $nowMig = time();
        foreach ($cm as $id => $rec) {
            if (! is_array($rec)) {
                continue;
            }
            $kind = $this->constructionKind((string) $id);
            $elapsedDone = (int) ($rec['start'] ?? 0)
                + (self::CONSTRUCTION_SECONDS[$kind] ?? 900) <= $nowMig;
            if (! empty($rec['done']) || $elapsedDone) {
                continue;
            }
            if ($kind === 'cottage') {
                $this->queueAdd($q, 'cottage', (string) $id, 'Worker house');
            } elseif (in_array($kind, ['smithy', 'mill', 'school', 'market', 'shop',
                'watchtower', 'chapel', 'storehouse'], true)) {
                $this->queueAdd($q, 'building', (string) $id,
                    self::CIVIC_LABELS[$kind] ?? (string) $id);
            } else {
                continue;
            }
            unset($cm[$id]);
            $changed = true;
        }

        // Queue items whose site already finished (e.g. a cottage
        // record seeded directly) are stale — retire them.
        foreach ($q['items'] as $id => $it) {
            if (in_array($it['status'], ['done', 'cancelled'], true)) {
                continue;
            }
            $ref = (string) $it['ref'];
            if (! isset($cm[$ref]) || ! is_array($cm[$ref])) {
                continue;
            }
            $k = $this->constructionKind($ref);
            $done = ! empty($cm[$ref]['done'])
                || (int) ($cm[$ref]['start'] ?? 0)
                    + (self::CONSTRUCTION_SECONDS[$k] ?? 900) <= $nowMig;
            if ($done) {
                $q['items'][$id]['status'] = 'cancelled';
                $changed = true;
            }
        }

        // Civic demand: reported unlocks become building items.
        foreach ($reported as $id) {
            if ($id === 'tavern'
                || isset($cm[$id])
                || isset($q['items']['building:'.$id])) {
                continue;
            }
            $kind = $this->constructionKind($id);
            $this->queueAdd($q, 'building', $id,
                self::CIVIC_LABELS[$kind] ?? $id);
            $changed = true;
        }

        // Worker-house demand: NPCs beyond the 5 founding residents
        // need 2 beds each — tavern(2) + tents(3) cover the first 5.
        $houses = intdiv(max(0, $npcPop - 5) + 1, 2);
        if ($houses > 0) {
            $have = 0;
            foreach ($cm as $id => $rec) {
                if (is_array($rec)
                    && $this->constructionKind((string) $id) === 'cottage') {
                    $have++;
                }
            }
            foreach ($q['items'] as $it) {
                if ($it['kind'] === 'cottage'
                    && ! in_array($it['status'], ['done', 'cancelled'], true)) {
                    $have++;
                }
            }
            while ($have < $houses) {
                $ref = $this->nextCottageRef($slug, $q);
                if ($ref === null) {
                    break;
                }
                $this->queueAdd($q, 'cottage', $ref, 'Worker house');
                $have++;
                $changed = true;
            }
        }

        // Streets: buildings and houses need a finished road beside
        // them — queue one when none exists or is underway.
        $pendingBuild = false;
        $roadDone = false;
        foreach ($q['items'] as $it) {
            if ($it['kind'] === 'road'
                && $it['status'] === 'done') {
                $roadDone = true;
            }
            if (in_array($it['kind'], ['building', 'cottage'], true)
                && ! in_array($it['status'], ['done', 'cancelled'], true)) {
                $pendingBuild = true;
            }
        }
        if ($pendingBuild && ! $roadDone) {
            $hasRoadItem = false;
            foreach ($q['items'] as $it) {
                if ($it['kind'] === 'road'
                    && ! in_array($it['status'], ['done', 'cancelled'], true)) {
                    $hasRoadItem = true;
                }
            }
            if (! $hasRoadItem) {
                $this->queueAdd($q, 'road', 'road-1', 'Street extension');
                $changed = true;
            }
        }

        if ($changed) {
            $this->store->kvSet($key, json_encode($cm));
            $this->saveBuildQueue($slug, $q);
        }

        return $this->buildQueueManagedIds($slug);
    }

    /** Advance worker crews through the queue. */
    private function buildQueueTick(string $slug): void
    {
        $q = $this->buildQueue($slug);
        if ($q['items'] === []) {
            return;
        }
        $now = time();
        $dt = max(0, $now - $q['last']);
        $q['last'] = $now;
        if ($dt === 0) {
            // Still recompute statuses below with zero progress.
        }

        $workers = (int) ($this->vitalsState($slug)['workers'] ?? 2);
        $crews = intdiv($workers, self::BUILD_CREW);
        $leftover = $workers - $crews * self::BUILD_CREW;

        $roadDone = false;
        foreach ($q['items'] as $it) {
            if ($it['kind'] === 'road' && $it['status'] === 'done') {
                $roadDone = true;
            }
        }

        // Eligible pending items, roads first then insertion order.
        $eligible = [];
        foreach ($q['items'] as $id => $it) {
            if (! in_array($it['status'], ['queued', 'active'], true)) {
                continue;
            }
            if ($it['kind'] !== 'road' && ! $roadDone) {
                continue;
            }
            $eligible[] = $id;
        }
        usort($eligible, function (string $a, string $b) use ($q): int {
            $ka = $q['items'][$a]['kind'] === 'road' ? 0 : 1;
            $kb = $q['items'][$b]['kind'] === 'road' ? 0 : 1;
            if ($ka !== $kb) {
                return $ka <=> $kb;
            }

            return ((int) $q['items'][$a]['seq']) <=> ((int) $q['items'][$b]['seq']);
        });
        $assigned = array_fill_keys(array_slice($eligible, 0, $crews), true);

        $cmKey = 'village_construct_'.$slug;
        $cmRaw = $this->store->kvGet($cmKey);
        $cm = is_string($cmRaw) ? (json_decode($cmRaw, true) ?: []) : [];
        $cmChanged = false;
        $completed = [];

        foreach ($q['items'] as $id => &$it) {
            if (in_array($it['status'], ['done', 'cancelled'], true)) {
                continue;
            }
            $isActive = isset($assigned[$id]);
            if ($isActive && $it['status'] !== 'active') {
                $it['activated'] = $now;
            } elseif (! $isActive) {
                unset($it['activated']);
            }
            $it['status'] = $isActive ? 'active' : 'queued';
            $it['workers'] = $isActive ? self::BUILD_CREW : 0;
            if (! $isActive || $dt === 0) {
                continue;
            }
            $duration = $it['kind'] === 'road'
                ? self::ROAD_SECONDS
                : (self::CONSTRUCTION_SECONDS[$this->constructionKind((string) $it['ref'])] ?? 900);
            $speed = 1.0;
            // The odd leftover worker crews the first active project.
            if ($leftover > 0 && $id === $eligible[0]) {
                $speed += $leftover * 0.25;
            }
            $it['progress'] = min(1.0,
                (float) $it['progress'] + $dt * $speed / $duration);
            if ($it['progress'] >= 1.0) {
                $it['status'] = 'done';
                $it['workers'] = 0;
                $completed[] = $it;
                if ($it['kind'] !== 'road') {
                    // Backdate the start so the legacy construction
                    // readers see a finished site immediately.
                    $cm[$it['ref']] = [
                        'start' => $now - $duration, 'queued' => true,
                        'news' => true,
                    ];
                    $cmChanged = true;
                }
            }
        }
        unset($it);

        if ($cmChanged) {
            $this->store->kvSet($cmKey, json_encode($cm));
        }
        foreach ($completed as $it) {
            if ($it['kind'] === 'road') {
                $this->recordNews($slug, 'construction',
                    $it['label'].' is complete.');
                $this->spendMaterials($slug, self::ROAD_COST);
            } else {
                $kind = $this->constructionKind((string) $it['ref']);
                $this->recordNews($slug, 'construction',
                    ($it['label'] ?? (self::CIVIC_LABELS[$kind] ?? $it['ref']))
                    .' is complete.');
                $this->spendMaterials($slug,
                    ['lumber' => 15.0, 'stone' => 10.0]);
            }
        }
        $this->saveBuildQueue($slug, $q);
    }

    /** POST {queue:{op:...}} — member-facing queue commands. */
    private function buildQueueCommand(string $slug, array $cmd)
    {
        $q = $this->buildQueue($slug);
        $op = (string) ($cmd['op'] ?? '');
        if ($op === 'enqueue') {
            $kind = (string) ($cmd['kind'] ?? '');
            if ($kind === 'building') {
                $ref = (string) ($cmd['ref'] ?? '');
                $known = $this->vitalBuildings([$ref]);
                if ($known === []) {
                    return $this->error('Unknown building.', 422);
                }
                $this->queueAdd($q, 'building', $known[0],
                    self::CIVIC_LABELS[$this->constructionKind($known[0])]
                    ?? $known[0]);
            } elseif ($kind === 'cottage') {
                $ref = $this->nextCottageRef($slug, $q);
                if ($ref !== null) {
                    $this->queueAdd($q, 'cottage', $ref, 'Worker house');
                }
            } elseif ($kind === 'road') {
                $n = 1;
                foreach ($q['items'] as $it) {
                    if ($it['kind'] === 'road'
                        && preg_match('/road-(\d+)/', (string) $it['ref'], $m)) {
                        $n = max($n, (int) $m[1] + 1);
                    }
                }
                $this->queueAdd($q, 'road', 'road-'.$n, 'Street extension');
            } else {
                return $this->error('Bad kind.', 422);
            }
            $this->saveBuildQueue($slug, $q);
            $this->buildQueueTick($slug);
        } elseif ($op === 'cancel') {
            $id = (string) ($cmd['id'] ?? '');
            if (isset($q['items'][$id])
                && $q['items'][$id]['status'] === 'queued') {
                $q['items'][$id]['status'] = 'cancelled';
                $this->saveBuildQueue($slug, $q);
            }
        }

        return $this->ok(['queue' => $this->buildQueueView($slug)]);
    }

    /**
     * Drain material stocks (lumber/stone) up to the amounts given,
     * floored at zero. Used by construction completions and road
     * crews — a soft sink: builders use what's stockpiled.
     *
     * @param  array<string, float>  $costs
     */
    private function spendMaterials(string $slug, array $costs): void
    {
        $state = $this->vitalsState($slug);
        $changed = false;
        foreach ($costs as $k => $amount) {
            $have = (float) ($state[$k] ?? 0);
            $take = min($have, (float) $amount);
            if ($take > 0) {
                $state[$k] = round($have - $take, 2);
                $changed = true;
            }
        }
        if ($changed) {
            $this->store->kvSet('village_vitals_'.$slug, json_encode($state));
        }
    }

    /**
     * Civic building ids still under construction (not yet done).
     * Public-safe — used by atlas/info so maps can mark sites.
     *
     * @return array<int, string>
     */
    private function unfinishedConstruction(string $slug): array
    {
        $raw = $this->store->kvGet('village_construct_'.$slug);
        $map = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        if (! is_array($map)) {
            return [];
        }
        $now = time();
        $out = [];
        foreach ($map as $id => $rec) {
            $ready = (int) ($rec['start'] ?? 0)
                + (self::CONSTRUCTION_SECONDS[$id] ?? 900);
            if ($now < $ready) {
                $out[] = (string) $id;
            }
        }

        return $out;
    }

    /** @return array<string, float|int> */
    private function vitalsState(string $slug): array
    {
        $raw = $this->store->kvGet('village_vitals_'.$slug);
        $state = $raw !== null ? json_decode($raw, true) : null;
        if (! is_array($state)) {
            $state = [
                'food' => 60.0, 'water' => 70.0, 'shelter' => 60.0,
                'morale' => 55.0, 'bonusShelter' => 0,
                'lumber' => 0.0, 'stone' => 0.0,
                'ore' => 0.0, 'fiber' => 0.0, 'grain' => 0.0,
                'autopilot' => true, 'autoTrade' => true, 'autoAid' => true,
                'lastTick' => time(),
            ];
        }
        // Founding crew — every village starts with 2 workers (one
        // build crew) and an explorer alongside the tavern staff:
        // 2 + 2 + 1 = 5 NPCs, the three non-tavern residents in tents.
        // Backfilled for saves written before the roster existed.
        $state['workers'] = (int) ($state['workers'] ?? 2);
        $state['explorers'] = (int) ($state['explorers'] ?? 1);
        // Management autopilots default on for every village — the
        // master autopilot, auto trade, and auto mutual aid all run
        // hands-off until an admin dials them back.
        $state['autopilot'] = (bool) ($state['autopilot'] ?? true);
        $state['autoTrade'] = (bool) ($state['autoTrade'] ?? true);
        $state['autoAid'] = (bool) ($state['autoAid'] ?? true);

        return $state;
    }

    /**
     * Resident NPC population, derived from the economic chain rather
     * than reported: the tavern always staffs a barkeep and a bard,
     * each finished civic building implies a crew, each accepted trade
     * partner needs a wagon driver, and each road touching the village
     * keeps a crew. Everyone implied has a job — which is also why
     * they produce.
     *
     * @param  array<int, string>  $built
     */
    /**
     * Resident population: members plus the implied NPC roster — the
     * same estimate the vitals tick reports. Finished civic buildings
     * on the construction clock add their crews; an unhosted village
     * has no residents beyond its members.
     */
    private function residentPopulation(string $slug, int $members): int
    {
        $raw = $this->store->kvGet('village_construct_'.$slug);
        $map = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        $built = ['tavern'];
        $doneCottages = 0;
        $now = time();
        foreach ($map as $id => $rec) {
            $kind = $this->constructionKind((string) $id);
            if (! is_array($rec)) {
                continue;
            }
            $ready = (int) ($rec['start'] ?? 0)
                + (int) (self::CONSTRUCTION_SECONDS[$kind] ?? 900);
            if ($now < $ready) {
                continue;
            }
            if ($kind === 'cottage') {
                $doneCottages++;
            } else {
                $built[] = (string) $id;
            }
        }
        $crew = $this->vitalsState($slug);
        // Worker houses sleep 2 NPCs each; founding NPCs live in the
        // tavern and tents, so only finished cottages (plus bought
        // shelter) add beds.
        $cottages = $doneCottages + (int) ($crew['bonusShelter'] ?? 0);

        return $members + $this->housedNpcCount($members,
            $this->npcPopulation($slug, $built), $cottages);
    }

    /**
     * Tent-camp capacity in people. A new village sleeps three
     * pioneers in canvas; once the population reaches six the camp
     * is capped at half the residents — more mouths means more
     * cottages needed, not more tents. Absolute camp limit stays 12.
     */
    private function tentCapacity(int $population): int
    {
        // Canvas camp: three tents, one sleeper each — the camp does
        // not grow; overflow waits for worker housing.
        return 3;
    }

    /**
     * NPCs that actually take up residence: the implied roster capped
     * by housing — finished cottages plus tent slots, with members
     * keeping their claims on beds first. Everyone beyond waits for
     * the crew to raise more cottages.
     */
    private function housedNpcCount(int $members, int $npcPop, int $cottages): int
    {
        // Members keep their own houses and are exempt from NPC
        // housing: the tavern sleeps its 2 staff, the tent camp its
        // 3 pioneers, and each finished worker house sleeps 2 more.
        // Everyone beyond that waits in the build-queue backlog.
        unset($members);

        return min($npcPop, 5 + 2 * max(0, $cottages));
    }

    private function npcPopulation(string $slug, array $built): int
    {
        // An unhosted village has no residents — nobody is running
        // the settlement, so there's nobody to count.
        if (! $this->villageHosted($slug)) {
            return 0;
        }
        // Founding roster: the tavern staffs a barkeep and a bard,
        // plus the 3 workers and explorer every village is planted
        // with — all housed in their own cottages.
        $crew = $this->vitalsState($slug);
        $n = 2 + (int) ($crew['workers'] ?? 3) + (int) ($crew['explorers'] ?? 1);
        $n += 2 * count(array_diff($built, ['tavern']));
        foreach (($this->tradeOffers($slug)['offers'] ?? []) as $o) {
            if (($o['status'] ?? '') === 'accepted') {
                $n++; // wagon driver for the route
            }
        }
        $cfg = $this->villageConfig($slug);
        $cell = [(int) ($cfg['geo_x'] ?? 0), (int) ($cfg['geo_y'] ?? 0)];
        foreach ($this->readRoads() as $r) {
            $a = [(int) ($r['a']['x'] ?? 0), (int) ($r['a']['y'] ?? 0)];
            $b = [(int) ($r['b']['x'] ?? 0), (int) ($r['b']['y'] ?? 0)];
            if ($a === $cell || $b === $cell) {
                $n++; // road crew / trade traffic
            }
        }

        // Demographic drift — births, deaths and migration move the
        // roster off its structural baseline, but never below the
        // founding crew the village was planted with.
        $founding = 2 + (int) ($crew['workers'] ?? 3)
            + (int) ($crew['explorers'] ?? 1);
        $n += (int) ($crew['demo_offset'] ?? 0);

        return min(60, max($founding, $n));
    }

    // ------------------------------------------------------------------
    // Resource nodes — depletable, renewable extraction sites on the
    // world map. Terrain decides where nodes can exist (forest →
    // woodlot/lumber, hill/mountain → quarry/stone); every node
    // computes the same catalog from the shared world seed, and the
    // hub tracks stock so all villages see the same diggings. Stocks
    // regenerate toward cap — a worked-out woodlot grows back, a
    // quarried hillside keeps giving, just slowly.
    // ------------------------------------------------------------------

    private const NODE_CAP = 100.0;

    /** Stock regeneration per hour by kind — worked-out ground
     *  recovers at its own pace: grain and fiber bounce back fast,
     *  quarry faces and ore seams run deep. */
    private const NODE_REGEN = [
        'lumber' => 0.15, 'stone' => 0.30, 'ore' => 0.20,
        'fiber' => 0.35, 'grain' => 0.60,
    ];

    /** Share of the worker crew's labour devoted to each node kind —
     *  the crew splits across woodlots, quarries, mines and fields. */
    private const NODE_LABOR_SHARE = [
        'lumber' => 0.40, 'stone' => 0.22, 'ore' => 0.16,
        'fiber' => 0.12, 'grain' => 0.10,
    ];

    /** Furthest atlas-cell distance a village can work without roads. */
    private const NODE_RADIUS = 5;

    /**
     * Terrain → resource kind. Forest yields lumber, hills stone,
     * mountains ore, marshes fiber and — only on generated ground —
     * meadows grain (off-map cells read as meadow but aren't real
     * farmland). Shared by the node catalog and debit validation so
     * both agree on what a cell yields.
     */
    private function nodeKindFor(string $terrain, bool $generated): ?string
    {
        return match (true) {
            $terrain === 'forest' => 'lumber',
            $terrain === 'hill' => 'stone',
            $terrain === 'mountain' => 'ore',
            $terrain === 'marsh' => 'fiber',
            $terrain === 'meadow' && $generated => 'grain',
            default => null,
        };
    }

    /**
     * Deterministic node catalog around an atlas cell: every
     * resource-bearing cell out to [radius] is a potential node,
     * nearest first.
     *
     * @return array<int, array{cell: string, kind: string, dist: int}>
     */
    private function resourceNodeCatalog(int $gx, int $gy, int $radius = self::NODE_RADIUS): array
    {
        $world = $this->worldMap();
        $out = [];
        for ($dy = -$radius; $dy <= $radius; $dy++) {
            for ($dx = -$radius; $dx <= $radius; $dx++) {
                if ($dx === 0 && $dy === 0) {
                    continue; // the village cell itself
                }
                $t = $world->terrainAt($gx + $dx, $gy + $dy);
                $kind = $this->nodeKindFor($t,
                    $world->hasCell($gx + $dx, $gy + $dy));
                if ($kind === null) {
                    continue;
                }
                $out[] = [
                    'cell' => ($gx + $dx).','.($gy + $dy),
                    'kind' => $kind,
                    'dist' => max(abs($dx), abs($dy)),
                ];
            }
        }
        usort($out, static fn (array $a, array $b) => $a['dist'] <=> $b['dist']);

        return $out;
    }

    /** Harvest-eligible node counts per kind — what `extractable` reports. */
    private function accessibleNodes(string $slug, ?array $explored = null): array
    {
        $cfg = $this->villageConfig($slug);
        $gx = (int) ($cfg['geo_x'] ?? 0);
        $gy = (int) ($cfg['geo_y'] ?? 0);
        $explored ??= $this->exploredSet($slug);
        $out = array_fill_keys(array_keys(self::NODE_REGEN), 0);
        foreach ($this->resourceNodeCatalog($gx, $gy) as $n) {
            // The home ring is common knowledge; farther ground must
            // be charted on the village's explored map first.
            if ($n['dist'] > 2 && ! isset($explored[$n['cell']])) {
                continue;
            }
            $out[$n['kind']]++;
        }

        return $out;
    }

    /**
     * Villagers work the resource nodes their village can reach.
     * Nearest-first allocation: each node supplies up to its
     * labor-weighted share of the tick, far nodes yield at half or
     * quarter rate (the haul) and only once explored. Returns debit
     * orders for the hub (or local registry on the hub itself).
     *
     * @param  array<int, array{cell: string, kind: string, dist: int}>|null  $catalog
     * @param  array<string, bool>|null  $explored
     * @return array<int, array{cell: string, kind: string, amount: float}>
     */
    private function planNodeHarvest(string $slug, string $kind, float $labor, float $hours, ?array $catalog = null, ?array $explored = null): array
    {
        // Geo coords are only needed to build a catalog from scratch —
        // skip the config read when the caller already scanned.
        if ($catalog === null) {
            $cfg = $this->villageConfig($slug);
            $catalog = $this->resourceNodeCatalog(
                (int) ($cfg['geo_x'] ?? 0), (int) ($cfg['geo_y'] ?? 0));
        }
        $explored ??= $this->exploredSet($slug);
        $nodes = [];
        foreach ($catalog as $n) {
            if ($n['kind'] !== $kind) {
                continue;
            }
            if ($n['dist'] > 2 && ! isset($explored[$n['cell']])) {
                continue;
            }
            $nodes[] = [
                'cell' => $n['cell'],
                'kind' => $n['kind'],
                'far' => $n['dist'] > 2,
                'factor' => $n['dist'] <= 2 ? 1.0 : ($n['dist'] <= 4 ? 0.5 : 0.25),
            ];
        }
        if ($nodes === [] || $labor <= 0 || $hours <= 0) {
            return [];
        }
        $remaining = 0.5 * $labor * $hours
            * array_sum(array_column($nodes, 'factor'));
        $debits = [];
        foreach ($nodes as $n) {
            $cap = 0.5 * $n['factor'] * $labor * $hours;
            $take = min($cap, $remaining);
            if ($take <= 0.0005) {
                break;
            }
            $debits[] = ['cell' => $n['cell'], 'kind' => $kind,
                'far' => $n['far'], 'amount' => round($take, 3)];
            $remaining -= $take;
        }

        return $debits;
    }

    /**
     * Dispatch planned debits: peer nodes forward to the hub (same
     * push model as roads), the hub applies them to its registry.
     * Returns the amount actually drawn — depleted nodes give less
     * than asked, or nothing.
     *
     * @param  array<int, array{cell: string, kind: string, amount: float}>  $debits
     * @return array<string, float> kind => amount actually drawn
     */
    private function applyNodeHarvest(array $debits): array
    {
        if ($debits === []) {
            return [];
        }
        if (! $this->isHub() && $this->control !== null) {
            $hub = $this->config->villageHubUrl;
            try {
                $data = $this->control->postRemoteJson(
                    rtrim((string) $hub, '/').'/api/village/nodes/harvest',
                    ['debits' => $debits]);

                $byKind = $data['by_kind'] ?? null;

                return is_array($byKind) ? $byKind : [];
            } catch (\Throwable) {
                return []; // hub unreachable — crews stay home
            }
        }

        return $this->applyNodeDebits($debits)['by_kind'];
    }

    /**
     * Hub-side debit application, shared by the harvest endpoint and
     * hub-local ticks. Lazy regen runs first so idle nodes recover;
     * each debit is validated against the terrain — a cell only yields
     * the kind its biome actually provides.
     *
     * @param  array<int, array{cell: string, kind: string, amount: float}>  $debits
     * @return array{drawn: float, nodes: array<string, float>, by_kind: array<string, float>}
     */
    private function applyNodeDebits(array $debits): array
    {
        $raw = $this->store->kvGet('world_resources');
        $data = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        $reg = is_array($data['nodes'] ?? null) ? $data['nodes'] : [];
        $world = $this->worldMap();
        $now = time();
        $drawn = 0.0;
        $out = [];
        $byKind = [];
        $grew = false;
        foreach ($debits as $d) {
            $cell = (string) ($d['cell'] ?? '');
            $kind = (string) ($d['kind'] ?? '');
            $amount = min(200.0, (float) ($d['amount'] ?? 0));
            if ($cell === '' || $amount <= 0
                || ! isset(self::NODE_REGEN[$kind])) {
                continue;
            }
            // Validate the claim against terrain: the cell must exist
            // in the world map and actually yield this kind. Grow
            // coverage first so remote villages' rings resolve.
            [$cx, $cy] = array_map('intval', explode(',', $cell));
            if (max(abs($cx), abs($cy)) > $world->radius()) {
                $world->ensureCoverage($cx, $cy, 1);
                $grew = true;
            }
            $realKind = $this->nodeKindFor(
                $world->terrainAt($cx, $cy), $world->hasCell($cx, $cy));
            if ($realKind !== $kind) {
                continue;
            }
            $entry = is_array($reg[$cell] ?? null) ? $reg[$cell] : null;
            if ($entry === null || ($entry['kind'] ?? '') !== $kind) {
                $entry = ['kind' => $kind, 'stock' => self::NODE_CAP, 'ts' => $now];
            } else {
                $elapsed = max(0, $now - (int) ($entry['ts'] ?? $now)) / 3600.0;
                $entry['stock'] = min(self::NODE_CAP,
                    (float) $entry['stock']
                        + self::NODE_REGEN[$kind] * $elapsed);
            }
            $take = min((float) $entry['stock'], $amount);
            $entry['stock'] = round((float) $entry['stock'] - $take, 3);
            $entry['ts'] = $now;
            $reg[$cell] = $entry;
            $drawn += $take;
            $out[$cell] = ($out[$cell] ?? 0.0) + $take;
            $byKind[$kind] = ($byKind[$kind] ?? 0.0) + $take;
        }
        if ($drawn > 0 || $grew) {
            $this->store->kvSet('world_resources',
                json_encode(['nodes' => $reg]));
        }

        return ['drawn' => round($drawn, 3), 'nodes' => $out,
            'by_kind' => array_map(
                static fn (float $v) => round($v, 3), $byKind)];
    }

    /**
     * Resource nodes around a village: the deterministic catalog
     * (forest→woodlot, hill/mountain→quarry out to five cells) merged
     * with hub-tracked stock. `eligible` marks nodes the village can
     * actually work — the home ring always, farther cells once they
     * are charted on the explored map. Peer nodes proxy the hub like
     * roads do.
     *
     * @param  array<string, mixed>  $query
     * @return array{status: int, body: mixed}
     */
    private function nodes(string $method, array $query): array
    {
        if ($method !== 'GET') {
            return $this->error('Method not allowed', 405);
        }
        $village = $this->village($query);
        if ($village === null) {
            return $this->error('Village not found', 404);
        }
        $slug = (string) $village['slug'];

        if (! $this->isHub() && $this->control !== null) {
            $hub = $this->config->villageHubUrl;
            $cacheKey = 'village_nodes_remote_'.$slug;
            $raw = $this->store->kvGet($cacheKey);
            $cached = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
            if (is_array($cached['data'] ?? null)
                && time() - (int) ($cached['ts'] ?? 0) < 60) {
                return $this->ok($cached['data'] + ['hub' => true]);
            }
            try {
                $data = $this->control->fetchRemoteJson(
                    rtrim((string) $hub, '/').'/api/village/nodes?village='.$slug);
            } catch (\Throwable) {
                $data = [];
            }
            if (isset($data['nodes']) && is_array($data['nodes'])) {
                $this->store->kvSet($cacheKey,
                    json_encode(['ts' => time(), 'data' => $data]));

                return $this->ok($data + ['hub' => true]);
            }
            // Hub unreachable — fall through to the local catalog.
        }

        $cfg = $this->villageConfig($slug);
        $gx = (int) ($cfg['geo_x'] ?? 0);
        $gy = (int) ($cfg['geo_y'] ?? 0);
        $explored = $this->exploredSet($slug);
        $stocks = $this->nodeStocksEffective();
        $out = [];
        foreach ($this->resourceNodeCatalog($gx, $gy) as $n) {
            $cell = $n['cell'];
            [$cx, $cy] = array_map('intval', explode(',', $cell));
            $out[] = $n + [
                'x' => $cx,
                'y' => $cy,
                'eligible' => $n['dist'] <= 2 || isset($explored[$cell]),
                'stock' => isset($stocks[$cell])
                    ? round($stocks[$cell], 1) : self::NODE_CAP,
            ];
        }

        return $this->ok(['village' => $slug, 'nodes' => $out]);
    }

    /**
     * Effective node stocks with lazy regen applied (read-only — used
     * for display; debits persist their own regen in applyNodeDebits).
     *
     * @return array<string, float> cell => stock units
     */
    private function nodeStocksEffective(): array
    {
        $raw = $this->store->kvGet('world_resources');
        $data = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        $nodes = is_array($data['nodes'] ?? null) ? $data['nodes'] : [];
        $now = time();
        $out = [];
        foreach ($nodes as $cell => $n) {
            if (! is_array($n)) {
                continue;
            }
            $kind = (string) ($n['kind'] ?? '');
            if (! isset(self::NODE_REGEN[$kind])) {
                continue;
            }
            $elapsed = max(0, $now - (int) ($n['ts'] ?? $now)) / 3600.0;
            $out[(string) $cell] = min(self::NODE_CAP,
                (float) ($n['stock'] ?? self::NODE_CAP)
                    + self::NODE_REGEN[$kind] * $elapsed);
        }

        return $out;
    }

    /**
     * First time crews work a node beyond the home ring, the village
     * hears about the expedition — once per node, remembered in kv so
     * a busy tick narrates one event rather than a stream.
     *
     * @param  array<int, array{cell: string, kind: string, amount: float, far?: bool}>  $debits
     */
    private function maybeExpeditionNews(string $slug, array $debits): void
    {
        $fresh = [];
        foreach ($debits as $d) {
            if (! empty($d['far']) && isset($d['cell'])) {
                $fresh[(string) $d['cell']] = (string) ($d['kind'] ?? '');
            }
        }
        if ($fresh === []) {
            return;
        }
        $key = 'village_far_nodes_'.$slug;
        $raw = $this->store->kvGet($key);
        $seenRaw = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        $seen = is_array($seenRaw) ? $seenRaw : [];
        $seenSet = array_fill_keys(array_map('strval', $seen), true);
        $new = array_diff_key($fresh, $seenSet);
        if ($new === []) {
            return;
        }
        $this->store->kvSet($key,
            json_encode(array_values(array_keys($seenSet + $new))));
        $counts = array_count_values($new);
        $parts = [];
        foreach (['lumber' => 'woodlots', 'stone' => 'quarries',
            'ore' => 'mines', 'fiber' => 'reedbeds', 'grain' => 'fields'] as $k => $label) {
            $c = $counts[$k] ?? 0;
            if ($c > 0) {
                $parts[] = $c.' '.$label;
            }
        }
        $this->recordNews($slug, 'explore',
            'Crews reached new ground — far '.implode(' and ', $parts)
                .' now supply the village.');
    }

    /**
     * Hub endpoint: peer nodes forward planned harvest debits here;
     * the hub is the single authority on node stocks.
     *
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: mixed}
     */
    private function nodeHarvest(string $method, array $input, ?array $actor): array
    {
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        $debits = $input['debits'] ?? null;
        if (! is_array($debits) || $debits === []) {
            return $this->error('debits array required', 422);
        }
        $clean = [];
        foreach (array_slice($debits, 0, 64) as $d) {
            if (is_array($d)) {
                $clean[] = [
                    'cell' => (string) ($d['cell'] ?? ''),
                    'kind' => (string) ($d['kind'] ?? ''),
                    'amount' => (float) ($d['amount'] ?? 0),
                ];
            }
        }

        // Peer nodes debit the hub's world stock but keep their own
        // village books — forward the draw, then credit locally.
        if (! $this->isHub() && $this->control !== null) {
            $data = $this->control->postRemoteJson(
                rtrim((string) $this->config->villageHubUrl, '/')
                    .'/api/village/nodes/harvest',
                ['debits' => $clean]);
            $byKind = $data['by_kind'] ?? null;
            if (is_array($byKind)) {
                $this->creditVillageHarvest(
                    $input['village'] ?? null, $byKind);
                $this->grantHarvestItems($input, $byKind, $actor);
            }

            return $this->ok($data !== [] ? $data : ['by_kind' => []]);
        }

        $res = $this->applyNodeDebits($clean);
        $this->creditVillageHarvest(
            $input['village'] ?? null, $res['by_kind'] ?? []);
        $this->grantHarvestItems($input, $res['by_kind'] ?? [], $actor);

        return $this->ok($res);
    }

    /**
     * Credit a village's stockpiles for client-asserted node debits
     * (avatar foraging). Worker crews credit through tickVitals
     * instead — this only runs when a caller names the village it
     * gathered for. Material caps follow the storehouse rule.
     *
     * @param  array<string, float>  $byKind
     */
    private function creditVillageHarvest(mixed $slug, array $byKind): void
    {
        if (! is_string($slug) || $slug === '' || $byKind === []) {
            return;
        }
        if ($this->store->villageBySlug($slug) === null) {
            return;
        }
        $state = $this->vitalsState($slug);
        $cap = $this->storehouseBuilt($slug) ? 200.0 : 100.0;
        $changed = false;
        foreach ($byKind as $kind => $amount) {
            if (! isset(self::NODE_REGEN[$kind])) {
                continue;
            }
            $have = (float) ($state[$kind] ?? 0.0);
            $next = min($cap, $have + (float) $amount);
            if ($next !== $have) {
                $state[$kind] = round($next, 2);
                $changed = true;
            }
        }
        if ($changed) {
            $this->store->kvSet('village_vitals_'.$slug, json_encode($state));
        }
    }

    /** Satchel item display names for harvest kinds. */
    private const ITEM_NAMES = [
        'lumber' => 'Lumber', 'stone' => 'Stone', 'ore' => 'Iron ore',
        'fiber' => 'Fiber', 'grain' => 'Grain',
    ];

    /**
     * The satchel owner key mirrors presence identity: accounts carry
     * 'u<id>', anonymous visitors 'guest-<hash of guest_id>'. Items
     * follow the player across sessions on the same browser, and a
     * guest's satchel merges into their account on sign-in.
     */
    private function ownerKey(?array $actor, array $input): string
    {
        if ($actor !== null && ($actor['user_id'] ?? null) !== null) {
            return 'u'.$actor['user_id'];
        }

        return 'guest-'.substr(md5((string) ($input['guest_id'] ?? 'anon')), 0, 12);
    }

    /**
     * GET /satchel — the caller's carried items. POST /satchel — pack
     * a personal item (kind 'note' by default; name required).
     * POST /satchel/items/{id}/drop — set something down.
     */
    private function satchel(string $method, array $query, array $input, ?array $actor): array
    {
        $village = $this->village($query);
        if ($village === null) {
            return $this->error('Village not found', 404);
        }
        $villageId = (int) $village['id'];
        $key = $this->ownerKey($actor, $input + $query);

        if ($method === 'GET') {
            return $this->ok([
                'village' => $village['slug'],
                'owner' => $key,
                'items' => $this->store->inventoryForOwner($villageId, $key),
            ]);
        }
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }

        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 120) {
            return $this->error('name required (max 120 chars)', 422);
        }
        $kind = trim((string) ($input['kind'] ?? 'note')) ?: 'note';
        if (! preg_match('/^[a-z0-9_-]{1,24}$/', $kind)) {
            return $this->error('kind must be a short slug', 422);
        }
        $qty = max(0.01, min(999.0, (float) ($input['qty'] ?? 1)));
        $this->store->grantInventoryItem($villageId, $key,
            $actor['user_id'] ?? null, $kind, $name, $qty);

        return $this->ok([
            'village' => $village['slug'],
            'items' => $this->store->inventoryForOwner($villageId, $key),
        ], 201);
    }

    /** POST /satchel/items/{id}/drop — discard one carried stack. */
    private function satchelDrop(string $method, int $id, array $query, array $input, ?array $actor): array
    {
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        $village = $this->village($query);
        if ($village === null) {
            return $this->error('Village not found', 404);
        }
        $key = $this->ownerKey($actor, $input + $query);
        if (! $this->store->dropInventoryItem($id, (int) $village['id'], $key)) {
            return $this->error('Item not found', 404);
        }

        return $this->ok([
            'village' => $village['slug'],
            'items' => $this->store->inventoryForOwner((int) $village['id'], $key),
        ]);
    }

    /**
     * Credit the forager's satchel for a successful node harvest —
     * villagers carry what they gather. Runs alongside the village
     * stockpile credit; anonymous foragers keep goods under their
     * guest key.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, float>  $byKind
     * @param  array<string, mixed>|null  $actor
     */
    private function grantHarvestItems(array $input, array $byKind, ?array $actor): void
    {
        $slug = $input['village'] ?? null;
        if (! is_string($slug) || $slug === '' || $byKind === []) {
            return;
        }
        $village = $this->store->villageBySlug($slug);
        if ($village === null) {
            return;
        }
        $key = $this->ownerKey($actor, $input);
        foreach ($byKind as $kind => $amount) {
            $amount = (float) $amount;
            if ($amount <= 0 || ! isset(self::NODE_REGEN[$kind])) {
                continue;
            }
            $this->store->grantInventoryItem((int) $village['id'], $key,
                $actor['user_id'] ?? null, $kind,
                self::ITEM_NAMES[$kind] ?? ucfirst($kind), $amount);
        }
    }

    /** True once the village's storehouse construction has finished. */
    private function storehouseBuilt(string $slug): bool
    {
        $raw = $this->store->kvGet('village_construct_'.$slug);
        $map = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        $rec = is_array($map['storehouse'] ?? null) ? $map['storehouse'] : null;
        if ($rec === null) {
            return false;
        }

        return time() >= (int) ($rec['start'] ?? 0)
            + (int) (self::CONSTRUCTION_SECONDS['storehouse'] ?? 1350);
    }

    /**
     * Staffing split for the implied NPC population. Roughly a third
     * of villagers are homesteaders — hunters, fishers, foragers and
     * millers who work the land and water; the rest (tavern staff,
     * civic crews, wagon drivers, road crews) work trades that earn
     * through trade and roads grows hungrier per job held — it
     * must build market/mill or keep homesteaders fed.
     *
     * @return array{providers: int, workers: int}
     */
    /**
     * Split the NPC roster into homesteaders (providers) and trade
     * labour (workers). The tavern staff and explorers forage and
     * serve — providers by nature. Founding workers split between
     * the fields and the haul; implied crews (civic, wagon drivers,
     * road gangs) split evenly.
     *
     * @param  array<string, mixed>  $crew
     * @return array{providers: int, workers: int}
     */
    private function npcStaffing(int $npcPop, array $crew): array
    {
        $staff = 2 + (int) ($crew['explorers'] ?? 1);
        $hands = (int) ($crew['workers'] ?? 3);
        $extras = max(0, $npcPop - $staff - $hands);
        $providers = $staff + intdiv($hands, 2) + intdiv($extras, 2);

        return ['providers' => $providers, 'workers' => $npcPop - $providers];
    }

    /**
     * Shortage and price signals for village members: the same
     * thresholds the autopilot and demographics react to, surfaced
     * so residents can see *why* the village is hurting — a vital in
     * critical want, a stockpile running dry, or a digging the crew
     * has worked out.
     *
     * @param  array<string, mixed>  $state
     * @param  array<string, int>  $nodes
     * @return array<int, array{key: string, level: string, label: string}>
     */
    private function villageSignals(string $slug, array $state, array $nodes): array
    {
        $signals = [];
        $labels = [
            'food' => 'Food is critically short',
            'water' => 'Water is critically short',
            'shelter' => 'Shelter is critically short',
            'morale' => 'Morale is collapsing',
        ];
        foreach (['food', 'water', 'shelter', 'morale'] as $k) {
            $v = (float) ($state[$k] ?? 50);
            $floor = $k === 'shelter' ? 10.0 : ($k === 'morale' ? 20.0 : 15.0);
            if ($v < $floor) {
                $signals[] = ['key' => 'critical:'.$k,
                    'level' => 'critical', 'label' => $labels[$k]];
            } elseif ($v < $floor + 15) {
                $signals[] = ['key' => 'low:'.$k,
                    'level' => 'low',
                    'label' => ucfirst($k).' is running low'];
            }
        }
        // Stockpile signals — materials below a working reserve.
        foreach (['lumber', 'stone', 'ore', 'fiber', 'grain'] as $k) {
            if ((float) ($state[$k] ?? 0) < 5.0) {
                $signals[] = ['key' => 'stock:'.$k, 'level' => 'low',
                    'label' => ucfirst($k).' stockpile is nearly empty'];
            }
        }
        // Depletion signals — the crew's labor share has no reachable
        // ground left of that kind.
        foreach (self::NODE_LABOR_SHARE as $kind => $share) {
            if ($share > 0 && (int) ($nodes[$kind] ?? 0) === 0) {
                $signals[] = ['key' => 'depleted:'.$kind, 'level' => 'low',
                    'label' => 'No reachable '.$kind
                        .' — the diggings are worked out'];
            }
        }
        // Aid posture: an unanswered cry for help is village-visible.
        $aidLog = $this->aidRequests($slug);
        $openAid = 0;
        $ignoredAid = 0;
        foreach (($aidLog['requests'] ?? []) as $r) {
            if (($r['status'] ?? '') === 'open') {
                $openAid++;
            } elseif (($r['status'] ?? '') === 'ignored'
                && time() - (int) ($r['ts'] ?? 0) < 345600) {
                $ignoredAid++;
            }
        }
        if ($ignoredAid > 0) {
            $signals[] = ['key' => 'aid_ignored', 'level' => 'low',
                'label' => 'Aid requests went unanswered — morale suffers'];
        } elseif ($openAid > 0) {
            $signals[] = ['key' => 'aid_waiting', 'level' => 'low',
                'label' => 'Aid requests are still waiting for an answer'];
        }

        return $signals;
    }

    /** Advance vitals by elapsed time and persist. Returns the state. */
    private function tickVitals(string $slug, int $vid, int $members, array $buildings, int $npcPop = 0, ?int $cottages = null, ?array $explored = null): array
    {
        $state = $this->vitalsState($slug);
        // Unhosted villages don't simulate — no decay, no production,
        // no autopilot. The widget still reads vitals; they just
        // stand still until someone hosts the village again.
        if (! $this->villageHosted($slug)) {
            return $state;
        }
        $now = time();
        $last = (int) ($state['lastTick'] ?? $now);
        $hours = min(48.0, max(0.0, ($now - $last) / 3600.0));
        $state['lastTick'] = $now;
        if ($hours <= 0) {
            // Aid requests are cooldown-gated like auto-aid, so they
            // still evaluate on reads with no elapsed time.
            if ($this->maybeAutoAid($slug, $state)) {
                $this->store->kvSet('village_vitals_'.$slug, json_encode($state));
            }
            $this->maybeRequestAid($slug, $state);

            return $state;
        }

        $has = fn (string $b) => in_array($b, $buildings, true);
        // Per-hour flows (positive = gain). NPCs are residents: they
        // eat, drink, and need roof — and their labour produces, split
        // by role: homesteaders grow food and draw water, trade
        // workers earn their keep.
        $staff = $this->npcStaffing($npcPop, $state);
        $foodRate = (0.4 + ($has('market') ? 1.4 : 0.0)
            + ($has('mill') ? 0.3 : 0.0) + $staff['providers'] * 0.45)
            - $members * 0.38 - $npcPop * 0.30;
        $waterRate = (0.9 + ($has('mill') ? 0.2 : 0.0)
            + $staff['providers'] * 0.05)
            - $members * 0.14 - $npcPop * 0.10;
        // Every founding villager has a cottage of their own — the
        // tavern staff, the workers, the explorer — plus any bought
        // or raised by the crew for newcomers. Cottages
        // beyond the roster house newcomers; overflow sleeps in the
        // tent camp.
        $cottages ??= 2 + (int) ($state['workers'] ?? 3)
            + (int) ($state['explorers'] ?? 1)
            + (int) ($state['bonusShelter'] ?? 0);
        $capacity = 4 + min($members, 12) + 5 + $cottages * 2;
        // Tent camp: NPCs overflow into canvas shelters while housing
        // is built — the camp's size follows the half-population rule
        // (three pioneers at founding, half the residents beyond six).
        $homeless = max(0, ($members + $npcPop)
            - ($capacity
                + min($npcPop, $this->tentCapacity($members + $npcPop))));
        $shelterRate = $homeless > 0 ? -1.6 : 0.6;
        // Morale drifts toward a target set by current needs.
        $target = 50.0
            + (((float) $state['food']) > 30 ? 12 : -15)
            + (((float) $state['water']) > 30 ? 12 : -15)
            + (((float) $state['shelter']) > 30 ? 10 : -12);
        $moraleRate = ((float) $state['morale'] - $target) / 12.0;

        $state['lumber'] = (float) ($state['lumber'] ?? 0.0);
        $state['stone'] = (float) ($state['stone'] ?? 0.0);

        foreach ([
            'food' => $foodRate, 'water' => $waterRate,
            'shelter' => $shelterRate,
        ] as $k => $r) {
            $state[$k] = round(min(100.0, max(0.0,
                ((float) ($state[$k] ?? 50)) + $r * $hours)), 2);
        }
        $state['morale'] = round(min(100.0, max(0.0,
            ((float) ($state['morale'] ?? 55)) - $moraleRate * $hours)), 2);

        // Materials come from resource nodes, not the market: crews
        // work the ground the village can reach — the home ring at
        // full rate, explored ground farther out at a haul discount —
        // and the hub debits real stock, so worked-out nodes yield
        // less until they regenerate. The crew splits across kinds:
        // timber, stone, ore, fiber and grain each get a share.
        // Morale feeds the fields: a happy, well-fed crew works
        // harder, a desperate one barely manages. The factor runs
        // 0.8 (morale 0) to 1.0 (morale 100) on top of headcount.
        // Craft skill is the village's accumulated know-how — a
        // seasoned crew punches above its headcount.
        $skills = is_array($state['skills'] ?? null)
            ? $state['skills'] : ['farm' => 0.0, 'labor' => 0.0];
        $laborSkill = (float) ($skills['labor'] ?? 0);
        $labor = min(1.0, ((float) ($state['workers'] ?? 3)) / 4.0
            * (1.0 + $laborSkill * 0.015))
            * (0.8 + ((float) ($state['morale'] ?? 55)) / 500.0);

        // Construction drag: every unfinished site pulls builders
        // off the diggings — policy (what the village is raising)
        // directly taxes production until the crews catch up.
        $consRaw = $this->store->kvGet('village_construct_'.$slug);
        $consMap = is_string($consRaw)
            ? (json_decode($consRaw, true) ?: []) : [];
        $pendingSites = 0;
        $nowSites = time();
        // Same crew-adjusted clock trackConstruction uses — the
        // worker roster sets the build pace.
        $buildCrew = 1.0 + ((float) ($state['workers'] ?? 3)) / 4.0;
        foreach ($consMap as $id => $rec) {
            if (! is_array($rec)) {
                continue;
            }
            $kind = $this->constructionKind((string) $id);
            $ready = (int) ($rec['start'] ?? 0)
                + (int) round(
                    (self::CONSTRUCTION_SECONDS[$kind] ?? 900) / $buildCrew);
            if ($nowSites < $ready) {
                $pendingSites++;
            }
        }
        // Every unfinished site — queued or crewed — pulls builders
        // off the diggings eventually, so pending work taxes labor.
        foreach ($this->buildQueue($slug)['items'] as $it) {
            if (in_array($it['status'] ?? '', ['queued', 'active'], true)) {
                $pendingSites++;
            }
        }
        if ($pendingSites > 0) {
            $labor *= max(0.6, 1.0 - 0.04 * $pendingSites);
        }
        $state['productivity'] = round($labor, 3);
        // One catalog scan serves every labor share — the terrain
        // lookup is the expensive part, not the per-kind filtering.
        $vcfg = $this->villageConfig($slug);
        $catalog = $this->resourceNodeCatalog(
            (int) ($vcfg['geo_x'] ?? 0), (int) ($vcfg['geo_y'] ?? 0));
        // The explored map can hold thousands of cells — decode it
        // once for all five labor shares, not once per kind.
        $explored ??= $this->exploredSet($slug);
        $debits = [];
        foreach (self::NODE_LABOR_SHARE as $kind => $share) {
            $debits = array_merge($debits,
                $this->planNodeHarvest($slug, $kind, $labor * $share, $hours,
                    $catalog, $explored));
        }
        $drawn = $this->applyNodeHarvest($debits);
        // A finished storehouse doubles material stockpile capacity —
        // rock, wood, ore, fiber and grain have somewhere to go.
        $matCap = $has('storehouse') ? 200.0 : 100.0;
        $drawnTotal = 0.0;
        foreach ($drawn as $kind => $amount) {
            $drawnTotal += $amount;
            $state[$kind] = min($matCap, round(
                ((float) ($state[$kind] ?? 0.0)) + $amount, 2));
        }
        // Know-how accrues with work: labor skill from every digging,
        // farm skill from grain specifically. Capped at 10 — mastery,
        // not infinity.
        $skills['labor'] = min(10.0,
            (float) ($skills['labor'] ?? 0) + $drawnTotal * 0.02);
        $skills['farm'] = min(10.0,
            (float) ($skills['farm'] ?? 0)
            + (float) ($drawn['grain'] ?? 0) * 0.05);
        $state['skills'] = $skills;
        $this->maybeExpeditionNews($slug, $debits);

        // Stockpile conversions — raw materials become village
        // provisions when the right workshop or season applies.
        // Grain feeds the granary; fiber keeps the tent camp warm and
        // the roofs tight.
        $grain = (float) ($state['grain'] ?? 0);
        if ($grain > 0) {
            $milled = min($grain, 3.0 * $hours);
            $state['grain'] = round($grain - $milled, 2);
            // Farm skill sweetens the mill — a practiced granary
            // squeezes up to 10% more flour from the same grain.
            $milling = 0.9 + min(10.0, (float) ($skills['farm'] ?? 0)) * 0.01;
            $state['food'] = round(min(100.0,
                (float) $state['food'] + $milled * $milling), 2);
        }
        $fiber = (float) ($state['fiber'] ?? 0);
        if ($fiber > 0) {
            $state['fiber'] = round(max(0.0, $fiber - 0.4 * $hours), 2);
            $state['shelter'] = round(min(100.0,
                (float) $state['shelter'] + 0.15 * $hours), 2);
            $state['morale'] = round(min(100.0,
                (float) $state['morale'] + 0.10 * $hours), 2);
        }

        // Household economics: residents live in families of ~4
        // sharing one pantry. Each household draws its keep from the
        // village granary every tick — uncooked grain still feeds
        // bellies (at half the milled yield), so a granary that only
        // feeds the mill starves the families.
        $households = max(1, intdiv($members + $npcPop + 3, 4));
        $grainNow = (float) ($state['grain'] ?? 0);
        $pantry = min($grainNow, 0.2 * $households * $hours);
        if ($pantry > 0) {
            $state['grain'] = round($grainNow - $pantry, 2);
            $state['food'] = round(min(100.0,
                (float) $state['food'] + $pantry * 0.5), 2);
        }
        $state['households'] = $households;

        // Autopilot: once per tick, run the village action that best
        // addresses the neediest vital — actions are communal effort
        // on cooldown, so the autopilot respects the same timers a
        // member would.
        unset($state['autopilotAction']);
        if (! empty($state['autopilot']) && $hours >= 0.25) {
            $need = 'food';
            foreach (['water', 'shelter', 'morale'] as $k) {
                if (((float) $state[$k]) < ((float) $state[$need])) {
                    $need = $k;
                }
            }
            // Candidate actions per need, best fit first. A candidate
            // only fires when its cooldown has elapsed (and a cottage
            // has timber to work with).
            $candidates = match ($need) {
                'food' => ['granary', 'feast'],
                'water' => ['festival'],
                'shelter' => ['cottage'],
                default => ['festival', 'feast'],
            };
            $now = time();
            foreach ($candidates as $act) {
                $cd = (int) ($state['cd_'.$act] ?? 0)
                    + self::ACTION_COOLDOWN[$act];
                if ($now < $cd) {
                    continue;
                }
                if ($act === 'cottage'
                    && ((float) ($state['lumber'] ?? 0)) < 10) {
                    continue;
                }
                $state['cd_'.$act] = $now;
                if ($act === 'cottage') {
                    $state['bonusShelter'] =
                        ((int) ($state['bonusShelter'] ?? 0)) + 1;
                    $state['lumber'] = round(max(0.0,
                        ((float) ($state['lumber'] ?? 0)) - 10), 2);
                } else {
                    foreach ($this->actionEffects($act) as $k => $v) {
                        $state[$k] = min(100.0,
                            ((float) ($state[$k] ?? 50)) + $v);
                    }
                }
                $state['autopilotAction'] = $act;
                break;
            }

            // Staffing: the autopilot also manages the crew. Thin
            // stockpiles pull in hands; glutted stores send them back
            // to the fields. Explorers scale with open trade business.
            $workers = (int) ($state['workers'] ?? 3);
            $explorers = (int) ($state['explorers'] ?? 1);
            $lumber = (float) ($state['lumber'] ?? 0);
            $stone = (float) ($state['stone'] ?? 0);
            $pendingOffers = 0;
            foreach (($this->tradeOffers($slug)['offers'] ?? []) as $o) {
                if (($o['status'] ?? '') === 'pending') {
                    $pendingOffers++;
                }
            }
            $staffChanged = false;
            if (($lumber < 25 || $stone < 25) && $workers < 8) {
                $state['workers'] = ++$workers;
                $staffChanged = true;
            } elseif ($lumber > 70 && $stone > 70 && $workers > 3) {
                $state['workers'] = --$workers;
                $staffChanged = true;
            }
            $targetExplorers = min(4, max(1, 1 + $pendingOffers));
            if ($explorers < $targetExplorers) {
                $state['explorers'] = ++$explorers;
                $staffChanged = true;
            } elseif ($explorers > $targetExplorers && $explorers > 1) {
                $state['explorers'] = --$explorers;
                $staffChanged = true;
            }
            if ($staffChanged) {
                $this->recordNews($slug, 'vitals',
                    'Autopilot adjusted the crew — '.$state['workers']
                    .' workers, '.$state['explorers'].' explorers.');
            }
        }
        if (($state['autopilotAction'] ?? null) !== null) {
            $this->recordNews($slug, 'vitals',
                'Autopilot held a '.$state['autopilotAction']
                .' to ease the village\'s needs.');
        }
        $this->maybeAutoTrade($slug, $state);
        $this->maybeAutoAid($slug, $state);
        $this->maybeRequestAid($slug, $state);
        $struggling = ((float) $state['food'] < 30)
            || ((float) $state['water'] < 30)
            || ((float) $state['shelter'] < 30);
        if ($struggling && empty($state['struggling'])) {
            $state['struggling'] = true;
            $this->recordNews($slug, 'vitals',
                'The village is struggling — food, water or shelter is running low.');
        } elseif (! $struggling) {
            unset($state['struggling']);
        }
        // Aid posture: requests the mesh ignored leave a sting —
        // the village called for help and nobody came. Recent
        // neglect (marked ignored within the last ~4 days) drags
        // morale while it is fresh.
        $aidLog = $this->aidRequests($slug);
        $neglected = 0;
        foreach (($aidLog['requests'] ?? []) as $r) {
            if (($r['status'] ?? '') === 'ignored'
                && $now - (int) ($r['ts'] ?? 0) < 345600) {
                $neglected++;
            }
        }
        if ($neglected > 0) {
            $state['morale'] = round(max(0.0,
                ((float) $state['morale']) - 0.15 * $neglected * $hours), 2);
        }
        $this->maybeMemberDeparture($slug, $vid, $state);
        $this->maybeVillageDemographics($slug, $state,
            $members + $npcPop, $cottages ?? 0);
        $this->maybeTavernHappening($slug, $state, $hours, $npcPop, $members);
        $this->store->kvSet('village_vitals_'.$slug, json_encode($state));

        return $state;
    }

    /**
     * Shortage consequences: a village in critical want (any vital
     * below survival floor) eventually loses people. `starveSince`
     * tracks how long the crisis has lasted; once it passes 24h the
     * lowest-ranked, least-reputed non-elder member walks out, at most
     * one departure per 24h. Leadership (elder+) stays — someone has
     * to keep the remaining villagers fed and governed.
     *
     * @param  array<string, mixed>  $state
     */
    private function maybeMemberDeparture(string $slug, int $vid, array &$state): void
    {
        $critical = ((float) ($state['food'] ?? 50) < 15)
            || ((float) ($state['water'] ?? 50) < 15)
            || ((float) ($state['shelter'] ?? 50) < 10);
        $now = time();
        if (! $critical) {
            unset($state['starveSince']);

            return;
        }
        $state['starveSince'] ??= $now;
        if ($now - (int) $state['starveSince'] < 86400) {
            return;
        }
        if ($now - (int) ($state['lastDeparture'] ?? 0) < 86400) {
            return;
        }

        $candidates = [];
        foreach ($this->store->villageMembers($vid) as $m) {
            $rank = self::ROLE_RANK[$m['role'] ?? ''] ?? 0;
            if ($rank >= self::ROLE_RANK['elder']) {
                continue;
            }
            $candidates[] = $m;
        }
        if ($candidates === []) {
            return;
        }
        usort($candidates, fn (array $a, array $b) => [
            self::ROLE_RANK[$a['role'] ?? ''] ?? 0,
            (float) ($a['reputation'] ?? 0),
        ] <=> [
            self::ROLE_RANK[$b['role'] ?? ''] ?? 0,
            (float) ($b['reputation'] ?? 0),
        ]);
        $leaver = $candidates[0];
        $this->store->removeVillageMembership((int) $leaver['id']);
        $state['lastDeparture'] = $now;
        $name = (string) ($leaver['name'] ?? 'A villager');
        $this->recordNews($slug, 'vitals',
            $name.' left the village — the hunger drove them out.');
        $this->broadcastVillageUpdate('membership', [
            'village' => $slug,
            'user_id' => (int) ($leaver['user_id'] ?? 0),
            'role' => null,
        ]);
    }

    /**
     * Population lifecycle: births, deaths and migration move the
     * resident NPC roster off its structural baseline. The derived
     * roster (staff, building crews, wagon drivers) can't express a
     * baby born in a cottage or a family that packed up and left —
     * `demo_offset` carries that net drift, bounded so a runaway
     * village can't inflate past the housing rules.
     *
     * Rolls are seeded by slug + evaluation index, so a village's
     * demographic history is deterministic: the same save always
     * produces the same births, deaths and arrivals.
     *
     * @param  array<string, mixed>  $state
     */
    private function maybeVillageDemographics(string $slug, array &$state, int $population, int $cottages): void
    {
        $now = time();
        $last = (int) ($state['demo_last'] ?? 0);
        if ($now - $last < 72000) { // ~daily evaluation
            return;
        }
        $state['demo_last'] = $now;
        $tick = (int) ($state['demo_tick'] ?? 0) + 1;
        $state['demo_tick'] = $tick;

        $food = (float) ($state['food'] ?? 50);
        $water = (float) ($state['water'] ?? 50);
        $shelter = (float) ($state['shelter'] ?? 50);
        $morale = (float) ($state['morale'] ?? 55);
        $prosperity = ($food + $water + $shelter + $morale) / 4.0;
        $offset = (int) ($state['demo_offset'] ?? 0);
        $events = is_array($state['demo_events'] ?? null)
            ? $state['demo_events'] : [];
        $push = function (string $kind, int $delta, string $note) use (&$events): void {
            $events[] = ['t' => time(), 'kind' => $kind, 'delta' => $delta, 'note' => $note];
            $state['demo_events'] = array_slice($events, -24);
        };

        // Roll sequence: births, deaths, arrivals, departures — each
        // consumes its own seeded roll so outcomes don't correlate.
        $roll = fn (int $n) => (crc32($slug.'|'.$tick.'|'.$n) % 1000) / 1000.0;

        // Births: a well-fed, well-housed, hopeful village grows.
        // Housing slack (cottages+tents beyond current residents) is
        // the hard gate — nobody adds mouths to a full camp.
        $slack = max(0, $cottages + $this->tentCapacity($population)
            - $population);
        if ($prosperity >= 60 && $morale >= 55 && $slack > 0) {
            if ($roll(1) < 0.30) {
                $delta = ($population >= 15 && $roll(2) < 0.15) ? 2 : 1;
                $offset += $delta;
                $push('birth', $delta, $delta === 1
                    ? 'A child is born in the village.'
                    : 'Two children are born in the village.');
            }
        }

        // Attrition: critical want kills NPCs outright; merely poor
        // conditions thin the roster slowly.
        $critical = min($food, $water, $shelter) < 15;
        $poor = min($food, $water, $shelter) < 30;
        if ($critical || ($poor && $roll(3) < 0.25)) {
            $delta = -1;
            $offset += $delta;
            $push('death', $delta, 'A villager dies — the want was too much.');
            $this->recordNews($slug, 'vitals',
                'The village mourns — want claimed another resident.');
        }

        // Migration: a thriving village with open doors draws
        // newcomers; a struggling one loses them. Trade partners
        // give arrivals somewhere to go — word travels the roads.
        $partners = 0;
        foreach (($this->tradeOffers($slug)['offers'] ?? []) as $o) {
            if (($o['status'] ?? '') === 'accepted') {
                $partners++;
            }
        }
        if ($prosperity >= 70 && $morale >= 65 && $slack > 0
            && ($partners > 0 || $morale >= 75) && $roll(4) < 0.28) {
            $delta = ($population >= 20 && $roll(5) < 0.12) ? 2 : 1;
            $offset += $delta;
            $push('arrival', $delta, 'Newcomers arrive seeking a better life.');
            $this->recordNews($slug, 'vitals',
                'New faces settle in — word of the village spread.');
        } elseif ($prosperity < 35 && $roll(6) < 0.30) {
            $offset--;
            $push('departure', -1, 'A family packs up and moves on.');
        }

        // Aging: even a healthy, growing village loses elders to
        // time — a slow attrition the want-based rules never see.
        if ($population > 8 && $roll(7) < 0.05) {
            $offset--;
            $push('death', -1, 'An elder passes; the village gathers to remember.');
        }

        // The drift is bounded: a village can't outgrow its housing
        // story, and the founding crew always remains.
        $state['demo_offset'] = max(-15, min(25, $offset));
        $state['demo_events'] = $events;
    }

    /**
     * Tavern meetings: the hearth is where village life is narrated.
     * On a lazy probabilistic clock (~one happening per 20h of ticking,
     * never while the village is starving) the tavern cast — Wren's
     * songs, Oswin's gossip, Marta's suppers, Petra's counsel —
     * generates a news item. Struggling villages keep their heads
     * down instead.
     *
     * @param  array<string, mixed>  $state
     */
    private function maybeTavernHappening(string $slug, array &$state, float $hours, int $npcPop, int $members): void
    {
        $state['lastTavernNews'] ??= 0;
        if (time() - (int) $state['lastTavernNews'] < 72000) {
            return; // ~20h minimum between hearth stories
        }
        $struggling = ((float) ($state['food'] ?? 50) < 30)
            || ((float) ($state['water'] ?? 50) < 30)
            || ((float) ($state['shelter'] ?? 50) < 30);
        if ($struggling) {
            return;
        }
        // Chance scales with elapsed time so idle villages still
        // occasionally produce a story on the next read.
        if (mt_rand(1, 1000) > (int) min(1000, $hours * 40)) {
            return;
        }

        $crowd = $members + $npcPop;
        $lines = [
            'Wren played for the evening crowd — the hall was standing room only.',
            'Oswin kept the taps flowing and the gossip flowing faster.',
            'Marta\'s supper drew half the village to the long tables.',
            'Petra settled a dispute over the fire before it reached the elders.',
            'A traveller at the bar told of roads and raiders in equal measure.',
        ];
        if ($crowd >= 8) {
            $lines[] = 'The tavern was so full the overflow spilled into the tent camp.';
        }
        if ($npcPop > $members) {
            $lines[] = 'The workers drank deep after a long shift on the sites.';
        }
        $text = $lines[mt_rand(0, count($lines) - 1)];
        $state['lastTavernNews'] = time();
        $this->recordNews($slug, 'tavern', $text);
    }

    // ------------------------------------------------------------------
    // Explorer discovery -> trade -> roads.
    //
    // Members report the atlas cells their avatar has explored; the
    // village keeps a cumulative union. When a report covers a village
    // the settlement has never seen, the mayor gets a trade offer.
    // Accepting sends a worker to build a road — slow, permanent, and
    // recorded on the hub's geo map.
    // ------------------------------------------------------------------

    /** @return array<string, true> */
    private function exploredSet(string $slug): array
    {
        $raw = $this->store->kvGet('village_explored_'.$slug);
        $data = is_string($raw) ? (json_decode($raw, true) ?: []) : [];

        return is_array($data['cells'] ?? null) ? $data['cells'] : [];
    }

    /** @return array{nextId?: int, offers?: array<int, array<string, mixed>>} */
    private function tradeOffers(string $slug): array
    {
        $raw = $this->store->kvGet('village_trade_'.$slug);
        $data = is_string($raw) ? (json_decode($raw, true) ?: []) : [];

        return is_array($data) ? $data : ['nextId' => 1, 'offers' => []];
    }

    private function saveTradeOffers(string $slug, array $data): void
    {
        $this->store->kvSet('village_trade_'.$slug, json_encode($data));
    }

    /** Member-gated cumulative explored map + discovery detection. */
    private function explored(string $method, array $query, array $input, ?array $actor): array
    {
        $village = $this->village($query);
        if ($village === null) {
            return $this->error('Village not found', 404);
        }
        $slug = (string) $village['slug'];
        $vid = (int) $village['id'];

        if ($method === 'GET') {
            if ($actor === null || $actor['user_id'] === null
                || $this->store->villageMembership($vid, (int) $actor['user_id']) === null) {
                return $this->error('Only villagers may read the village map.', 403);
            }
            $cells = $this->exploredSet($slug);

            return $this->ok([
                'village' => $slug,
                'count' => count($cells),
                'cells' => array_slice(array_keys($cells), 0, 500),
            ]);
        }
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        if ($actor === null || $actor['user_id'] === null) {
            return $this->error('Unauthenticated', 401);
        }
        if ($this->store->villageMembership($vid, (int) $actor['user_id']) === null) {
            return $this->error('Only villagers may chart the lands.', 403);
        }

        // Normalize reported cells: [[x,y],...] or ['x,y',...].
        $reported = [];
        foreach ((array) ($input['cells'] ?? []) as $c) {
            if (is_array($c) && count($c) >= 2) {
                $reported[((int) $c[0]).','.(int) $c[1]] = true;
            } elseif (is_string($c) && preg_match('/^-?\d+,-?\d+$/', $c)) {
                $reported[$c] = true;
            }
        }
        if ($reported === []) {
            return $this->error('cells is required', 422);
        }

        $known = $this->exploredSet($slug);
        $atlas = $this->atlas('GET', $query);
        $villages = is_array($atlas['body']['villages'] ?? null)
            ? $atlas['body']['villages'] : [];
        $selfGeo = $this->villageConfig($slug);
        $selfKey = ((int) ($selfGeo['geo_x'] ?? 0)).','
            .((int) ($selfGeo['geo_y'] ?? 0));

        // Villages the settlement has never seen, newly reported now.
        $discoveries = [];
        $offers = $this->tradeOffers($slug);
        $offerList = $offers['offers'] ?? [];
        $seenSlugs = [];
        foreach ($offerList as $o) {
            $seenSlugs[(string) ($o['slug'] ?? '')] = true;
        }
        foreach ($villages as $v) {
            if (! is_array($v) || ($v['self'] ?? false) === true) {
                continue;
            }
            $g = $v['geo'] ?? [];
            $key = ((int) ($g['x'] ?? 0)).','.(int) ($g['y'] ?? 0);
            if ($key === $selfKey || isset($known[$key]) || ! isset($reported[$key])) {
                continue;
            }
            $slugOther = (string) ($v['slug'] ?? '');
            if ($slugOther === '' || isset($seenSlugs[$slugOther])) {
                continue;
            }
            $offer = [
                'id' => (int) ($offers['nextId'] ?? 1),
                'slug' => $slugOther,
                'name' => (string) ($v['name'] ?? 'Village'),
                'geo' => ['x' => (int) ($g['x'] ?? 0), 'y' => (int) ($g['y'] ?? 0)],
                'status' => 'pending',
                'reported_by' => (int) $actor['user_id'],
                'ts' => time(),
            ];
            $offers['nextId'] = $offer['id'] + 1;
            $offerList[] = $offer;
            $seenSlugs[$slugOther] = true;
            $discoveries[] = $offer;
        }

        // Merge the report into the cumulative union (capped).
        foreach ($reported as $k => $_) {
            $known[$k] = true;
        }
        if (count($known) > 4000) {
            $known = array_slice($known, -4000, null, true);
        }
        $this->store->kvSet('village_explored_'.$slug, json_encode(['cells' => $known]));
        $offers['offers'] = $offerList;
        $this->saveTradeOffers($slug, $offers);
        if ($discoveries !== []) {
            $this->broadcastVillageUpdate('trade', ['village' => $slug, 'offers' => $discoveries]);
        }

        return $this->ok([
            'village' => $slug,
            'added' => count($reported),
            'count' => count($known),
            'discoveries' => $discoveries,
        ]);
    }

    /** Trade offers: GET lists them for members; resolve is elder+. */
    private function trade(string $method, array $query, array $input, ?array $actor): array
    {
        $village = $this->village($query);
        if ($village === null) {
            return $this->error('Village not found', 404);
        }
        $slug = (string) $village['slug'];

        if ($method === 'GET') {
            if ($actor === null || $actor['user_id'] === null
                || $this->store->villageMembership((int) $village['id'], (int) $actor['user_id']) === null) {
                return $this->error('Only villagers may see trade offers.', 403);
            }

            $trust = $this->trustMap($slug);
            $offersOut = [];
            foreach ($this->tradeOffers($slug)['offers'] ?? [] as $o) {
                $oSlug = (string) ($o['slug'] ?? '');
                $level = (string) ($trust[$oSlug]['level'] ?? 'stranger');
                $offersOut[] = $o + [
                    'trust_score' => (int) ($trust[$oSlug]['score'] ?? 0),
                    'trust_level' => $level,
                    'terms' => $this->tradeTerms($slug, $oSlug, $level),
                ];
            }

            return $this->ok([
                'village' => $slug,
                'offers' => $offersOut,
            ]);
        }
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }

        return $this->error('Use /trade/{id}/accept or /deny.', 405);
    }

    /**
     * Per-partner trade policy — reserve amounts, mutual-aid toggle and
     * the aid threshold each known village trades under. Reads are
     * member-gated; writes need elder+ like trade decisions. Stored
     * per village slug under `village_trade_policy_{slug}`.
     */
    private function tradePolicy(string $method, array $query, array $input, ?array $actor): array
    {
        $village = $this->village($query);
        if ($village === null) {
            return $this->error('Village not found', 404);
        }
        $slug = (string) $village['slug'];
        $vid = (int) $village['id'];

        if ($method === 'GET') {
            if ($actor === null || $actor['user_id'] === null
                || $this->store->villageMembership($vid, (int) $actor['user_id']) === null) {
                return $this->error('Only villagers may read trade policy.', 403);
            }

            return $this->ok([
                'village' => $slug,
                'partners' => $this->tradePolicies($slug)['partners'] ?? [],
            ]);
        }
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }

        $gate = $this->requireRole($actor, $vid, 'elder',
            'Only the mayor, elders, or reeve may set trade policy.');
        if ($gate !== null) {
            return $gate;
        }

        $partner = trim((string) ($input['partner'] ?? ''));
        if ($partner === '' || strlen($partner) > 80) {
            return $this->error('partner is required', 422);
        }
        $policies = $this->tradePolicies($slug);
        $partners = $policies['partners'] ?? [];
        $partners[$partner] = [
            'reserve_food' => max(0, min(100, (int) ($input['reserve_food'] ?? 0))),
            'reserve_water' => max(0, min(100, (int) ($input['reserve_water'] ?? 0))),
            'mutual_aid' => (bool) ($input['mutual_aid'] ?? false),
            'aid_threshold' => max(0, min(100, (int) ($input['aid_threshold'] ?? 30))),
        ];
        $policies['partners'] = $partners;
        $this->store->kvSet('village_trade_policy_'.$slug, json_encode($policies));

        return $this->ok([
            'village' => $slug,
            'partner' => $partner,
            'policy' => $partners[$partner],
        ]);
    }

    /** @return array<string, mixed> */
    private function tradePolicies(string $slug): array
    {
        $raw = $this->store->kvGet('village_trade_policy_'.$slug);
        $data = is_string($raw) ? (json_decode($raw, true) ?: []) : [];

        return is_array($data) ? $data : [];
    }

    // ------------------------------------------------------------------
    // Mutual aid — resource shipments between partner villages.
    //
    // Elders (or the auto-aid autopilot) ship surplus vitals to known
    // trade partners, never dipping into the per-partner reserves set
    // in trade policy. Shipments are recorded in each village's local
    // log and on the hub's aid bus; receiving nodes pull pending
    // shipments on their next aid read and credit the vital once
    // (deduped by shipment ref). Partner vitals arrive via geo
    // reports, so auto-aid sees need the same way the atlas does.
    // ------------------------------------------------------------------

    private const AID_RESOURCES = ['food', 'water', 'lumber', 'stone'];

    /** @return array{nextId?: int, shipments?: array<int, array<string, mixed>>} */
    private function aidShipments(string $slug): array
    {
        $raw = $this->store->kvGet('village_aid_'.$slug);
        $data = is_string($raw) ? (json_decode($raw, true) ?: []) : [];

        return is_array($data) ? $data : ['nextId' => 1, 'shipments' => []];
    }

    private function saveAidShipments(string $slug, array $data): void
    {
        $this->store->kvSet('village_aid_'.$slug, json_encode($data));
    }

    /** @return array{nextId?: int, shipments?: array<int, array<string, mixed>>} */
    private function aidBus(): array
    {
        $raw = $this->store->kvGet('village_aid_bus');
        $data = is_string($raw) ? (json_decode($raw, true) ?: []) : [];

        return is_array($data) ? $data : ['nextId' => 1, 'shipments' => []];
    }

    private function saveAidBus(array $data): void
    {
        $this->store->kvSet('village_aid_bus', json_encode($data));
    }

    /**
     * Aid requests — a village in want broadcasts what it needs;
     * partners reply with shipments (or ignore it). Open requests
     * expire after 72h as 'ignored'.
     *
     * @return array{nextId?: int, requests?: array<int, array<string, mixed>>}
     */
    private function aidRequests(string $slug): array
    {
        $raw = $this->store->kvGet('village_aid_req_'.$slug);
        $data = is_string($raw) ? (json_decode($raw, true) ?: []) : [];

        return is_array($data) ? $data : ['nextId' => 1, 'requests' => []];
    }

    private function saveAidRequests(string $slug, array $data): void
    {
        $this->store->kvSet('village_aid_req_'.$slug, json_encode($data));
    }

    /**
     * Raise aid requests for any resource below the want threshold.
     * Runs inside the vitals tick; one open request per resource per
     * day so a starving village doesn't spam the wire. Requests that
     * go unanswered for 72h are marked 'ignored'.
     *
     * @param  array<string, mixed>  $state
     */
    private function maybeRequestAid(string $slug, array $state): bool
    {
        $log = $this->aidRequests($slug);
        $reqs = is_array($log['requests'] ?? null) ? $log['requests'] : [];
        $now = time();
        $dirty = false;
        foreach ($reqs as $i => $r) {
            if (($r['status'] ?? '') === 'open'
                && $now - (int) ($r['ts'] ?? 0) > 259200) {
                $reqs[$i]['status'] = 'ignored';
                $dirty = true;
            }
        }
        // Requests cover survival needs only — materials move through
        // trade caravans, and stockpiles legitimately
        // sit low early on.
        foreach (['food', 'water'] as $res) {
            $level = (float) ($state[$res] ?? 50);
            if ($level >= 30) {
                continue;
            }
            $recent = false;
            foreach ($reqs as $r) {
                if (($r['resource'] ?? '') === $res
                    && in_array($r['status'] ?? '', ['open', 'answered'], true)
                    && $now - (int) ($r['ts'] ?? 0) < 86400) {
                    $recent = true;
                    break;
                }
            }
            if ($recent) {
                continue;
            }
            $reqs[] = [
                'id' => (int) ($log['nextId'] ?? 1),
                'resource' => $res,
                'need' => round(max(0.0, 50 - $level), 1),
                'ts' => $now,
                'status' => 'open',
            ];
            $log['nextId'] = (int) ($log['nextId'] ?? 1) + 1;
            $dirty = true;
            $this->recordNews($slug, 'aid',
                'The village sent out an aid request — '.$res.' is running low.');
        }
        if (count($reqs) > 100) {
            $reqs = array_slice($reqs, -100);
        }
        $log['requests'] = $reqs;
        if ($dirty) {
            $this->saveAidRequests($slug, $log);
            $this->broadcastVillageUpdate('aid', ['village' => $slug]);
        }

        return $dirty;
    }

    /**
     * Close the oldest open request matching [resource] — called when
     * aid is credited so the requester can see whether help came.
     */
    private function answerAidRequest(string $toSlug, string $fromSlug,
        string $resource, float $amount): void
    {
        $log = $this->aidRequests($toSlug);
        $reqs = is_array($log['requests'] ?? null) ? $log['requests'] : [];
        $now = time();
        foreach ($reqs as $i => $r) {
            if (($r['status'] ?? '') === 'open'
                && ($r['resource'] ?? '') === $resource) {
                $reqs[$i]['status'] = 'answered';
                $reqs[$i]['answered_by'] = $fromSlug;
                $reqs[$i]['answered_ts'] = $now;
                $reqs[$i]['amount'] = round(
                    ((float) ($reqs[$i]['amount'] ?? 0)) + $amount, 2);
                $log['requests'] = $reqs;
                $this->saveAidRequests($toSlug, $log);

                return;
            }
        }
    }

    /**
     * Aid shipments: GET lists this village's sent/received log for
     * members (peers also pull pending inbound shipments from the hub
     * and apply them). POST sends aid to a trade partner — elder+ —
     * or, with `to`+`from` and no `partner`, records a bus shipment
     * node-to-node (peers forward these to the hub).
     */
    private function aid(string $method, array $query, array $input, ?array $actor): array
    {
        $village = $this->village($query);
        if ($village === null) {
            return $this->error('Village not found', 404);
        }
        $slug = (string) $village['slug'];
        $vid = (int) $village['id'];

        // Hub inbox read — node-to-node, no member auth. Peers pull
        // their own slug's pending shipments; the receiver dedupes.
        if ($method === 'GET' && isset($query['for']) && is_string($query['for'])) {
            if (! $this->isHub()) {
                return $this->error('Not found', 404);
            }
            $for = mb_substr($query['for'], 0, 80);
            $pending = [];
            foreach (($this->aidBus()['shipments'] ?? []) as $s) {
                if (($s['to'] ?? '') === $for || ($s['from'] ?? '') === $for) {
                    $pending[] = $s;
                }
            }

            return $this->ok(['for' => $for, 'shipments' => $pending]);
        }

        if ($method === 'POST' && isset($input['to'], $input['from'])
            && ! isset($input['partner'])) {
            // Bus write — peers forward shipments to the hub.
            $from = mb_substr((string) $input['from'], 0, 80);
            $to = mb_substr((string) $input['to'], 0, 80);
            $resource = (string) ($input['resource'] ?? '');
            $amount = (float) ($input['amount'] ?? 0);
            if ($from === '' || $to === '' || $from === $to
                || ! in_array($resource, self::AID_RESOURCES, true)
                || $amount < 1 || $amount > 200) {
                return $this->error('Valid from/to, resource and amount required', 422);
            }
            if (! $this->isHub() && $this->control !== null) {
                $this->control->postRemoteJson(
                    rtrim((string) $this->config->villageHubUrl, '/').'/api/village/aid',
                    ['from' => $from, 'to' => $to, 'resource' => $resource,
                        'amount' => $amount,
                        'ref' => mb_substr((string) ($input['ref'] ?? ''), 0, 80)]
                );

                return $this->ok(['forwarded' => true]);
            }
            $ref = mb_substr((string) ($input['ref'] ?? ''), 0, 80);
            $bus = $this->aidBus();
            $shipments = $bus['shipments'] ?? [];
            $shipments[] = [
                'id' => (int) ($bus['nextId'] ?? 1),
                'from' => $from, 'to' => $to,
                'resource' => $resource, 'amount' => $amount,
                'ref' => $ref !== '' ? $ref : null,
                'ts' => time(),
            ];
            $bus['nextId'] = (int) ($bus['nextId'] ?? 1) + 1;
            if (count($shipments) > 500) {
                $shipments = array_slice($shipments, -500);
            }
            $bus['shipments'] = $shipments;
            $this->saveAidBus($bus);
            $this->deliverLocalAid($to, $from, $resource, $amount, $ref);

            return $this->ok(['stored' => true]);
        }

        if ($method === 'GET') {
            if ($actor === null || $actor['user_id'] === null
                || $this->store->villageMembership($vid, (int) $actor['user_id']) === null) {
                return $this->error('Only villagers may read aid shipments.', 403);
            }
            // Peers pull pending inbound shipments from the hub and
            // apply them once before reporting the local log.
            if (! $this->isHub() && $this->control !== null) {
                $this->pullInboundAid($slug);
            }
            $log = $this->aidShipments($slug);
            $list = $log['shipments'] ?? [];
            usort($list, static fn (array $a, array $b) => ($b['ts'] ?? 0) <=> ($a['ts'] ?? 0));
            $reqs = $this->aidRequests($slug)['requests'] ?? [];
            usort($reqs, static fn (array $a, array $b) => ($b['ts'] ?? 0) <=> ($a['ts'] ?? 0));

            return $this->ok([
                'village' => $slug,
                'shipments' => array_slice($list, 0, 50),
                'requests' => array_slice($reqs, 0, 20),
            ]);
        }
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }

        $gate = $this->requireRole($actor, $vid, 'elder',
            'Only the mayor, elders, or reeve may send aid.');
        if ($gate !== null) {
            return $gate;
        }

        $partner = trim((string) ($input['partner'] ?? ''));
        if ($partner === '' || strlen($partner) > 80) {
            return $this->error('partner is required', 422);
        }
        $resource = (string) ($input['resource'] ?? 'food');
        if (! in_array($resource, self::AID_RESOURCES, true)) {
            return $this->error('resource must be food, water, lumber or stone', 422);
        }
        $amount = min(200.0, max(1.0, (float) ($input['amount'] ?? 10)));

        $policies = $this->tradePolicies($slug)['partners'] ?? [];
        // Partner must be known: a policy key or an accepted offer.
        $accepted = [];
        foreach (($this->tradeOffers($slug)['offers'] ?? []) as $o) {
            if (($o['status'] ?? '') === 'accepted') {
                $accepted[] = (string) ($o['slug'] ?? '');
            }
        }
        $partnerKey = isset($policies[$partner]) ? $partner
            : (in_array($partner, $accepted, true) ? $partner : null);
        if ($partnerKey === null) {
            return $this->error('Unknown trade partner — set policy or accept their offer first.', 422);
        }
        $toSlug = $this->resolvePartnerSlug($partnerKey, $accepted);
        if ($toSlug === null) {
            return $this->error('Partner village not found on the atlas.', 422);
        }

        // Surplus check: may only give what sits above the reserve.
        $policy = is_array($policies[$partnerKey] ?? null) ? $policies[$partnerKey] : [];
        $state = $this->vitalsState($slug);
        $reserve = $this->aidReserve($policy, $resource);
        $surplus = ((float) ($state[$resource] ?? 50)) - $reserve;
        if ($amount > $surplus + 0.001) {
            return $this->error(sprintf(
                'Not enough surplus — %.0f %s available above the %.0f reserve.',
                max(0.0, $surplus), $resource, $reserve), 422);
        }
        $state[$resource] = round(((float) ($state[$resource] ?? 50)) - $amount, 2);
        $state['lastTick'] = time();
        $this->store->kvSet('village_vitals_'.$slug, json_encode($state));

        $log = $this->aidShipments($slug);
        $ship = [
            'id' => (int) ($log['nextId'] ?? 1),
            'direction' => 'sent',
            'partner' => $partnerKey,
            'to' => $toSlug,
            'resource' => $resource,
            'amount' => $amount,
            'ts' => time(),
            'by' => (int) $actor['user_id'],
        ];
        $ship['ref'] = 'aid-'.$slug.'-'.$ship['id'];
        $log['nextId'] = $ship['id'] + 1;
        $list = $log['shipments'] ?? [];
        $list[] = $ship;
        if (count($list) > 300) {
            $list = array_slice($list, -300);
        }
        $log['shipments'] = $list;
        $this->saveAidShipments($slug, $log);

        $label = $this->partnerLabel($partnerKey, $toSlug);
        $this->recordNews($slug, 'aid',
            sprintf('Aid sent to %s — %.0f %s.', $label, $amount, $resource));
        $this->dispatchAid($slug, $toSlug, $resource, $amount,
            'aid-'.$slug.'-'.$ship['id']);
        $this->broadcastVillageUpdate('aid', ['village' => $slug, 'shipment' => $ship]);

        return $this->ok(['village' => $slug, 'shipment' => $ship]);
    }

    /**
     * Auto mutual aid, run inside tickVitals before persist: for each
     * partner policy with mutual_aid on, check the partner's reported
     * vitals (geo reports / co-located villages) and ship the neediest
     * vital when it sits below the configured aid threshold. One
     * shipment per partner per hour.
     *
     * @param  array<string, mixed>  $state
     */
    /**
     * Auto trade — when enabled, each vitals tick accepts pending
     * trade offers hands-off: the offer flips to accepted, the road
     * to the partner starts building, and a caravan leaves with the
     * trust-appropriate goods. Capped per tick so a discovery burst
     * doesn't open every road at once.
     *
     * @param  array<string, mixed>  $state
     */
    private function maybeAutoTrade(string $slug, array &$state): bool
    {
        if (empty($state['autoTrade'])) {
            return false;
        }
        $offers = $this->tradeOffers($slug);
        $list = $offers['offers'] ?? [];
        $accepted = 0;
        foreach ($list as $i => $o) {
            if ($accepted >= 3) {
                break;
            }
            if (($o['status'] ?? '') !== 'pending') {
                continue;
            }
            $partnerSlug = (string) ($o['slug'] ?? '');
            $tm = $this->trustMap($slug);
            $level = (string) ($tm[$partnerSlug]['level'] ?? 'stranger');
            $check = $this->tradeCaravanGoods($slug, $partnerSlug,
                $this->tradeTerms($slug, $partnerSlug, $level));
            $goods = $check['goods'] ?? null;

            $list[$i]['status'] = 'accepted';
            $list[$i]['decided_by'] = 0;
            $list[$i]['decided_at'] = time();
            $list[$i]['auto'] = true;
            if ($goods !== null) {
                $list[$i]['goods'] = $goods;
            }
            $accepted++;

            // Road to the partner — hub-authoritative like a manual
            // accept; peers forward the report upstream.
            $cfg = $this->villageConfig($slug);
            $a = ['x' => (int) ($cfg['geo_x'] ?? 0), 'y' => (int) ($cfg['geo_y'] ?? 0)];
            $b = ['x' => (int) ($o['geo']['x'] ?? 0), 'y' => (int) ($o['geo']['y'] ?? 0)];
            if (! $this->isHub() && $this->control !== null) {
                $this->control->postRemoteJson(
                    rtrim((string) $this->config->villageHubUrl, '/').'/api/village/roads',
                    ['a' => $a, 'b' => $b, 'village' => $slug]
                );
            } else {
                $this->recordRoad($a, $b, $slug);
            }
            $caravan = $goods !== null
                ? $this->dispatchTradeCaravan($slug, $list[$i], $goods) : null;
            $other = (string) ($o['name'] ?? 'a neighboring village');
            $this->recordNews($slug, 'trade',
                'Autopilot accepted the trade offer from '.$other
                .' — road builders are on the way.'
                .($caravan !== null ? ' A caravan set out bearing '.$caravan.'.' : ''));
        }
        if ($accepted === 0) {
            return false;
        }
        $offers['offers'] = $list;
        $this->saveTradeOffers($slug, $offers);
        $this->store->kvSet('village_trust_'.$slug,
            json_encode(['ts' => 0, 'map' => []]));
        $this->broadcastVillageUpdate('trade', ['village' => $slug]);

        return true;
    }

    private function maybeAutoAid(string $slug, array &$state): bool
    {
        if (empty($state['autoAid'])) {
            return false;
        }
        $policies = $this->tradePolicies($slug)['partners'] ?? [];
        if ($policies === []) {
            return false;
        }
        $known = $this->partnerVitals($slug);
        if ($known === []) {
            return false;
        }
        // Autopilot aid only flows to partners the village has a
        // record with — strangers must earn acquaintance first
        // (accepted offer, completed road, or prior shipments).
        $trust = $this->trustMap($slug);
        $now = time();
        $sentAt = is_array($state['autoAidAt'] ?? null) ? $state['autoAidAt'] : [];
        $sent = false;
        foreach ($policies as $partner => $p) {
            if (! is_array($p) || empty($p['mutual_aid'])) {
                continue;
            }
            if ($now - (int) ($sentAt[$partner] ?? 0) < 3600) {
                continue;
            }
            $toSlug = $this->resolvePartnerSlug((string) $partner, []);
            if ($toSlug === null || ! isset($known[$toSlug])) {
                continue;
            }
            if (($trust[$toSlug]['level'] ?? 'stranger') === 'stranger') {
                continue;
            }
            $pv = $known[$toSlug];
            $threshold = (float) ($p['aid_threshold'] ?? 30);
            $need = null;
            $low = null;
            foreach (self::AID_RESOURCES as $k) {
                $v = (float) ($pv[$k] ?? 100);
                if ($v < $threshold && ($low === null || $v < $low)) {
                    $need = $k;
                    $low = $v;
                }
            }
            if ($need === null) {
                continue;
            }
            $reserve = $this->aidReserve($p, $need);
            $amount = min(20.0, floor(((float) ($state[$need] ?? 50)) - $reserve));
            if ($amount < 1) {
                continue;
            }
            $state[$need] = round(((float) ($state[$need] ?? 50)) - $amount, 2);
            $sentAt[$partner] = $now;
            $label = $this->partnerLabel((string) $partner, $toSlug);
            $ref = 'auto-aid-'.$slug.'-'.$partner.'-'.$now;
            $this->recordAidShipmentLocal($slug, (string) $partner, $toSlug,
                $need, $amount, 'auto', $ref);
            $this->recordNews($slug, 'aid',
                sprintf('Autopilot sent %.0f %s to aid %s.', $amount, $need, $label));
            $this->dispatchAid($slug, $toSlug, $need, $amount, $ref);
            $sent = true;
        }
        if ($sent) {
            // Sending aid is its own reward — a village that can
            // spare for neighbors isn't drowning.
            $state['morale'] = min(100.0,
                ((float) ($state['morale'] ?? 55)) + 1.0);
        }
        $state['autoAidAt'] = $sentAt;

        return $sent;
    }

    /**
     * Partner slug → latest reported vitals. Sourced from geo reports
     * (federated villages) plus any villages co-located on this node.
     *
     * @return array<string, array<string, float>> slug => vitals
     */
    private function partnerVitals(string $selfSlug): array
    {
        $out = [];
        foreach ($this->geoReportVillages() as $v) {
            $vitals = $v['vitals'] ?? null;
            if (is_array($vitals) && ($v['slug'] ?? '') !== $selfSlug) {
                $out[(string) $v['slug']] = $vitals;
            }
        }
        foreach ($this->store->villages() as $lv) {
            $lslug = (string) ($lv['slug'] ?? '');
            if ($lslug === '' || $lslug === $selfSlug || isset($out[$lslug])) {
                continue;
            }
            $st = $this->vitalsState($lslug);
            $out[$lslug] = array_intersect_key($st, array_flip(self::AID_RESOURCES));
        }

        return $out;
    }

    /**
     * Resolve a partner policy/offer key to a village slug. Keys are
     * slugs or 'x,y' geo cells (what the widget picker emits).
     *
     * @param  array<int, string>  $acceptedSlugs
     */
    private function resolvePartnerSlug(string $partner, array $acceptedSlugs = []): ?string
    {
        if (in_array($partner, $acceptedSlugs, true)
            || $this->store->villageBySlug($partner) !== null) {
            return $partner;
        }
        foreach ($this->geoReportVillages() as $v) {
            $slug = (string) ($v['slug'] ?? '');
            if ($slug === '') {
                continue;
            }
            $g = $v['geo'] ?? [];
            $geoKey = ((int) ($g['x'] ?? 0)).','.(int) ($g['y'] ?? 0);
            if ($slug === $partner || $geoKey === $partner) {
                return $slug;
            }
        }

        return null;
    }

    private function partnerLabel(string $partner, string $toSlug): string
    {
        foreach ($this->geoReportVillages() as $v) {
            if ((string) ($v['slug'] ?? '') === $toSlug) {
                return (string) ($v['name'] ?? $toSlug);
            }
        }

        return $toSlug;
    }

    /** Reserve held back per resource. */
    private function aidReserve(array $policy, string $resource): float
    {
        return match ($resource) {
            'food' => (float) ($policy['reserve_food'] ?? 0),
            'water' => (float) ($policy['reserve_water'] ?? 0),
            'lumber' => (float) ($policy['reserve_lumber'] ?? 0),
            'stone' => (float) ($policy['reserve_stone'] ?? 0),
            default => 0.0,
        };
    }

    /** Record a locally-initiated shipment in the village's aid log. */
    private function recordAidShipmentLocal(string $slug, string $partner, string $toSlug,
        string $resource, float $amount, string $kind, string $ref = ''): void
    {
        $log = $this->aidShipments($slug);
        $ship = [
            'id' => (int) ($log['nextId'] ?? 1),
            'direction' => 'sent',
            'partner' => $partner,
            'to' => $toSlug,
            'resource' => $resource,
            'amount' => $amount,
            'kind' => $kind,
            'ref' => $ref !== '' ? $ref : null,
            'ts' => time(),
        ];
        $log['nextId'] = $ship['id'] + 1;
        $list = $log['shipments'] ?? [];
        $list[] = $ship;
        if (count($list) > 300) {
            $list = array_slice($list, -300);
        }
        $log['shipments'] = $list;
        $this->saveAidShipments($slug, $log);
    }

    /**
     * Put a shipment on the bus: local append on the hub, forwarded
     * node-to-node otherwise. If the receiver village lives on this
     * node the vital is credited immediately.
     */
    private function dispatchAid(string $fromSlug, string $toSlug, string $resource,
        float $amount, string $ref): void
    {
        if (! $this->isHub() && $this->control !== null) {
            $this->control->postRemoteJson(
                rtrim((string) $this->config->villageHubUrl, '/').'/api/village/aid',
                ['from' => $fromSlug, 'to' => $toSlug, 'resource' => $resource,
                    'amount' => $amount, 'ref' => $ref]
            );

            return;
        }
        $bus = $this->aidBus();
        $shipments = $bus['shipments'] ?? [];
        $shipments[] = [
            'id' => (int) ($bus['nextId'] ?? 1),
            'from' => $fromSlug, 'to' => $toSlug,
            'resource' => $resource, 'amount' => $amount,
            'ref' => $ref, 'ts' => time(),
        ];
        $bus['nextId'] = (int) ($bus['nextId'] ?? 1) + 1;
        if (count($shipments) > 500) {
            $shipments = array_slice($shipments, -500);
        }
        $bus['shipments'] = $shipments;
        $this->saveAidBus($bus);
        $this->deliverLocalAid($toSlug, $fromSlug, $resource, $amount, $ref);
    }

    /** Credit aid when the receiving village is hosted on this node. */
    private function deliverLocalAid(string $toSlug, string $fromSlug,
        string $resource, float $amount, string $ref): void
    {
        if ($toSlug === '' || $this->store->villageBySlug($toSlug) === null) {
            return;
        }
        $this->creditAid($toSlug, $fromSlug, $resource, $amount, $ref);
    }

    /**
     * Pull pending inbound shipments from the hub and apply each once.
     * Applied refs are remembered so repeat reads don't double-credit.
     */
    private function pullInboundAid(string $slug): void
    {
        $hub = $this->config->villageHubUrl;
        if (! is_string($hub) || $hub === '' || $this->control === null) {
            return;
        }
        try {
            $data = $this->control->fetchRemoteJson(
                rtrim($hub, '/').'/api/village/aid?for='.rawurlencode($slug));
        } catch (\Throwable) {
            return;
        }
        $remote = is_array($data['shipments'] ?? null) ? $data['shipments'] : [];
        if ($remote === []) {
            return;
        }
        $appliedKey = 'village_aid_applied_'.$slug;
        $raw = $this->store->kvGet($appliedKey);
        $applied = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        $applied = is_array($applied) ? $applied : [];
        $dirty = false;
        foreach ($remote as $s) {
            if (($s['to'] ?? '') !== $slug) {
                continue; // outbound shipments aren't ours to apply
            }
            $ref = (string) ($s['ref'] ?? 'bus-'.($s['id'] ?? uniqid()));
            if (isset($applied[$ref])) {
                continue;
            }
            $this->creditAid($slug,
                (string) ($s['from'] ?? 'a neighboring village'),
                (string) ($s['resource'] ?? 'food'),
                (float) ($s['amount'] ?? 0), $ref);
            $applied[$ref] = true;
            $dirty = true;
        }
        if ($dirty) {
            if (count($applied) > 500) {
                $applied = array_slice($applied, -500, null, true);
            }
            $this->store->kvSet($appliedKey, json_encode($applied));
        }
    }

    /** Credit a received shipment to this village's vitals + log. */
    private function creditAid(string $toSlug, string $fromSlug, string $resource,
        float $amount, string $ref): void
    {
        if (! in_array($resource, self::AID_RESOURCES, true) || $amount <= 0) {
            return;
        }
        $appliedKey = 'village_aid_applied_'.$toSlug;
        $raw = $this->store->kvGet($appliedKey);
        $applied = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        $key = $ref !== '' ? $ref : 'bus-'.time().'-'.mt_rand();
        if (isset($applied[$key])) {
            return;
        }
        $state = $this->vitalsState($toSlug);
        $state[$resource] = min(100.0, ((float) ($state[$resource] ?? 50)) + $amount);
        // Neighbors answered the call — relief lifts spirits, not
        // just stomachs.
        $state['morale'] = min(100.0,
            ((float) ($state['morale'] ?? 55)) + 3.0);
        $this->store->kvSet('village_vitals_'.$toSlug, json_encode($state));
        $applied[$key] = true;
        if (count($applied) > 500) {
            $applied = array_slice($applied, -500, null, true);
        }
        $this->store->kvSet($appliedKey, json_encode($applied));

        $log = $this->aidShipments($toSlug);
        $ship = [
            'id' => (int) ($log['nextId'] ?? 1),
            'direction' => 'received',
            'partner' => $fromSlug,
            'from' => $fromSlug,
            'resource' => $resource,
            'amount' => $amount,
            'ref' => $ref !== '' ? $ref : null,
            'ts' => time(),
        ];
        $log['nextId'] = $ship['id'] + 1;
        $list = $log['shipments'] ?? [];
        $list[] = $ship;
        if (count($list) > 300) {
            $list = array_slice($list, -300);
        }
        $log['shipments'] = $list;
        $this->saveAidShipments($toSlug, $log);

        $label = $this->partnerLabel($fromSlug, $fromSlug);
        $this->recordNews($toSlug, 'aid',
            sprintf('Aid arrived from %s — %.0f %s.', $label, $amount, $resource));
        $this->answerAidRequest($toSlug, $fromSlug, $resource, $amount);
        $this->broadcastVillageUpdate('aid', ['village' => $toSlug, 'shipment' => $ship]);
    }

    // ------------------------------------------------------------------
    // Inter-village trust — derived from the relationship record rather
    // than stored: aid shipments on the hub bus, trade-offer decisions,
    // and completed roads. Aid received counts most (they helped us);
    // aid sent, accepted offers, and finished roads build standing too.
    // Denied offers sting. Cached ~60s per village.
    // ------------------------------------------------------------------

    /**
     * All aid-bus shipments involving this village — hub-local on the
     * hub, pulled node-to-node on peers. Local log entries are merged
     * for same-node edge cases.
     *
     * @return array<int, array<string, mixed>>
     */
    private function aidShipmentsFor(string $slug): array
    {
        $out = [];
        $seen = [];
        $push = function (array $s) use (&$out, &$seen): void {
            $key = (string) ($s['ref'] ?? 'bus-'.($s['id'] ?? ''));
            if ($key !== '' && isset($seen[$key])) {
                return;
            }
            $seen[$key] = true;
            $out[] = $s;
        };
        if (! $this->isHub() && $this->control !== null) {
            $hub = $this->config->villageHubUrl;
            if (is_string($hub) && $hub !== '') {
                try {
                    $data = $this->control->fetchRemoteJson(
                        rtrim($hub, '/').'/api/village/aid?for='
                            .rawurlencode($slug));
                    foreach ((array) ($data['shipments'] ?? []) as $s) {
                        if (is_array($s)) {
                            $push($s);
                        }
                    }
                } catch (\Throwable) {
                    // Bus unreachable — fall back to the local log.
                }
            }
        } else {
            foreach (($this->aidBus()['shipments'] ?? []) as $s) {
                if (is_array($s)) {
                    $push($s);
                }
            }
        }
        // Local log: sent entries carry 'to', received carry 'from'.
        foreach (($this->aidShipments($slug)['shipments'] ?? []) as $s) {
            if (! is_array($s)) {
                continue;
            }
            $dir = (string) ($s['direction'] ?? '');
            if ($dir === 'sent') {
                $push(['from' => $slug, 'to' => (string) ($s['to'] ?? $s['partner'] ?? ''),
                    'id' => 'local-'.($s['id'] ?? ''),
                    'resource' => $s['resource'] ?? null,
                    'ref' => $s['ref'] ?? null]);
            } elseif ($dir === 'received') {
                $push(['from' => (string) ($s['from'] ?? $s['partner'] ?? ''),
                    'to' => $slug, 'id' => 'local-'.($s['id'] ?? ''),
                    'resource' => $s['resource'] ?? null,
                    'ref' => $s['ref'] ?? null]);
            }
        }

        return $out;
    }

    /**
     * Partner slug → trust stats + score/level. Score weights:
     * aid received +3, aid sent +1, accepted offer +2, denied −1,
     * completed road +2 (floor 0). Levels: stranger <3,
     * acquaintance <10, trusted <25, ally ≥25.
     *
     * @return array<string, array{score: int, level: string, aid_sent: int,
     *     aid_received: int, offers_accepted: int, offers_denied: int, roads: int}>
     */
    private function trustMap(string $slug): array
    {
        $cacheKey = 'village_trust_'.$slug;
        $raw = $this->store->kvGet($cacheKey);
        $cached = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        if (is_array($cached['map'] ?? null)
            && time() - (int) ($cached['ts'] ?? 0) < 60) {
            return $cached['map'];
        }

        $stats = [];
        $bump = function (string $partner, string $field) use (&$stats): void {
            if ($partner === '') {
                return;
            }
            $stats[$partner] ??= ['aid_sent' => 0, 'aid_received' => 0,
                'offers_accepted' => 0, 'offers_denied' => 0, 'roads' => 0];
            $stats[$partner][$field]++;
        };

        foreach ($this->aidShipmentsFor($slug) as $s) {
            $from = (string) ($s['from'] ?? '');
            $to = (string) ($s['to'] ?? '');
            if ($from === $slug && $to !== '') {
                $bump($to, 'aid_sent');
            }
            if ($to === $slug && $from !== '') {
                $bump($from, 'aid_received');
            }
        }
        foreach (($this->tradeOffers($slug)['offers'] ?? []) as $o) {
            $p = (string) ($o['slug'] ?? '');
            $status = (string) ($o['status'] ?? '');
            if ($status === 'accepted') {
                $bump($p, 'offers_accepted');
            } elseif ($status === 'denied') {
                $bump($p, 'offers_denied');
            }
        }

        // Completed roads to partner villages (hub-authoritative list).
        $cfg = $this->villageConfig($slug);
        $own = [(int) ($cfg['geo_x'] ?? 0), (int) ($cfg['geo_y'] ?? 0)];
        $byGeo = [];
        foreach ($this->geoReportVillages() as $v) {
            $g = $v['geo'] ?? [];
            $byGeo[((int) ($g['x'] ?? 0)).','.(int) ($g['y'] ?? 0)]
                = (string) ($v['slug'] ?? '');
        }
        $roadsRes = $this->roads('GET', [], [], null);
        foreach ((array) ($roadsRes['body']['roads'] ?? []) as $r) {
            if (! is_array($r) || (float) ($r['progress'] ?? 0) < 1.0) {
                continue;
            }
            $a = [(int) ($r['a']['x'] ?? 0), (int) ($r['a']['y'] ?? 0)];
            $b = [(int) ($r['b']['x'] ?? 0), (int) ($r['b']['y'] ?? 0)];
            $other = null;
            if ($a === $own) {
                $other = $b;
            } elseif ($b === $own) {
                $other = $a;
            }
            if ($other === null) {
                continue;
            }
            $pslug = $byGeo[$other[0].','.$other[1]] ?? null;
            if ($pslug !== null && $pslug !== $slug) {
                $bump($pslug, 'roads');
            }
        }

        $map = [];
        foreach ($stats as $p => $s) {
            $score = max(0,
                3 * $s['aid_received'] + $s['aid_sent']
                + 2 * $s['offers_accepted'] - $s['offers_denied']
                + 2 * $s['roads']);
            $map[$p] = $s + [
                'score' => $score,
                'level' => $score >= 25 ? 'ally'
                    : ($score >= 10 ? 'trusted'
                        : ($score >= 3 ? 'acquaintance' : 'stranger')),
            ];
        }
        // Narrate upward trust transitions once per level — the news
        // feed is the village's memory of relationships warming.
        $order = ['stranger' => 0, 'acquaintance' => 1,
            'trusted' => 2, 'ally' => 3];
        $prevRaw = $this->store->kvGet('village_trust_levels_'.$slug);
        $prev = is_string($prevRaw) ? (json_decode($prevRaw, true) ?: []) : [];
        $prev = is_array($prev) ? $prev : [];
        $levels = [];
        foreach ($map as $p => $t) {
            $lvl = (string) $t['level'];
            $levels[$p] = $lvl;
            if ($lvl !== 'stranger'
                && ($order[$lvl] ?? 0)
                    > ($order[(string) ($prev[$p] ?? 'stranger')] ?? 0)) {
                $this->recordNews($slug, 'trust',
                    'Trust with '.$this->partnerLabel($p, $p)
                    .' grows — now '.$lvl.'.');
            }
        }
        $this->store->kvSet('village_trust_levels_'.$slug,
            json_encode($levels));
        $this->store->kvSet($cacheKey, json_encode(['ts' => time(), 'map' => $map]));

        return $map;
    }

    /** Member-readable trust scores per partner village. */
    private function trust(string $method, array $query, ?array $actor): array
    {
        $village = $this->village($query);
        if ($village === null) {
            return $this->error('Village not found', 404);
        }
        if ($method !== 'GET') {
            return $this->error('Method not allowed', 405);
        }
        if ($actor === null || $actor['user_id'] === null
            || $this->store->villageMembership((int) $village['id'], (int) $actor['user_id']) === null) {
            return $this->error('Only villagers may read trust scores.', 403);
        }

        return $this->ok([
            'village' => (string) $village['slug'],
            'partners' => $this->trustMap((string) $village['slug']),
        ]);
    }

    /** Mayor/elder decision on a trade offer; accept builds a road
     * and can dispatch a goods caravan (`goods` in the body). */
    private function resolveTrade(string $method, int $id, string $decision,
        array $query, array $input, ?array $actor): array
    {
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        $village = $this->village($query);
        if ($village === null) {
            return $this->error('Village not found', 404);
        }
        $slug = (string) $village['slug'];
        $vid = (int) $village['id'];

        $gate = $this->requireRole($actor, $vid, 'elder',
            'Only the mayor, elders, or reeve may answer trade offers.');
        if ($gate !== null) {
            return $gate;
        }

        $offers = $this->tradeOffers($slug);
        $list = $offers['offers'] ?? [];
        $idx = null;
        foreach ($list as $i => $o) {
            if ((int) ($o['id'] ?? 0) === $id) {
                $idx = $i;
                break;
            }
        }
        if ($idx === null) {
            return $this->error('Offer not found', 404);
        }
        if (($list[$idx]['status'] ?? '') !== 'pending') {
            return $this->error('Offer already decided.', 422);
        }

        $accept = $decision === 'accept';
        // Optional caravan manifest — validated before the decision
        // mutates anything so a bad payload can't strand an offer.
        $goods = null;
        $goodsError = null;
        if ($accept) {
            $partnerSlug = (string) ($list[$idx]['slug'] ?? '');
            $rawGoods = $input['goods'] ?? null;
            if ($rawGoods === 'auto') {
                // Trust-modulated terms: the relationship decides what
                // the village sends — strangers propose nothing.
                $tm = $this->trustMap($slug);
                $level = (string) ($tm[$partnerSlug]['level'] ?? 'stranger');
                $rawGoods = $this->tradeTerms($slug, $partnerSlug, $level);
            }
            $check = $this->tradeCaravanGoods($slug, $partnerSlug, $rawGoods);
            if (isset($check['error'])) {
                $goodsError = $check['error'];
            } else {
                $goods = $check['goods'] ?? null;
            }
        }
        if ($goodsError !== null) {
            return $this->error($goodsError, 422);
        }
        $list[$idx]['status'] = $accept ? 'accepted' : 'denied';
        if ($goods !== null) {
            $list[$idx]['goods'] = $goods;
        }
        $list[$idx]['decided_by'] = (int) $actor['user_id'];
        $list[$idx]['decided_at'] = time();
        $offers['offers'] = $list;
        $this->saveTradeOffers($slug, $offers);
        // The decision just changed trust — drop the cached map so
        // road-priority stamping sees the fresh score.
        $this->store->kvSet('village_trust_'.$slug,
            json_encode(['ts' => 0, 'map' => []]));

        $road = null;
        if ($accept) {
            $cfg = $this->villageConfig($slug);
            $a = ['x' => (int) ($cfg['geo_x'] ?? 0), 'y' => (int) ($cfg['geo_y'] ?? 0)];
            $b = ['x' => (int) ($list[$idx]['geo']['x'] ?? 0),
                'y' => (int) ($list[$idx]['geo']['y'] ?? 0)];
            if (! $this->isHub() && $this->control !== null) {
                // Roads are hub-authoritative — report upstream.
                $this->control->postRemoteJson(
                    rtrim((string) $this->config->villageHubUrl, '/').'/api/village/roads',
                    ['a' => $a, 'b' => $b, 'village' => $slug]
                );
                $road = ['forwarded' => true];
            } else {
                $res = $this->recordRoad($a, $b, $slug);
                $road = $res['body'] ?? null;
            }
        }
        $caravan = null;
        if ($goods !== null) {
            $caravan = $this->dispatchTradeCaravan($slug, $list[$idx], $goods);
        }
        $this->broadcastVillageUpdate('trade', ['village' => $slug, 'offer' => $list[$idx]]);
        $other = (string) ($list[$idx]['name'] ?? 'a neighboring village');
        $this->recordNews($slug, 'trade', $accept
            ? "Trade established with $other — road builders are on the way."
                .($caravan !== null ? ' A caravan set out bearing '.$caravan.'.' : '')
            : "The trade offer from $other was declined.");

        return $this->ok(['offer' => $list[$idx], 'road' => $road,
            'caravan' => $caravan]);
    }

    /**
     * Validate an accept-time caravan manifest against the village's
     * stockpiles. Returns the normalized goods map, or an error —
     * same surplus rules as manual aid (per-partner reserves hold).
     *
     * @return array{goods?: array<string, float>, error?: string}
     */
    private function tradeCaravanGoods(string $slug, string $partnerSlug,
        mixed $raw): array
    {
        if (! is_array($raw) || $raw === []) {
            return ['goods' => null];
        }
        $goods = [];
        foreach ($raw as $res => $amt) {
            $res = (string) $res;
            if (! in_array($res, self::AID_RESOURCES, true)) {
                return ['error' => 'goods must use food, water, lumber or stone'];
            }
            $amt = (float) $amt;
            if ($amt < 1 || $amt > 200) {
                return ['error' => "goods.$res must be between 1 and 200"];
            }
            $goods[$res] = round($amt, 2);
        }
        if (count($goods) > count(self::AID_RESOURCES)) {
            return ['error' => 'Too many goods on one caravan.'];
        }
        $policies = $this->tradePolicies($slug)['partners'] ?? [];
        $policy = is_array($policies[$partnerSlug] ?? null)
            ? $policies[$partnerSlug] : [];
        $state = $this->vitalsState($slug);
        foreach ($goods as $res => $amt) {
            $surplus = ((float) ($state[$res] ?? 50))
                - $this->aidReserve($policy, $res);
            if ($amt > $surplus + 0.001) {
                return ['error' => sprintf(
                    'Not enough surplus for the caravan — %.0f %s available above reserve.',
                    max(0.0, $surplus), $res)];
            }
        }

        return ['goods' => $goods];
    }

    /**
     * Trust-modulated caravan terms: what a relationship earns the
     * village when an offer is accepted. Strangers get nothing
     * proposed — trust literally moves goods. Trimmed to what the
     * stockpiles can spare above reserves.
     *
     * @return array<string, float>|null
     */
    private function tradeTerms(string $slug, string $partnerSlug,
        string $level): ?array
    {
        $base = match ($level) {
            'acquaintance' => ['food' => 5.0],
            'trusted' => ['food' => 10.0, 'water' => 5.0],
            'ally' => ['food' => 15.0, 'water' => 8.0],
            default => null,
        };
        if ($base === null) {
            return null;
        }
        $policies = $this->tradePolicies($slug)['partners'] ?? [];
        $policy = is_array($policies[$partnerSlug] ?? null)
            ? $policies[$partnerSlug] : [];
        $state = $this->vitalsState($slug);
        $out = [];
        foreach ($base as $res => $amt) {
            $surplus = ((float) ($state[$res] ?? 50))
                - $this->aidReserve($policy, $res);
            $take = min($amt, floor(max(0.0, $surplus)));
            if ($take >= 1) {
                $out[$res] = $take;
            }
        }

        return $out === [] ? null : $out;
    }

    /**
     * Debit the manifest from vitals and send each resource down the
     * aid bus as a `caravan` shipment — the partner credits it on
     * their next aid read exactly like mutual aid.
     *
     * @param  array<string, mixed>  $offer
     * @param  array<string, float>  $goods
     */
    private function dispatchTradeCaravan(string $slug, array $offer,
        array $goods): ?string
    {
        $partnerSlug = (string) ($offer['slug'] ?? '');
        if ($partnerSlug === '') {
            return null;
        }
        $toSlug = $this->resolvePartnerSlug($partnerSlug, [$partnerSlug])
            ?? $partnerSlug;
        $offerId = (int) ($offer['id'] ?? 0);
        $state = $this->vitalsState($slug);
        foreach ($goods as $res => $amt) {
            $state[$res] = round(
                ((float) ($state[$res] ?? 50)) - (float) $amt, 2);
        }
        $this->store->kvSet('village_vitals_'.$slug, json_encode($state));

        $parts = [];
        foreach ($goods as $res => $amt) {
            $ref = sprintf('caravan-%s-%d-%s', $slug, $offerId, $res);
            $this->recordAidShipmentLocal($slug, $partnerSlug, $toSlug,
                $res, (float) $amt, 'caravan', $ref);
            $this->dispatchAid($slug, $toSlug, $res, (float) $amt, $ref);
            $parts[] = rtrim(rtrim(number_format((float) $amt, 1), '0'), '.').' '.$res;
        }

        return implode(', ', $parts);
    }

    /**
     * Permanent roads between trading villages. The hub owns the list;
     * peers proxy reads and forward writes. Progress is time-derived —
     * a worker needs ~3 weeks to pave a road.
     */
    private function roads(string $method, array $query, array $input, ?array $actor): array
    {
        if ($method === 'GET') {
            if (! $this->isHub() && $this->control !== null) {
                $hub = $this->config->villageHubUrl;
                $raw = $this->store->kvGet('village_roads_remote');
                $cached = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
                if (is_array($cached) && isset($cached['data'])
                    && time() - (int) ($cached['ts'] ?? 0) < 60) {
                    return $this->ok($cached['data'] + ['hub' => true]);
                }
                try {
                    $data = $this->control->fetchRemoteJson(
                        rtrim((string) $hub, '/').'/api/village/roads');
                } catch (\Throwable) {
                    $data = [];
                }
                if (isset($data['roads']) && is_array($data['roads'])) {
                    $this->store->kvSet('village_roads_remote',
                        json_encode(['ts' => time(), 'data' => $data]));

                    return $this->ok($data + ['hub' => true]);
                }
            }

            $roads = $this->readRoads();
            $this->noteCompletedRoads($roads);

            return $this->ok(['roads' => $roads]);
        }
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }

        // Peer nodes forward road reports to the hub (same push model
        // as geo reports — no synchronous peer calls).
        if (! $this->isHub() && $this->control !== null) {
            $hub = $this->config->villageHubUrl;
            $this->control->postRemoteJson(
                rtrim((string) $hub, '/').'/api/village/roads',
                ['a' => $input['a'] ?? null, 'b' => $input['b'] ?? null,
                    'village' => (string) ($input['village'] ?? '')]
            );

            return $this->ok(['forwarded' => true]);
        }

        return $this->recordRoad(
            is_array($input['a'] ?? null) ? $input['a'] : null,
            is_array($input['b'] ?? null) ? $input['b'] : null,
            (string) ($input['village'] ?? '')
        );
    }

    /** @return array<int, array<string, mixed>> */
    private function readRoads(): array
    {
        $raw = $this->store->kvGet('world_roads');
        $data = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        $roads = is_array($data['roads'] ?? null) ? $data['roads'] : [];
        // Build time is crew-paced: one hour per atlas cell the road
        // spans, quadrupled where it must bridge water. The builder
        // village's worker crew shaves time off the pace — a full
        // founding crew (3) paves ~28% faster than one hand.
        $world = $this->worldMap();
        $villageCells = $this->villageGeoCells();
        foreach ($roads as &$r) {
            $ax = (int) ($r['a']['x'] ?? 0);
            $ay = (int) ($r['a']['y'] ?? 0);
            $bx = (int) ($r['b']['x'] ?? 0);
            $by = (int) ($r['b']['y'] ?? 0);
            $cells = (int) ($r['cells'] ?? 0) > 0
                ? (int) $r['cells']
                : $this->roadCellCount($ax, $ay, $bx, $by);
            $bridge = (bool) ($r['bridge'] ?? false)
                || $this->roadCrossesWater($world, $ax, $ay, $bx, $by, $villageCells);
            $r['cells'] = $cells;
            $r['bridge'] = $bridge;
            $seconds = $cells * 3600.0 * ($bridge ? 4.0 : 1.0);
            $builder = (string) ($r['village'] ?? '');
            if ($builder !== '') {
                $crew = 1.0 + ((float) ($this->vitalsState($builder)['workers'] ?? 3)) / 10.0;
                $seconds /= $crew;
            }
            $r['progress'] = min(1.0, max(0.0,
                (time() - (int) ($r['ts'] ?? time())) / $seconds));
        }
        unset($r);

        return $roads;
    }

    /** Atlas cells a road spans — Chebyshev steps between endpoints. */
    /** Lazily-built world map for terrain lookups. */
    private ?WorldMap $worldMap = null;

    /**
     * Widest water crossing a road bridge can span, in atlas cells.
     * Roads never ford water: a crossing becomes a bridge (4× build
     * time, see [readRoads]) and only when the contiguous water run
     * is at most this many cells, bank to bank.
     */
    private const MAX_BRIDGE_CELLS = 4;

    /**
     * Shared world map for the request — the cell grid is large, so
     * decoding it once beats re-reading the kv blob at every call
     * site (catalogs, debits, terrain lookups all hit this).
     */
    private function worldMap(): WorldMap
    {
        $map = $this->worldMap ??= new WorldMap($this->store);
        if (! $this->worldSeedSynced) {
            $this->worldSeedSynced = true;
            $this->syncWorldSeedFromHub($map);
        }

        return $map;
    }

    private bool $worldSeedSynced = false;

    /**
     * Peers mirror the hub's terrain: the world map is generated
     * deterministically from a seed, so adopting the hub's seed
     * reproduces its exact map locally. The hub's seed reaches peers
     * through the cached /world payload (refreshed here when stale)
     * and through the `world_seed` field on geo-report replies.
     */
    private function syncWorldSeedFromHub(WorldMap $map): void
    {
        if ($this->isHub() || $this->control === null) {
            return;
        }
        $hub = $this->config->villageHubUrl;
        if (! is_string($hub) || $hub === '') {
            return;
        }
        $cacheKey = 'village_world_remote';
        $raw = $this->store->kvGet($cacheKey);
        $cached = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        $data = is_array($cached['data'] ?? null) ? $cached['data'] : null;
        if ($data === null || time() - (int) ($cached['ts'] ?? 0) >= 300) {
            try {
                $data = $this->control->fetchRemoteJson(
                    rtrim($hub, '/').'/api/village/world');
            } catch (\Throwable) {
                return;
            }
            if (! isset($data['seed'], $data['cells']) || ! is_array($data['cells'])) {
                return;
            }
            $payload = [
                'seed' => (int) $data['seed'],
                'radius' => (int) ($data['radius'] ?? 8),
                'cells' => $data['cells'],
                'min_x' => (int) ($data['min_x'] ?? -10),
                'max_x' => (int) ($data['max_x'] ?? 10),
                'min_y' => (int) ($data['min_y'] ?? -10),
                'max_y' => (int) ($data['max_y'] ?? 10),
            ];
            $this->store->kvSet($cacheKey,
                json_encode(['ts' => time(), 'data' => $payload]));
            $data = $payload;
        }
        $seed = (int) ($data['seed'] ?? 0);
        if ($seed > 0 && $seed !== $map->seed()) {
            $this->adoptWorldSeed($seed);
        }
    }

    /**
     * Rebuild the local terrain under a hub-issued seed and drop the
     * explored map — fog-of-war cells refer to a world that no longer
     * exists locally. Roads and buildings are village state and stay.
     */
    private function adoptWorldSeed(int $seed): void
    {
        ($this->worldMap ??= new WorldMap($this->store))->regenerate($seed);
        $this->worldSeedSynced = true;
        foreach ($this->store->villages() as $v) {
            $slug = (string) $v['slug'];
            if ($this->store->kvGet('village_explored_'.$slug) !== null) {
                $this->store->kvSet('village_explored_'.$slug, '');
            }
        }
    }

    /** @var array<string, bool> atlas cell => is water (no village) */
    private array $waterCellCache = [];

    /**
     * Whether an absolute world position sits on water terrain with
     * no village — avatars may not report presence there. Village
     * cells are exempt (a settlement on a riverbank is still land).
     */
    private function atlasWaterAt(float $x, float $z, ?string $slug = null): bool
    {
        $gx = (int) floor(($x + 22) / 44);
        $gz = (int) floor(($z + 22) / 44);
        if ($this->villageAtGeo($gx, $gz) !== null) {
            return false;
        }
        // The reporting village's own cell is always land to its
        // residents. A village with no atlas cell yet has an
        // ambiguous local frame — don't second-guess its reports.
        if ($slug !== null) {
            $cfg = $this->villageConfig($slug);
            if (! isset($cfg['geo_x']) || ! isset($cfg['geo_y'])) {
                return false;
            }
            if ((int) $cfg['geo_x'] === $gx
                && (int) $cfg['geo_y'] === $gz) {
                return false;
            }
        }
        $key = $gx.','.$gz;
        if (! array_key_exists($key, $this->waterCellCache)) {
            $this->worldMap()->ensureCoverage($gx, $gz, 1);
            $terrain = $this->worldMap()->terrainAt($gx, $gz);
            $this->waterCellCache[$key] = $terrain === 'river'
                || $terrain === 'marsh';
            if (count($this->waterCellCache) > 512) {
                $this->waterCellCache = array_slice(
                    $this->waterCellCache, -256, null, true);
            }
        }

        return $this->waterCellCache[$key];
    }

    private function roadCellCount(int $ax, int $ay, int $bx, int $by): int
    {
        return max(1, max(abs($bx - $ax), abs($by - $ay)));
    }

    /**
     * Atlas cells that hold a village — always land for water rules,
     * mirroring the atlasWaterAt exemption (a settlement can sit on a
     * river cell; the village is the bridge).
     *
     * @return array<string, true> 'x,y' => true
     */
    private function villageGeoCells(): array
    {
        $out = [];
        foreach ($this->readGeoAssignments() as $a) {
            $x = (int) ($a['x'] ?? -9999);
            $y = (int) ($a['y'] ?? -9999);
            if ($x !== -9999 && $y !== -9999) {
                $out[$x.','.$y] = true;
            }
        }
        foreach ($this->readGeoReportsRaw() as $rep) {
            $x = (int) ($rep['x'] ?? -9999);
            $y = (int) ($rep['y'] ?? -9999);
            if ($x !== -9999 && $y !== -9999) {
                $out[$x.','.$y] = true;
            }
        }
        $cfg = $this->villageConfig($this->defaultSlug());
        if (isset($cfg['geo_x'], $cfg['geo_y'])) {
            $out[((int) $cfg['geo_x']).','.(int) $cfg['geo_y']] = true;
        }

        return $out;
    }

    /** Whether atlas cell [$x,$y] is water for road purposes. */
    private function roadCellIsWater(WorldMap $world, int $x, int $y, array $villageCells): bool
    {
        if (isset($villageCells[$x.','.$y])) {
            return false;
        }

        return in_array($world->terrainAt($x, $y), ['river', 'marsh'], true);
    }

    /**
     * Whether the straight-line route between two atlas cells crosses
     * water terrain (rivers, marsh pools). Sampled along the line so
     * a road that clips a river bend still needs a bridge. Cells
     * holding a village count as land.
     *
     * @param  array<string, true>  $villageCells
     */
    private function roadCrossesWater(WorldMap $world, int $ax, int $ay, int $bx, int $by, array $villageCells = []): bool
    {
        $world->ensureCoverage($ax, $ay, 1);
        $world->ensureCoverage($bx, $by, 1);
        $cells = $this->roadCellCount($ax, $ay, $bx, $by);
        $steps = max(2, $cells * 3);
        for ($i = 1; $i < $steps; $i++) {
            $t = $i / $steps;
            $x = (int) round($ax + ($bx - $ax) * $t);
            $y = (int) round($ay + ($by - $ay) * $t);
            if ($this->roadCellIsWater($world, $x, $y, $villageCells)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Longest run of consecutive water atlas cells along the route —
     * the bridge span a road would need. Endpoint cells are excluded
     * (they are the banks); interior river/marsh cells count, except
     * cells holding a village (always land).
     *
     * @param  array<string, true>  $villageCells
     */
    private function roadWaterSpan(WorldMap $world, int $ax, int $ay, int $bx, int $by, array $villageCells = []): int
    {
        $world->ensureCoverage($ax, $ay, 1);
        $world->ensureCoverage($bx, $by, 1);
        $cells = $this->roadCellCount($ax, $ay, $bx, $by);
        $steps = max(2, $cells * 4);
        $maxRun = 0;
        $run = 0;
        $prevX = null;
        $prevY = null;
        for ($i = 1; $i < $steps; $i++) {
            $t = $i / $steps;
            $x = (int) round($ax + ($bx - $ax) * $t);
            $y = (int) round($ay + ($by - $ay) * $t);
            if ($x === $prevX && $y === $prevY) {
                continue;
            }
            $prevX = $x;
            $prevY = $y;
            if ($this->roadCellIsWater($world, $x, $y, $villageCells)) {
                $run++;
                $maxRun = max($maxRun, $run);
            } else {
                $run = 0;
            }
        }

        return $maxRun;
    }

    /** @return array{status: int, body: mixed} */
    private function recordRoad(?array $a, ?array $b, string $village): array
    {
        $ax = (int) ($a['x'] ?? 0);
        $ay = (int) ($a['y'] ?? 0);
        $bx = (int) ($b['x'] ?? 0);
        $by = (int) ($b['y'] ?? 0);
        if ($a === null || $b === null || ($ax === $bx && $ay === $by)) {
            return $this->error('Two distinct geo endpoints required', 422);
        }
        $roads = $this->readRoads();
        // One road per village pair — dedupe unordered.
        foreach ($roads as $r) {
            $same = ((int) $r['a']['x'] === $ax && (int) $r['a']['y'] === $ay
                    && (int) $r['b']['x'] === $bx && (int) $r['b']['y'] === $by)
                || ((int) $r['a']['x'] === $bx && (int) $r['a']['y'] === $by
                    && (int) $r['b']['x'] === $ax && (int) $r['b']['y'] === $ay);
            if ($same) {
                return $this->ok(['road' => $r, 'existing' => true]);
            }
        }
        // Stamp the requester's trust in the partner — road crews
        // pave faster for villages the requester has a record with.
        $trustScore = 0;
        if ($village !== '') {
            $own = $this->villageConfig($village);
            $ownCell = [(int) ($own['geo_x'] ?? -9999), (int) ($own['geo_y'] ?? -9999)];
            $partnerSlug = null;
            foreach ([$b, $a] as $cell) {
                $cx = (int) ($cell['x'] ?? 0);
                $cy = (int) ($cell['y'] ?? 0);
                if ([$cx, $cy] === $ownCell) {
                    continue;
                }
                $candidate = $this->villageSlugAtGeo($cx, $cy);
                if ($candidate !== null && $candidate !== $village) {
                    $partnerSlug = $candidate;
                    break;
                }
            }
            if ($partnerSlug !== null) {
                $trustScore = (int) ($this->trustMap($village)[$partnerSlug]['score'] ?? 0);
            }
        }
        $world = $this->worldMap();
        $villageCells = $this->villageGeoCells();
        // The requester's own cell is land to it even before geo
        // registration lands — same exemption atlasWaterAt applies.
        // Remote villages are covered by their geo reports instead.
        if ($village !== '' && $this->store->villageBySlug($village) !== null) {
            $own = $this->villageConfig($village);
            $villageCells[((int) ($own['geo_x'] ?? 0)).','.((int) ($own['geo_y'] ?? 0))] = true;
        }
        // Roads never ford water — crossings become bridges, and only
        // spans of up to MAX_BRIDGE_CELLS atlas cells can be bridged,
        // bank to bank. Wider water has no road at all; endpoints on
        // water can't anchor one either unless a village holds the
        // cell (village cells are always land).
        foreach ([[$ax, $ay], [$bx, $by]] as [$ex, $ey]) {
            if ($this->roadCellIsWater($world, $ex, $ey, $villageCells)) {
                return $this->error('Roads must start and end on land', 422);
            }
        }
        $waterSpan = $this->roadWaterSpan($world, $ax, $ay, $bx, $by, $villageCells);
        if ($waterSpan > self::MAX_BRIDGE_CELLS) {
            return $this->error('Water too wide to bridge — no road across it', 422);
        }
        $road = [
            'a' => ['x' => $ax, 'y' => $ay],
            'b' => ['x' => $bx, 'y' => $by],
            'village' => mb_substr($village, 0, 80),
            'trust' => $trustScore,
            'cells' => $this->roadCellCount($ax, $ay, $bx, $by),
            'bridge' => $waterSpan > 0,
            'water_cells' => $waterSpan,
            'ts' => time(),
        ];
        $roads[] = $road;
        $this->store->kvSet('world_roads', json_encode(['roads' => $roads]));

        // Road crews eat stone — drain the requester's quarry stock
        // when that village lives on this node (soft sink; remote
        // villages pay from their own stockpile on their own reads).
        if ($village !== ''
            && $this->store->villageBySlug($village) !== null) {
            $this->spendMaterials($village, ['stone' => 20.0]);
        }

        return $this->ok(['road' => $road + ['progress' => 0.0]], 201);
    }

    /**
     * Flag roads that just reached progress 1.0 and narrate the
     * completion into each endpoint village's news feed. [roads] is
     * index-aligned with the stored list (readRoads preserves order).
     *
     * @param  array<int, array<string, mixed>>  $roads
     */
    private function noteCompletedRoads(array $roads): void
    {
        $raw = $this->store->kvGet('world_roads');
        $data = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        $stored = is_array($data['roads'] ?? null) ? $data['roads'] : [];
        $dirty = false;
        foreach ($roads as $i => $r) {
            if (((float) ($r['progress'] ?? 0)) < 1.0
                || ! isset($stored[$i]) || ! empty($stored[$i]['news'])) {
                continue;
            }
            $stored[$i]['news'] = true;
            $dirty = true;
            $this->announceRoadComplete($stored[$i]);
        }
        if ($dirty) {
            $this->store->kvSet('world_roads',
                json_encode(['roads' => $stored]));
        }
    }

    /** Narrate a finished road into both endpoint villages' feeds. */
    private function announceRoadComplete(array $road): void
    {
        $a = $this->villageAtGeo((int) ($road['a']['x'] ?? 0),
            (int) ($road['a']['y'] ?? 0));
        $b = $this->villageAtGeo((int) ($road['b']['x'] ?? 0),
            (int) ($road['b']['y'] ?? 0));
        if ($a === null || $b === null) {
            return;
        }
        $this->recordNews($a['slug'], 'roads',
            'The road to '.$b['name'].' is complete.');
        $this->recordNews($b['slug'], 'roads',
            'The road to '.$a['name'].' is complete.');
    }

    /** Resolve an atlas cell to a village slug via geo reports. */
    private function villageSlugAtGeo(int $x, int $y): ?string
    {
        foreach ($this->geoReportVillages() as $v) {
            $g = $v['geo'] ?? [];
            if ((int) ($g['x'] ?? -9999) === $x
                && (int) ($g['y'] ?? -9999) === $y) {
                $slug = (string) ($v['slug'] ?? '');

                return $slug !== '' ? $slug : null;
            }
        }

        return null;
    }

    /** Resolve an atlas cell to a known village (assignments, geo
     * reports, then the home village's config). */
    private function villageAtGeo(int $x, int $y): ?array
    {
        foreach ($this->readGeoAssignments() as $slug => $a) {
            if ((int) ($a['x'] ?? -9999) === $x
                && (int) ($a['y'] ?? -9999) === $y) {
                return ['slug' => (string) $slug,
                    'name' => (string) ($a['name'] ?? $slug)];
            }
        }
        foreach ($this->readGeoReportsRaw() as $slug => $rep) {
            if ((int) ($rep['x'] ?? -9999) === $x
                && (int) ($rep['y'] ?? -9999) === $y) {
                return ['slug' => (string) $slug,
                    'name' => (string) ($rep['name'] ?? $slug)];
            }
        }
        $cfg = $this->villageConfig($this->defaultSlug());
        if ((int) ($cfg['geo_x'] ?? -9999) === $x
            && (int) ($cfg['geo_y'] ?? -9999) === $y) {
            $v = $this->store->villageBySlug($this->defaultSlug());
            if ($v !== null) {
                return ['slug' => (string) $v['slug'],
                    'name' => (string) $v['name']];
            }
        }

        return null;
    }

    /**
     * Village happenings feed — members read the latest news items
     * (newest first). Producers call [recordNews] as village life
     * unfolds: joins, petitions, trade, construction, roads, vitals.
     */
    private function news(string $method, array $query, ?array $actor): array
    {
        $village = $this->village($query);
        if ($village === null) {
            return $this->error('Village not found', 404);
        }
        if ($method !== 'GET') {
            return $this->error('Method not allowed', 405);
        }
        $vid = (int) $village['id'];
        if ($actor === null || $actor['user_id'] === null
            || $this->store->villageMembership($vid, (int) $actor['user_id']) === null) {
            return $this->error('Only villagers may read the village news.', 403);
        }

        return $this->ok([
            'village' => $village['slug'],
            'news' => $this->newsItems((string) $village['slug']),
        ]);
    }

    /** @return array<int, array{ts: int, kind: string, text: string}> */
    private function newsItems(string $slug): array
    {
        $raw = $this->store->kvGet('village_news_'.$slug);
        $data = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        $items = is_array($data['items'] ?? null) ? $data['items'] : [];

        return array_slice($items, 0, 20);
    }

    /**
     * Append a happening to the village news feed (newest first, cap
     * 50) and broadcast it so live widgets update immediately.
     */
    private function recordNews(string $slug, string $kind, string $text): void
    {
        $key = 'village_news_'.$slug;
        $raw = $this->store->kvGet($key);
        $data = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        $items = is_array($data['items'] ?? null) ? $data['items'] : [];
        array_unshift($items, [
            'ts' => time(), 'kind' => $kind,
            'text' => mb_substr($text, 0, 200),
        ]);
        $this->store->kvSet($key,
            json_encode(['items' => array_slice($items, 0, 50)]));
        $this->broadcastVillageUpdate('news', [
            'village' => $slug, 'kind' => $kind, 'text' => $text,
        ]);
    }
}
