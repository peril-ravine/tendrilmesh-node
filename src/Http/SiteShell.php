<?php

declare(strict_types=1);

namespace Trellis\Node\Http;

/**
 * Renders the HTML shell that boots the Dart WASM apps.
 *
 * Mirrors trellis-control's app.blade.php / dashboard.blade.php, but with
 * meta values resolved per-request (api-url, domain) and basic SEO fields
 * pulled from the site definition.
 */
final class SiteShell
{
    /**
     * @param  array<string, mixed>  $siteConfig
     */
    public static function frontend(array $siteConfig, string $schemeHost, string $storagePath): string
    {
        return self::render('frontend', $siteConfig, $schemeHost, 'Trellis Site', $storagePath);
    }

    /**
     * @param  array<string, mixed>  $siteConfig
     */
    public static function dashboard(array $siteConfig, string $schemeHost, string $storagePath): string
    {
        return self::render('dashboard', $siteConfig, $schemeHost, 'Trellis Dashboard', $storagePath);
    }

    /**
     * @param  array<string, mixed>  $siteConfig
     */
    private static function render(string $app, array $siteConfig, string $schemeHost, string $fallbackTitle, string $storagePath): string
    {
        $site = $siteConfig['site'] ?? [];
        $seo = $site['seo'] ?? [];

        $title = self::e((string) ($seo['ogTitle'] ?? $site['title'] ?? $fallbackTitle));
        $description = self::e((string) ($seo['ogDescription'] ?? $site['description'] ?? ''));
        $host = self::e((string) (parse_url($schemeHost, PHP_URL_HOST) ?: $schemeHost));
        $apiUrl = self::e($schemeHost.'/api');

        $ogTitle = self::e((string) ($seo['ogTitle'] ?? $title));
        $ogDescription = self::e((string) ($seo['ogDescription'] ?? $description));
        $ogImage = self::e((string) ($seo['ogImage'] ?? ''));
        $favicon = self::e((string) ($seo['favicon'] ?? '/favicon.ico'));
        $appleIcon = self::e((string) ($seo['appleTouchIcon'] ?? $favicon));
        $ogType = self::e((string) ($seo['ogType'] ?? 'website'));
        $twitterCard = self::e((string) ($seo['twitterCard'] ?? 'summary_large_image'));
        $robots = self::e((string) ($seo['robots'] ?? 'index, follow'));
        $canonical = self::e((string) ($seo['canonical'] ?? $schemeHost.'/'));
        $wsUrl = self::e(self::reverbWsUrl());
        // Cache-bust WASM/CSS on every deploy — filemtime changes per build.
        $wasmFile = rtrim($storagePath, '/')."/wasm/{$app}/main.wasm";
        $wasmV = is_file($wasmFile) ? '?v='.filemtime($wasmFile) : '';

        // Optional per-site theme layer (e.g. TPR's noir/CRT). Lives at
        // {storage}/wasm/{app}/site.css and loads after trellis.css so it can
        // override shared rules without polluting every node.
        $siteCssFile = rtrim($storagePath, '/')."/wasm/{$app}/site.css";
        $siteCss = is_file($siteCssFile)
            ? '<link rel="stylesheet" href="/wasm/'.$app.'/site.css'.$wasmV.'">'
            : '';

        $stylesheets = $app === 'dashboard'
            ? <<<HTML
            <link
              rel="stylesheet"
              type="text/css"
              href="https://cdn.jsdelivr.net/npm/@phosphor-icons/web@2.1.1/src/regular/style.css"
            />
            <link
              rel="stylesheet"
              type="text/css"
              href="https://cdn.jsdelivr.net/npm/@phosphor-icons/web@2.1.1/src/fill/style.css"
            />
            <link rel="stylesheet" href="/wasm/frontend/trellis.css{$wasmV}">
            <link rel="stylesheet" href="/wasm/dashboard/dashboard.css{$wasmV}">
            {$siteCss}
            HTML
            : <<<HTML
            <link rel="stylesheet" href="/wasm/frontend/styles.css{$wasmV}">
            <link rel="stylesheet" href="/wasm/frontend/trellis.css{$wasmV}">
            {$siteCss}
            HTML;

        return <<<HTML
        <!DOCTYPE html>
        <html lang="en">
        <head>
            <meta charset="UTF-8">
            <meta name="viewport" content="width=device-width, initial-scale=1.0">
            <title>{$title}</title>
            <meta name="description" content="{$description}">
            <meta property="og:title" content="{$ogTitle}">
            <meta property="og:description" content="{$ogDescription}">
            <meta property="og:image" content="{$ogImage}">
            <meta property="og:type" content="{$ogType}">
            <meta name="twitter:card" content="{$twitterCard}">
            <link rel="icon" href="{$favicon}">
            <link rel="apple-touch-icon" href="{$appleIcon}">
            <link rel="canonical" href="{$canonical}">
            <meta name="robots" content="{$robots}">
            <meta name="api-url" content="{$apiUrl}">
            <meta name="ws-url" content="{$wsUrl}">
            <meta name="domain" content="{$host}">
            {$stylesheets}
        </head>
        <body class="app-{$app}">
            <div id="app"></div>
            <script type="module">
                import { compileStreaming } from '/wasm/{$app}/main.mjs{$wasmV}';

                async function run() {
                    const app = await compileStreaming(fetch('/wasm/{$app}/main.wasm{$wasmV}'));
                    const instantiatedApp = await app.instantiate();
                    instantiatedApp.invokeMain();
                }

                run().catch(err => console.error('Failed to load WASM:', err));
            </script>
        </body>
        </html>
        HTML;
    }

    /**
     * Pusher-protocol WebSocket URL for the configured Reverb server,
     * matching trellis-control's blade templates. Empty when Reverb
     * isn't configured — clients then fall back to REST polling.
     */
    private static function reverbWsUrl(): string
    {
        $env = static fn (string $key, ?string $default = null): ?string => $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key) ?: $default;

        $key = (string) $env('REVERB_APP_KEY', '');
        if ($key === '') {
            return '';
        }

        $scheme = strtolower((string) $env('REVERB_SCHEME', 'http')) === 'https' ? 'wss' : 'ws';
        $host = (string) $env('REVERB_HOST', 'localhost');
        $port = (string) $env('REVERB_PORT', '8080');

        return "{$scheme}://{$host}:{$port}/app/{$key}?protocol=7&client=js&version=8.4.0-rc2&flash=false";
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
