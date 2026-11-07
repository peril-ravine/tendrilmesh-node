<?php

declare(strict_types=1);

namespace Trellis\Node\Assets;

use Trellis\Node\Config\NodeConfig;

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
        'woff2' => 'font/woff2',
    ];

    public function __construct(private readonly NodeConfig $config) {}

    /**
     * Resolve a local file path for a request path, or null if not present.
     */
    public function localPath(string $requestPath): ?string
    {
        $base = $this->config->storagePath.'/wasm';
        $rel = ltrim($requestPath, '/');
        $candidate = $rel === '' ? "{$base}/frontend/index.html" : "{$base}/{$rel}";

        // Prevent path traversal
        $real = realpath($candidate);
        if ($real === false || ! str_starts_with($real, realpath($base) ?: $base)) {
            return null;
        }

        return is_file($real) ? $real : null;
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
