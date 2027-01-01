<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Api;

use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Content\ContentStore;
use TendrilMesh\Node\Realtime\ReverbBroadcaster;

/**
 * Organizations — the generic Guild primitive (Workstream O.1).
 *
 * Unions, clubs, co-ops, associations, regulatory bodies. Node-local;
 * `visibility` controls profile exposure and `roster_visibility`
 * controls member-list exposure — private member data never becomes
 * public because an org is public. The Village's game guilds remain
 * a separate consumer (village_guilds).
 *
 *   GET    /api/orgs                     directory (?kind, ?all=1 admin)
 *   GET    /api/orgs/mine                orgs the caller belongs to
 *   POST   /api/orgs                     create → founder membership
 *   GET    /api/orgs/{slug}              profile + my_role + counts
 *   PATCH  /api/orgs/{slug}              officer update
 *   GET    /api/orgs/{slug}/members      roster (visibility-gated)
 *   POST   /api/orgs/{slug}/join         join (open) or apply (approval)
 *   POST   /api/orgs/{slug}/leave        leave
 *   POST   /api/orgs/{slug}/members/{uid}/approve   officer: approve pending
 *   POST   /api/orgs/{slug}/members/{uid}/role      officer: set role
 *   POST   /api/orgs/{slug}/members/{uid}/remove    officer: remove member
 *   GET    /api/orgs/{slug}/commons      linked Digital Commons group
 *   POST   /api/orgs/{slug}/commons      officer: provision commons group
 *   POST   /api/orgs/{slug}/me           {role_label?, title?} self-update
 */
final class OrgsApi
{
    use ApiResponses;

    private const ROLES = ['founder', 'officer', 'steward', 'member'];

    private const KINDS = [
        'guild', 'union', 'club', 'cooperative', 'association',
        'professional', 'neighborhood', 'school', 'charity', 'other',
    ];

    private const VISIBILITIES = ['public', 'private'];

    private const JOIN_POLICIES = ['open', 'approval', 'invite'];

    private const ROSTER_VISIBILITIES = ['members', 'public'];

    public function __construct(
        private readonly ContentStore $store,
        private readonly ?ReverbBroadcaster $realtime = null,
        private readonly ?NodeConfig $config = null,
    ) {}

    /** @return array{status: int, body: mixed} */
    public function handle(string $method, string $path, array $query, array $input, ?array $actor): array
    {
        $rest = substr($path, strlen('/api/orgs'));
        $rest = $rest === '' ? '/' : $rest;

        if ($rest === '/' && $method === 'GET') {
            return $this->list($query, $actor);
        }
        if ($rest === '/' && $method === 'POST') {
            return $this->create($input, $actor);
        }
        if ($rest === '/mine' && $method === 'GET') {
            return $this->mine($actor);
        }
        if (preg_match('#^/([^/]+)(?:/(members|join|leave|commons|me|channel))?(?:/(\d+))?(?:/(approve|role|remove))?$#', $rest, $m) === 1) {
            $slug = rawurldecode($m[1]);
            $sub = $m[2] ?? '';
            $uid = isset($m[3]) && $m[3] !== '' ? (int) $m[3] : null;
            $action = $m[4] ?? '';

            if ($sub === 'members' && $uid !== null && $action !== '') {
                return $this->memberAction($slug, $action, $uid, $input, $actor);
            }

            return match (true) {
                $sub === '' => $this->show($method, $slug, $input, $actor),
                $sub === 'members' => $this->members($method, $slug, $actor),
                $sub === 'join' => $this->join($method, $slug, $actor),
                $sub === 'leave' => $this->leave($method, $slug, $actor),
                $sub === 'commons' => $this->commons($method, $slug, $input, $actor),
                $sub === 'me' => $this->me($method, $slug, $input, $actor),
                $sub === 'channel' => $this->channel($method, $slug, $actor),
                default => $this->error('Not found', 404),
            };
        }

        return $this->error('Not found', 404);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function requireUserId(?array $actor): ?int
    {
        $id = $actor['user_id'] ?? null;

        return $id === null ? null : (int) $id;
    }

    private function membership(array $org, ?array $actor): ?array
    {
        $userId = $this->requireUserId($actor);
        if ($userId === null) {
            return null;
        }

        return $this->store->orgMember((int) $org['id'], $userId);
    }

    /** founder/officer may govern; steward moderates content only. */
    private function isOfficer(array $org, ?array $actor): bool
    {
        if ($this->isAdmin($actor)) {
            return true;
        }
        $m = $this->membership($org, $actor);

        return in_array($m['role'] ?? '', ['founder', 'officer'], true);
    }

    private function orgOr404(string $slug): ?array
    {
        return $this->store->orgBySlug($slug);
    }

    /** Public callers only see public orgs; members/admins see all. */
    private function visibleOrg(string $slug, ?array $actor): ?array
    {
        $org = $this->orgOr404($slug);
        if ($org === null) {
            return null;
        }
        if (($org['visibility'] ?? 'private') === 'public'
            || $this->isAdmin($actor)
            || $this->membership($org, $actor) !== null) {
            return $org;
        }

        return null;
    }

    private function presentOrg(array $org, ?array $actor): array
    {
        $out = $org;
        $out['member_count'] = $this->store->orgMemberCount((int) $org['id']);
        $m = $this->membership($org, $actor);
        $out['my_role'] = $m['role'] ?? null;
        $out['my_role_label'] = $m['role_label'] ?? null;
        $out['my_title'] = $m['title'] ?? null;
        $out['my_status'] = $m['status'] ?? null;
        $out['can_officer'] = $this->isOfficer($org, $actor);
        unset($out['founded_by']);

        return $out;
    }

    private function presentMember(array $row, ?array $actor): array
    {
        $user = $this->store->findUser((int) $row['user_id']);

        return [
            'user_id' => (int) $row['user_id'],
            'name' => $user['name'] ?? null,
            'role' => $row['role'],
            'role_label' => $row['role_label'],
            'title' => $row['title'],
            'status' => $row['status'],
            'joined_at' => $row['joined_at'],
        ];
    }

    // ------------------------------------------------------------------
    // Endpoints
    // ------------------------------------------------------------------

    private function list(array $query, ?array $actor): array
    {
        $kind = isset($query['kind']) && is_string($query['kind']) ? $query['kind'] : null;
        $includePrivate = $this->isAdmin($actor)
            && isset($query['all']) && $query['all'] === '1';
        $orgs = array_map(
            fn (array $o) => $this->presentOrg($o, $actor),
            $this->store->orgsPage($kind, $includePrivate),
        );

        return $this->ok(['orgs' => $orgs]);
    }

    private function create(array $input, ?array $actor): array
    {
        $userId = $this->requireUserId($actor);
        if ($userId === null) {
            return $this->error('Unauthenticated', 401);
        }
        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 120) {
            return $this->error('name must be 1–120 characters', 422);
        }
        $slug = trim((string) ($input['slug'] ?? ''));
        if ($slug === '') {
            $slug = strtolower(trim((string) preg_replace('/[^a-zA-Z0-9]+/', '-', $name), '-'));
        }
        if ($slug === '' || $this->store->orgBySlug($slug) !== null) {
            return $this->error('slug is taken or invalid', 422);
        }
        $kind = (string) ($input['kind'] ?? 'guild');
        if (! in_array($kind, self::KINDS, true)) {
            return $this->error('kind must be one of: '.implode(', ', self::KINDS), 422);
        }
        $visibility = (string) ($input['visibility'] ?? 'private');
        if (! in_array($visibility, self::VISIBILITIES, true)) {
            return $this->error('visibility must be public or private', 422);
        }
        $joinPolicy = (string) ($input['join_policy'] ?? ($visibility === 'public' ? 'open' : 'approval'));
        if (! in_array($joinPolicy, self::JOIN_POLICIES, true)) {
            return $this->error('join_policy must be open, approval, or invite', 422);
        }
        $description = isset($input['description']) ? mb_substr(trim((string) $input['description']), 0, 2000) : null;
        $bylaws = isset($input['bylaws']) ? mb_substr(trim((string) $input['bylaws']), 0, 8000) : null;

        $id = $this->store->createOrg([
            'slug' => $slug,
            'name' => $name,
            'kind' => $kind,
            'visibility' => $visibility,
            'join_policy' => $joinPolicy,
            'description' => $description !== '' ? $description : null,
            'bylaws' => $bylaws !== '' ? $bylaws : null,
            'founded_by' => $userId,
        ]);
        $this->store->addOrgMember($id, $userId, 'founder');
        $this->broadcastOrg('org.created', $slug);

        return $this->ok(['org' => $this->presentOrg($this->store->orgById($id), $actor)], 201);
    }

    private function show(string $method, string $slug, array $input, ?array $actor): array
    {
        $org = $this->visibleOrg($slug, $actor);
        if ($org === null) {
            return $this->error('Organization not found', 404);
        }
        if ($method === 'GET') {
            return $this->ok(['org' => $this->presentOrg($org, $actor)]);
        }
        if ($method === 'PATCH') {
            return $this->update($org, $actor, $input);
        }

        return $this->methodNotAllowed();
    }

    private function methodNotAllowed(): array
    {
        return $this->error('Method not allowed', 405);
    }

    private function update(array $org, ?array $actor, array $input): array
    {
        if (! $this->isOfficer($org, $actor)) {
            return $this->error('Only officers may update the organization', 403);
        }
        $fields = [];
        foreach (['name', 'description', 'bylaws'] as $f) {
            if (isset($input[$f])) {
                $fields[$f] = mb_substr(trim((string) $input[$f]), 0, $f === 'bylaws' ? 8000 : 2000);
            }
        }
        if (isset($input['kind']) && in_array($input['kind'], self::KINDS, true)) {
            $fields['kind'] = $input['kind'];
        }
        if (isset($input['visibility']) && in_array($input['visibility'], self::VISIBILITIES, true)) {
            $fields['visibility'] = $input['visibility'];
        }
        if (isset($input['join_policy']) && in_array($input['join_policy'], self::JOIN_POLICIES, true)) {
            $fields['join_policy'] = $input['join_policy'];
        }
        if (isset($input['roster_visibility']) && in_array($input['roster_visibility'], self::ROSTER_VISIBILITIES, true)) {
            $fields['roster_visibility'] = $input['roster_visibility'];
        }
        $this->store->updateOrg((int) $org['id'], $fields);
        $this->broadcastOrg('org.updated', (string) $org['slug']);

        return $this->ok(['org' => $this->presentOrg($this->store->orgById((int) $org['id']), $actor)]);
    }

    /** GET /members — roster; gated by roster_visibility. */
    private function members(string $method, string $slug, ?array $actor): array
    {
        if ($method !== 'GET') {
            return $this->methodNotAllowed();
        }
        $org = $this->visibleOrg($slug, $actor);
        if ($org === null) {
            return $this->error('Organization not found', 404);
        }
        $vid = (int) $org['id'];
        $m = $this->membership($org, $actor);
        $rosterPublic = ($org['roster_visibility'] ?? 'members') === 'public';
        $officer = $this->isOfficer($org, $actor);
        if (! $rosterPublic && $m === null && ! $officer && ! $this->isAdmin($actor)) {
            return $this->error('Member roster is private', 403);
        }
        // Officers see pending applications too; everyone else only
        // active members.
        $rows = $officer || $this->isAdmin($actor)
            ? $this->store->orgMemberRows($vid)
            : $this->store->orgMembers($vid);
        $out = array_map(fn (array $r) => $this->presentMember($r, $actor), $rows);

        return $this->ok(['members' => $out, 'count' => count($out)]);
    }

    private function memberAction(string $slug, string $action, int $uid, array $input, ?array $actor): array
    {
        $org = $this->visibleOrg($slug, $actor);
        if ($org === null) {
            return $this->error('Organization not found', 404);
        }
        if (! $this->isOfficer($org, $actor)) {
            return $this->error('Only officers may manage members', 403);
        }
        $target = $this->store->orgMemberAnyStatus((int) $org['id'], $uid);
        if ($target === null) {
            return $this->error('Member not found', 404);
        }
        $oid = (int) $org['id'];

        $result = match ($action) {
            'approve' => $this->approveMember($oid, $uid, $actor),
            'role' => $this->setRole($org, $oid, $uid, $target, $input, $actor),
            'remove' => $this->removeMember($oid, $uid, $target, $actor),
            default => $this->error('Not found', 404),
        };
        if (($result['status'] ?? 500) < 400) {
            $this->broadcastOrg('org.member.'.$action, (string) $org['slug'],
                ['user_id' => $uid]);
        }

        return $result;
    }

    private function approveMember(int $oid, int $uid, ?array $actor): array
    {
        $this->store->setOrgMemberStatus($oid, $uid, 'active');
        $org = $this->store->orgById($oid);
        if ($org !== null) {
            $this->syncOrgChannel($oid, (string) $org['slug']);
        }

        return $this->ok(['member' => $this->store->orgMember($oid, $uid)]);
    }

    private function setRole(array $org, int $oid, int $uid, array $target, array $input, ?array $actor): array
    {
        $role = (string) ($input['role'] ?? '');
        if (! in_array($role, self::ROLES, true)) {
            return $this->error('role must be one of: '.implode(', ', self::ROLES), 422);
        }
        // Only the founder may grant/revoke founder or officer seats.
        $actorMember = $this->membership($org, $actor);
        $actorIsFounder = ($actorMember['role'] ?? null) === 'founder';
        if (in_array($role, ['founder', 'officer'], true) && ! $actorIsFounder && ! $this->isAdmin($actor)) {
            return $this->error('Only the founder may grant officer roles', 403);
        }
        if (($target['role'] ?? null) === 'founder' && ! $actorIsFounder && ! $this->isAdmin($actor)) {
            return $this->error('Only the founder may change the founder', 403);
        }
        $this->store->setOrgMemberRole($oid, $uid, $role,
            isset($input['role_label']) ? mb_substr((string) $input['role_label'], 0, 60) : null,
            isset($input['title']) ? mb_substr((string) $input['title'], 0, 120) : null);

        return $this->ok(['member' => $this->store->orgMember($oid, $uid)]);
    }

    private function removeMember(int $oid, int $uid, array $target, ?array $actor): array
    {
        if (($target['role'] ?? null) === 'founder') {
            return $this->error('The founder cannot be removed', 422);
        }
        $this->store->setOrgMemberStatus($oid, $uid, 'removed');
        $org = $this->store->orgById($oid);
        if ($org !== null) {
            $this->syncOrgChannel($oid, (string) $org['slug']);
        }

        return $this->ok(['removed' => true]);
    }

    private function join(string $method, string $slug, ?array $actor): array
    {
        if ($method !== 'POST') {
            return $this->methodNotAllowed();
        }
        $userId = $this->requireUserId($actor);
        if ($userId === null) {
            return $this->error('Unauthenticated', 401);
        }
        // Join bypasses profile visibility — a private org with an
        // approval/open policy must still be joinable; officers review
        // applications before membership (and thus visibility) is granted.
        $org = $this->orgOr404($slug);
        if ($org === null || ($org['status'] ?? 'active') !== 'active') {
            return $this->error('Organization not found', 404);
        }
        $oid = (int) $org['id'];
        if ($this->store->orgMember($oid, $userId) !== null) {
            return $this->error('Already a member', 409);
        }
        $policy = (string) ($org['join_policy'] ?? 'approval');
        if ($policy === 'invite') {
            return $this->error('This organization is invite-only', 403);
        }
        $status = $policy === 'open' ? 'active' : 'pending';
        $this->store->addOrgMember($oid, $userId, 'member');
        if ($status === 'pending') {
            $this->store->setOrgMemberStatus($oid, $userId, 'pending');
        }
        $this->syncOrgChannel($oid, (string) $org['slug']);
        $this->broadcastOrg('org.member.joined', (string) $org['slug'],
            ['user_id' => $userId, 'status' => $status]);

        return $this->ok([
            'member' => $status === 'active',
            'status' => $status,
        ], $status === 'active' ? 200 : 202);
    }

    private function leave(string $method, string $slug, ?array $actor): array
    {
        if ($method !== 'POST') {
            return $this->methodNotAllowed();
        }
        $userId = $this->requireUserId($actor);
        if ($userId === null) {
            return $this->error('Unauthenticated', 401);
        }
        $org = $this->visibleOrg($slug, $actor);
        if ($org === null) {
            return $this->error('Organization not found', 404);
        }
        $m = $this->store->orgMember((int) $org['id'], $userId);
        if ($m === null) {
            return $this->error('Not a member', 404);
        }
        if (($m['role'] ?? null) === 'founder') {
            return $this->error('The founder cannot leave — transfer or dissolve first', 422);
        }
        $this->store->setOrgMemberStatus((int) $org['id'], $userId, 'removed');
        $this->syncOrgChannel((int) $org['id'], (string) $org['slug']);
        $this->broadcastOrg('org.member.left', (string) $org['slug'],
            ['user_id' => $userId]);

        return $this->ok(['left' => true]);
    }

    /** Self-service profile fields: role_label + title. */
    private function me(string $method, string $slug, array $input, ?array $actor): array
    {
        if ($method !== 'POST') {
            return $this->methodNotAllowed();
        }
        $userId = $this->requireUserId($actor);
        if ($userId === null) {
            return $this->error('Unauthenticated', 401);
        }
        $org = $this->visibleOrg($slug, $actor);
        if ($org === null) {
            return $this->error('Organization not found', 404);
        }
        $m = $this->store->orgMember((int) $org['id'], $userId);
        if ($m === null) {
            return $this->error('Not a member', 404);
        }
        $this->store->setOrgMemberRole((int) $org['id'], $userId,
            (string) $m['role'],
            isset($input['role_label']) ? mb_substr((string) $input['role_label'], 0, 60) : $m['role_label'],
            isset($input['title']) ? mb_substr((string) $input['title'], 0, 120) : $m['title']);

        return $this->ok(['member' => $this->store->orgMember((int) $org['id'], $userId)]);
    }

    /** GET /mine — orgs the caller belongs to. */
    private function mine(?array $actor): array
    {
        $userId = $this->requireUserId($actor);
        if ($userId === null) {
            return $this->error('Unauthenticated', 401);
        }
        $orgs = [];
        foreach ($this->store->orgsForUser($userId) as $row) {
            $org = $this->store->orgById((int) $row['id']);
            if ($org !== null) {
                $orgs[] = $this->presentOrg($org, $actor);
            }
        }

        return $this->ok(['orgs' => $orgs]);
    }

    // ------------------------------------------------------------------
    // Digital Commons link (O.4 hook, minimal v1)
    // ------------------------------------------------------------------

    /**
     * Org channel (O.1): the org's roster-synced group conversation.
     * GET returns it if opened; POST find-or-creates it and reconciles
     * participants against the active roster. Active members only —
     * pending applicants get access when their membership activates.
     * Channels are never E2EE (roster changes would orphan wrapped
     * keys); private-org confidentiality rides on roster visibility.
     */
    private function channel(string $method, string $slug, ?array $actor): array
    {
        $userId = $this->requireUserId($actor);
        if ($userId === null) {
            return $this->error('Unauthenticated', 401);
        }
        $org = $this->visibleOrg($slug, $actor);
        if ($org === null) {
            return $this->error('Organization not found', 404);
        }
        if ($this->membership($org, $actor) === null) {
            return $this->error('Only active members may use the org channel', 403);
        }
        $oid = (int) $org['id'];

        if ($method === 'GET') {
            $channel = $this->store->orgChannelConversation($slug);

            return $this->ok(['channel' => $channel === null ? null : [
                'id' => (int) $channel['id'],
                'subject' => $channel['subject'] ?? null,
            ]]);
        }
        if ($method !== 'POST') {
            return $this->methodNotAllowed();
        }

        $existing = $this->store->orgChannelConversation($slug);
        $created = false;
        if ($existing === null) {
            $existing = $this->store->createConversation([
                'subject' => '# '.(string) $org['name'],
                'type' => 'org',
                'created_by' => $userId,
                'status' => 'active',
                'e2ee' => false,
                'org_slug' => $slug,
            ]);
            $created = true;
        }
        $this->syncOrgChannel($oid, $slug);
        $cid = (int) $existing['id'];
        if ($created) {
            $this->broadcastOrg('org.channel.opened', $slug,
                ['conversation_id' => $cid]);
        }

        return $this->ok([
            'channel' => [
                'id' => $cid,
                'subject' => $existing['subject'] ?? null,
            ],
        ], $created ? 201 : 200);
    }

    /**
     * Reconcile channel participants with the active roster — adds
     * new members, removes departed ones. Idempotent; called after
     * every membership mutation so the channel can never drift.
     */
    private function syncOrgChannel(int $orgId, string $slug): void
    {
        $channel = $this->store->orgChannelConversation($slug);
        if ($channel === null) {
            return;
        }
        $cid = (int) $channel['id'];
        $wanted = array_map('intval',
            array_column($this->store->orgMembers($orgId), 'user_id'));
        $have = array_map('intval',
            array_column($this->store->conversationParticipants($cid), 'user_id'));
        foreach (array_diff($wanted, $have) as $uid) {
            $this->store->addParticipant($cid, $uid);
        }
        foreach (array_diff($have, $wanted) as $uid) {
            $this->store->removeParticipant($cid, $uid);
        }
    }

    private function commons(string $method, string $slug, array $input, ?array $actor): array
    {
        $org = $this->visibleOrg($slug, $actor);
        if ($org === null) {
            return $this->error('Organization not found', 404);
        }
        $oid = (int) $org['id'];
        $group = $this->store->dcGroupByOrgId($oid);
        $member = $this->membership($org, $actor);

        if ($method === 'GET') {
            if ($group === null) {
                return $this->ok(['group' => null]);
            }
            $page = $this->store->dcResourcesPage(null, null, 100, 1, (string) $group['slug']);
            $resources = $page['data'] ?? [];
            // Public callers only see public-level resources.
            if ($member === null && ! $this->isAdmin($actor)) {
                $resources = array_values(array_filter(
                    $resources, fn ($r) => ($r['permission_level'] ?? 'public') === 'public'));
            }

            return $this->ok(['group' => $group, 'resources' => $resources]);
        }
        if ($method === 'POST') {
            if (! $this->isOfficer($org, $actor)) {
                return $this->error('Only officers may provision commons', 403);
            }
            if ($group !== null) {
                return $this->ok(['group' => $group], 200);
            }
            $gslug = $org['slug'];
            $gid = $this->store->createDcGroup([
                'slug' => $gslug,
                'name' => $org['name'].' Commons',
                'description' => $org['description'] ?? null,
            ], $this->requireUserId($actor));
            if ($gid === null) {
                return $this->error('Could not create commons group', 422);
            }
            $this->store->setDcGroupOrg($gid, $oid);
            $this->broadcastOrg('org.commons.linked', (string) $org['slug']);
            // Founders/officers become group members.
            foreach ($this->store->orgMembers($oid) as $om) {
                if (in_array($om['role'], ['founder', 'officer'], true)) {
                    $this->store->dcGroupJoin((string) $org['slug'], (int) $om['user_id']);
                }
            }

            return $this->ok(['group' => $this->store->dcGroupByOrgId($oid)], 201);
        }

        return $this->methodNotAllowed();
    }

    /**
     * Org mutations fan out on `orgs-updates.{domain}` so dashboard
     * widgets can refresh websocket-first (Workstream X.2). Kinds all
     * sit under the `org.` prefix for client-side matching.
     */
    private function broadcastOrg(string $kind, string $slug, array $data = []): void
    {
        if ($this->realtime === null) {
            return;
        }
        $domain = (string) ($this->config?->defaultSite ?? 'orgs');
        $this->realtime->broadcast('orgs.updated',
            ["orgs-updates.{$domain}"], $data + ['kind' => $kind, 'slug' => $slug]);
    }
}
