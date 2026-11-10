<?php

declare(strict_types=1);

namespace Trellis\Node\Api;

use Trellis\Node\Config\NodeConfig;
use Trellis\Node\Content\ContentStore;
use Trellis\Node\Realtime\ReverbBroadcaster;
use Trellis\Node\Reporting\ControlClient;
use Trellis\Node\World\WorldMap;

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

    private const VOUCH_STATUSES = ['pending', 'fulfilled', 'failed', 'breached', 'betrayed'];

    public function __construct(
        private readonly ContentStore $store,
        private readonly NodeConfig $config,
        private readonly ?ReverbBroadcaster $realtime = null,
        private readonly ?ControlClient $control = null,
    ) {}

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
    ): ?array {
        $actor ??= $this->actorFromProxyClaims($proxyClaims);
        $rest = substr($path, strlen('/api/village/'));
        $this->maybeDecayReputations();
        $this->maybeFlushVillageEvents();

        return match (true) {
            $rest === 'info' => $this->info($method, $query),
            $rest === 'members' => $this->members($method, $query),
            $rest === 'me' => $this->me($method, $query, $actor),
            $rest === 'join' => $this->join($method, $input, $actor),
            $rest === 'petitions' => $this->petitions($method, $query, $actor),
            preg_match('#^petitions/(\d+)/(approve|deny)$#', $rest, $m) === 1 => $this->resolvePetition($method, (int) $m[1], $m[2], $actor),
            $rest === 'posts' => $this->posts($method, $query, $input, $actor),
            $rest === 'events' => $this->events($method, $query, $input, $actor),
            $rest === 'news' => $this->news($method, $query, $actor),
            $rest === 'resources' => $this->resources($method, $query, $input, $actor),
            $rest === 'guild' => $this->guild($method, $query, $input, $actor),
            $rest === 'guilds' => $this->guilds($method, $query, $input, $actor),
            preg_match('#^guilds/(\d+)/(accept|decline|invite|leave)$#', $rest, $m) === 1 => $this->guildAction($method, (int) $m[1], $m[2], $query, $input, $actor),
            $rest === 'vouches' || $rest === 'vouch' => $this->vouches($method, $rest, $query, $input, $actor),
            $rest === 'presence' => $this->presence($method, $query, $input, $actor),
            $rest === 'config' => $this->config($method, $query, $input, $actor),
            $rest === 'prefs' => $this->prefs($method, $query, $input, $actor),
            $rest === 'gaps' => $this->gaps($method, $query, $input, $actor),
            $rest === 'atlas' => $this->atlas($method, $query),
            $rest === 'world' => $this->world($method, $query),
            $rest === 'positions' => $this->positions($method, $query, $input, $actor),
            $rest === 'vitals' => $this->vitals($method, $query, $input, $actor),
            $rest === 'provision' => $this->provision($method, $query, $input, $actor),
            $rest === 'explored' => $this->explored($method, $query, $input, $actor),
            $rest === 'trade' => $this->trade($method, $query, $input, $actor),
            preg_match('#^trade/(\d+)/(accept|deny)$#', $rest, $m) === 1 => $this->resolveTrade($method, (int) $m[1], $m[2], $query, $actor),
            $rest === 'roads' => $this->roads($method, $query, $input, $actor),
            $rest === 'reset' => $this->resetWorld($method, $input, $actor),
            $rest === 'reseed' => $this->reseedWorld($method, $input, $actor),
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
            'member_count' => count($members),
            // Published guild listings stand in for guilds until real
            // guild entities land — the Guild Hall only appears once
            // the village actually has a guild presence.
            'guild_count' => count($this->store->guildListings((int) $village['id']))
                + $this->store->countActiveGuilds((int) $village['id']),
            'construction' => $this->unfinishedConstruction((string) $village['slug']),
            'roles' => $counts,
            'spaces' => ['bulletin_board', 'hall', 'commons', 'guild_hall'],
        ]);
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

        return $this->ok([
            'village' => $village['slug'],
            'member' => $membership,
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
            // Already a villager — idempotent join. The node admin's seat
            // is mayor; upgrade legacy elder memberships on re-join.
            if ($this->isAdmin($actor)
                && ($membership['role'] ?? '') !== 'mayor') {
                $this->store->setMembershipRole((int) $membership['id'], 'mayor');
                $membership['role'] = 'mayor';
            }

            return $this->ok(['member' => $membership]);
        }

        // The node owner (admin) is always the Mayor of their own village.
        if ($this->isAdmin($actor)) {
            $membership = $this->store->villageMembership((int) $village['id'], (int) $actor['user_id'])
                ?? $this->store->joinVillage((int) $village['id'], (int) $actor['user_id']);
            if (($membership['role'] ?? '') !== 'mayor') {
                $this->store->setMembershipRole((int) $membership['id'], 'mayor');
                $membership['role'] = 'mayor';
            }
            $this->broadcastVillageUpdate('membership', [
                'village' => $village['slug'],
                'user_id' => $actor['user_id'],
                'role' => $membership['role'],
            ]);
            $this->recordNews((string) $village['slug'], 'member',
                ($actor['name'] ?? 'The mayor')
                .(($membership['role'] ?? '') === 'mayor'
                    ? ' became mayor of the village.'
                    : ' joined the village.'));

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
        } else {
            $this->recordNews($slug, 'petition',
                "$who's petition to join was denied.");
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
            return $this->ok([
                'village' => $village['slug'] ?? null,
                'resources' => $this->store->villageResources($villageId, $this->isAdmin($actor) ? null : 'published'),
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

        $gate = $this->requireRole($actor, $villageId, 'denizen', 'The guild hall is for denizens and above.');
        if ($gate !== null) {
            return $gate;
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
            trim((string) ($input['kind'] ?? 'showcase')) ?: 'showcase',
        );
        $this->awardRep($villageId, (int) $actor['user_id'], self::REP_GUILD);
        $this->broadcastVillageUpdate('guild', ['village' => $village['slug'], 'listing' => $listing]);

        return $this->ok(['listing' => $listing], 201);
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
            return $this->ok([
                'village' => $village['slug'],
                'guilds' => $this->store->villageGuilds($villageId),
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
                $this->broadcastVillageUpdate('guild', ['village' => $slug, 'guild_id' => $guildId]);

                return $this->ok(['invited' => true], 201);

            case 'leave':
                if ($this->store->guildMemberRow($guildId, $userId) === null) {
                    return $this->error('Not a guild member', 404);
                }
                $this->store->leaveGuild($guildId, $userId);
                $this->broadcastVillageUpdate('guild', ['village' => $slug, 'guild_id' => $guildId]);

                return $this->ok(['left' => true]);
        }

        return $this->error('Unknown guild action', 404);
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
        // admin (the mayor's seat belongs to the node owner).
        $grantRank = self::ROLE_RANK[$role];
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

        $target = $this->store->joinVillage((int) $village['id'], $userId);
        $this->store->setMembershipRole((int) $target['id'], $role);
        $this->broadcastVillageUpdate('role', [
            'village' => $village['slug'],
            'user_id' => $userId,
            'role' => $role,
        ]);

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
            // villages so avatars from other Trellis sites appear as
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
        $entry = [
            'key' => $key,
            'name' => $name,
            'user_id' => $actor['user_id'] ?? null,
            'appearance' => $prefs['appearance'] ?? null,
            'behaviour' => $prefs['behaviour'] ?? null,
            'x' => (float) ($input['x'] ?? 0),
            'y' => (float) ($input['y'] ?? 0),
            'z' => (float) ($input['z'] ?? 0),
            'ry' => (float) ($input['ry'] ?? 0),
            'theme' => is_string($input['theme'] ?? null) ? $input['theme'] : null,
            'ts' => time(),
        ];

        $presence = $this->readPresence($slug);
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
            $origin = (string) ($peer['name'] ?? $peer['domain'] ?? $peer['display_name'] ?? parse_url($address, PHP_URL_HOST) ?? 'peer');
            foreach ($this->control->fetchRemoteVillagePresence($address) as $e) {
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

    private function isAdmin(?array $actor): bool
    {
        return $actor !== null
            && in_array($actor['role'] ?? '', ['admin', 'superAdmin'], true);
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
            $cfg['geo_x'] = max(-8, min(8, (int) ($input['geo_x'] ?? $cfg['geo_x'] ?? 0)));
            $cfg['geo_y'] = max(-8, min(8, (int) ($input['geo_y'] ?? $cfg['geo_y'] ?? 0)));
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
            'guild_count' => count($this->store->guildListings((int) $village['id']))
                + $this->store->countActiveGuilds((int) $village['id']),
            'construction' => $this->unfinishedConstruction($slug),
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
        $free = $this->freeGeoCell((int) $self['geo']['x'], (int) $self['geo']['y'], $others);
        if ($free !== null) {
            $cfg['geo_x'] = $free[0];
            $cfg['geo_y'] = $free[1];
            $this->store->kvSet('village_cfg_'.$slug, json_encode($cfg));
            $self['geo'] = ['x' => $free[0], 'y' => $free[1]];
            $villages[0] = $self;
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
                'address' => rtrim((string) $this->config->address, '/'),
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
        foreach ($this->spiralCells($maxRing) as $c) {
            $clear = true;
            foreach ($others as $o) {
                if (max(abs($c[0] - $o[0]), abs($c[1] - $o[1])) < 3) {
                    $clear = false;
                    break;
                }
            }
            if ($clear) {
                return $c;
            }
        }

        return null;
    }

    /**
     * Nearest atlas cell at least 3 Chebyshev units from every other
     * village (room for the rural ring), or null when the current cell
     * already qualifies. Searches a spiral outward from the village's
     * own cell — position-dependent, so two crowded villages can't
     * lockstep onto the same escape cell the way a shared global
     * ordering would.
     *
     * @param  array<int, array{0: int, 1: int}>  $others
     * @return array{0: int, 1: int}|null
     */
    private function freeGeoCell(int $x, int $y, array $others): ?array
    {
        $clear = function (int $cx, int $cy) use ($others): bool {
            foreach ($others as $o) {
                if (max(abs($cx - $o[0]), abs($cy - $o[1])) < 3) {
                    return false;
                }
            }

            return true;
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
     * The hub-maintained world map: terrain cells (hills, forests,
     * marshes, deserts, rivers) every village renders identically.
     * Nodes configured with TRELLIS_VILLAGE_HUB_URL proxy the hub's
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

        return $this->ok((new WorldMap($this->store))->data());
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

        // First spiral-ordered cell at least 3 Chebyshev units from
        // every village/claim — the world grows outward from the
        // center in a spiral as villages join.
        $cell = $this->firstFreeSpiralCell($others);
        if ($cell === null) {
            return $this->error('No free atlas cells remain', 409);
        }
        [$gx, $gy] = $cell;

        // Grow the world map so the village tile plus its rural ring
        // are covered by authoritative terrain.
        (new WorldMap($this->store))->ensureCoverage($gx, $gy, 2);
        $world = (new WorldMap($this->store))->data();

        // Relevant geography: terrain within Chebyshev distance 2.
        $features = [];
        for ($dy = -2; $dy <= 2; $dy++) {
            for ($dx = -2; $dx <= 2; $dx++) {
                $features[($gx + $dx).','.(($gy + $dy))]
                    = (new WorldMap($this->store))->terrainAt($gx + $dx, $gy + $dy);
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
            'biome' => (new WorldMap($this->store))->terrainAt($gx, $gy),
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
                    'address' => mb_substr((string) ($input['address'] ?? ''), 0, 300)]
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
            'address' => mb_substr((string) ($input['address'] ?? ''), 0, 300),
            'ts' => time(),
        ];
        $this->store->kvSet('village_geo_reports', json_encode($reports));

        return $this->ok(['stored' => true]
            + ($relocate !== null ? ['relocate' => $relocate] : []));
    }

    /** Push this village's geo to the hub, at most every 5 minutes
     * unless the cell changed. Best-effort — never blocks atlas. */
    private function reportGeoToHub(string $slug, string $name, int $gx, int $gy, array $meta = []): void
    {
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
                'geo' => ['x' => $gx, 'y' => $gy], 'source' => 'atlas'] + $meta
        );
        // The hub may answer with a reseed assignment — adopt it as
        // this village's new atlas cell.
        $relocate = $resp['relocate'] ?? null;
        if (is_array($relocate)) {
            $rx = max(-12, min(12, (int) ($relocate['x'] ?? $gx)));
            $ry = max(-12, min(12, (int) ($relocate['y'] ?? $gy)));
            if ($rx !== $gx || $ry !== $gy) {
                $cfg = $this->villageConfig($slug);
                $cfg['geo_x'] = $rx;
                $cfg['geo_y'] = $ry;
                $this->store->kvSet('village_cfg_'.$slug, json_encode($cfg));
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
                'guild_count' => (int) ($rep['guild_count'] ?? 0),
                'address' => (string) ($rep['address'] ?? ''),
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
                'guild_count' => (int) ($info['guild_count'] ?? 0),
                'construction' => is_array($info['construction'] ?? null)
                    ? $info['construction'] : [],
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
     * Clear per-village explored maps/trade offers plus world-level
     * roads, positions and geo reports. Shared by [resetWorld] and
     * [reseedWorld]. Returns the kv keys that were cleared.
     *
     * @return array<int, string>
     */
    private function clearEphemeralWorldState(): array
    {
        $cleared = [];
        foreach ($this->store->villages() as $v) {
            $slug = (string) $v['slug'];
            foreach (['village_explored_', 'village_trade_',
                'village_news_', 'village_construct_'] as $prefix) {
                $key = $prefix.$slug;
                if ($this->store->kvGet($key) !== null) {
                    $this->store->kvSet($key, '');
                    $cleared[] = $key;
                }
            }
        }
        foreach (['world_roads', 'village_roads_remote',
            'village_positions', 'village_positions_remote',
            'village_geo_reports'] as $key) {
            if ($this->store->kvGet($key) !== null) {
                $this->store->kvSet($key, '');
                $cleared[] = $key;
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
    private function reseedWorld(string $method, array $input, ?array $actor): array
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
            $resp = $this->control->postRemoteJson(
                rtrim((string) $hub, '/').'/api/village/reseed', $input);

            return $resp !== []
                ? $this->ok($resp + ['hub' => true])
                : $this->error('Village hub unavailable', 502);
        }

        $seedOpt = $input['seed'] ?? null;
        $world = new WorldMap($this->store);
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

        $cleared = $this->clearEphemeralWorldState();
        foreach (['village_claims', 'village_world_remote'] as $key) {
            if ($this->store->kvGet($key) !== null) {
                $this->store->kvSet($key, '');
                $cleared[] = $key;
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

        // Spiral order from the origin: reseeded villages repopulate
        // the map as a compact growing spiral. Prefer the atlas's
        // 3-cell rural-ring spacing, relaxing only when the spiral
        // fragment is exhausted.
        $candidates = $this->spiralCells(14);

        $out = [];
        $taken = [];
        foreach ($slugs as $slug) {
            $cell = null;
            foreach ([3, 2, 1] as $gap) {
                foreach ($candidates as $c) {
                    $clear = true;
                    foreach ($taken as $t) {
                        if (max(abs($c[0] - $t[0]), abs($c[1] - $t[1])) < $gap) {
                            $clear = false;
                            break;
                        }
                    }
                    if ($clear) {
                        $cell = $c;
                        break;
                    }
                }
                if ($cell !== null) {
                    break;
                }
            }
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
    // water, shelter, coin, morale) tick lazily on read using elapsed
    // time; members spend coin on actions that boost them. Civic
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
            $construction = $this->trackConstruction($slug, $reported);
            // Only finished buildings earn production bonuses — a
            // building under construction is a construction site, not
            // yet part of the economy.
            $built = ['tavern'];
            foreach ($construction as $id => $c) {
                if ($c['done']) {
                    $built[] = $id;
                }
            }
            $state = $this->tickVitals($slug, $vid, $m, $built);
            $state['construction'] = $construction;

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

        $action = (string) ($input['action'] ?? '');
        $state = $this->vitalsState($slug);

        // Autopilot toggle — when on, each vitals tick auto-spends coin
        // on whichever need is lowest, so villages run themselves.
        if (array_key_exists('autopilot', $input)) {
            $state['autopilot'] = (bool) $input['autopilot'];
            $state['lastTick'] = time();
            $this->store->kvSet('village_vitals_'.$slug, json_encode($state));
            $this->broadcastVillageUpdate('vitals', ['village' => $slug]);

            return $this->ok(['vitals' => $state]);
        }

        $cost = 0.0;
        $fx = [];
        switch ($action) {
            case 'feast':
                $cost = 8;
                $fx = ['food' => 18, 'morale' => 8];
                break;
            case 'festival':
                $cost = 15;
                $fx = ['food' => 6, 'water' => 6, 'morale' => 15, 'coin' => 5];
                break;
            case 'granary':
                $cost = 12;
                $fx = ['food' => 25];
                break;
            case 'cottage':
                $cost = 14;
                $state['bonusShelter'] = ((int) ($state['bonusShelter'] ?? 0)) + 1;
                break;
            default:
                return $this->error('Unknown action.', 422);
        }

        if (((float) $state['coin']) < $cost) {
            return $this->error('Not enough coin.', 422);
        }
        $state['coin'] = round(((float) $state['coin']) - $cost, 2);
        foreach ($fx as $k => $v) {
            $state[$k] = min(100.0, ((float) ($state[$k] ?? 50)) + (float) $v);
        }
        $state['lastTick'] = time();
        $this->store->kvSet('village_vitals_'.$slug, json_encode($state));
        $this->broadcastVillageUpdate('vitals', ['village' => $slug]);

        return $this->ok(['vitals' => $state, 'action' => $action]);
    }

    /** Normalize a buildings param (csv string or list) to known ids. */
    private function vitalBuildings(mixed $raw): array
    {
        $list = is_array($raw) ? $raw : explode(',', (string) $raw);
        $known = ['tavern', 'smithy', 'mill', 'school', 'market', 'shop',
            'watchtower', 'chapel'];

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
        'chapel' => 2400,
    ];

    /** Display names for civic buildings in news items. */
    private const CIVIC_LABELS = [
        'smithy' => 'The Smithy', 'mill' => 'The Windmill',
        'school' => 'The Schoolhouse', 'market' => 'The Market',
        'shop' => 'The Shop', 'watchtower' => 'The Watchtower',
        'chapel' => 'The Chapel',
    ];

    /**
     * Track worker construction: the first time a building id appears
     * in the client's reported unlock set its start is recorded; it is
     * done once its duration elapses. Ids that disappear (member loss)
     * are forgotten. Returns id => {ready_at, done}.
     *
     * @param  array<int, string>  $reported
     * @return array<string, array{ready_at: int, done: bool}>
     */
    private function trackConstruction(string $slug, array $reported): array
    {
        $key = 'village_construct_'.$slug;
        $raw = $this->store->kvGet($key);
        $map = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        $now = time();
        foreach ($reported as $id) {
            if ($id === 'tavern' || isset($map[$id])) {
                continue;
            }
            $map[$id] = ['start' => $now];
        }
        foreach (array_keys($map) as $id) {
            if (! in_array($id, $reported, true)) {
                unset($map[$id]);
            }
        }
        $out = [];
        $completed = [];
        foreach ($map as $id => $rec) {
            $ready = (int) ($rec['start'] ?? $now)
                + (self::CONSTRUCTION_SECONDS[$id] ?? 900);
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
            $this->recordNews($slug, 'construction',
                (self::CIVIC_LABELS[$id] ?? $id).' is complete.');
        }

        return $out;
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
                'coin' => 20.0, 'morale' => 55.0, 'bonusShelter' => 0,
                'autopilot' => false, 'lastTick' => time(),
            ];
        }

        return $state;
    }

    /** Advance vitals by elapsed time and persist. Returns the state. */
    private function tickVitals(string $slug, int $vid, int $members, array $buildings): array
    {
        $state = $this->vitalsState($slug);
        $now = time();
        $last = (int) ($state['lastTick'] ?? $now);
        $hours = min(48.0, max(0.0, ($now - $last) / 3600.0));
        $state['lastTick'] = $now;
        if ($hours <= 0) {
            return $state;
        }

        $has = fn (string $b) => in_array($b, $buildings, true);
        // Per-hour flows (positive = gain).
        $foodRate = (0.4 + ($has('market') ? 1.4 : 0.0)
            + ($has('mill') ? 0.3 : 0.0)) - $members * 0.38;
        $waterRate = (0.9 + ($has('mill') ? 0.2 : 0.0)) - $members * 0.14;
        $capacity = 4 + min($members, 10) + (int) ($state['bonusShelter'] ?? 0);
        $shelterRate = $members > $capacity ? -1.6 : 0.6;
        $coinRate = (0.15 * $members
            + ($has('shop') ? 1.1 : 0.0)
            + ($has('market') ? 0.7 : 0.0)
            + ($has('chapel') ? 0.2 : 0.0)) - 0.35;
        // Morale drifts toward a target set by current needs.
        $target = 50.0
            + (((float) $state['food']) > 30 ? 12 : -15)
            + (((float) $state['water']) > 30 ? 12 : -15)
            + (((float) $state['shelter']) > 30 ? 10 : -12);
        $moraleRate = ((float) $state['morale'] - $target) / 12.0;

        foreach ([
            'food' => $foodRate, 'water' => $waterRate,
            'shelter' => $shelterRate, 'coin' => $coinRate,
        ] as $k => $r) {
            $state[$k] = round(min(100.0, max(0.0,
                ((float) ($state[$k] ?? 50)) + $r * $hours)), 2);
        }
        $state['morale'] = round(min(100.0, max(0.0,
            ((float) ($state['morale'] ?? 55)) - $moraleRate * $hours)), 2);

        // Autopilot: once per tick, spend coin on the neediest vital.
        // Picks the cheapest action that addresses the lowest stat.
        unset($state['autopilotAction']);
        if (! empty($state['autopilot']) && $hours >= 0.25) {
            $need = 'food';
            foreach (['water', 'shelter', 'morale'] as $k) {
                if (((float) $state[$k]) < ((float) $state[$need])) {
                    $need = $k;
                }
            }
            $coin = (float) $state['coin'];
            [$act, $cost, $fx] = match ($need) {
                'food' => $coin >= 12 ? ['granary', 12.0, ['food' => 25]]
                    : ($coin >= 8 ? ['feast', 8.0, ['food' => 18, 'morale' => 8]]
                        : ['', 0.0, []]),
                'water' => $coin >= 15 ? ['festival', 15.0,
                    ['food' => 6, 'water' => 6, 'morale' => 15, 'coin' => 5]]
                    : ($coin >= 8 ? ['feast', 8.0, ['food' => 18, 'morale' => 8]]
                        : ['', 0.0, []]),
                'shelter' => $coin >= 14 ? ['cottage', 14.0, []]
                    : ($coin >= 8 ? ['feast', 8.0, ['food' => 18, 'morale' => 8]]
                        : ['', 0.0, []]),
                default => ((float) $state['morale']) < 60
                    ? ($coin >= 15 ? ['festival', 15.0,
                        ['food' => 6, 'water' => 6, 'morale' => 15, 'coin' => 5]]
                        : ($coin >= 8 ? ['feast', 8.0,
                            ['food' => 18, 'morale' => 8]] : ['', 0.0, []]))
                    : ['', 0.0, []],
            };
            if ($act !== '') {
                $state['coin'] = round($coin - $cost, 2);
                foreach ($fx as $k => $v) {
                    $state[$k] = min(100.0, ((float) ($state[$k] ?? 50)) + (float) $v);
                }
                if ($act === 'cottage') {
                    $state['bonusShelter'] = ((int) ($state['bonusShelter'] ?? 0)) + 1;
                }
                $state['autopilotAction'] = $act;
            }
        }
        if (($state['autopilotAction'] ?? null) !== null) {
            $this->recordNews($slug, 'vitals',
                'Autopilot held a '.$state['autopilotAction']
                .' to ease the village\'s needs.');
        }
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
        $this->store->kvSet('village_vitals_'.$slug, json_encode($state));

        return $state;
    }

    /**
     * Control-plane proxy identity: the control app asserts who the
     * caller is (HMAC-verified upstream in NodeBridgeController); we
     * map them onto a node-local shadow user so village membership,
     * roles, and vitals actions work for dashboard users. Control
     * admins/superadmins become node admins — on The Village that
     * makes the control superadmin the mayor on join.
     *
     * @param  array{email?: string, name?: string, role?: string}|null  $claims
     * @return array{name: string, user_id: int|null, role: string, kind: string}|null
     */
    private function actorFromProxyClaims(?array $claims): ?array
    {
        if ($claims === null) {
            return null;
        }
        $email = strtolower(trim((string) ($claims['email'] ?? '')));
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        $privileged = in_array($claims['role'] ?? '', ['admin', 'superAdmin'], true);
        $user = $this->store->ensureProxyUser(
            $email,
            trim((string) ($claims['name'] ?? '')),
            $privileged
        );

        return [
            'name' => (string) ($claims['name'] ?? $email),
            'user_id' => $user['id'],
            'role' => $user['role'],
            'kind' => 'proxy',
        ];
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

            return $this->ok([
                'village' => $slug,
                'offers' => $this->tradeOffers($slug)['offers'] ?? [],
            ]);
        }
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }

        return $this->error('Use /trade/{id}/accept or /deny.', 405);
    }

    /** Mayor/elder decision on a trade offer; accept builds a road. */
    private function resolveTrade(string $method, int $id, string $decision,
        array $query, ?array $actor): array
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
        $list[$idx]['status'] = $accept ? 'accepted' : 'denied';
        $list[$idx]['decided_by'] = (int) $actor['user_id'];
        $list[$idx]['decided_at'] = time();
        $offers['offers'] = $list;
        $this->saveTradeOffers($slug, $offers);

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
        $this->broadcastVillageUpdate('trade', ['village' => $slug, 'offer' => $list[$idx]]);
        $other = (string) ($list[$idx]['name'] ?? 'a neighboring village');
        $this->recordNews($slug, 'trade', $accept
            ? "Trade established with $other — road builders are on the way."
            : "The trade offer from $other was declined.");

        return $this->ok(['offer' => $list[$idx], 'road' => $road]);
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
        // Progress derives from elapsed time: ~3 weeks to pave.
        foreach ($roads as &$r) {
            $r['progress'] = min(1.0, max(0.0,
                (time() - (int) ($r['ts'] ?? time())) / (21.0 * 86400)));
        }
        unset($r);

        return $roads;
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
        $road = [
            'a' => ['x' => $ax, 'y' => $ay],
            'b' => ['x' => $bx, 'y' => $by],
            'village' => mb_substr($village, 0, 80),
            'ts' => time(),
        ];
        $roads[] = $road;
        $this->store->kvSet('world_roads', json_encode(['roads' => $roads]));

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

    /** @return array{status: int, body: mixed} */
    private function ok(mixed $body, int $status = 200): array
    {
        return ['status' => $status, 'body' => $body];
    }

    /** @return array{status: int, body: array<string, string>} */
    private function error(string $message, int $status = 400): array
    {
        return ['status' => $status, 'body' => ['error' => $message]];
    }
}
