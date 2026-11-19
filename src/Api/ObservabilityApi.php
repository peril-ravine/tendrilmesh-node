<?php

declare(strict_types=1);

namespace Trellis\Node\Api;

use Trellis\Node\Config\NodeConfig;
use Trellis\Node\Content\ContentStore;

/**
 * Observability API for the dashboard widgets: server log viewer, traffic
 * analytics, and node monitor. All endpoints require the admin role.
 *
 * Data sources are the node's own request_log (HTTP traffic) and peers
 * tables (gossip-discovered nodes), plus self-reported node config.
 */
final class ObservabilityApi
{
    public function __construct(
        private readonly ContentStore $store,
        private readonly NodeConfig $config,
    ) {}

    /**
     * Handle an observability route.
     *
     * @param  array{name: string, user_id: int|null, role: string, kind: string}  $actor
     * @return array{status: int, body: mixed}|null null when the path is not ours
     */
    public function handle(string $method, string $path, array $query, array $actor): ?array
    {
        if (! $this->isAdmin($actor)) {
            return ['status' => 403, 'body' => ['error' => 'Admin access required']];
        }

        if ($method === 'GET' && $path === '/api/dashboard/logs') {
            $limit = (int) ($query['limit'] ?? 200);
            $level = isset($query['level']) ? (string) $query['level'] : null;
            $page = (int) ($query['page'] ?? 1);

            return ['status' => 200, 'body' => $this->store->recentRequestLogs($limit, $level, $page)];
        }

        if ($method === 'GET' && $path === '/api/admin/analytics/summary') {
            $days = (int) ($query['days'] ?? 7);
            $summary = $this->store->analyticsSummary($days);
            $summary['client_events'] = $this->store->analyticsEventCounts($days);

            return ['status' => 200, 'body' => $summary];
        }

        if ($method === 'GET' && $path === '/api/admin/analytics/pages') {
            return ['status' => 200, 'body' => ['pages' => $this->store->analyticsPages((int) ($query['days'] ?? 30))]];
        }

        if ($method === 'GET' && $path === '/api/admin/analytics/referrers') {
            return ['status' => 200, 'body' => ['referrers' => $this->store->analyticsReferrers((int) ($query['days'] ?? 30))]];
        }

        if ($method === 'GET' && $path === '/api/admin/nodes') {
            return ['status' => 200, 'body' => $this->nodes()];
        }

        if ($method === 'GET' && $path === '/api/admin/nodes/metrics/summary') {
            return ['status' => 200, 'body' => $this->metricsSummary()];
        }

        if ($method === 'GET' && $path === '/api/admin/nodes/topology') {
            return ['status' => 200, 'body' => $this->topology()];
        }

        if ($method === 'GET' && $path === '/api/admin/nodes/reputation-histogram') {
            return ['status' => 200, 'body' => $this->reputationHistogram()];
        }

        if ($method === 'GET' && preg_match('#^/api/admin/nodes/([^/]+)/metrics$#', $path, $m)) {
            return ['status' => 200, 'body' => $this->nodeMetrics(rawurldecode($m[1]))];
        }

        return null;
    }

    private function isAdmin(array $actor): bool
    {
        return ($actor['role'] ?? '') === 'admin' || ($actor['role'] ?? '') === 'superAdmin';
    }

    /** @return array{host: string, port: int, uptime_seconds: int} */
    private function selfAddress(): array
    {
        $host = (string) (parse_url($this->config->address, PHP_URL_HOST) ?: $this->config->address);
        $port = (int) (parse_url($this->config->address, PHP_URL_PORT) ?: $this->config->port);

        return ['host' => $host, 'port' => $port, 'uptime_seconds' => $this->uptimeSeconds()];
    }

    private function uptimeSeconds(): int
    {
        // php -S (and most PHP SAPIs) rebuild the app per request, so process
        // uptime isn't observable — approximate with time since first logged
        // request instead.
        $first = $this->store->oldestRequestAt();

        return $first !== null ? max(0, time() - $first) : 0;
    }

    /** @return array{self: array<string, mixed>, nodes: array<int, array<string, mixed>>} */
    private function nodes(): array
    {
        $selfAddr = $this->selfAddress();
        $nodes = [[
            'id' => $this->selfId(),
            'display_name' => $this->config->displayName,
            'address' => $selfAddr['host'],
            'port' => $selfAddr['port'],
            'access_level' => 'admin',
            'reputation_score' => null,
            'geographic_region' => $this->config->region,
            'status' => 'active',
            // Self has no peer-trust relationship — hide the toggle.
            'is_self' => true,
            'can_toggle' => false,
            'trusted' => false,
            'trust_label' => null,
            'display_trust_label' => null,
            'address_label' => $selfAddr['host'].':'.$selfAddr['port'],
            'source_label' => 'self',
            'trusted_peers_count' => null,
        ]];

        $trustedCount = 0;
        foreach ($this->store->peers() as $peer) {
            $addr = $this->parseAddress((string) ($peer['address'] ?? ''));
            $lastSeen = strtotime((string) $peer['last_seen']) ?: 0;
            $trustLevel = (float) ($peer['trust_level'] ?? 0);
            $trusted = $trustLevel > 0;
            $trustedCount += $trusted ? 1 : 0;
            $addressLabel = ($addr['host'] ?? '').':'.($addr['port'] ?? '');
            $nodes[] = [
                'id' => $peer['peer_id'],
                'peer_id' => $peer['peer_id'],
                'display_name' => $this->shortId((string) $peer['peer_id']),
                'address' => $addr['host'] ?? '',
                'port' => $addr['port'] ?? 0,
                'access_level' => 'standard',
                'reputation_score' => (float) $peer['reputation_score'],
                'trust_level' => $trustLevel,
                'trust_source' => $peer['trust_source'] ?? null,
                'trusted_at' => $peer['trusted_at'] ?? null,
                'geographic_region' => 'unknown',
                'status' => (time() - $lastSeen) < 300 ? 'active' : 'stale',
                // Template-ready trust fields (mirrors Control's
                // formatNode so one template works on either backend).
                'is_self' => false,
                'can_toggle' => true,
                'trusted' => $trusted,
                'trust_label' => $this->peerTrustLabel($trustLevel, (string) ($peer['trust_source'] ?? '')),
                'display_trust_label' => $trusted
                    ? $this->fmtTrustLevel($trustLevel)
                    : null,
                'toggle_url' => '/admin/peers/'.rawurlencode((string) $peer['peer_id']).'/trust',
                'address_label' => $addressLabel,
                'source_label' => $peer['trust_source'] ?? '—',
                'trusted_peers_count' => null,
            ];
        }

        return [
            'self' => [
                'host' => $selfAddr['host'],
                'port' => $selfAddr['port'],
                'uptime_seconds' => $selfAddr['uptime_seconds'],
            ],
            'trusted_count' => $trustedCount,
            'total' => count($nodes),
            'nodes' => $nodes,
        ];
    }

    /** Peer trust label with bootstrap marker, e.g. "3" or "2.5 ⭑". */
    private function peerTrustLabel(float $level, string $source): ?string
    {
        if ($level <= 0) {
            return null;
        }

        return $this->fmtTrustLevel($level).($source === 'bootstrap' ? ' ⭑' : '');
    }

    private function fmtTrustLevel(float $level): string
    {
        return $level == floor($level)
            ? (string) (int) $level
            : number_format($level, 1);
    }

    /** @return array{nodes: array<string, int>, trust_relationships: array<string, int>, reputation_distribution: array<string, int>} */
    private function metricsSummary(): array
    {
        $nodes = $this->store->peers();
        $active = 0;
        $recent = 0;
        $trusted = 0;
        $distribution = ['standard' => 1];
        foreach ($nodes as $peer) {
            $lastSeen = strtotime((string) $peer['last_seen']) ?: 0;
            if ((time() - $lastSeen) < 300) {
                $active++;
            }
            if ((time() - $lastSeen) < 86400) {
                $recent++;
            }
            if ((float) ($peer['trust_level'] ?? 0) > 0) {
                $trusted++;
            }
            $score = (float) $peer['reputation_score'];
            $tier = $score >= 50 ? 'trusted' : 'standard';
            $distribution[$tier] = ($distribution[$tier] ?? 0) + 1;
        }

        return [
            'nodes' => [
                'total' => count($nodes) + 1,
                'active' => $active + 1,
                'recently_seen_24h' => $recent + 1,
            ],
            'trust_relationships' => ['active' => $trusted, 'total' => count($nodes)],
            'reputation_distribution' => $distribution,
        ];
    }

    /** @return array{nodes: array<int, array<string, mixed>>, edges: array<int, array<string, mixed>>} */
    private function topology(): array
    {
        $selfAddr = $this->selfAddress();
        $nodes = [[
            'id' => 1,
            'label' => $this->config->displayName,
            'tier' => 'admin',
            'reputation' => 0,
            'region' => $this->config->region,
        ]];
        $edges = [];
        $i = 2;
        foreach ($this->store->peers() as $peer) {
            $trust = (float) ($peer['trust_level'] ?? 0);
            $nodes[] = [
                'id' => $i,
                'label' => $this->shortId((string) $peer['peer_id']),
                'tier' => $trust > 0 ? 'trusted' : 'standard',
                'reputation' => (float) $peer['reputation_score'],
                'region' => 'unknown',
            ];
            // Star topology: every discovered peer links back to this node;
            // edge weight is the trust level (0 = untrusted link).
            $edges[] = ['from' => 1, 'to' => $i, 'weight' => $trust];
            $i++;
        }

        return ['nodes' => $nodes, 'edges' => $edges];
    }

    /** @return array{histogram: array<string, int>} */
    private function reputationHistogram(): array
    {
        $histogram = [];
        foreach ($this->store->peers() as $peer) {
            $score = (float) $peer['reputation_score'];
            $bucket = min(9, (int) floor($score / 10)).'-'.(min(9, (int) floor($score / 10)) + 1) * 10;
            $histogram[$bucket] = ($histogram[$bucket] ?? 0) + 1;
        }
        $histogram['0-10'] = ($histogram['0-10'] ?? 0) + 1; // self

        ksort($histogram);

        return ['histogram' => $histogram];
    }

    /** @return array<string, mixed> */
    private function nodeMetrics(string $id): array
    {
        $selfAddr = $this->selfAddress();
        $selfId = $this->selfId();
        $isSelf = $id === $selfId
            || $id === $this->config->displayName
            || $id === (string) $selfAddr['host'];

        if (! $isSelf) {
            $peer = null;
            foreach ($this->store->peers() as $p) {
                if ($p['peer_id'] === $id || $p['address'] === $id) {
                    $peer = $p;
                    break;
                }
            }
            if ($peer === null) {
                return ['error' => 'Unknown node'];
            }

            return [
                'id' => $peer['peer_id'],
                'reputation_score' => (float) $peer['reputation_score'],
                'trust_level' => (float) ($peer['trust_level'] ?? 0),
                'trust_source' => $peer['trust_source'] ?? null,
                'last_seen' => $peer['last_seen'],
                'address' => $peer['address'],
            ];
        }

        return [
            'id' => $selfId,
            'display_name' => $this->config->displayName,
            'uptime_seconds' => $selfAddr['uptime_seconds'],
            'requests_total' => $this->store->requestCount(),
            'requests_24h' => $this->store->requestCountSince('-1 day'),
            'errors_24h' => $this->store->requestCountSince('-1 day', 400),
        ];
    }

    /** @return array{host: string, port: int} */
    private function parseAddress(string $address): array
    {
        if (str_starts_with($address, 'http')) {
            return [
                'host' => (string) (parse_url($address, PHP_URL_HOST) ?: ''),
                'port' => (int) (parse_url($address, PHP_URL_PORT) ?: 80),
            ];
        }

        $parts = explode(':', $address, 2);

        return ['host' => $parts[0] ?? '', 'port' => isset($parts[1]) ? (int) $parts[1] : 0];
    }

    private function selfId(): string
    {
        return $this->config->publicKey !== ''
            ? $this->config->publicKey
            : $this->config->displayName;
    }

    private function shortId(string $id): string
    {
        return strlen($id) > 12 ? substr($id, 0, 8).'…'.substr($id, -4) : $id;
    }
}
