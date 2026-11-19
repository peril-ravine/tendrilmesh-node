<?php

declare(strict_types=1);

namespace Trellis\Node\Api;

use Trellis\Node\Config\NodeConfig;
use Trellis\Node\Content\ContentStore;
use Trellis\Node\Realtime\ReverbBroadcaster;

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
    /**
     * Community post board kinds: feed, mutual aid, restorative circle.
     * `bulletin` is the global announcement board — community_id NULL.
     */
    private const POST_KINDS = ['post', 'help', 'give', 'circle', 'bulletin'];

    /** Kinds that must be scoped to a community. */
    private const COMMUNITY_KINDS = ['help', 'give', 'circle'];

    public function __construct(
        private readonly ContentStore $store,
        private readonly ?ReverbBroadcaster $realtime = null,
        private readonly ?NodeConfig $config = null,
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
        foreach ($posts as &$p) {
            $authorId = (int) ($p['author_user_id'] ?? 0);
            $cid = isset($p['community_id']) ? (int) $p['community_id'] : null;
            $isMayor = false;
            if ($cid !== null && $userId !== null) {
                if (! array_key_exists($cid, $mayorCache)) {
                    $m = $this->store->villageMembership($cid, $userId);
                    $mayorCache[$cid] = ($m['role'] ?? null) === 'mayor';
                }
                $isMayor = $mayorCache[$cid];
            }
            $p['can_delete'] = $userId !== null
                && ($authorId === $userId || $isAdmin || $isMayor);
            $p['can_edit'] = $userId !== null && $authorId === $userId;
            $p['can_report'] = $userId !== null && $authorId !== $userId;
            $p['can_moderate'] = $userId !== null && ($isAdmin || $isMayor);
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

    /** Resolve a Control proxy identity to its shadow user, same as VillageApi. */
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
