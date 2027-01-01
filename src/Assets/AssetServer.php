<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Assets;

use TendrilMesh\Node\Config\NodeConfig;

/**
 * Serves WASM frontend bundles and content-addressed assets from local storage,
 * falling back to fetching from the control server / mesh when not cached locally.
 */
final class AssetServer
{
    private const MIME_TYPES = [
        'html' => 'text/html',
        'js' => 'application/javascript',
        'mjs' => 'application/javascript',
        'wasm' => 'application/wasm',
        'css' => 'text/css',
        'json' => 'application/json',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'svg' => 'image/svg+xml',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
        'avif' => 'image/avif',
        'ico' => 'image/x-icon',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf' => 'font/ttf',
        'otf' => 'font/otf',
        'mp3' => 'audio/mpeg',
        'wav' => 'audio/wav',
        'ogg' => 'audio/ogg',
        'flac' => 'audio/flac',
        'm4a' => 'audio/mp4',
        'mp4' => 'video/mp4',
        'm4v' => 'video/mp4',
        'mov' => 'video/quicktime',
        'webm' => 'video/webm',
        // HLS (HTTP Live Streaming): playlist + segments. Range requests
        // are handled by Response, so .ts segments seek correctly.
        'm3u8' => 'application/vnd.apple.mpegurl',
        'm3u' => 'application/vnd.apple.mpegurl',
        'ts' => 'video/mp2t',
        'm4s' => 'video/iso.segment',
        'aac' => 'audio/aac',
        'pdf' => 'application/pdf',
        'txt' => 'text/plain',
        'xml' => 'application/xml',
        'webmanifest' => 'application/manifest+json',
    ];

    public function __construct(private readonly NodeConfig $config) {}

    /**
     * Resolve a local file path for a request path, or null if not present.
     */
    public function localPath(string $requestPath): ?string
    {
        $base = $this->config->storagePath.'/wasm';
        $rel = ltrim($requestPath, '/');
        // Empty paths must not resolve to a static index.html — HTML
        // shells are rendered by SiteShell so meta/config stay dynamic.
        if ($rel === '') {
            return null;
        }
        $candidate = "{$base}/{$rel}";

        // Prevent path traversal
        $real = realpath($candidate);
        if ($real !== false && str_starts_with($real, realpath($base) ?: $base) && is_file($real)) {
            return $real;
        }

        // Canonical fallback: the compiled frontend/dashboard bundles ship
        // inside the tendrilmesh-node package (public/wasm) so every node serves
        // byte-identical assets. storage/wasm stays as a per-node override
        // for staged rollouts — it is checked first.
        $bundledBase = dirname(__DIR__, 2).'/public/wasm';
        $bundled = realpath($bundledBase) === false ? false : realpath("{$bundledBase}/{$rel}");
        if ($bundled !== false && str_starts_with($bundled, realpath($bundledBase)) && is_file($bundled)) {
            return $bundled;
        }

        return null;
    }

    /**
     * Resolve a file under the site's public/ directory (brand assets,
     * favicons, uploaded media) for a request path, or null if absent.
     */
    public function publicPath(string $requestPath): ?string
    {
        $base = $this->config->publicPath ?? $this->config->storagePath.'/../public';
        $real = realpath($base);
        if ($real === false) {
            return null;
        }

        $rel = ltrim($requestPath, '/');
        $candidate = $rel === '' ? '' : "{$real}/{$rel}";
        $file = realpath($candidate);

        if ($file === false || ! str_starts_with($file, $real) || ! is_file($file)) {
            return null;
        }

        return $file;
    }

    /**
     * Path to a content-addressed asset by SHA-256 checksum, or null.
     */
    public function contentAddressedPath(string $sha256): ?string
    {
        if (! preg_match('/^[a-f0-9]{64}$/', $sha256)) {
            return null;
        }

        $path = "{$this->config->storagePath}/assets/{$sha256}";

        return is_file($path) ? $path : null;
    }

    /**
     * Verify a stored asset matches its claimed checksum (integrity check).
     */
    public function verifyChecksum(string $path, string $expectedSha256): bool
    {
        return is_file($path) && hash_equals($expectedSha256, hash_file('sha256', $path));
    }

    public function mimeFor(string $path): string
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return self::MIME_TYPES[$ext] ?? 'application/octet-stream';
    }
}
