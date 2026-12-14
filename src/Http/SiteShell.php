<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Http;

/**
 * Renders the HTML shell that boots the Dart WASM apps.
 *
 * Mirrors tendrilmesh-control's app.blade.php / dashboard.blade.php, but with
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
        return self::render('frontend', $siteConfig, $schemeHost, 'TendrilMesh Site', $storagePath);
    }

    /**
     * @param  array<string, mixed>  $siteConfig
     */
    public static function dashboard(array $siteConfig, string $schemeHost, string $storagePath): string
    {
        return self::render('dashboard', $siteConfig, $schemeHost, 'TendrilMesh Dashboard', $storagePath);
    }

    /**
     * Member self-service area (account/village/social) — distinct from
     * the admin dashboard, which nodes opt into via site.dashboard.
     *
     * @param  array<string, mixed>  $siteConfig
     */
    public static function domicile(array $siteConfig, string $schemeHost, string $storagePath): string
    {
        return self::render('domicile', $siteConfig, $schemeHost, 'TendrilMesh Domicile', $storagePath);
    }

    /**
     * Editorial board workspace — issues, pencraft documents, and
     * edition assembly. Auth-gated client-side; the pencraft API
     * enforces roles on every call.
     */
    public static function office(array $siteConfig, string $schemeHost, string $storagePath): string
    {
        return self::render('office', $siteConfig, $schemeHost, 'TendrilMesh Office', $storagePath);
    }

    /**
     * Flatplan viewer — read-only proof sheets and press-order print
     * for issue layouts authored in Office. Auth-gated client-side.
     */
    public static function design(array $siteConfig, string $schemeHost, string $storagePath): string
    {
        return self::render('design', $siteConfig, $schemeHost, 'TendrilMesh Design', $storagePath);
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
        $siteDomain = self::e((string) ($site['domain'] ?? $host));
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
        $wsUrl = self::e(self::reverbWsUrl($schemeHost));
        // Ordered failover candidates (primary first) as a JSON array —
        // clients try each until one connects.
        $wsUrls = self::e((string) json_encode(self::reverbWsUrls($schemeHost)));

        // Stealth sites (`privacy.stealth`): the shell must not identify
        // the site to anyone who views source — no title, description,
        // OG/Twitter cards, canonical, or branded favicon. Functional
        // metas (api/ws endpoints, domain) stay; styling (fonts, custom
        // CSS, theme tokens) is identity-free by convention.
        $stealth = ($siteConfig['privacy']['stealth'] ?? false) === true;
        if ($stealth) {
            $title = '';
            $description = '';
            $ogTitle = '';
            $ogDescription = '';
            $ogImage = '';
            $twitterCard = '';
            $favicon = '';
            $appleIcon = '';
            $canonical = '';
            $robots = 'noindex, nofollow';
        }

        // Identity/SEO meta block — emitted only for non-stealth sites.
        $seoMeta = $stealth ? '' : <<<HTML
            <meta property="og:title" content="{$ogTitle}">
            <meta property="og:description" content="{$ogDescription}">
            <meta property="og:image" content="{$ogImage}">
            <meta property="og:type" content="{$ogType}">
            <meta name="twitter:card" content="{$twitterCard}">
            <link rel="icon" href="{$favicon}">
            <link rel="apple-touch-icon" href="{$appleIcon}">
            <link rel="canonical" href="{$canonical}">
            HTML;

        // Site-specific theming is frontend-only — dashboards keep the
        // shared generic look regardless of the site's public face.
        $isFrontend = $app === 'frontend';
        $fontLinks = $isFrontend ? self::fontLinks($site['fonts'] ?? []) : '';
        $customCss = $isFrontend ? self::customCssStyle($site['customCss'] ?? null) : '';
        // Cache-bust WASM/CSS on every deploy — filemtime changes per build.
        $wasmFile = rtrim($storagePath, '/')."/wasm/{$app}/main.wasm";
        if (! is_file($wasmFile)) {
            // No per-node override — version against the bundle shipped
            // inside the tendrilmesh-node package.
            $bundled = dirname(__DIR__, 2)."/public/wasm/{$app}/main.wasm";
            if (is_file($bundled)) {
                $wasmFile = $bundled;
            }
        }
        $wasmV = is_file($wasmFile) ? '?v='.filemtime($wasmFile) : '';

        // Optional per-site theme layer (e.g. TPR's noir/CRT). Lives at
        // {storage}/wasm/{app}/site.css and loads after tendrilmesh.css so it can
        // override shared rules without polluting every node.
        $siteCssFile = rtrim($storagePath, '/')."/wasm/{$app}/site.css";
        $siteCss = is_file($siteCssFile)
            ? '<link rel="stylesheet" href="/wasm/'.$app.'/site.css'.$wasmV.'">'
            : '';

        // Office hosts widget-backed modules (dashboard.apps) — it needs
        // the dashboard stylesheet bundle (Phosphor icons + OPA view
        // styles) on top of the shared tendrilmesh.css.
        $stylesheets = in_array($app, ['dashboard', 'office'], true)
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
            <link rel="stylesheet" href="/wasm/frontend/tendrilmesh.css{$wasmV}">
            <link rel="stylesheet" href="/wasm/dashboard/dashboard.css{$wasmV}">
            {$siteCss}
            HTML
            : <<<HTML
            <link rel="stylesheet" href="/wasm/frontend/styles.css{$wasmV}">
            <link rel="stylesheet" href="/wasm/frontend/tendrilmesh.css{$wasmV}">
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
            {$seoMeta}
            <meta name="robots" content="{$robots}">
            <meta name="api-url" content="{$apiUrl}">
            <meta name="ws-url" content="{$wsUrl}">
            <meta name="ws-urls" content="{$wsUrls}">
            <meta name="domain" content="{$host}">
            <meta name="site-domain" content="{$siteDomain}">
            {$fontLinks}
            {$stylesheets}
            {$customCss}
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
     * Google Fonts <link> tags for `site.fonts` — each entry is a family
     * name optionally followed by `:weights` (e.g. "Inter:400;700;800")
     * or a map {family, weights}. Keeps typography pixel-exact without
     * a separate CSS file: the whole look stays inside the site JSON.
     *
     * @param  array<int, mixed>  $fonts
     */
    private static function fontLinks(array $fonts): string
    {
        if ($fonts === []) {
            return '';
        }
        $links = '<link rel="preconnect" href="https://fonts.googleapis.com">'
            .'<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>';
        foreach ($fonts as $entry) {
            $family = '';
            $weights = '';
            if (is_string($entry)) {
                $parts = explode(':', $entry, 2);
                $family = trim($parts[0]);
                $weights = isset($parts[1]) ? trim($parts[1]) : '';
            } elseif (is_array($entry)) {
                $family = trim((string) ($entry['family'] ?? ''));
                $weights = trim((string) ($entry['weights'] ?? ''));
            }
            if ($family === '') {
                continue;
            }
            $href = 'https://fonts.googleapis.com/css2?family='
                .str_replace(' ', '+', $family);
            if ($weights !== '') {
                $href .= ':wght@'.str_replace(';', ';', $weights);
            }
            $href .= '&display=swap';
            $links .= '<link rel="stylesheet" href="'.self::e($href).'">';
        }

        return $links;
    }

    /**
     * Inline `site.customCss` as a <style> block after the shared
     * stylesheets. This is the JSON-native replacement for per-site
     * site.css files: arbitrary rules live in the site definition so a
     * site can be generated end-to-end from JSON alone.
     *
     * `</style` sequences are stripped so the CSS can't break out of
     * the element.
     */
    private static function customCssStyle(mixed $css): string
    {
        if (! is_string($css) || trim($css) === '') {
            return '';
        }
        // Drop markup that could break out of or abuse the style element:
        // </style sequences and whole <script> blocks.
        $css = (string) preg_replace('#</\s*style#i', '', $css);
        $css = (string) preg_replace('#<script\b.*?</script>#is', '', $css);

        return '<style id="site-custom-css">'."\n".$css."\n".'</style>';
    }

    /**
     * Pusher-protocol WebSocket URL for the configured Reverb server,
     * matching tendrilmesh-control's blade templates. Empty when Reverb
     * isn't configured — clients then fall back to REST polling.
     */
    public static function reverbWsUrl(?string $clientHost = null): string
    {
        $env = static fn (string $key, ?string $default = null): ?string => $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key) ?: $default;

        $key = (string) $env('REVERB_APP_KEY', '');
        if ($key === '') {
            return '';
        }

        $scheme = strtolower((string) $env('REVERB_SCHEME', 'http')) === 'https' ? 'wss' : 'ws';
        $host = self::reverbClientHost((string) $env('REVERB_HOST', 'localhost'), $clientHost);
        $port = (string) $env('REVERB_PORT', '8080');

        return "{$scheme}://{$host}:{$port}/app/{$key}?protocol=7&client=js&version=8.4.0-rc2&flash=false";
    }

    /**
     * Ordered Pusher-protocol WebSocket URLs — primary first, then any
     * REVERB_FANOUT_HOSTS / REVERB_ENDPOINTS backups. The node publishes
     * every broadcast to all of them, so a client that fails over keeps
     * receiving live events. Empty when Reverb isn't configured.
     *
     * @return array<int, string>
     */
    public static function reverbWsUrls(?string $clientHost = null): array
    {
        $env = static fn (string $key, ?string $default = null): ?string => $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key) ?: $default;

        $key = (string) $env('REVERB_APP_KEY', '');
        if ($key === '') {
            return [];
        }

        $build = static function (string $scheme, string $host, int $port) use ($key): string {
            $ws = strtolower($scheme) === 'https' ? 'wss' : 'ws';

            return "{$ws}://{$host}:{$port}/app/{$key}?protocol=7&client=js&version=8.4.0-rc2&flash=false";
        };

        $urls = [];
        $primary = $build(
            strtolower((string) $env('REVERB_SCHEME', 'http')) === 'https' ? 'https' : 'http',
            self::reverbClientHost((string) $env('REVERB_HOST', 'localhost'), $clientHost),
            (int) $env('REVERB_PORT', '8080'),
        );
        $urls[] = $primary;

        // Explicit endpoints (per-endpoint keys possible).
        $raw = (string) $env('REVERB_ENDPOINTS', '');
        if ($raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                foreach ($decoded as $ep) {
                    if (! is_array($ep)) {
                        continue;
                    }
                    $epKey = (string) ($ep['key'] ?? $key);
                    $host = (string) ($ep['host'] ?? '');
                    if ($epKey === '' || $host === '') {
                        continue;
                    }
                    $url = $build(
                        strtolower((string) ($ep['scheme'] ?? 'http')) === 'https' ? 'https' : 'http',
                        $host,
                        (int) ($ep['port'] ?? 8080),
                    );
                    // The URL embeds the app key — endpoints with their
                    // own key need their own URL shape; substitute it.
                    $urls[] = str_replace("/app/{$key}?", "/app/{$epKey}?", $url);
                }
            }
        }

        foreach (array_filter(array_map('trim', explode(',', (string) $env('REVERB_FANOUT_HOSTS', '')))) as $target) {
            $parts = parse_url($target);
            $host = (string) ($parts['host'] ?? '');
            if ($host === '') {
                continue;
            }
            $scheme = ($parts['scheme'] ?? 'http') === 'https' ? 'https' : 'http';
            $urls[] = $build($scheme, $host, (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 8080)));
        }

        return array_values(array_unique($urls));
    }

    /**
     * Client-facing Reverb host. When REVERB_HOST is loopback (dev/LAN
     * setups bind 0.0.0.0 but advertise 127.0.0.1), substitute the host
     * the client actually reached us on — a phone on wifi gets the LAN
     * IP, not an unreachable loopback. Explicit non-loopback
     * REVERB_HOST values (production domains) always win.
     */
    private static function reverbClientHost(string $configured, ?string $clientHost): string
    {
        $loopback = ['127.0.0.1', 'localhost', '::1', '0.0.0.0'];
        if (! in_array($configured, $loopback, true)
            || $clientHost === null || $clientHost === '') {
            return $configured;
        }
        $h = $clientHost;
        if (str_contains($h, '://')) {
            $h = (string) (parse_url($h, PHP_URL_HOST) ?: $h);
        } else {
            $h = (string) preg_replace('/:\d+$/', '', $h);
        }
        if ($h === '' || in_array($h, $loopback, true)) {
            return $configured;
        }

        return $h;
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
