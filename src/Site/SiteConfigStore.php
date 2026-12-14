<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Site;

use TendrilMesh\Node\Config\NodeConfig;

/**
 * Loads site-definition JSON scripts from storage/site-definitions/.
 *
 * A node is provisioned by dropping `{domain}.json` files into that
 * directory — the "JSON creation script". The file for the request's Host
 * (or TENDRILMESH_SITE_DOMAIN when set, for single-site nodes) becomes the
 * site's runtime configuration, served to the Dart WASM frontend via
 * /api/site-config and /api/page-config.
 */
final class SiteConfigStore
{
    /** @var array<string, array<string, mixed>> */
    private array $cache = [];

    /** @var array<string, object> */
    private array $objectCache = [];

    public function __construct(private readonly NodeConfig $config) {}

    /**
     * Resolve the site-definition domain for a request host.
     */
    public function domainFor(string $host): string
    {
        if ($this->config->defaultSite !== null && $this->config->defaultSite !== '') {
            return $this->config->defaultSite;
        }

        // Strip port and normalize case
        $host = strtolower($host);
        if (str_contains($host, ':')) {
            $host = explode(':', $host, 2)[0];
        }

        return $host;
    }

    /**
     * Load the full site configuration for a request host.
     *
     * @return array<string, mixed>
     *
     * @throws \RuntimeException when no definition exists for the domain
     */
    public function forDomain(string $host): array
    {
        $domain = $this->domainFor($host);

        if (isset($this->cache[$domain])) {
            return $this->cache[$domain];
        }

        $path = $this->definitionPath($domain);
        if ($path === null) {
            throw new \RuntimeException("No site definition found for domain: {$domain}");
        }

        $config = json_decode((string) file_get_contents($path), true);
        if (! is_array($config)) {
            throw new \RuntimeException("Invalid JSON in site definition: {$path}");
        }

        return $this->cache[$domain] = $config;
    }

    /**
     * Load the site definition preserving the JSON object/array distinction.
     *
     * json_decode(..., true) collapses empty objects ({}) into empty arrays,
     * which re-encode as [] and break the Dart models (e.g. a section's
     * "config": {}). This variant keeps stdClass objects so API responses
     * round-trip the definition faithfully.
     */
    public function objectForDomain(string $host): object
    {
        $domain = $this->domainFor($host);

        if (isset($this->objectCache[$domain])) {
            return $this->objectCache[$domain];
        }

        $path = $this->definitionPath($domain);
        if ($path === null) {
            throw new \RuntimeException("No site definition found for domain: {$domain}");
        }

        $config = json_decode((string) file_get_contents($path));
        if (! $config instanceof \stdClass) {
            throw new \RuntimeException("Invalid JSON in site definition: {$path}");
        }

        return $this->objectCache[$domain] = $config;
    }

    /**
     * Persist a mutated site-definition object tree back to its JSON file.
     *
     * Writes the stdClass tree so empty JSON objects ({}) survive the round
     * trip — assoc arrays would re-encode them as []. Clears both caches.
     *
     * @throws \RuntimeException when no definition file exists for the domain
     */
    public function saveForDomain(string $host, object $config): void
    {
        $domain = $this->domainFor($host);
        $path = $this->definitionPath($domain);
        if ($path === null) {
            throw new \RuntimeException("No site definition found for domain: {$domain}");
        }

        $json = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false || file_put_contents($path, $json."\n") === false) {
            throw new \RuntimeException("Failed to write site definition: {$path}");
        }

        unset($this->cache[$domain], $this->objectCache[$domain]);
    }

    /**
     * Write a brand-new site definition for a domain (e.g. provisioning an
     * approved website request). Fails if the file already exists.
     *
     * @throws \RuntimeException on invalid domain, existing file, or write failure
     */
    public function createForDomain(string $domain, object $config): void
    {
        $domain = strtolower(trim($domain));
        if (! preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $domain)) {
            throw new \RuntimeException("Invalid domain: {$domain}");
        }

        $dir = $this->definitionsDir();
        if (! is_dir($dir) && ! mkdir($dir, 0755, true)) {
            throw new \RuntimeException("Failed to create definitions dir: {$dir}");
        }

        $path = "{$dir}/{$domain}.json";
        if (is_file($path)) {
            throw new \RuntimeException("Site definition already exists for domain: {$domain}");
        }

        $json = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false || file_put_contents($path, $json."\n") === false) {
            throw new \RuntimeException("Failed to write site definition: {$path}");
        }

        unset($this->cache[$domain], $this->objectCache[$domain]);
    }

    /**
     * Find a page by route or slug on the object-preserving tree.
     */
    public function pageObjectForRoute(object $config, ?string $route): ?object
    {
        if ($route === null) {
            return null;
        }

        foreach ($config->pages ?? [] as $page) {
            if (! $page instanceof \stdClass) {
                continue;
            }
            if (($page->route ?? null) === $route || ($page->slug ?? null) === $route) {
                return $page;
            }
        }

        return null;
    }

    /**
     * Find a page by route or slug, mirroring tendrilmesh-control's loadPage().
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>|null
     */
    public function pageForRoute(array $config, ?string $route): ?array
    {
        if ($route === null) {
            return null;
        }

        foreach ($config['pages'] ?? [] as $page) {
            if (($page['route'] ?? null) === $route || ($page['slug'] ?? null) === $route) {
                return $page;
            }
        }

        return null;
    }

    /**
     * List domains that have a site definition on disk.
     *
     * @return array<int, string>
     */
    public function domains(): array
    {
        $dir = $this->definitionsDir();
        if (! is_dir($dir)) {
            return [];
        }

        $domains = [];
        foreach (glob("{$dir}/*.json") ?: [] as $file) {
            $domains[] = pathinfo($file, PATHINFO_FILENAME);
        }

        return $domains;
    }

    private function definitionsDir(): string
    {
        return rtrim($this->config->storagePath, '/').'/site-definitions';
    }

    private function definitionPath(string $domain): ?string
    {
        // Prevent path traversal — domain must be a bare hostname
        if (! preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $domain)) {
            return null;
        }

        $path = "{$this->definitionsDir()}/{$domain}.json";

        return is_file($path) ? $path : null;
    }
}
