<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Api;

use TendrilMesh\Node\Assets\AssetServer;
use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Content\ContentStore;
use TendrilMesh\Node\Site\SiteConfigStore;

/**
 * Diagnostics API — runs a battery of live health checks against the node
 * and reports pass/warn/fail for each. Admin only.
 *
 * Backs the dashboard `diagnostics` widget; the same checks are exercised
 * in-process by the Pest smoke suite.
 */
final class DiagnosticsApi
{
    /** Collections the public feed is expected to aggregate. */
    private const CONTENT_COLLECTIONS = [
        'blog', 'gallery', 'events', 'songs', 'projects', 'merch', 'statuses',
    ];

    private const WASM_DIRS = ['frontend', 'dashboard'];

    public function __construct(
        private readonly ContentStore $store,
        private readonly NodeConfig $config,
        private readonly AssetServer $assets,
        private readonly SiteConfigStore $sites,
    ) {}

    /**
     * @param  array{name: string, user_id: int|null, role: string, kind: string}  $actor
     * @return array{status: int, body: mixed}|null
     */
    public function handle(string $method, string $path, array $query, array $actor): ?array
    {
        if ($method !== 'GET' || $path !== '/api/admin/diagnostics') {
            return null;
        }

        if (! in_array($actor['role'] ?? '', ['admin', 'superAdmin'], true)) {
            return ['status' => 403, 'body' => ['error' => 'Admin access required']];
        }

        $checks = $this->runChecks();
        $summary = ['pass' => 0, 'warn' => 0, 'fail' => 0];
        foreach ($checks as $check) {
            $summary[$check['status']] = ($summary[$check['status']] ?? 0) + 1;
        }

        return [
            'status' => 200,
            'body' => [
                'ran_at' => date(DATE_ATOM),
                'node' => $this->config->displayName,
                'checks' => $checks,
                'summary' => $summary,
            ],
        ];
    }

    /**
     * Run every check, capturing failures as data rather than exceptions.
     *
     * @return array<int, array{name: string, status: string, detail: string}>
     */
    public function runChecks(): array
    {
        return [
            $this->check('database', fn () => $this->store->userCount() >= 0
                ? 'SQLite content store reachable'
                : 'unreachable'),
            $this->check('content_collections', fn () => $this->contentSummary()),
            $this->check('site_definitions', fn () => $this->siteSummary()),
            $this->check('wasm_frontend', fn () => $this->wasmSummary('frontend')),
            $this->check('wasm_dashboard', fn () => $this->wasmSummary('dashboard')),
            $this->check('public_assets', fn () => $this->publicSummary()),
            $this->check('users', fn () => "{$this->store->userCount()} registered users"),
            $this->check('peers', fn () => $this->peerSummary()),
            $this->check('request_log', fn () => "{$this->store->requestCount()} logged requests"),
        ];
    }

    /**
     * @param  callable(): (string|array{status: string, detail: string})  $probe
     * @return array{name: string, status: string, detail: string}
     */
    private function check(string $name, callable $probe): array
    {
        try {
            $result = $probe();
            if (is_array($result)) {
                return ['name' => $name, 'status' => $result['status'], 'detail' => $result['detail']];
            }

            return ['name' => $name, 'status' => 'pass', 'detail' => (string) $result];
        } catch (\Throwable $e) {
            return ['name' => $name, 'status' => 'fail', 'detail' => $e->getMessage()];
        }
    }

    /**
     * @return string|array{status: string, detail: string}
     */
    private function contentSummary(): string|array
    {
        $counts = [];
        $total = 0;
        foreach (self::CONTENT_COLLECTIONS as $collection) {
            $count = count($this->store->all($collection));
            $counts[] = "{$collection}:{$count}";
            $total += $count;
        }

        // Empty collections are normal for site-def-driven sites — warn
        // rather than fail so the signal survives without crying wolf.
        if ($total === 0) {
            return [
                'status' => 'warn',
                'detail' => 'no content collections populated — '.implode(' ', $counts),
            ];
        }

        return implode(' ', $counts);
    }

    private function siteSummary(): string
    {
        $domains = $this->sites->domains();
        if ($domains === []) {
            throw new \RuntimeException('no site definitions found');
        }

        $default = $this->config->defaultSite;

        return count($domains).' site(s): '.implode(', ', $domains)
            .($default !== null ? " (default: {$default})" : '');
    }

    private function wasmSummary(string $app): string
    {
        // Resolve through AssetServer so the check sees the same files the
        // site actually serves: storage/wasm overrides first, then the
        // bundled tendrilmesh-node/public/wasm fallback. localPath expects the
        // /wasm prefix already stripped (same as Kernel's asset route).
        $missing = [];
        foreach (['main.wasm', 'main.mjs'] as $file) {
            if ($this->assets->localPath("/{$app}/{$file}") === null) {
                $missing[] = $file;
            }
        }
        if ($missing !== []) {
            throw new \RuntimeException('missing '.implode(', ', $missing));
        }

        return "{$app} bundle deployed";
    }

    private function publicSummary(): string
    {
        $base = $this->config->publicPath ?? $this->config->storagePath.'/../public';
        $real = realpath($base);
        if ($real === false || ! is_dir($real)) {
            throw new \RuntimeException("public dir not found: {$base}");
        }

        $count = 0;
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($real, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $count++;
            }
        }

        return "{$count} public files";
    }

    private function peerSummary(): string
    {
        $count = count($this->store->peers());

        return $count === 0
            ? 'no peers discovered yet'
            : "{$count} peer(s) in trust graph";
    }
}
