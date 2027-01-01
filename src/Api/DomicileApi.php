<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Api;

use TendrilMesh\Node\Content\ContentStore;
use TendrilMesh\Node\Site\SiteConfigStore;

/**
 * The Domicile — the user's space (Roadmap Workstream P).
 *
 * One aggregated, member-scoped bind channel for everything that
 * pertains to the signed-in user on this node. Each key resolves
 * through the owning API's own GET handler with the member's actor,
 * so visibility and shaping are identical to the direct endpoints —
 * the same rule as the studio bind channel (Workstream K.1). A
 * surface the node does not carry resolves to null (never an error),
 * so the client never mounts a view whose data cannot exist here.
 *
 *   GET    /api/domicile/bind?keys=profile,notifications,sessions,apps
 *   GET    /api/domicile/sessions          member's session tokens
 *   DELETE /api/domicile/sessions/{id}     revoke one session
 *
 * Keys (v1):
 *   profile          users row (via DashboardApi::profile shaping)
 *   sessions         session tokens + which one is current
 *   notifications    notification list + unread + preferences
 *   messages         conversation summary (top by recency)
 *   appointments     client appointments + intake (booking nodes)
 *   orders           own orders + subscriptions (store nodes)
 *   site_status      node-local website requests for this account
 *   village_standing village membership (hosting nodes only)
 *   social_summary   social profile counts (social-exposed nodes)
 *   apps             workspace accessibility map (dashboard/office)
 *
 * Node-local by design: Control enrichment of site_status is a later
 * addition (needs a Control-side per-account endpoint) and must never
 * be a runtime dependency — an unconfigured or unreachable Control
 * degrades to local data, never to an error.
 */
final class DomicileApi
{
    use ApiResponses;

    public function __construct(
        private readonly ContentStore $store,
        private readonly SiteConfigStore $sites,
        private readonly ?DashboardApi $dashboard = null,
        private readonly ?MessagingApi $messaging = null,
        private readonly ?BookingApi $booking = null,
        private readonly ?StorefrontApi $storefront = null,
        private readonly ?SocialApi $social = null,
        private readonly ?VillageApi $village = null,
    ) {}

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>|null  $actor
     * @return array{status: int, body: mixed}|null null when the path is not ours
     */
    public function handle(
        string $method,
        string $path,
        array $query,
        array $input,
        ?array $actor,
        ?string $authorization = null,
        ?string $host = null,
    ): ?array {
        if ($path !== '/api/domicile/bind' && ! str_starts_with($path, '/api/domicile/')) {
            return null;
        }
        if ($actor === null || ($actor['user_id'] ?? null) === null) {
            return $this->error('Authentication required', 401);
        }

        $rest = substr($path, strlen('/api/domicile/'));

        return match (true) {
            $rest === 'bind' => $this->bind($method, $query, $actor, $authorization, $host),
            $rest === 'sessions' && $method === 'GET' => $this->sessionsBody($actor, $authorization),
            $rest === 'sessions' => $this->error('Method not allowed', 405),
            preg_match('#^sessions/(\d+)$#', $rest, $m) === 1 && $method === 'DELETE' => $this->sessionRevoke($actor, (int) $m[1]),
            preg_match('#^sessions/(\d+)$#', $rest, $m) === 1 => $this->error('Method not allowed', 405),
            default => $this->error('Not found', 404),
        };
    }

    // ------------------------------------------------ bind channel

    /**
     * Resolve many member keys in one request. Per-key query overrides
     * use the `key_param` convention (longest key first), exactly as
     * the studio channel does.
     *
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $actor
     * @return array{status: int, body: mixed}
     */
    private function bind(
        string $method,
        array $query,
        array $actor,
        ?string $authorization,
        ?string $host,
    ): array {
        if ($method !== 'GET') {
            return $this->error('Method not allowed', 405);
        }
        $keys = preg_split('/[\s,]+/', trim((string) ($query['keys'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $keys = array_values(array_unique($keys));
        if ($keys === []) {
            return $this->error('keys is required', 422);
        }

        // Split global params from per-key `key_param` overrides.
        $global = $query;
        unset($global['keys']);
        $byLength = $keys;
        usort($byLength, static fn ($a, $b) => strlen((string) $b) <=> strlen((string) $a));
        $overrides = array_fill_keys($keys, []);
        foreach ($global as $param => $value) {
            foreach ($byLength as $key) {
                $prefix = $key.'_';
                if (str_starts_with((string) $param, $prefix)) {
                    $overrides[$key][substr((string) $param, strlen($prefix))] = $value;
                    unset($global[$param]);

                    break;
                }
            }
        }

        $out = [];
        foreach ($keys as $key) {
            $out[$key] = match ($key) {
                'profile' => $this->profilePayload($actor),
                'sessions' => $this->sessionsBody($actor, $authorization)['body'] ?? null,
                'notifications' => $this->notificationsPayload($actor, $overrides['notifications']),
                'messages' => $this->messagesPayload($actor),
                'appointments' => $this->appointmentsPayload($actor, $host),
                'orders' => $this->ordersPayload($actor),
                'site_status' => $this->siteStatusPayload($actor),
                'village_standing' => $this->villageStandingPayload($actor, $host),
                'social_summary' => $this->socialSummaryPayload($actor),
                'apps' => $this->appsPayload($actor, $host),
                default => null,
            };
        }

        return $this->ok(['bind_data' => $out]);
    }

    // ------------------------------------------------ key providers

    /**
     * The member's own profile — DashboardApi::profile already shapes
     * the row (avatar url, permissions, badges), so reuse it rather
     * than re-deriving the shape here.
     *
     * @param  array<string, mixed>  $actor
     */
    private function profilePayload(array $actor): mixed
    {
        if ($this->dashboard === null) {
            return null;
        }
        $result = $this->dashboard->profile($actor);

        return $result['status'] === 200 ? $result['body'] : null;
    }

    /**
     * Session tokens with the bearer's own token flagged current.
     *
     * @param  array<string, mixed>  $actor
     * @param  array<string, mixed>  $overrides
     * @return array{status: int, body: mixed}
     */
    private function sessionsBody(array $actor, ?string $authorization): array
    {
        $current = null;
        if ($authorization !== null
            && preg_match('/^Bearer\s+(\S+)\s*$/i', $authorization, $m) === 1) {
            $current = $this->store->findTokenId($m[1]);
        }
        $sessions = $this->store->userSessionTokens((int) $actor['user_id']);
        foreach ($sessions as &$row) {
            $row['current'] = $current !== null && $row['id'] === $current;
        }
        unset($row);

        return $this->ok(['sessions' => $sessions]);
    }

    /**
     * @param  array<string, mixed>  $actor
     * @param  array<string, mixed>  $query
     */
    private function notificationsPayload(array $actor, array $query): mixed
    {
        if ($this->messaging === null) {
            return null;
        }
        $list = $this->messaging->handle(
            'GET', '/api/notifications', $query, [], $actor);
        if (($list['status'] ?? 0) !== 200) {
            return null;
        }
        $prefs = $this->messaging->handle(
            'GET', '/api/notification-preferences', [], [], $actor);
        $body = $list['body'];
        if (is_array($body) && ($prefs['status'] ?? 0) === 200 && is_array($prefs['body'])) {
            $body['preferences'] = $prefs['body']['preferences'] ?? new \stdClass;
        }

        return $body;
    }

    /**
     * @param  array<string, mixed>  $actor
     */
    private function messagesPayload(array $actor): mixed
    {
        if ($this->messaging === null) {
            return null;
        }
        $result = $this->messaging->handle(
            'GET', '/api/conversations', [], [], $actor);
        if (($result['status'] ?? 0) !== 200 || ! is_array($result['body'])) {
            return null;
        }
        $conversations = $result['body']['conversations']
            ?? $result['body']['data']
            ?? $result['body'];
        if (! is_array($conversations)) {
            return null;
        }
        // Most recent first, capped — this is a summary surface; the
        // full conversations live on the messaging view.
        usort($conversations, static function ($a, $b): int {
            $at = strtotime((string) ($a['last_message_at'] ?? ''));

            return strtotime((string) ($b['last_message_at'] ?? '')) <=> $at ?: 0;
        });

        return [
            'conversations' => array_slice($conversations, 0, 10),
            'total' => count($conversations),
        ];
    }

    /**
     * Client appointments + intake — only when the node actually
     * offers bookable services (empty catalog = absent surface, so
     * the client never mounts the view).
     *
     * @param  array<string, mixed>  $actor
     */
    private function appointmentsPayload(array $actor, ?string $host): mixed
    {
        if ($this->booking === null) {
            return null;
        }
        $services = $this->booking->handle(
            'GET', '/api/booking/services', [], [], null, [], $host);
        $list = is_array($services['body'] ?? null) ? $services['body'] : [];
        if ($list === []) {
            return null;
        }

        $mine = $this->booking->handle(
            'GET', '/api/booking/appointments/mine', [], [], $actor, [], $host);
        if (($mine['status'] ?? 0) !== 200) {
            return null;
        }
        $intake = $this->booking->handle(
            'GET', '/api/booking/intake/mine', [], [], $actor, [], $host);
        $appointments = is_array($mine['body']) ? $mine['body'] : [];

        return [
            'appointments' => $appointments,
            'intake' => ($intake['status'] ?? 0) === 200 && is_array($intake['body'])
                ? ($intake['body']['intake'] ?? null)
                : null,
        ];
    }

    /**
     * Own orders + subscriptions — only when the store carries a
     * catalog (same absent-surface rule as appointments).
     *
     * @param  array<string, mixed>  $actor
     */
    private function ordersPayload(array $actor): mixed
    {
        if ($this->storefront === null) {
            return null;
        }
        $catalog = $this->storefront->handle(
            'GET', '/api/store/catalog', [], [], null);
        $items = $catalog['body']['items'] ?? null;
        if (! is_array($items) || $items === []) {
            return null;
        }

        $orders = $this->storefront->handle(
            'GET', '/api/store/orders/mine', [], [], $actor);
        $subs = $this->storefront->handle(
            'GET', '/api/store/subscriptions/mine', [], [], $actor);

        return [
            'orders' => ($orders['status'] ?? 0) === 200 && is_array($orders['body'])
                ? ($orders['body']['orders'] ?? [])
                : [],
            'subscriptions' => ($subs['status'] ?? 0) === 200 && is_array($subs['body'])
                ? ($subs['body']['subscriptions'] ?? [])
                : [],
        ];
    }

    /**
     * Node-local site status: website requests filed under this
     * account's email. Control enrichment is deliberately not wired
     * (no Control-side per-account endpoint yet) — the state is
     * reported so the view can explain itself.
     *
     * @param  array<string, mixed>  $actor
     * @return array<string, mixed>
     */
    private function siteStatusPayload(array $actor): array
    {
        // Token actors don't carry the email — resolve it from the
        // user row (proxy actors may carry it inline).
        $email = (string) ($actor['email'] ?? '');
        if ($email === '') {
            $user = $this->store->findUser((int) $actor['user_id']);
            $email = (string) ($user['email'] ?? '');
        }
        $requests = $email !== ''
            ? $this->store->websiteRequestsByEmail($email)
            : [];

        $provisioned = [];
        foreach ($requests as $request) {
            $domain = $request['domain'] ?? null;
            if (is_string($domain) && $domain !== ''
                && ($request['status'] ?? '') === 'approved') {
                $provisioned[] = ['domain' => $domain];
            }
        }

        return [
            'requests' => $requests,
            'provisioned' => $provisioned,
            'control' => 'not_linked',
        ];
    }

    /**
     * Village standing — hosting nodes only. The check mirrors the
     * Kernel's opt-in (site-def `village: true` or the host toggle).
     *
     * @param  array<string, mixed>  $actor
     */
    private function villageStandingPayload(array $actor, ?string $host): mixed
    {
        if ($this->village === null) {
            return null;
        }
        $siteVillage = false;
        if ($host !== null) {
            try {
                $config = $this->sites->forDomain($host);
                $siteVillage = ($config['village'] ?? null) === true;
            } catch (\Throwable) {
                $siteVillage = false;
            }
        }
        // Site-def `village: true` enables the runtime (Workstream J)
        // and the hosting toggle gates the settlement standing itself.
        if (! $siteVillage || $this->village->isHosting() !== true) {
            return null;
        }

        $result = $this->village->handle(
            'GET', '/api/village/me', [], [], $actor, null, $host);

        return ($result['status'] ?? 0) === 200 ? ($result['body'] ?? null) : null;
    }

    /**
     * @param  array<string, mixed>  $actor
     */
    private function socialSummaryPayload(array $actor): mixed
    {
        if ($this->social === null) {
            return null;
        }
        $result = $this->social->handle(
            'GET', '/api/social/me', [], [], $actor, null);

        return ($result['status'] ?? 0) === 200 ? ($result['body'] ?? null) : null;
    }

    /**
     * Workspace accessibility map. Computed server-side from the site
     * definition + the member's role so the shell's app-switch row
     * only ever links to surfaces the member can actually use.
     *
     * @param  array<string, mixed>  $actor
     * @return array<string, array<string, mixed>>
     */
    private function appsPayload(array $actor, ?string $host): array
    {
        $hasDashboard = false;
        if ($host !== null) {
            try {
                $config = $this->sites->forDomain($host);
                $dashboard = $config['site']['dashboard'] ?? ($config['dashboard'] ?? null);
                $hasDashboard = is_array($dashboard) && $dashboard !== [];
            } catch (\Throwable) {
                $hasDashboard = false;
            }
        }
        $isAdmin = in_array($actor['role'] ?? '', ['admin', 'superAdmin'], true);

        return [
            'dashboard' => [
                'available' => $hasDashboard && $isAdmin,
                'href' => '/dashboard',
            ],
            'office' => [
                'available' => true,
                'href' => '/office',
            ],
            'site' => [
                'available' => true,
                'href' => '/',
            ],
        ];
    }

    // ------------------------------------------------ sessions surface

    /**
     * @param  array<string, mixed>  $actor
     */
    private function sessionRevoke(array $actor, int $id): array
    {
        $revoked = $this->store->revokeUserSessionToken(
            (int) $actor['user_id'], $id);
        if (! $revoked) {
            return $this->error('Session not found', 404);
        }

        return $this->ok(['revoked' => $id]);
    }
}
