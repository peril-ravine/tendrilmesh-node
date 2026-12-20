<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Api;

use GuzzleHttp\Client;
use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Content\ContentStore;
use TendrilMesh\Node\Realtime\ReverbBroadcaster;
use TendrilMesh\Node\Reporting\ControlClient;
use TendrilMesh\Node\Site\SiteConfigStore;

/**
 * /api/social/* — the public social face of the village.
 *
 * Conventional social-media surface, no game mechanics: profiles,
 * friend graph (pending → accepted), a 3-degree-of-separation feed
 * (self + friends + friends-of-friends), directory search for
 * finding friends, onboarding, and topic communities — villages as
 * arbitrary shared-interest containers, not only geo settlements.
 *
 * Geo villages keep their world sim in VillageApi; this API treats
 * every `villages` row as a community container keyed by slug.
 */
final class SocialApi
{
    use ApiResponses;
    use ResolvesProxyActors;

    /**
     * Community post board kinds: feed, mutual aid, restorative circle.
     * `bulletin` is the global announcement board — community_id NULL.
     */
    private const POST_KINDS = ['post', 'help', 'give', 'circle', 'bulletin'];

    /** Kinds that must be scoped to a community. */
    private const COMMUNITY_KINDS = ['help', 'give', 'circle'];

    /** Bulletin categories (O.2) — `kind` stays 'bulletin'. */
    private const BULLETIN_CATEGORIES = [
        'announcements', 'needed', 'services', 'free_items', 'sales',
        'lost_found', 'events', 'housing', 'jobs', 'referrals',
        'alerts', 'governance', 'other',
    ];

    private const BULLETIN_STATUSES = [
        'draft', 'published', 'claimed', 'resolved', 'paused', 'expired', 'removed',
    ];

    private const CONTACT_PREFS = ['profile_link', 'message', 'none'];

    /** Categories where a viewer may claim the item/service. */
    private const CLAIMABLE = [
        'needed', 'services', 'free_items', 'sales',
        'lost_found', 'housing', 'jobs', 'referrals',
    ];

    public function __construct(
        private readonly ContentStore $store,
        private readonly ?ReverbBroadcaster $realtime = null,
        private readonly ?NodeConfig $config = null,
        private readonly ?ControlClient $control = null,
        private readonly ?SiteConfigStore $sites = null,
    ) {}

    /** Request host — set per handle() call for site-def lookups. */
    private ?string $requestHost = null;

    private ?Client $peerHttp = null;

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
        $rest = substr($path, strlen('/api/social/'));
        $userId = $actor['user_id'] ?? null;

        return match (true) {
            $rest === 'me' => $this->me($method, $userId),
            $rest === 'onboarding' => $this->onboarding($method, $input, $userId),
            $rest === 'profile' => $this->updateProfile($method, $input, $userId),
            $rest === 'directory' => $this->directory($method, $query, $userId),
            $rest === 'suggestions' => $this->suggestions($method, $userId),
            $rest === 'follows' => $this->follows($method, $query, $userId),
            $rest === 'feed' => $this->feed($method, $query, $userId),
            $rest === 'posts' => $this->posts($method, $input, $userId),
            // Bulletin board (Workstream O.2): node/org/community
            // classified surface on social_posts kind='bulletin'. Gated
            // independently via the `bulletin` site-def flag so generic
            // nodes get it without the full social graph.
            $rest === 'bulletin' => $this->bulletin($method, $input, $query, $userId),
            // Public capability probe for dashboard `requires` deps —
            // reachable only when the bulletin flag/social gate passes.
            $rest === 'bulletin/info' => $this->ok(['enabled' => true]),
            // Peer-facing federation feed (O.5) — public posts only,
            // served only when this node opted into federation.
            $rest === 'bulletin/federated' => $this->bulletinFederated($method),
            $rest === 'bulletin/hidden' => $this->bulletinHidden($method, $userId),
            preg_match('#^bulletin/(block|mute)/(\d+)$#', $rest, $m) === 1 => $this->bulletinBlockMute($method, $m[1], (int) $m[2], $userId),
            $rest === 'bulletin/admin/reports' => $this->bulletinAdminReports($method, $query, $userId),
            $rest === 'bulletin/admin/appeals' => $this->bulletinAdminAppeals($method, $userId),
            preg_match('#^bulletin/admin/reports/(\d+)/(resolve|reopen)$#', $rest, $m) === 1 => $this->bulletinAdminReportAction($method, (int) $m[1], $m[2], $userId),
            preg_match('#^bulletin/orgs/([a-z0-9-]+)$#', $rest, $m) === 1 => $this->bulletinOrg($method, $m[1], $query, $userId),
            preg_match('#^bulletin/(\d+)$#', $rest, $m) === 1 => $this->bulletinPost($method, (int) $m[1], $input, $userId),
            preg_match('#^bulletin/(\d+)/(claim|status|report|appeal)$#', $rest, $m) === 1 => $this->bulletinAction($method, (int) $m[1], $m[2], $input, $userId),
            preg_match('#^posts/(\d+)$#', $rest, $m) === 1 => $this->postById($method, (int) $m[1], $input, $userId),
            preg_match('#^posts/(\d+)/report$#', $rest, $m) === 1 => $this->reportPost($method, (int) $m[1], $input, $userId),
            preg_match('#^block/(\d+)$#', $rest, $m) === 1 => $this->blockUser($method, (int) $m[1], $userId),
            $rest === 'block' => $this->blocks($method, $userId),
            $rest === 'communities' => $this->communities($method, $input, $userId),
            preg_match('#^communities/([a-z0-9-]+)/(feed|join|leave)$#', $rest, $m) === 1 => $this->community($method, $m[1], $m[2], $input, $userId, $query),
            preg_match('#^communities/([a-z0-9-]+)/posts/(\d+)/resolve$#', $rest, $m) === 1 => $this->resolvePost($method, $m[1], (int) $m[2], $userId),
            preg_match('#^communities/([a-z0-9-]+)$#', $rest, $m) === 1 => $this->community($method, $m[1], '', $input, $userId, $query),
            preg_match('#^follow/(\d+)(?:/(accept))?$#', $rest, $m) === 1 => $this->followAction($method, (int) $m[1], $m[2] ?? '', $userId),
            preg_match('#^profile/(\d+)$#', $rest, $m) === 1 => $this->profile($method, (int) $m[1], $userId),
            $rest === 'admin/reports' => $this->adminReports($method, $query, $userId),
            preg_match('#^admin/reports/(\d+)/(resolve|reopen)$#', $rest, $m) === 1 => $this->adminReportAction($method, (int) $m[1], $m[2], $userId),
            default => null,
        };
    }

    // ------------------------------------------------------------------
    // Identity & onboarding
    // ------------------------------------------------------------------

    private function me(string $method, ?int $userId): ?array
    {
        if ($method !== 'GET') {
            return $this->error('Method not allowed', 405);
        }
        $user = $this->requireUser($userId);
        if ($user === null) {
            return $this->error('Unauthenticated', 401);
        }
        $friends = $this->store->friendIds($userId);

        return $this->ok([
            'user' => $this->store->publicUser($user),
            'onboarded' => (bool) ($user['preferences']['social_onboarded'] ?? false),
            'friend_count' => count($friends),
            'is_admin' => in_array($user['role'] ?? '', ['admin', 'superadmin'], true),
            'villages' => $this->store->userVillages($userId),
        ]);
    }

    /**
     * First-run social onboarding: optional bio + friend picks.
     * Marks the account onboarded so the flow doesn't reappear.
     */
    private function onboarding(string $method, array $input, ?int $userId): ?array
    {
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        $user = $this->requireUser($userId);
        if ($user === null) {
            return $this->error('Unauthenticated', 401);
        }
        $bio = $this->cleanBio($input['bio'] ?? null);
        if ($bio !== null) {
            $this->store->updateUser($userId, ['bio' => $bio]);
        }
        $requested = [];
        foreach ((array) ($input['follow_ids'] ?? []) as $fid) {
            $fid = (int) $fid;
            if ($fid > 0 && $fid !== $userId && $this->store->findUser($fid) !== null) {
                $edge = $this->store->socialFollowBetween($fid, $userId);
                if (($edge['status'] ?? null) === 'pending') {
                    // They already asked — accept instead of duplicating.
                    $this->store->acceptSocialFollow($fid, $userId);
                    $requested[] = ['user_id' => $fid, 'status' => 'friends'];
                } else {
                    $this->store->createSocialFollow($userId, $fid);
                    $requested[] = ['user_id' => $fid, 'status' => 'requested'];
                }
            }
        }
        $prefs = $user['preferences'] ?? [];
        $prefs['social_onboarded'] = true;
        $this->store->updateUser($userId, ['preferences' => json_encode($prefs)]);

        return $this->ok(['onboarded' => true, 'requests' => $requested]);
    }

    private function updateProfile(string $method, array $input, ?int $userId): ?array
    {
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        $user = $this->requireUser($userId);
        if ($user === null) {
            return $this->error('Unauthenticated', 401);
        }
        $bio = $this->cleanBio($input['bio'] ?? null);
        if ($bio === null && ! array_key_exists('bio', $input)) {
            return $this->error('Nothing to update', 422);
        }
        $this->store->updateUser($userId, ['bio' => $bio ?? '']);

        return $this->ok(['user' => $this->store->publicUser(
            $this->store->findUser($userId))]);
    }

    // ------------------------------------------------------------------
    // Discovery — directory search, suggestions, follows
    // ------------------------------------------------------------------

    private function directory(string $method, array $query, ?int $userId): ?array
    {
        if ($method !== 'GET') {
            return $this->error('Method not allowed', 405);
        }
        $user = $this->requireUser($userId);
        if ($user === null) {
            return $this->error('Unauthenticated', 401);
        }
        $q = trim((string) ($query['q'] ?? ''));
        if (mb_strlen($q) < 2) {
            return $this->ok(['users' => []]);
        }
        $users = $this->store->searchUsers($q, $userId, 20);
        $blocked = $this->store->blockedUserIds($userId);
        $out = [];
        foreach ($users as $u) {
            if (in_array((int) $u['id'], $blocked, true)) {
                continue;
            }
            $u['villages'] = $this->store->userVillages((int) $u['id']);
            $u['follow_status'] = $this->store->socialFollowStatus($userId, (int) $u['id']);
            $out[] = $u;
        }

        return $this->ok(['users' => $out]);
    }

    /** GET /api/social/block — users I have blocked. */
    private function blocks(string $method, ?int $userId): ?array
    {
        if ($method !== 'GET') {
            return $this->error('Method not allowed', 405);
        }
        $user = $this->requireUser($userId);
        if ($user === null) {
            return $this->error('Unauthenticated', 401);
        }
        $out = [];
        foreach ($this->store->blockedUserIds($userId) as $id) {
            $u = $this->store->findUser($id);
            if ($u !== null) {
                $out[] = $this->store->publicUser($u);
            }
        }

        return $this->ok(['blocked' => $out]);
    }

    /** Friend suggestions: people sharing a village, not yet connected. */
    private function suggestions(string $method, ?int $userId): ?array
    {
        if ($method !== 'GET') {
            return $this->error('Method not allowed', 405);
        }
        $user = $this->requireUser($userId);
        if ($user === null) {
            return $this->error('Unauthenticated', 401);
        }
        $out = [];
        $blocked = $this->store->blockedUserIds($userId);
        foreach ($this->store->villageCoMembers($userId) as $u) {
            if (in_array((int) $u['id'], $blocked, true)) {
                continue;
            }
            $status = $this->store->socialFollowStatus($userId, (int) $u['id']);
            if ($status !== null) {
                continue;
            }
            $out[] = $u + ['villages' => $this->store->userVillages((int) $u['id'])];
            if (count($out) >= 20) {
                break;
            }
        }

        return $this->ok(['suggestions' => $out]);
    }

    private function follows(string $method, array $query, ?int $userId): ?array
    {
        if ($method !== 'GET') {
            return $this->error('Method not allowed', 405);
        }
        $user = $this->requireUser($userId);
        if ($user === null) {
            return $this->error('Unauthenticated', 401);
        }
        $dir = ($query['dir'] ?? 'following') === 'followers' ? 'followers' : 'following';
        $status = in_array($query['status'] ?? '', ['pending', 'accepted'], true)
            ? $query['status'] : null;

        return $this->ok([
            'follows' => $this->store->socialFollows($userId, $dir, $status),
            'counts' => [
                'friends' => count($this->store->friendIds($userId)),
                'pending_out' => count($this->store->socialFollows($userId, 'following', 'pending')),
                'pending_in' => count($this->store->socialFollows($userId, 'followers', 'pending')),
            ],
        ]);
    }

    private function followAction(string $method, int $otherId, string $action, ?int $userId): ?array
    {
        $user = $this->requireUser($userId);
        if ($user === null) {
            return $this->error('Unauthenticated', 401);
        }
        if ($otherId === $userId || $this->store->findUser($otherId) === null) {
            return $this->error('User not found', 404);
        }
        if ($method === 'DELETE') {
            $this->store->removeSocialFollow($userId, $otherId);

            return $this->ok(['status' => null]);
        }
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        if ($action === 'accept') {
            // Only the followee can accept a pending request.
            $edge = $this->store->socialFollowBetween($otherId, $userId);
            if (($edge['status'] ?? null) !== 'pending') {
                return $this->error('No pending request from this user', 422);
            }
            $this->store->acceptSocialFollow($otherId, $userId);

            return $this->ok(['status' => 'friends']);
        }
        // Mutual pending requests become friends immediately.
        $reverse = $this->store->socialFollowBetween($otherId, $userId);
        if (($reverse['status'] ?? null) === 'pending') {
            $this->store->acceptSocialFollow($otherId, $userId);
            $this->store->acceptSocialFollow($userId, $otherId);

            return $this->ok(['status' => 'friends']);
        }
        $edge = $this->store->socialFollowBetween($userId, $otherId);
        if (($edge['status'] ?? null) === 'accepted') {
            return $this->ok(['status' => 'friends']);
        }
        $this->store->createSocialFollow($userId, $otherId);

        $this->broadcastUpdate('follow.changed', ['user_id' => $otherId]);

        return $this->ok(['status' => 'requested'], 201);
    }

    // ------------------------------------------------------------------
    // Profiles
    // ------------------------------------------------------------------

    private function profile(string $method, int $profileId, ?int $userId): ?array
    {
        if ($method !== 'GET') {
            return $this->error('Method not allowed', 405);
        }
        $target = $this->store->findUser($profileId);
        if ($target === null) {
            return $this->error('User not found', 404);
        }
        $me = $userId !== null ? $this->store->findUser($userId) : null;
        $friends = $this->store->friendIds($profileId);
        $villages = $this->store->userVillages($profileId);

        return $this->ok([
            'user' => $this->store->publicUser($target),
            'villages' => $villages,
            'friend_count' => count($friends),
            'posts' => $this->annotatePostPermissions(
                $this->store->socialPostsByAuthor($profileId, 20), $userId),
            'follow_status' => $me !== null
                ? $this->store->socialFollowStatus($userId, $profileId) : null,
            'is_self' => $me !== null && (int) $me['id'] === $profileId,
            'blocked' => $me !== null && $userId !== $profileId
                && $this->store->isUserBlocked($userId, $profileId),
        ]);
    }

    // ------------------------------------------------------------------
    // Feed & posts
    // ------------------------------------------------------------------

    /**
     * 3-degree feed: own posts + accepted friends + friends-of-friends.
     * Each post carries `degree` (0 self, 1 friend, 2 friend-of-friend).
     */
    private function feed(string $method, array $query, ?int $userId): ?array
    {
        if ($method !== 'GET') {
            return $this->error('Method not allowed', 405);
        }
        $user = $this->requireUser($userId);
        if ($user === null) {
            return $this->error('Unauthenticated', 401);
        }
        $limit = min(100, max(1, (int) ($query['limit'] ?? 50)));
        $friends = $this->store->friendIds($userId);
        $fof = $this->store->friendOfFriendIds($userId);
        $degree = [$userId => 0]
            + array_fill_keys($friends, 1)
            + array_fill_keys($fof, 2);
        $authors = array_keys($degree);
        // ?kind=post,bulletin etc. filters the board; default shows all
        // global kinds (post + bulletin).
        $kinds = null;
        $kindParam = $query['kind'] ?? null;
        if (is_string($kindParam) && $kindParam !== '') {
            $kinds = array_values(array_intersect(
                self::POST_KINDS,
                array_filter(array_map('trim', explode(',', $kindParam)))));
            if ($kinds === []) {
                return $this->error('Unknown kind', 422);
            }
        }
        $before = isset($query['before']) ? (int) $query['before'] : null;
        $blocked = $userId !== null ? $this->store->blockedUserIds($userId) : [];
        $posts = $this->store->socialPosts($authors, $limit, null, $kinds,
            $before, $blocked);
        foreach ($posts as &$p) {
            $p['degree'] = $degree[(int) $p['author_user_id']] ?? 2;
        }
        unset($p);
        $posts = $this->annotatePostPermissions($posts, $userId);

        return $this->ok([
            'posts' => $posts,
            'counts' => ['friends' => count($friends), 'reachable' => count($authors)],
        ]);
    }

    /**
     * Annotate posts with viewer-relative action flags so clients
     * don't re-derive permissions: `can_delete` (author, community
     * mayor, or node admin), `can_report` (non-author), `can_moderate`
     * (mayor/admin — circle resolve).
     *
     * @param  array<int, array<string, mixed>>  $posts
     * @return array<int, array<string, mixed>>
     */
    private function annotatePostPermissions(array $posts, ?int $userId): array
    {
        $user = $userId !== null ? $this->store->findUser($userId) : null;
        $isAdmin = $user !== null
            && in_array($user['role'] ?? '', ['admin', 'superadmin'], true);
        $mayorCache = [];
        $orgRoleCache = [];
        foreach ($posts as &$p) {
            $authorId = (int) ($p['author_user_id'] ?? 0);
            $cid = isset($p['community_id']) ? (int) $p['community_id'] : null;
            $oid = isset($p['org_id']) && $p['org_id'] !== null ? (int) $p['org_id'] : null;
            $isMayor = false;
            if ($cid !== null && $userId !== null) {
                if (! array_key_exists($cid, $mayorCache)) {
                    $m = $this->store->villageMembership($cid, $userId);
                    $mayorCache[$cid] = ($m['role'] ?? null) === 'mayor';
                }
                $isMayor = $mayorCache[$cid];
            }
            $isOrgOfficer = false;
            if ($oid !== null && $userId !== null) {
                if (! array_key_exists($oid, $orgRoleCache)) {
                    $m = $this->store->orgMember($oid, $userId);
                    $orgRoleCache[$oid] = in_array($m['role'] ?? '', ['founder', 'officer'], true);
                }
                $isOrgOfficer = $orgRoleCache[$oid];
            }
            $canModerate = $isAdmin || $isMayor || $isOrgOfficer;
            $p['can_delete'] = $userId !== null
                && ($authorId === $userId || $canModerate);
            $p['can_edit'] = $userId !== null && $authorId === $userId;
            $p['can_report'] = $userId !== null && $authorId !== $userId;
            $p['can_moderate'] = $userId !== null && $canModerate;
        }
        unset($p);

        return $posts;
    }

    private function posts(string $method, array $input, ?int $userId): ?array
    {
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        $user = $this->requireUser($userId);
        if ($user === null) {
            return $this->error('Unauthenticated', 401);
        }
        // Generous hourly cap per author — social posting shouldn't
        // be spammable.
        if ($this->store->countSocialPostsSince($userId, '-1 hour') >= 60) {
            return $this->error('Slow down — too many posts this hour', 429);
        }
        $body = trim((string) ($input['body'] ?? ''));
        if ($body === '' || mb_strlen($body) > 2000) {
            return $this->error('body must be 1–2000 characters', 422);
        }
        $kind = (string) ($input['kind'] ?? 'post');
        if (! in_array($kind, self::POST_KINDS, true)) {
            return $this->error('kind must be one of: '.implode(', ', self::POST_KINDS), 422);
        }
        $communityId = isset($input['community_id']) ? (int) $input['community_id'] : null;
        if ($communityId !== null) {
            $village = $this->store->villageById($communityId);
            if ($village === null) {
                return $this->error('Community not found', 404);
            }
            $membership = $this->store->villageMembership($communityId, $userId);
            if ($membership === null) {
                return $this->error('Only community members may post', 403);
            }
        } elseif (in_array($kind, self::COMMUNITY_KINDS, true)) {
            // Help & Give and Circle boards are community spaces.
            return $this->error('kind requires a community_id', 422);
        }
        $post = $this->store->createSocialPost($userId, $body, $communityId, $kind);
        if ($communityId !== null) {
            $post['community'] = [
                'id' => $communityId,
                'slug' => $village['slug'] ?? null,
                'name' => $village['name'] ?? null,
            ];
        }

        $this->broadcastUpdate('post.created', ['post_id' => $post['id'] ?? null]);

        return $this->ok(['post' => $post], 201);
    }

    // ------------------------------------------------------------------
    // Topic communities — villages as arbitrary shared-interest groups
    // ------------------------------------------------------------------

    private function communities(string $method, array $input, ?int $userId): ?array
    {
        if ($method === 'GET') {
            $communities = $this->store->topicCommunities();
            foreach ($communities as &$c) {
                $c['my_role'] = null;
                if ($userId !== null) {
                    $m = $this->store->villageMembership((int) $c['id'], $userId);
                    $c['my_role'] = $m['role'] ?? null;
                }
            }

            return $this->ok(['communities' => $communities]);
        }
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        $user = $this->requireUser($userId);
        if ($user === null) {
            return $this->error('Unauthenticated', 401);
        }
        $name = trim((string) ($input['name'] ?? ''));
        $description = trim((string) ($input['description'] ?? ''));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 80) {
            return $this->error('name must be 2–80 characters', 422);
        }
        if (mb_strlen($description) > 500) {
            return $this->error('description must be ≤500 characters', 422);
        }
        $slug = $this->slugify($name);
        if ($slug === '' || $this->store->villageBySlug($slug) !== null) {
            return $this->error('A community with that name already exists', 422);
        }
        $vid = $this->store->createVillage($slug, $name,
            $description !== '' ? $description : null, null, 'topic');
        $membership = $this->store->joinVillage($vid, $userId);
        $this->store->setMembershipRole((int) $membership['id'], 'mayor');

        return $this->ok(['community' => $this->store->villageById($vid)], 201);
    }

    private function community(string $method, string $slug, string $action,
        array $input, ?int $userId, array $query = []): ?array
    {
        $village = $this->store->villageBySlug($slug);
        if ($village === null) {
            return $this->error('Community not found', 404);
        }
        $vid = (int) $village['id'];
        $isTopic = ($village['kind'] ?? 'geo') === 'topic';

        if ($action === 'feed') {
            if ($method !== 'GET') {
                return $this->error('Method not allowed', 405);
            }
            $membership = $userId !== null
                ? $this->store->villageMembership($vid, $userId) : null;
            if ($membership === null) {
                return $this->error('Only community members may read the feed', 403);
            }
            // ?kind=post (default), help,give, or circle — comma list.
            $kinds = null;
            $kindParam = $query['kind'] ?? null;
            if (is_string($kindParam) && $kindParam !== '') {
                $kinds = array_values(array_intersect(
                    self::POST_KINDS,
                    array_filter(array_map('trim', explode(',', $kindParam)))));
                if ($kinds === []) {
                    return $this->error('Unknown kind', 422);
                }
            } else {
                $kinds = ['post'];
            }
            $before = isset($query['before']) ? (int) $query['before'] : null;
            $blocked = $userId !== null ? $this->store->blockedUserIds($userId) : [];
            $posts = $this->store->socialPosts([], 100, $vid, $kinds,
                $before, $blocked);
            foreach ($posts as &$p) {
                $p['degree'] = 0;
            }
            unset($p);
            $posts = $this->annotatePostPermissions($posts, $userId);

            return $this->ok(['posts' => $posts, 'community' => $village]);
        }
        if ($action === 'join' || $action === 'leave') {
            if ($method !== 'POST') {
                return $this->error('Method not allowed', 405);
            }
            if (! $isTopic) {
                // Geo villages keep their petition/vouch join flow.
                return $this->error(
                    'Join through the village page — membership here is by petition.', 422);
            }
            $user = $this->requireUser($userId);
            if ($user === null) {
                return $this->error('Unauthenticated', 401);
            }
            $membership = $this->store->villageMembership($vid, $userId);
            if ($action === 'leave') {
                if ($membership === null) {
                    return $this->error('Not a member', 422);
                }
                $this->store->removeVillageMembership((int) $membership['id']);
                $this->broadcastUpdate('community.left', ['community_id' => $vid]);

                return $this->ok(['member' => false]);
            }
            if ($membership !== null) {
                return $this->ok(['member' => true, 'role' => $membership['role']]);
            }
            $membership = $this->store->joinVillage($vid, $userId);
            // Topic communities have no petition/vouch ladder — joining is
            // direct, at denizen rank (full member for social purposes).
            $this->store->setMembershipRole((int) $membership['id'], 'denizen');
            $this->broadcastUpdate('community.joined', ['community_id' => $vid]);

            return $this->ok(['member' => true, 'role' => 'denizen'], 201);
        }
        if ($method === 'GET' && $action === '') {
            $members = $this->store->villageMembers($vid);
            foreach ($members as &$m) {
                $m['user'] = $this->store->publicUser(
                    $this->store->findUser((int) $m['user_id']) ?? []);
            }
            $myMembership = $userId !== null
                ? $this->store->villageMembership($vid, $userId) : null;

            return $this->ok([
                'community' => $village,
                'members' => $members,
                'my_role' => $myMembership['role'] ?? null,
            ]);
        }

        return $this->error('Method not allowed', 405);
    }

    /**
     * Circle facilitator action: community mayors (and node admins)
     * resolve or reopen a peace-circle post.
     */
    private function resolvePost(string $method, string $slug, int $postId,
        ?int $userId): ?array
    {
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        $village = $this->store->villageBySlug($slug);
        if ($village === null) {
            return $this->error('Community not found', 404);
        }
        $vid = (int) $village['id'];
        $post = $this->store->socialPostById($postId);
        if ($post === null || (int) ($post['community_id'] ?? 0) !== $vid) {
            return $this->error('Post not found', 404);
        }
        if (($post['kind'] ?? 'post') !== 'circle') {
            return $this->error('Only circle posts can be resolved', 422);
        }
        // Facilitator = community mayor; node admins may also act.
        $user = $this->requireUser($userId);
        if ($user === null) {
            return $this->error('Unauthenticated', 401);
        }
        $membership = $this->store->villageMembership($vid, $userId);
        $isMayor = ($membership['role'] ?? null) === 'mayor';
        $isAdmin = in_array($user['role'] ?? '', ['admin', 'superadmin'], true);
        if (! $isMayor && ! $isAdmin) {
            return $this->error('Only circle facilitators may resolve posts', 403);
        }
        $resolved = $post['resolved_at'] ?? null;
        $this->store->setSocialPostResolved($postId,
            $resolved === null ? date('c') : null);

        return $this->ok(['post' => $this->store->socialPostById($postId)]);
    }

    // ------------------------------------------------------------------
    // Bulletin board (Workstream O.2) — classified/community posting on
    // social_posts kind='bulletin'. Node board, org boards, and
    // community boards share the same lifecycle.
    // ------------------------------------------------------------------

    /** GET/POST /api/social/bulletin — the node-wide board. */
    private function bulletin(string $method, array $input, array $query, ?int $userId): ?array
    {
        if ($method === 'GET') {
            $user = $this->requireUser($userId);
            if ($user === null) {
                return $this->error('Unauthenticated', 401);
            }
            // Opportunistic housekeeping — expiry sweep + retention
            // purge; cheap UPDATE/DELETE, keeps stored state honest
            // between decay runs.
            $this->store->expireBulletinPosts();
            $this->store->purgeBulletinPosts();
            $opts = $this->bulletinQueryOpts($query);
            $opts['exclude'] = array_merge(
                $this->store->blockedUserIds($userId),
                $this->store->mutedUserIds($userId));
            // ?mine=1 → the caller's own posts in every status (drafts
            // included) for their "my posts" view.
            if (in_array($query['mine'] ?? '', ['1', 'true'], true)) {
                $opts['statuses'] = self::BULLETIN_STATUSES;
                $opts['author_id'] = $userId;
                unset($opts['exclude']);
            }
            $posts = $this->store->bulletinPosts(null, null, true, $opts);
            $posts = $this->annotateBulletin($posts, $userId);
            // Federation (O.5): merge peer public posts unless the
            // caller opted out — peer fetches pass federated=0 so
            // they never recurse.
            if (($query['federated'] ?? '1') !== '0'
                && ! isset($opts['author_id'])
                && $this->bulletinFederationEnabled()) {
                $posts = array_merge($posts,
                    $this->remoteBulletinPosts($opts));
                usort($posts, fn ($a, $b) => strcmp((string) ($b['created_at'] ?? ''),
                    (string) ($a['created_at'] ?? '')));
                $posts = array_slice($posts, 0, 100);
            }

            return $this->ok([
                'posts' => $posts,
                'categories' => self::BULLETIN_CATEGORIES,
            ]);
        }
        if ($method === 'POST') {
            return $this->createBulletinPost($input, $userId);
        }

        return $this->error('Method not allowed', 405);
    }

    /**
     * Federation opt-in (O.5): `bulletin_federation: true` on the
     * site-def. Gates both directions — this node only merges peer
     * posts and only serves its own feed to peers when enabled.
     */
    private function bulletinFederationEnabled(): bool
    {
        if ($this->sites === null || $this->requestHost === null) {
            return false;
        }
        try {
            $config = $this->sites->forDomain($this->requestHost);
        } catch (\Throwable) {
            return false;
        }

        return ($config['bulletin_federation'] ?? null) === true;
    }

    /**
     * GET /api/social/bulletin/federated — the peer-facing feed.
     * Public, unauthenticated, and strictly node-wide public posts:
     * no org/community scopes, no members audience, live statuses
     * only. 404s unless this node opted into federation.
     */
    private function bulletinFederated(string $method): ?array
    {
        if ($method !== 'GET') {
            return $this->error('Method not allowed', 405);
        }
        if (! $this->bulletinFederationEnabled()) {
            return $this->error('Not found', 404);
        }
        $this->store->expireBulletinPosts();
        $this->store->purgeBulletinPosts();
        $posts = $this->store->bulletinPosts(null, null, true, [
            'statuses' => ['published', 'claimed'],
            'federation' => true,
            'limit' => 50,
        ]);
        // Strip viewer-relative fields — peers get display data only.
        $out = array_map(fn (array $p) => [
            'id' => $p['id'],
            'kind' => 'bulletin',
            'body' => $p['body'] ?? '',
            'category' => $p['category'] ?? 'other',
            'location_text' => $p['location_text'] ?? null,
            'starts_at' => $p['starts_at'] ?? null,
            'expires_at' => $p['expires_at'] ?? null,
            'contact_pref' => $p['contact_pref'] ?? null,
            'status' => $p['status'] ?? 'published',
            'created_at' => $p['created_at'] ?? null,
            'author' => $p['author'] ?? null,
        ], $posts);

        return $this->ok([
            'posts' => $out,
            'categories' => self::BULLETIN_CATEGORIES,
            'node' => $this->config->displayName ?? null,
        ]);
    }

    /**
     * Merge bulletin posts from peer nodes (market federation
     * pattern): fetch each peer's public `/bulletin/federated` feed,
     * namespace ids so local mutation routes can never hit a peer's
     * row, tag `origin`/`origin_url`, cache ~60s. Category/text
     * filters apply to remote rows too so `?category=` stays honest.
     *
     * @param  array<string, mixed>  $opts  local query opts (category/q)
     * @return array<int, array<string, mixed>>
     */
    private function remoteBulletinPosts(array $opts = []): array
    {
        if ($this->config === null) {
            return [];
        }
        $cacheKey = 'bulletin_federated_'.($this->config->displayName ?? 'node');
        $raw = $this->store->kvGet($cacheKey);
        $cached = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        if (is_array($cached) && time() - (int) ($cached['ts'] ?? 0) < 60) {
            return $this->filterRemoteBulletin(
                is_array($cached['remote'] ?? null) ? $cached['remote'] : [],
                $opts);
        }

        $self = rtrim((string) $this->config->address, '/');
        $selfPort = (int) (parse_url($self, PHP_URL_PORT) ?: $this->config->port);
        $remote = [];
        foreach (array_slice($this->federationPeers(), 0, 6) as $peer) {
            $address = $peer['address'];
            // Skip self — exact address AND port (localhost/127.0.0.1
            // aliases would otherwise fetch our own feed).
            $peerPort = (int) (parse_url($address, PHP_URL_PORT) ?: 0);
            if (rtrim($address, '/') === $self
                || ($peerPort !== 0 && $peerPort === $selfPort)) {
                continue;
            }
            $origin = (string) ($peer['name']
                ?? parse_url($address, PHP_URL_HOST) ?? 'peer');
            $data = $this->fetchPeerJson($address.'/api/social/bulletin/federated');
            foreach (is_array($data['posts'] ?? null) ? $data['posts'] : [] as $p) {
                if (! is_array($p)) {
                    continue;
                }
                // Remote ids collide with local ones — namespace them
                // so claim/status/report routes can never hit a peer.
                $p['id'] = 'remote:'.$origin.':'.($p['id'] ?? '?');
                $p['origin'] = $origin;
                $p['origin_url'] = $address;
                $p['effective_status'] = 'published';
                $remote[] = $p;
            }
        }
        $remote = array_slice($remote, 0, 200);
        $this->store->kvSet($cacheKey,
            json_encode(['ts' => time(), 'remote' => $remote]));

        return $this->filterRemoteBulletin($remote, $opts);
    }

    /**
     * Federation peer candidates (O.5): mesh-known peers + configured
     * seeds are the primary source — Control's peer list is unioned
     * in when reachable but is never required. A node with no Control
     * at all still federates over the mesh plane.
     *
     * @return array<int, array{address: string, name: ?string}>
     */
    private function federationPeers(): array
    {
        $out = [];
        $seen = [];
        $add = function (string $address, ?string $name = null) use (&$out, &$seen): void {
            $address = rtrim(trim($address), '/');
            if ($address === '' || isset($seen[$address])) {
                return;
            }
            $seen[$address] = true;
            $out[] = ['address' => $address, 'name' => $name];
        };

        foreach ($this->store->peers() as $peer) {
            if ((int) ($peer['stale'] ?? 0) !== 0) {
                continue;
            }
            $address = $peer['address'] ?? null;
            if (is_string($address) && $address !== '') {
                $add($address, isset($peer['peer_id']) ? (string) $peer['peer_id'] : null);
            }
        }
        foreach ($this->config->meshSeeds ?? [] as $seed) {
            $add((string) $seed);
        }
        if ($this->control !== null) {
            foreach ($this->control->fetchPeers(false) as $peer) {
                $address = $peer['address'] ?? null;
                if (is_string($address) && $address !== '') {
                    $name = $peer['name'] ?? $peer['domain'] ?? $peer['display_name'] ?? null;
                    $add($address, is_string($name) ? $name : null);
                }
            }
        }

        return $out;
    }

    /**
     * GET a JSON document from a peer node. ControlClient doubles as
     * the peer-HTTP helper in production; when it is absent (tests,
     * stripped deployments) fetch directly so mesh-sourced federation
     * never depends on the Control plane.
     *
     * @return array<string, mixed>
     */
    private function fetchPeerJson(string $url): array
    {
        if ($this->control !== null) {
            return $this->control->fetchRemoteJson($url);
        }
        try {
            $response = $this->peerHttp()->get($url, ['timeout' => 4]);
            $body = json_decode((string) $response->getBody(), true);

            return is_array($body) ? $body : [];
        } catch (\Throwable) {
            return [];
        }
    }

    private function peerHttp(): Client
    {
        return $this->peerHttp ??= new Client;
    }

    /**
     * Apply the board's category/text filters to remote rows — the
     * local SQL already filtered its own posts, peers return unfiltered.
     *
     * @param  array<int, array<string, mixed>>  $posts
     * @param  array<string, mixed>  $opts
     * @return array<int, array<string, mixed>>
     */
    private function filterRemoteBulletin(array $posts, array $opts): array
    {
        $category = (string) ($opts['category'] ?? '');
        $q = mb_strtolower(trim((string) ($opts['q'] ?? '')));
        if ($category === '' && $q === '') {
            return $posts;
        }

        return array_values(array_filter($posts, function (array $p) use ($category, $q) {
            if ($category !== '' && ($p['category'] ?? '') !== $category) {
                return false;
            }
            if ($q !== '' && mb_strpos(mb_strtolower((string) ($p['body'] ?? '')), $q) === false) {
                return false;
            }

            return true;
        }));
    }

    /** GET /api/social/bulletin/orgs/{slug} — an organization's board. */
    private function bulletinOrg(string $method, string $slug, array $query, ?int $userId): ?array
    {
        if ($method !== 'GET') {
            return $this->error('Method not allowed', 405);
        }
        $user = $this->requireUser($userId);
        if ($user === null) {
            return $this->error('Unauthenticated', 401);
        }
        $org = $this->store->orgBySlug($slug);
        if ($org === null || ($org['status'] ?? 'active') !== 'active') {
            return $this->error('Organization not found', 404);
        }
        $oid = (int) $org['id'];
        $member = $this->store->orgMember($oid, $userId) !== null;
        $isAdmin = in_array($user['role'] ?? '', ['admin', 'superadmin'], true);
        // Private orgs' boards are member-only; public orgs show their
        // public-audience posts to any signed-in user.
        if (! $member && ! $isAdmin
            && ($org['visibility'] ?? 'private') !== 'public') {
            return $this->error('Organization not found', 404);
        }
        $this->store->expireBulletinPosts();
        $this->store->purgeBulletinPosts();
        $opts = $this->bulletinQueryOpts($query);
        $opts['exclude'] = array_merge(
            $this->store->blockedUserIds($userId),
            $this->store->mutedUserIds($userId));
        if (in_array($query['mine'] ?? '', ['1', 'true'], true)) {
            $opts['statuses'] = self::BULLETIN_STATUSES;
            $opts['author_id'] = $userId;
            unset($opts['exclude']);
        }
        $posts = $this->store->bulletinPosts($oid, null, $member || $isAdmin, $opts);
        $posts = $this->annotateBulletin($posts, $userId);
        $memberRow = $member ? $this->store->orgMember($oid, $userId) : null;

        return $this->ok([
            'posts' => $posts,
            'org' => ['slug' => $org['slug'], 'name' => $org['name']],
            'categories' => self::BULLETIN_CATEGORIES,
            'my_role' => $memberRow['role'] ?? null,
        ]);
    }

    /** PATCH/DELETE /api/social/bulletin/{id} — author edit/remove. */
    private function bulletinPost(string $method, int $postId, array $input, ?int $userId): ?array
    {
        $post = $this->store->socialPostById($postId);
        if ($post === null || ($post['kind'] ?? '') !== 'bulletin') {
            return $this->error('Post not found', 404);
        }
        $user = $this->requireUser($userId);
        if ($user === null) {
            return $this->error('Unauthenticated', 401);
        }
        if (! $this->bulletinVisible($post, $userId)) {
            return $this->error('Post not found', 404);
        }

        if ($method === 'DELETE') {
            $isAuthor = (int) ($post['author_user_id'] ?? 0) === $userId;
            if (! $isAuthor && ! $this->bulletinModerator($post, $userId)) {
                return $this->error('Not allowed', 403);
            }
            $this->store->deleteSocialPost($postId);
            $this->store->logModeration($postId, $userId, 'delete',
                $post['status'] ?? null, 'removed');
            $this->broadcastUpdate('post.deleted', ['post_id' => $postId]);

            return $this->ok(['deleted' => true]);
        }
        if ($method !== 'PATCH') {
            return $this->error('Method not allowed', 405);
        }
        if ((int) ($post['author_user_id'] ?? 0) !== $userId) {
            return $this->error('Only the author may edit a post', 403);
        }
        $fields = [];
        if (array_key_exists('body', $input)) {
            $body = trim((string) $input['body']);
            if ($body === '' || mb_strlen($body) > 2000) {
                return $this->error('body must be 1–2000 characters', 422);
            }
            $this->store->updateSocialPost($postId, $body);
        }
        foreach (['category', 'location_text', 'geo', 'contact_pref'] as $col) {
            if (array_key_exists($col, $input)) {
                $fields[$col] = match ($col) {
                    'category' => in_array($input[$col], self::BULLETIN_CATEGORIES, true)
                        ? $input[$col] : null,
                    'contact_pref' => $this->cleanContactPref($input[$col]),
                    default => mb_substr(trim((string) $input[$col]), 0, $col === 'location_text' ? 200 : 40),
                };
                if ($fields[$col] === null) {
                    return $this->error('category must be one of: '.implode(', ', self::BULLETIN_CATEGORIES), 422);
                }
            }
        }
        foreach (['starts_at', 'expires_at'] as $col) {
            if (array_key_exists($col, $input)) {
                $raw = trim((string) $input[$col]);
                if ($raw === '') {
                    $fields[$col] = null;

                    continue;
                }
                $ts = strtotime($raw);
                if ($ts === false || ($col === 'expires_at' && $ts <= time())) {
                    return $this->error("{$col} must be a valid future date/time", 422);
                }
                $fields[$col] = gmdate('Y-m-d H:i:s', $ts);
            }
        }
        $this->store->updateSocialPostFields($postId, $fields);
        $this->broadcastUpdate('post.updated', ['post_id' => $postId]);

        return $this->ok(['post' => $this->store->socialPostById($postId)]);
    }

    /** POST /api/social/bulletin/{id}/claim|status */
    private function bulletinAction(string $method, int $postId, string $action,
        array $input, ?int $userId): ?array
    {
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        $user = $this->requireUser($userId);
        if ($user === null) {
            return $this->error('Unauthenticated', 401);
        }
        $post = $this->store->socialPostById($postId);
        if ($post === null || ($post['kind'] ?? '') !== 'bulletin') {
            return $this->error('Post not found', 404);
        }
        if (! $this->bulletinVisible($post, $userId)) {
            return $this->error('Post not found', 404);
        }

        return match ($action) {
            'claim' => $this->claimBulletin($post, $userId),
            'report' => $this->reportBulletin($post, $input, $userId),
            'appeal' => $this->appealBulletin($post, $input, $userId),
            default => $this->setBulletinStatus($post, $input, $userId),
        };
    }

    private function claimBulletin(array $post, int $userId): ?array
    {
        if ((int) ($post['author_user_id'] ?? 0) === $userId) {
            return $this->error('You cannot claim your own post', 422);
        }
        if (! in_array($post['category'] ?? '', self::CLAIMABLE, true)) {
            return $this->error('This category cannot be claimed', 422);
        }
        if (($post['status'] ?? 'published') !== 'published') {
            return $this->error('Post is not open for claims', 422);
        }
        // Claim spam guard — claims are cheap but shouldn't be farmable.
        if ($this->store->countBulletinClaimsSince($userId, '-1 hour') >= 30) {
            return $this->error('Slow down — too many claims this hour', 429);
        }
        if (! $this->store->claimSocialPost((int) $post['id'], $userId)) {
            return $this->error('Post is not open for claims', 422);
        }
        $this->store->logModeration((int) $post['id'], $userId, 'claim',
            'published', 'claimed');
        $this->broadcastUpdate('post.updated', ['post_id' => $post['id']]);
        $fresh = $this->store->socialPostById((int) $post['id']);
        $claimer = $this->store->findUser($userId);
        $fresh['claimed_by_name'] = $claimer['name'] ?? null;

        return $this->ok(['post' => $fresh]);
    }

    /**
     * Lifecycle transitions. Author may publish/pause/resolve/reopen
     * their own post; org officers, community mayors, and node admins
     * may additionally remove or pause any post in their scope.
     */
    private function setBulletinStatus(array $post, array $input, int $userId): ?array
    {
        $target = (string) ($input['status'] ?? '');
        if (! in_array($target, self::BULLETIN_STATUSES, true)) {
            return $this->error('status must be one of: '.implode(', ', self::BULLETIN_STATUSES), 422);
        }
        $from = ContentStore::bulletinEffectiveStatus($post);
        $isAuthor = (int) ($post['author_user_id'] ?? 0) === $userId;
        $isMod = $this->bulletinModerator($post, $userId);
        if (! $isAuthor && ! $isMod) {
            return $this->error('Not allowed', 403);
        }
        $allowed = $this->bulletinTransitions($from, $isAuthor, $isMod);
        if (! in_array($target, $allowed, true)) {
            return $this->error("Cannot move post from {$from} to {$target}", 422);
        }
        $this->store->setSocialPostStatus((int) $post['id'], $target);
        $this->store->logModeration((int) $post['id'], $userId, 'status',
            $from, $target, isset($input['reason']) ? mb_substr((string) $input['reason'], 0, 300) : null);
        if ($target === 'resolved' || $target === 'published') {
            // Reopening/claim-release clears the claim pointer only when
            // returning to published.
            if ($target === 'published' && ($post['claimed_by'] ?? null) !== null) {
                $this->store->updateSocialPostFields((int) $post['id'],
                    ['claimed_by' => null, 'claimed_at' => null]);
            }
        }
        $this->broadcastUpdate('post.updated', ['post_id' => $post['id']]);

        return $this->ok(['post' => $this->store->socialPostById((int) $post['id'])]);
    }

    /** @return array<int, string> */
    private function bulletinTransitions(string $from, bool $isAuthor, bool $isMod): array
    {
        $moves = [
            'draft' => ['published'],
            'published' => ['paused', 'resolved'],
            'claimed' => ['resolved', 'published'],
            'paused' => ['published', 'resolved'],
            'resolved' => ['published'],
            'expired' => [],
            'removed' => [],
        ];
        if (! $isAuthor && ! $isMod) {
            return [];
        }
        $allowed = $moves[$from] ?? [];
        if ($isMod && ! in_array($from, ['removed', 'expired'], true)) {
            // Moderators can remove or pause from any live state.
            $allowed = array_values(array_unique(
                array_merge($allowed, ['removed', 'paused'])));
        }

        return $allowed;
    }

    /** Scope check: may this user see the post at all? */
    private function bulletinVisible(array $post, int $userId): bool
    {
        $cid = $post['community_id'] ?? null;
        if ($cid !== null) {
            $m = $this->store->villageMembership((int) $cid, $userId);
            if ($m === null && ! $this->isNodeAdmin($userId)) {
                return false;
            }
        }
        $oid = $post['org_id'] ?? null;
        if ($oid !== null) {
            if ($this->store->orgMember((int) $oid, $userId) !== null
                || $this->isNodeAdmin($userId)) {
                return true;
            }
            // Non-members only see public-audience posts on public orgs.
            $org = $this->store->orgById((int) $oid);

            return ($post['audience'] ?? 'public') === 'public'
                && ($org['visibility'] ?? 'private') === 'public';
        }

        return true;
    }

    /** Org officer / community mayor / node admin moderation rights. */
    private function bulletinModerator(array $post, int $userId): bool
    {
        if ($this->isNodeAdmin($userId)) {
            return true;
        }
        $oid = $post['org_id'] ?? null;
        if ($oid !== null) {
            $m = $this->store->orgMember((int) $oid, $userId);
            if (in_array($m['role'] ?? '', ['founder', 'officer'], true)) {
                return true;
            }
        }
        $cid = $post['community_id'] ?? null;
        if ($cid !== null) {
            $m = $this->store->villageMembership((int) $cid, $userId);
            if (($m['role'] ?? null) === 'mayor') {
                return true;
            }
        }

        return false;
    }

    private function isNodeAdmin(int $userId): bool
    {
        $user = $this->store->findUser($userId);

        return $user !== null
            && in_array($user['role'] ?? '', ['admin', 'superadmin'], true);
    }

    /**
     * POST /api/social/bulletin — create a classified post.
     * Scope: org slug, community_id, or node-wide (audience public).
     */
    private function createBulletinPost(array $input, ?int $userId): ?array
    {
        $user = $this->requireUser($userId);
        if ($user === null) {
            return $this->error('Unauthenticated', 401);
        }
        if ($this->store->countSocialPostsSince($userId, '-1 hour') >= 60) {
            return $this->error('Slow down — too many posts this hour', 429);
        }
        $body = trim((string) ($input['body'] ?? ''));
        if ($body === '' || mb_strlen($body) > 2000) {
            return $this->error('body must be 1–2000 characters', 422);
        }
        $category = (string) ($input['category'] ?? '');
        if (! in_array($category, self::BULLETIN_CATEGORIES, true)) {
            return $this->error('category must be one of: '.implode(', ', self::BULLETIN_CATEGORIES), 422);
        }

        // Scope resolution: org slug wins, then community, else node.
        $orgId = null;
        $communityId = null;
        $orgSlug = trim((string) ($input['org'] ?? ''));
        if ($orgSlug !== '') {
            $org = $this->store->orgBySlug($orgSlug);
            if ($org === null || ($org['status'] ?? 'active') !== 'active') {
                return $this->error('Organization not found', 404);
            }
            if ($this->store->orgMember((int) $org['id'], $userId) === null
                && ! $this->isNodeAdmin($userId)) {
                return $this->error('Only organization members may post to its board', 403);
            }
            $orgId = (int) $org['id'];
        } elseif (isset($input['community_id']) && (int) $input['community_id'] > 0) {
            $communityId = (int) $input['community_id'];
            $village = $this->store->villageById($communityId);
            if ($village === null) {
                return $this->error('Community not found', 404);
            }
            if ($this->store->villageMembership($communityId, $userId) === null
                && ! $this->isNodeAdmin($userId)) {
                return $this->error('Only community members may post', 403);
            }
        }

        $audience = (string) ($input['audience'] ?? 'public');
        if (! in_array($audience, ['public', 'members'], true)) {
            return $this->error('audience must be public or members', 422);
        }
        // 'members' audience only makes sense inside a scope.
        if ($audience === 'members' && $orgId === null && $communityId === null) {
            return $this->error('members audience requires an org or community scope', 422);
        }
        // Org posts default to members-only; node posts are always public.
        if ($orgId !== null && ! isset($input['audience'])) {
            $audience = 'members';
        }
        if ($communityId !== null) {
            $audience = 'members';
        }
        if ($orgId === null && $communityId === null) {
            $audience = 'public';
        }

        $status = (string) ($input['status'] ?? 'published');
        if (! in_array($status, ['draft', 'published'], true)) {
            return $this->error('status may only be draft or published at create', 422);
        }

        $fields = [
            'category' => $category,
            'org_id' => $orgId,
            'audience' => $audience,
            'status' => $status,
            'contact_pref' => $this->cleanContactPref($input['contact_pref'] ?? null),
        ];
        foreach (['location_text' => 200, 'geo' => 40] as $col => $max) {
            $raw = trim((string) ($input[$col] ?? ''));
            if ($raw !== '') {
                if ($col === 'geo' && ! preg_match('/^-?\d+(\.\d+)?,-?\d+(\.\d+)?$/', $raw)) {
                    return $this->error('geo must be "lat,lng"', 422);
                }
                $fields[$col] = mb_substr($raw, 0, $max);
            }
        }
        foreach (['starts_at', 'expires_at'] as $col) {
            $raw = trim((string) ($input[$col] ?? ''));
            if ($raw === '') {
                continue;
            }
            $ts = strtotime($raw);
            if ($ts === false) {
                return $this->error("{$col} must be a valid date/time", 422);
            }
            if ($col === 'expires_at' && $ts <= time()) {
                return $this->error('expires_at must be in the future', 422);
            }
            $fields[$col] = gmdate('Y-m-d H:i:s', $ts);
        }

        $post = $this->store->createSocialPost($userId, $body, $communityId, 'bulletin', $fields);
        $this->broadcastUpdate('post.created', ['post_id' => $post['id'] ?? null]);

        return $this->ok(['post' => $post], 201);
    }

    /** @return array<string, mixed> query → bulletinPosts opts */
    private function bulletinQueryOpts(array $query): array
    {
        $opts = [
            'limit' => min(100, max(1, (int) ($query['limit'] ?? 50))),
        ];
        $category = trim((string) ($query['category'] ?? ''));
        if ($category !== '') {
            $opts['category'] = $category;
        }
        $q = trim((string) ($query['q'] ?? ''));
        if ($q !== '') {
            $opts['q'] = mb_substr($q, 0, 120);
        }
        if (in_array($query['expiring'] ?? '', ['1', 'true'], true)) {
            $opts['expiring'] = true;
        }
        $before = isset($query['before']) ? (int) $query['before'] : null;
        if ($before !== null && $before > 0) {
            $opts['before'] = $before;
        }
        // Explicit status filter — restricted to live statuses unless
        // ?mine=1 (handled by caller widening to all).
        $status = trim((string) ($query['status'] ?? ''));
        if ($status !== '') {
            $wanted = array_values(array_intersect(
                self::BULLETIN_STATUSES,
                array_filter(array_map('trim', explode(',', $status)))));
            if ($wanted !== []) {
                $opts['statuses'] = $wanted;
            }
        }

        return $opts;
    }

    /**
     * Viewer-relative flags + org/community labels for board cards.
     *
     * @param  array<int, array<string, mixed>>  $posts
     * @return array<int, array<string, mixed>>
     */
    private function annotateBulletin(array $posts, ?int $userId): array
    {
        $posts = $this->annotatePostPermissions($posts, $userId);
        foreach ($posts as &$p) {
            $p['effective_status'] = ContentStore::bulletinEffectiveStatus($p);
            // org_name/org_slug (joined on org posts) give the node
            // board context for org-sourced listings.
            // claimed_by → resolve display name.
            if (($p['claimed_by'] ?? null) !== null) {
                $claimer = $this->store->findUser((int) $p['claimed_by']);
                $p['claimed_by_name'] = $claimer['name'] ?? null;
            }
        }
        unset($p);

        return $posts;
    }

    /** POST /bulletin/{id}/report — flag a bulletin post for review. */
    private function reportBulletin(array $post, array $input, int $userId): ?array
    {
        if ((int) ($post['author_user_id'] ?? 0) === $userId) {
            return $this->error('You cannot report your own post', 422);
        }
        $reason = trim((string) ($input['reason'] ?? ''));
        $this->store->reportSocialPost($userId, (int) $post['id'],
            $reason === '' ? null : mb_substr($reason, 0, 500));
        $this->store->logModeration((int) $post['id'], $userId, 'report_filed',
            null, null, $reason === '' ? null : mb_substr($reason, 0, 300));
        $this->notifyAdmins('bulletin.report', [
            'post_id' => (int) $post['id'],
            'reason' => $reason === '' ? null : mb_substr($reason, 0, 300),
        ]);

        return $this->ok(['reported' => true]);
    }

    /**
     * POST /bulletin/{id}/appeal — author appeals a removal/closure.
     * Logged for the admin appeals queue; does not change status.
     */
    private function appealBulletin(array $post, array $input, int $userId): ?array
    {
        if ((int) ($post['author_user_id'] ?? 0) !== $userId) {
            return $this->error('Only the author may appeal', 403);
        }
        $effective = ContentStore::bulletinEffectiveStatus($post);
        if (! in_array($effective, ['removed', 'resolved', 'expired'], true)) {
            return $this->error('Only removed, resolved, or expired posts can be appealed', 422);
        }
        // One open appeal per post — the log's latest entry decides.
        $log = $this->store->moderationLogForPost((int) $post['id'], 1);
        if (($log[0]['action'] ?? null) === 'appeal') {
            return $this->error('An appeal is already open for this post', 409);
        }
        $reason = trim((string) ($input['reason'] ?? ''));
        if ($reason === '') {
            return $this->error('Appeal reason is required', 422);
        }
        $this->store->logModeration((int) $post['id'], $userId, 'appeal',
            $effective, null, mb_substr($reason, 0, 500));
        $this->notifyAdmins('bulletin.appeal', [
            'post_id' => (int) $post['id'],
            'reason' => mb_substr($reason, 0, 300),
        ]);

        return $this->ok(['appealed' => true]);
    }

    /**
     * Fan a moderation-queue event out to node admins (O.3 deferred:
     * report/appeal notifications). Best-effort — a notification
     * failure must never break the moderation action itself.
     *
     * @param  array<string, mixed>  $data
     */
    private function notifyAdmins(string $type, array $data): void
    {
        try {
            foreach ($this->store->adminUserIds() as $adminId) {
                $this->store->createNotification($adminId, $type, $data);
            }
        } catch (\Throwable) {
            // Notification fan-out is advisory; the queue row + audit
            // log already carry the event.
        }
    }

    /** GET /bulletin/hidden — authors the caller has blocked or muted. */
    private function bulletinHidden(string $method, ?int $userId): ?array
    {
        if ($method !== 'GET') {
            return $this->error('Method not allowed', 405);
        }
        $user = $this->requireUser($userId);
        if ($user === null) {
            return $this->error('Unauthenticated', 401);
        }
        $blocked = [];
        foreach ($this->store->blockedUserIds($userId) as $id) {
            $u = $this->store->findUser($id);
            if ($u !== null) {
                $blocked[] = $this->store->publicUser($u) + ['relation' => 'blocked'];
            }
        }
        $muted = [];
        foreach ($this->store->mutedUserIds($userId) as $id) {
            $u = $this->store->findUser($id);
            if ($u !== null) {
                $muted[] = $this->store->publicUser($u) + ['relation' => 'muted'];
            }
        }

        return $this->ok(['hidden' => ['blocked' => $blocked, 'muted' => $muted]]);
    }

    /** POST/DELETE /bulletin/block/{uid} and /bulletin/mute/{uid}. */
    private function bulletinBlockMute(string $method, string $kind, int $targetId, ?int $userId): ?array
    {
        $user = $this->requireUser($userId);
        if ($user === null) {
            return $this->error('Unauthenticated', 401);
        }
        if ($targetId === $userId) {
            return $this->error('You cannot '.($kind === 'block' ? 'block' : 'mute').' yourself', 422);
        }
        if ($this->store->findUser($targetId) === null) {
            return $this->error('User not found', 404);
        }
        $active = false;
        if ($method === 'POST') {
            if ($kind === 'block') {
                $this->store->blockUser($userId, $targetId);
            } else {
                $this->store->muteUser($userId, $targetId);
            }
            $active = true;
        } elseif ($method === 'DELETE') {
            if ($kind === 'block') {
                $this->store->unblockUser($userId, $targetId);
            } else {
                $this->store->unmuteUser($userId, $targetId);
            }
        } else {
            return $this->error('Method not allowed', 405);
        }

        return $this->ok([$kind === 'block' ? 'blocked' : 'muted' => $active]);
    }

    /** GET /bulletin/admin/reports — bulletin-scoped report queue. */
    private function bulletinAdminReports(string $method, array $query, ?int $userId): ?array
    {
        if ($method !== 'GET') {
            return $this->error('Method not allowed', 405);
        }
        $admin = $this->requireAdmin($userId);
        if ($admin === null) {
            return $this->error('Unauthenticated', 401);
        }
        if ($admin === false) {
            return $this->error('Admin access required', 403);
        }
        $openOnly = ! in_array($query['all'] ?? '', ['1', 'true'], true);
        $reports = array_values(array_filter(
            $this->store->socialReportsForAdmin($openOnly),
            fn (array $r) => ($r['post_kind'] ?? null) === 'bulletin'));
        $open = 0;
        foreach ($reports as &$r) {
            $r['post_deleted'] = ($r['post_id'] ?? null) === null;
            $r['reviewed'] = ($r['reviewed_at'] ?? null) !== null;
            if (! $r['reviewed']) {
                $open++;
            }
        }
        unset($r);

        return $this->ok(['reports' => $reports, 'open_count' => $open]);
    }

    /** POST /bulletin/admin/reports/{id}/resolve|reopen — audited. */
    private function bulletinAdminReportAction(string $method, int $reportId, string $action,
        ?int $userId): ?array
    {
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        $admin = $this->requireAdmin($userId);
        if ($admin === null) {
            return $this->error('Unauthenticated', 401);
        }
        if ($admin === false) {
            return $this->error('Admin access required', 403);
        }
        $report = $this->store->findSocialReport($reportId);
        if ($report === null) {
            return $this->error('Report not found', 404);
        }
        $reported = $report['post_id'] !== null
            ? $this->store->socialPostById((int) $report['post_id']) : null;
        if (($reported['kind'] ?? null) !== 'bulletin') {
            return $this->error('Report not found', 404);
        }
        if ($action === 'resolve') {
            $this->store->resolveSocialReport($reportId);
        } else {
            $this->store->reopenSocialReport($reportId);
        }
        $this->store->logModeration((int) ($report['post_id'] ?? 0), $userId,
            $action === 'resolve' ? 'report_resolved' : 'report_reopened',
            null, null, 'report_id='.$reportId);
        // Close the loop for the author — their post was flagged and
        // a moderator resolved the report (O.3 report notifications).
        if ($action === 'resolve' && $reported !== null) {
            $authorId = (int) ($reported['author_user_id'] ?? 0);
            if ($authorId > 0) {
                try {
                    $this->store->createNotification($authorId, 'bulletin.report.resolved', [
                        'post_id' => (int) $report['post_id'],
                    ]);
                } catch (\Throwable) {
                    // advisory only
                }
            }
        }

        return $this->ok(['report_id' => $reportId, 'action' => $action]);
    }

    /** GET /bulletin/admin/appeals — open appeals on bulletin posts. */
    private function bulletinAdminAppeals(string $method, ?int $userId): ?array
    {
        if ($method !== 'GET') {
            return $this->error('Method not allowed', 405);
        }
        $admin = $this->requireAdmin($userId);
        if ($admin === null) {
            return $this->error('Unauthenticated', 401);
        }
        if ($admin === false) {
            return $this->error('Admin access required', 403);
        }

        return $this->ok(['appeals' => $this->store->moderationAppeals()]);
    }

    private function cleanContactPref(mixed $raw): string
    {
        $pref = is_string($raw) ? trim($raw) : '';

        return in_array($pref, self::CONTACT_PREFS, true) ? $pref : 'profile_link';
    }

    // ------------------------------------------------------------------
    // Admin moderation — report review queue
    // ------------------------------------------------------------------

    /**
     * Node admins only. Returns the user array, null when
     * unauthenticated, false when authenticated but not admin.
     *
     * @return array<string, mixed>|false|null
     */
    private function requireAdmin(?int $userId)
    {
        $user = $this->requireUser($userId);
        if ($user === null) {
            return null;
        }
        if (! in_array($user['role'] ?? '', ['admin', 'superadmin'], true)) {
            return false;
        }

        return $user;
    }

    /**
     * GET /api/social/admin/reports?all=1 — open report queue by default;
     * `all` includes reviewed items.
     */
    private function adminReports(string $method, array $query, ?int $userId): ?array
    {
        if ($method !== 'GET') {
            return $this->error('Method not allowed', 405);
        }
        $admin = $this->requireAdmin($userId);
        if ($admin === null) {
            return $this->error('Unauthenticated', 401);
        }
        if ($admin === false) {
            return $this->error('Admin access required', 403);
        }
        $openOnly = ! in_array($query['all'] ?? '', ['1', 'true'], true);
        $reports = $this->store->socialReportsForAdmin($openOnly);
        $open = 0;
        foreach ($reports as &$r) {
            $r['post_deleted'] = ($r['post_id'] ?? null) === null;
            $r['reviewed'] = ($r['reviewed_at'] ?? null) !== null;
            $r['date_label'] = $this->reportDateLabel((string) ($r['created_at'] ?? ''));
            $body = trim((string) ($r['post_body'] ?? ''));
            $r['post_excerpt'] = $body === '' ? ''
                : (mb_strlen($body) > 180 ? mb_substr($body, 0, 177).'…' : $body);
            if (! $r['reviewed']) {
                $open++;
            }
        }
        unset($r);

        return $this->ok([
            'reports' => $reports,
            'open_count' => $open,
        ]);
    }

    /** Human-friendly report timestamp for admin surfaces. */
    private function reportDateLabel(string $iso): string
    {
        $ts = strtotime($iso);
        if ($ts === false) {
            return $iso;
        }
        $diff = time() - $ts;
        if ($diff < 3600) {
            return max(1, (int) floor($diff / 60)).'m ago';
        }
        if ($diff < 86400) {
            return (int) floor($diff / 3600).'h ago';
        }
        if ($diff < 604800) {
            return (int) floor($diff / 86400).'d ago';
        }

        return date('M j, Y', $ts);
    }

    /** POST /api/social/admin/reports/{id}/resolve|reopen */
    private function adminReportAction(string $method, int $reportId, string $action,
        ?int $userId): ?array
    {
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        $admin = $this->requireAdmin($userId);
        if ($admin === null) {
            return $this->error('Unauthenticated', 401);
        }
        if ($admin === false) {
            return $this->error('Admin access required', 403);
        }
        if ($action === 'resolve') {
            $this->store->resolveSocialReport($reportId);
        } else {
            $this->store->reopenSocialReport($reportId);
        }

        return $this->ok(['report_id' => $reportId, 'action' => $action]);
    }

    private function requireUser(?int $userId): ?array
    {
        return $userId !== null ? $this->store->findUser($userId) : null;
    }

    private function cleanBio(mixed $raw): ?string
    {
        if (! is_string($raw)) {
            return null;
        }
        $bio = trim($raw);

        return mb_strlen($bio) > 500 ? mb_substr($bio, 0, 500) : $bio;
    }

    /**
     * DELETE /api/social/posts/{id} — the author, a community mayor,
     * or a node admin may remove a post.
     */
    private function postById(string $method, int $postId, array $input,
        ?int $userId): ?array
    {
        if ($method === 'PATCH') {
            return $this->editPost($postId, $input, $userId);
        }
        if ($method !== 'DELETE') {
            return $this->error('Method not allowed', 405);
        }
        $post = $this->store->socialPostById($postId);
        if ($post === null) {
            return $this->error('Post not found', 404);
        }
        $user = $this->requireUser($userId);
        if ($user === null) {
            return $this->error('Unauthenticated', 401);
        }
        $isAuthor = (int) ($post['author_user_id'] ?? 0) === $userId;
        $isAdmin = in_array($user['role'] ?? '', ['admin', 'superadmin'], true);
        $isMayor = false;
        $communityId = $post['community_id'] ?? null;
        if (! $isAuthor && ! $isAdmin && $communityId !== null) {
            $membership = $this->store->villageMembership((int) $communityId, $userId);
            $isMayor = ($membership['role'] ?? null) === 'mayor';
        }
        if (! $isAuthor && ! $isAdmin && ! $isMayor) {
            return $this->error('Not allowed', 403);
        }
        $this->store->deleteSocialPost($postId);
        $this->broadcastUpdate('post.deleted', ['post_id' => $postId]);

        return $this->ok(['deleted' => true]);
    }

    /** PATCH /api/social/posts/{id} — authors edit their own posts. */
    private function editPost(int $postId, array $input, ?int $userId): ?array
    {
        $post = $this->store->socialPostById($postId);
        if ($post === null) {
            return $this->error('Post not found', 404);
        }
        $user = $this->requireUser($userId);
        if ($user === null) {
            return $this->error('Unauthenticated', 401);
        }
        if ((int) ($post['author_user_id'] ?? 0) !== $userId) {
            return $this->error('Only the author may edit a post', 403);
        }
        $body = trim((string) ($input['body'] ?? ''));
        if ($body === '' || mb_strlen($body) > 2000) {
            return $this->error('body must be 1–2000 characters', 422);
        }
        $this->store->updateSocialPost($postId, $body);
        $this->broadcastUpdate('post.updated', ['post_id' => $postId]);

        return $this->ok(['post' => $this->store->socialPostById($postId)]);
    }

    /** POST /api/social/posts/{id}/report — flag a post for review. */
    private function reportPost(string $method, int $postId,
        array $input, ?int $userId): ?array
    {
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        $user = $this->requireUser($userId);
        if ($user === null) {
            return $this->error('Unauthenticated', 401);
        }
        $post = $this->store->socialPostById($postId);
        if ($post === null) {
            return $this->error('Post not found', 404);
        }
        if ((int) ($post['author_user_id'] ?? 0) === $userId) {
            return $this->error('You cannot report your own post', 422);
        }
        $reason = trim((string) ($input['reason'] ?? ''));
        $this->store->reportSocialPost($userId, $postId,
            $reason === '' ? null : mb_substr($reason, 0, 500));

        return $this->ok(['reported' => true]);
    }

    /**
     * POST/DELETE /api/social/block/{userId} — block hides the user's
     * posts from your feed and directory.
     */
    private function blockUser(string $method, int $blockedId, ?int $userId): ?array
    {
        $user = $this->requireUser($userId);
        if ($user === null) {
            return $this->error('Unauthenticated', 401);
        }
        if ($blockedId === $userId) {
            return $this->error('You cannot block yourself', 422);
        }
        if ($this->store->findUser($blockedId) === null) {
            return $this->error('User not found', 404);
        }
        if ($method === 'POST') {
            $this->store->blockUser($userId, $blockedId);
            $blocked = true;
        } elseif ($method === 'DELETE') {
            $this->store->unblockUser($userId, $blockedId);
            $blocked = false;
        } else {
            return $this->error('Method not allowed', 405);
        }

        return $this->ok(['blocked' => $blocked]);
    }

    private function slugify(string $name): string
    {
        $slug = strtolower(trim($name));
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';

        return trim($slug, '-');
    }

    /**
     * Ping the social-updates channel so open clients refresh feeds,
     * member lists, and chat badges without waiting for their poll.
     *
     * @param  array<string, mixed>  $data
     */
    private function broadcastUpdate(string $kind, array $data = []): void
    {
        if ($this->realtime === null) {
            return;
        }
        $domain = (string) ($this->config?->defaultSite ?? 'social');
        $this->realtime->broadcast('social.updated',
            ["social-updates.{$domain}"], $data + ['kind' => $kind]);
    }
}
