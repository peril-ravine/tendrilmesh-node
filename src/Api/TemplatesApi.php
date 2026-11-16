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
 *
 * Authoring surface:
 *   GET    /api/templates            index of known template keys
 *   PUT    /api/admin/templates/{k}  write storage/templates/{k}.html (admin)
 *   DELETE /api/admin/templates/{k}  remove the file override (admin)
 *
 * Note: a site-definition `templates` override shadows file writes for
 * that domain — overrides are deliberate per-site chrome.
 */
final class TemplatesApi
{
    private const CACHE_TTL = 3600;

    private const MAX_PEERS = 4;

    private const SUCCESS_DELTA = 1.0;

    private const FAILURE_DELTA = -2.0;

    private const MAX_TEMPLATE_BYTES = 262144;

    public function __construct(
        private readonly ContentStore $store,
        private readonly NodeConfig $config,
        private readonly SiteConfigStore $sites,
        private readonly ControlClient $control,
        private readonly ?\Closure $remoteFetch = null,
    ) {}

    /**
     * @param  array{name: string, user_id: int|null, role: string, kind: string}|null  $actor
     * @param  array<string, mixed>|null  $proxyClaims
     * @return array{status: int, body: mixed}|null null when the path is not ours
     */
    public function handle(
        string $method,
        string $path,
        string $host,
        ?array $actor = null,
        ?array $proxyClaims = null,
        string $rawBody = '',
    ): ?array {
        $actor ??= $this->actorFromProxyClaims($proxyClaims);

        if ($path === '/api/templates') {
            return $method === 'GET'
                ? $this->index($host)
                : $this->error('Method not allowed', 405);
        }

        if (preg_match('#^/api/templates/([a-z0-9][a-z0-9_-]*)$#', $path, $m) === 1) {
            if ($method !== 'GET') {
                return $this->error('Method not allowed', 405);
            }

            return $this->resolve($m[1], $host);
        }

        if (preg_match('#^/api/admin/templates/([a-z0-9][a-z0-9_-]*)$#', $path, $m) === 1) {
            return $this->admin($method, $m[1], $actor, $rawBody);
        }

        return null;
    }

    // ------------------------------------------------------------------
    // Public surface
    // ------------------------------------------------------------------

    /** @return array{status: int, body: mixed} */
    private function resolve(string $key, string $host): array
    {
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

        return $this->error('Template not found', 404);
    }

    /**
     * Index of template keys this node can serve locally (site-definition
     * overrides + storage/templates files). Peer/cache-only keys aren't
     * enumerable cheaply — clients fetch by key.
     *
     * @return array{status: int, body: mixed}
     */
    private function index(string $host): array
    {
        $keys = [];
        foreach ($this->siteTemplateKeys($host) as $k) {
            $keys[$k] = 'site';
        }
        foreach (glob($this->templatesDir().'/*.html') ?: [] as $file) {
            $keys[pathinfo($file, PATHINFO_FILENAME)] = 'file';
        }
        ksort($keys);

        return $this->ok(['templates' => $keys]);
    }

    // ------------------------------------------------------------------
    // Admin authoring surface
    // ------------------------------------------------------------------

    /** @return array{status: int, body: mixed}|null */
    private function admin(string $method, string $key, ?array $actor, string $rawBody): ?array
    {
        if (! $this->isAdmin($actor)) {
            return $this->error('Admin role required', 403);
        }

        return match ($method) {
            'PUT' => $this->writeTemplate($key, $rawBody),
            'DELETE' => $this->deleteTemplate($key),
            default => $this->error('Method not allowed', 405),
        };
    }

    /** @return array{status: int, body: mixed} */
    private function writeTemplate(string $key, string $rawBody): array
    {
        $decoded = json_decode($rawBody, true);
        $html = is_array($decoded) && isset($decoded['html']) && is_string($decoded['html'])
            ? $decoded['html']
            : $rawBody;

        if (trim($html) === '') {
            return $this->error('Template html is required', 422);
        }
        if (strlen($html) > self::MAX_TEMPLATE_BYTES) {
            return $this->error('Template exceeds 256KB', 422);
        }

        $dir = $this->templatesDir();
        if (! is_dir($dir) && ! mkdir($dir, 0755, true)) {
            return $this->error('Failed to create templates dir', 500);
        }
        $path = $dir.'/'.$key.'.html';
        if (file_put_contents($path, $html) === false) {
            return $this->error('Failed to write template', 500);
        }
        // Invalidate any peer-cached copy so the local file wins cleanly.
        $this->store->kvSet('template:'.$key, '');

        return $this->ok($this->payload($key, $html, 'file'));
    }

    /** @return array{status: int, body: mixed} */
    private function deleteTemplate(string $key): array
    {
        $path = $this->templatesDir().'/'.$key.'.html';
        if (is_file($path) && ! unlink($path)) {
            return $this->error('Failed to delete template', 500);
        }
        $this->store->kvSet('template:'.$key, '');

        return $this->ok(['key' => $key, 'deleted' => true]);
    }

    private function isAdmin(?array $actor): bool
    {
        return in_array($actor['role'] ?? '', ['admin', 'superAdmin'], true);
    }

    /**
     * Resolve a proxy-claim actor into a local shadow user (same pattern
     * as SocialApi) so remote-admin calls carry a role.
     *
     * @param  array<string, mixed>|null  $claims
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
    // Resolution helpers
    // ------------------------------------------------------------------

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
        $entry = $this->siteTemplates($host)[$key] ?? null;
        if (is_string($entry)) {
            return $entry;
        }
        if (is_array($entry) && isset($entry['html']) && is_string($entry['html'])) {
            return $entry['html'];
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function siteTemplates(string $host): array
    {
        try {
            $config = $this->sites->forDomain($host);
        } catch (\Throwable) {
            return [];
        }
        $templates = $config['templates'] ?? null;

        return is_array($templates) ? $templates : [];
    }

    /** @return array<int, string> */
    private function siteTemplateKeys(string $host): array
    {
        return array_keys($this->siteTemplates($host));
    }

    private function templateFile(string $key): ?string
    {
        // Key charset is already restricted by the route regex — safe to
        // interpolate into the path.
        $path = $this->templatesDir().'/'.$key.'.html';
        if (! is_file($path)) {
            return null;
        }
        $html = file_get_contents($path);

        return is_string($html) && $html !== '' ? $html : null;
    }

    private function templatesDir(): string
    {
        return rtrim($this->config->storagePath, '/').'/templates';
    }

    /** @return array{html: string, origin: string}|null */
    private function peerCache(string $key): ?array
    {
        $raw = $this->store->kvGet('template:'.$key);
        if ($raw === null || $raw === '') {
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

    /** @return array{status: int, body: array<string, mixed>} */
    private function error(string $message, int $status = 400): array
    {
        return ['status' => $status, 'body' => ['error' => $message]];
    }
}
