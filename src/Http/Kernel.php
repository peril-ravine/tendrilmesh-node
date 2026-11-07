<?php

declare(strict_types=1);

namespace Trellis\Node\Http;

use Psr\Log\LoggerInterface;
use Trellis\Node\Assets\AssetServer;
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

        // Public content API: /api/content/{collection}
        if ($method === 'GET' && preg_match('#^/api/content/([a-z0-9][a-z0-9-]*)$#', $path, $m)) {
            if ($this->contentStore === null) {
                return Response::json(['error' => 'Content store unavailable'], 404);
            }

            return Response::json(['items' => $this->contentStore->published($m[1])]);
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
