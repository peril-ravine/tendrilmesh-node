<?php

declare(strict_types=1);

namespace Trellis\Node\Api;

use Trellis\Node\Config\NodeConfig;
use Trellis\Node\Content\ContentStore;
use Trellis\Node\Reporting\ControlClient;
use Trellis\Node\Site\SiteConfigStore;

/**
 * Server-driven widget templates (G.1).
 *
 * GET /api/templates/{key} resolves a mustache-style HTML template in
 * order:
 *
 *   1. Site-definition override — `"templates": {"key": "<html>"}` (or
 *      `{"html": "...", "version": n}`) in the domain's site definition,
 *      for node/site-specific chrome.
 *   2. Local file — `storage/templates/{key}.html`.
 *   3. Peer cache — a template previously fetched from a trusted peer
 *      (KV, refreshed after CACHE_TTL).
 *   4. Trusted peers — mesh peers with trust_level > 0, tried in trust
 *      order. A successful fetch is cached locally and nudges the
 *      peer's reputation up; a failure nudges it down.
 *
 * 404 when nothing resolves — the WASM client then falls back to its
 * bundled templates so first-load and offline still render.
 */
final class TemplatesApi
{
    private const CACHE_TTL = 3600;

    private const MAX_PEERS = 4;

    private const SUCCESS_DELTA = 1.0;

    private const FAILURE_DELTA = -2.0;

    /**
     * @param  (\Closure(string): array<string, mixed>)|null  $remoteFetch
     *                                                                      Peer JSON fetch override — tests inject a stub instead of HTTP.
     */
    public function __construct(
        private readonly ContentStore $store,
        private readonly NodeConfig $config,
        private readonly SiteConfigStore $sites,
        private readonly ControlClient $control,
        private readonly ?\Closure $remoteFetch = null,
    ) {}

    /**
     * @return array{status: int, body: mixed}|null null when the path is not ours
     */
    public function handle(string $method, string $path, string $host): ?array
    {
        if (preg_match('#^/api/templates/([a-z0-9][a-z0-9_-]*)$#', $path, $m) !== 1) {
            return null;
        }
        if ($method !== 'GET') {
            return ['status' => 405, 'body' => ['error' => 'Method not allowed']];
        }

        $key = $m[1];

        $override = $this->siteOverride($host, $key);
        if ($override !== null) {
            return $this->ok($this->payload($key, $override, 'site'));
        }

        $file = $this->templateFile($key);
        if ($file !== null) {
            return $this->ok($this->payload($key, $file, 'file'));
        }

        $cached = $this->peerCache($key);
        if ($cached !== null) {
            return $this->ok($this->payload($key, $cached['html'], 'cache', $cached['origin']));
        }

        foreach ($this->trustedPeers() as $peer) {
            $address = rtrim((string) ($peer['address'] ?? ''), '/');
            if ($address === '' || $address === rtrim($this->config->address, '/')) {
                continue;
            }
            $fetch = $this->remoteFetch
                ?? fn (string $url): array => $this->control->fetchRemoteJson($url);
            $remote = $fetch($address.'/api/templates/'.$key);
            $html = $remote['html'] ?? null;
            if (is_string($html) && $html !== '') {
                $this->store->kvSet('template:'.$key, json_encode([
                    'html' => $html,
                    'origin' => $address,
                    'ts' => time(),
                ]));
                $this->store->adjustPeerReputation((string) $peer['peer_id'], self::SUCCESS_DELTA);

                return $this->ok($this->payload($key, $html, 'peer', $address));
            }
            $this->store->adjustPeerReputation((string) $peer['peer_id'], self::FAILURE_DELTA);
        }

        return ['status' => 404, 'body' => ['error' => 'Template not found']];
    }

    /**
     * @return array{key: string, html: string, v: string, source: string, origin?: string}
     */
    private function payload(string $key, string $html, string $source, ?string $origin = null): array
    {
        $body = [
            'key' => $key,
            'html' => $html,
            'v' => substr(sha1($html), 0, 10),
            'source' => $source,
        ];
        if ($origin !== null) {
            $body['origin'] = $origin;
        }

        return $body;
    }

    /**
     * Site-definition `templates` override for this request's domain.
     * Accepts `"key": "<html>"` or `"key": {"html": "...", ...}`.
     */
    private function siteOverride(string $host, string $key): ?string
    {
        try {
            $config = $this->sites->forDomain($host);
        } catch (\Throwable) {
            return null;
        }
        $templates = $config['templates'] ?? null;
        if (! is_array($templates) || ! isset($templates[$key])) {
            return null;
        }
        $entry = $templates[$key];
        if (is_string($entry)) {
            return $entry;
        }
        if (is_array($entry) && isset($entry['html']) && is_string($entry['html'])) {
            return $entry['html'];
        }

        return null;
    }

    private function templateFile(string $key): ?string
    {
        // Key charset is already restricted by the route regex — safe to
        // interpolate into the path.
        $path = rtrim($this->config->storagePath, '/').'/templates/'.$key.'.html';
        if (! is_file($path)) {
            return null;
        }
        $html = file_get_contents($path);

        return is_string($html) && $html !== '' ? $html : null;
    }

    /** @return array{html: string, origin: string}|null */
    private function peerCache(string $key): ?array
    {
        $raw = $this->store->kvGet('template:'.$key);
        if ($raw === null) {
            return null;
        }
        $data = json_decode($raw, true);
        if (! is_array($data) || ! isset($data['html'], $data['ts'])
            || time() - (int) $data['ts'] >= self::CACHE_TTL) {
            return null;
        }

        return ['html' => (string) $data['html'], 'origin' => (string) ($data['origin'] ?? '')];
    }

    /**
     * Mesh peers this node trusts, best first. Peers with no recorded
     * trust are skipped — template fetches only ride established trust.
     *
     * @return array<int, array<string, mixed>>
     */
    private function trustedPeers(): array
    {
        $peers = array_values(array_filter(
            $this->store->peers(),
            static fn (array $p): bool => (float) ($p['trust_level'] ?? 0) > 0,
        ));
        usort($peers, static fn (array $a, array $b): int => (float) ($b['trust_level'] ?? 0) <=> (float) ($a['trust_level'] ?? 0));

        return array_slice($peers, 0, self::MAX_PEERS);
    }

    /** @return array{status: int, body: mixed} */
    private function ok(mixed $body, int $status = 200): array
    {
        return ['status' => $status, 'body' => $body];
    }
}
