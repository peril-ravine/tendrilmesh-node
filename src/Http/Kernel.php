<?php

declare(strict_types=1);

namespace Trellis\Node\Http;

use Psr\Log\LoggerInterface;
use Trellis\Node\Assets\AssetServer;
use Trellis\Node\Auth\ApiAuth;
use Trellis\Node\Config\NodeConfig;
use Trellis\Node\Content\ContentMerger;
use Trellis\Node\Content\ContentStore;
use Trellis\Node\Gossip\GossipClient;
use Trellis\Node\Site\SiteConfigStore;

/**
 * Minimal front-controller kernel. No framework — just enough routing for a
 * node: serve the WASM site (shell + config API + assets), serve
 * content-addressed assets, and accept inbound gossip.
 */
final class Kernel
{
    public function __construct(
        private readonly NodeConfig $config,
        private readonly AssetServer $assets,
        private readonly GossipClient $gossip,
        private readonly LoggerInterface $logger,
        private readonly SiteConfigStore $sites,
        private readonly ?ContentMerger $content = null,
        private readonly ?ContentStore $contentStore = null,
        private readonly ?ApiAuth $auth = null,
    ) {}

    /**
     * @param  array<string, mixed>  $query  Query-string parameters ($_GET)
     */
    public function handle(
        string $method,
        string $path,
        string $rawBody,
        ?string $host = null,
        array $query = [],
        ?string $referer = null,
        ?string $authorization = null,
    ): Response {
        $host = $host ?? 'localhost';

        // CORS preflight — the WASM frontend calls the API cross-origin
        if ($method === 'OPTIONS') {
            return Response::json(['ok' => true], 204);
        }

        // Inbound gossip
        if ($method === 'POST' && $path === '/api/p2p/gossip') {
            $message = json_decode($rawBody, true);
            if (! is_array($message)) {
                return Response::json(['error' => 'Invalid JSON'], 400);
            }
            $result = $this->gossip->receive($message);

            return Response::json($result, $result['accepted'] ? 200 : 200);
        }

        // Content-addressed asset: /api/p2p/resource/{sha256}
        if ($method === 'GET' && preg_match('#^/api/p2p/resource/([a-f0-9]{64})$#', $path, $m)) {
            $file = $this->assets->contentAddressedPath($m[1]);
            if ($file === null) {
                return Response::json(['error' => 'Not found'], 404);
            }

            return Response::file($file, $this->assets->mimeFor($file));
        }

        // Health
        if ($method === 'GET' && $path === '/health') {
            return Response::json(['status' => 'healthy', 'node' => $this->config->displayName]);
        }

        // Content API: /api/content/{collection}[/{slug}]
        // GET is public; writes require a bearer token.
        if (preg_match('#^/api/content/([a-z0-9][a-z0-9-]*)(?:/([a-z0-9][a-z0-9-]*))?$#', $path, $m)) {
            return $this->contentResponse(
                $method, $m[1], $m[2] ?? null, $rawBody, $authorization
            );
        }

        // Site configuration API consumed by the Dart WASM frontend.
        // objectForDomain preserves empty JSON objects ({}) — the assoc
        // decode used for shell rendering would emit them as [].
        if ($method === 'GET' && $path === '/api/site-config') {
            try {
                $config = $this->sites->objectForDomain($host);
                if ($this->content !== null) {
                    $config = $this->content->merge($config);
                }

                return Response::json((array) $config);
            } catch (\Throwable $e) {
                return Response::json(['error' => $e->getMessage()], 404);
            }
        }

        if ($method === 'GET' && $path === '/api/page-config') {
            try {
                $config = $this->sites->objectForDomain($host);
                if ($this->content !== null) {
                    $config = $this->content->merge($config);
                }
                $route = $query['route'] ?? $this->pathFromReferer($referer);
                $currentPage = $this->sites->pageObjectForRoute(
                    $config, is_string($route) ? $route : null
                );

                return Response::json([
                    'site' => $config->site ?? [],
                    'currentPage' => $currentPage,
                    'pages' => $config->pages ?? [],
                ]);
            } catch (\Throwable $e) {
                return Response::json(['error' => $e->getMessage()], 404);
            }
        }

        // Any other /api/* route is not owned by the node
        if (str_starts_with($path, '/api/')) {
            return Response::json(['error' => 'Not found'], 404);
        }

        if ($method === 'GET') {
            $schemeHost = $this->schemeHost($host);

            // Real files under storage/wasm (bundles, styles, assets).
            // Requests are prefixed /wasm/*; AssetServer resolves relative to
            // storage/wasm, so strip the prefix.
            $assetPath = preg_replace('#^/wasm#', '', $path) ?: '/';
            $file = $this->assets->localPath($assetPath);
            if ($file !== null) {
                return Response::file($file, $this->assets->mimeFor($file));
            }

            // HTML shells — dashboard gets its own app, everything else is the
            // public frontend (SPA fallback).
            try {
                $config = $this->sites->forDomain($host);
            } catch (\Throwable) {
                return Response::json(['error' => 'No site configured for this host'], 404);
            }

            if (str_starts_with($path, '/dashboard')) {
                return Response::html(SiteShell::dashboard($config, $schemeHost));
            }

            return Response::html(SiteShell::frontend($config, $schemeHost));
        }

        return Response::json(['error' => 'Not found'], 404);
    }

    private function contentResponse(
        string $method,
        string $collection,
        ?string $slug,
        string $rawBody,
        ?string $authorization,
    ): Response {
        if ($this->contentStore === null) {
            return Response::json(['error' => 'Content store unavailable'], 404);
        }

        $store = $this->contentStore;

        if ($method === 'GET') {
            if ($slug !== null) {
                $item = $store->find($collection, $slug);

                return $item === null
                    ? Response::json(['error' => 'Not found'], 404)
                    : Response::json($item);
            }

            return Response::json(['items' => $store->published($collection)]);
        }

        // Writes require auth
        $actor = $this->auth?->actor($authorization);
        if ($actor === null) {
            return Response::json(['error' => 'Unauthorized'], 401);
        }

        if ($method === 'POST' && $slug === null) {
            $payload = json_decode($rawBody, true);
            if (! is_array($payload)) {
                return Response::json(['error' => 'Invalid JSON body'], 400);
            }

            // Batch: {"items": [...]} or single item object
            $items = isset($payload['items']) && is_array($payload['items'])
                ? $payload['items']
                : [$payload];

            $slugs = [];
            foreach ($items as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $slugs[] = $store->upsert($collection, $item);
            }

            return Response::json(['ok' => true, 'collection' => $collection, 'slugs' => $slugs], 201);
        }

        if ($method === 'PUT' && $slug !== null) {
            $item = json_decode($rawBody, true);
            if (! is_array($item)) {
                return Response::json(['error' => 'Invalid JSON body'], 400);
            }
            $store->upsert($collection, $item, $slug);

            return Response::json($store->find($collection, $slug) ?? ['slug' => $slug], 200);
        }

        if ($method === 'DELETE' && $slug !== null) {
            return $store->delete($collection, $slug)
                ? Response::json(['ok' => true])
                : Response::json(['error' => 'Not found'], 404);
        }

        return Response::json(['error' => 'Method not allowed'], 405);
    }

    private function pathFromReferer(?string $referer): ?string
    {
        if ($referer === null || $referer === '') {
            return null;
        }

        $path = parse_url($referer, PHP_URL_PATH);

        return is_string($path) && $path !== '' ? $path : null;
    }

    private function schemeHost(string $host): string
    {
        $scheme = 'http';
        if (($_SERVER['HTTPS'] ?? '') === 'on'
            || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') {
            $scheme = 'https';
        }

        // Preserve the port from the Host header for dev servers
        $port = '';
        if (preg_match('/:(\d+)$/', $host, $m) && ! in_array($m[1], ['80', '443'], true)) {
            $port = ':'.$m[1];
        }

        $bare = preg_replace('/:\d+$/', '', $host);

        return "{$scheme}://{$bare}{$port}";
    }
}
