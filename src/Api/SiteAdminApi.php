<?php

declare(strict_types=1);

namespace Trellis\Node\Api;

use stdClass;
use Trellis\Node\Content\ContentStore;
use Trellis\Node\Site\SiteConfigStore;

/**
 * Admin site-management API backing the dashboard site_configurator widget,
 * plus the section-content CMS endpoints (/api/content).
 *
 * Mirrors trellis-control's SiteConfigController + ContentController
 * contracts: config mutations run against the object-preserving site
 * definition tree and persist back to the domain's JSON file, so empty
 * objects ({}) survive edits. Section content lives in the
 * section_contents table and merges into page-config at read time.
 */
final class SiteAdminApi
{
    public function __construct(
        private readonly SiteConfigStore $sites,
        private readonly ContentStore $store,
    ) {}

    private function isAdmin(array $actor): bool
    {
        return ($actor['role'] ?? '') === 'admin' || ($actor['role'] ?? '') === 'superAdmin';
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

    // ------------------------------------------------------------------
    // /api/admin/* — site configuration (admin only)
    // ------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: mixed}|null  null when not our path
     */
    public function admin(string $method, string $path, string $host, array $query, array $input, array $actor): ?array
    {
        if (! $this->isAdmin($actor)) {
            return $this->error('Admin access required', 403);
        }

        try {
            return match (true) {
                $method === 'GET' && $path === '/api/admin/site-config' => $this->showSiteConfig($host),
                $method === 'PUT' && $path === '/api/admin/site-config' => $this->updateSiteConfig($host, $input),
                $method === 'GET' && $path === '/api/admin/pages' => $this->listPages($host),
                $method === 'POST' && $path === '/api/admin/pages' => $this->storePage($host, $input),
                $method === 'GET' && $path === '/api/admin/design-tokens' => $this->showDesignTokens($host),
                $method === 'PUT' && $path === '/api/admin/design-tokens' => $this->updateDesignTokens($host, $input),
                $method === 'GET' && preg_match('#^/api/admin/pages/([^/]+)/sections$#', $path, $m) === 1
                    => $this->listSections($host, rawurldecode($m[1])),
                $method === 'POST' && preg_match('#^/api/admin/pages/([^/]+)/sections$#', $path, $m) === 1
                    => $this->storeSection($host, rawurldecode($m[1]), $input),
                $method === 'PUT' && preg_match('#^/api/admin/pages/([^/]+)/sections/([^/]+)$#', $path, $m) === 1
                    => $this->updateSection($host, rawurldecode($m[1]), rawurldecode($m[2]), $input),
                $method === 'DELETE' && preg_match('#^/api/admin/pages/([^/]+)/sections/([^/]+)$#', $path, $m) === 1
                    => $this->destroySection($host, rawurldecode($m[1]), rawurldecode($m[2])),
                $method === 'PUT' && preg_match('#^/api/admin/pages/([^/]+)$#', $path, $m) === 1
                    => $this->updatePage($host, rawurldecode($m[1]), $input),
                $method === 'DELETE' && preg_match('#^/api/admin/pages/([^/]+)$#', $path, $m) === 1
                    => $this->destroyPage($host, rawurldecode($m[1])),
                default => null,
            };
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage(), 404);
        }
    }

    // ------------------------------------------------------------------
    // /api/content — section content rows (GET any user, writes admin)
    // ------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $input
     * @param  array{name: string, user_id: int|null, role: string, kind: string}|null  $actor
     */
    public function content(string $method, string $path, array $query, array $input, ?array $actor): array
    {
        if ($actor === null) {
            return $this->error('Unauthenticated', 401);
        }

        $id = null;
        if (preg_match('#^/api/content/(\d+)$#', $path, $m) === 1) {
            $id = (int) $m[1];
        }

        if ($method === 'GET' && $id === null) {
            $pageSlug = isset($query['page_slug']) ? (string) $query['page_slug'] : null;

            return $this->ok($this->store->sectionContents($pageSlug));
        }

        if ($method === 'GET' && $id !== null) {
            $row = $this->store->findSectionContent($id);

            return $row === null ? $this->error('Not found', 404) : $this->ok($row);
        }

        if (! $this->isAdmin($actor)) {
            return $this->error('Admin access required', 403);
        }

        return match (true) {
            $method === 'POST' && $id === null => $this->createContent($input),
            $method === 'PUT' && $id !== null => $this->updateContent($id, $input),
            $method === 'DELETE' && $id !== null => $this->deleteContent($id),
            default => $this->error('Method not allowed', 405),
        };
    }

    // ------------------------------------------------------------------
    // Site config
    // ------------------------------------------------------------------

    /** @return array{status: int, body: mixed} */
    private function showSiteConfig(string $host): array
    {
        return $this->ok($this->sites->objectForDomain($host));
    }

    /** @param array<string, mixed> $input */
    private function updateSiteConfig(string $host, array $input): array
    {
        $partial = $input['config'] ?? null;
        if (! is_array($partial)) {
            return $this->error('config is required', 422);
        }

        return $this->modifyConfig($host, function (stdClass $config) use ($partial): void {
            $this->mergeInto($config, $this->toObject($partial));
        });
    }

    // ------------------------------------------------------------------
    // Pages
    // ------------------------------------------------------------------

    /** @return array{status: int, body: mixed} */
    private function listPages(string $host): array
    {
        $config = $this->sites->objectForDomain($host);

        return $this->ok(['pages' => $config->pages ?? []]);
    }

    /** @param array<string, mixed> $input */
    private function storePage(string $host, array $input): array
    {
        $slug = (string) ($input['slug'] ?? '');
        $title = (string) ($input['title'] ?? '');
        $route = (string) ($input['route'] ?? '');
        if ($slug === '' || $title === '' || $route === '') {
            return $this->error('slug, title and route are required', 422);
        }
        if (preg_match('/^[a-z0-9-]+$/', $slug) !== 1) {
            return $this->error('slug must match ^[a-z0-9-]+$', 422);
        }

        return $this->modifyConfig($host, function (stdClass $config) use ($input, $slug): void {
            foreach ($this->pages($config) as $page) {
                if (($page->slug ?? null) === $slug) {
                    throw new \RuntimeException("Page with slug '{$slug}' already exists.");
                }
            }

            $page = new stdClass;
            foreach (['slug', 'title', 'route', 'auth', 'meta', 'seo', 'sections'] as $key) {
                if (array_key_exists($key, $input)) {
                    $page->{$key} = $this->toObject($input[$key]);
                }
            }
            $config->pages[] = $page;
        });
    }

    /** @param array<string, mixed> $input */
    private function updatePage(string $host, string $slug, array $input): array
    {
        return $this->modifyConfig($host, function (stdClass $config) use ($slug, $input): void {
            $page = $this->findPage($config, $slug)
                ?? throw new \RuntimeException("Page '{$slug}' not found.");
            foreach (['title', 'route', 'auth', 'meta', 'seo', 'sections'] as $key) {
                if (array_key_exists($key, $input)) {
                    $page->{$key} = $this->toObject($input[$key]);
                }
            }
        });
    }

    private function destroyPage(string $host, string $slug): array
    {
        return $this->modifyConfig($host, function (stdClass $config) use ($slug): void {
            $before = count($this->pages($config));
            $config->pages = array_values(array_filter(
                $this->pages($config),
                fn ($p) => ($p->slug ?? null) !== $slug
            ));
            if (count($config->pages) === $before) {
                throw new \RuntimeException("Page '{$slug}' not found.");
            }
        });
    }

    // ------------------------------------------------------------------
    // Sections
    // ------------------------------------------------------------------

    /** @return array{status: int, body: mixed} */
    private function listSections(string $host, string $slug): array
    {
        $config = $this->sites->objectForDomain($host);
        $page = $this->findPage($config, $slug);
        if ($page === null) {
            return $this->error("Page '{$slug}' not found.", 404);
        }

        return $this->ok(['sections' => $page->sections ?? []]);
    }

    /** @param array<string, mixed> $input */
    private function storeSection(string $host, string $slug, array $input): array
    {
        $id = (string) ($input['id'] ?? '');
        $type = (string) ($input['type'] ?? '');
        if ($id === '' || $type === '') {
            return $this->error('id and type are required', 422);
        }

        return $this->modifyConfig($host, function (stdClass $config) use ($slug, $input, $id): void {
            $page = $this->findPage($config, $slug)
                ?? throw new \RuntimeException("Page '{$slug}' not found.");
            $sections = $this->sections($page);
            foreach ($sections as $section) {
                if (($section->id ?? null) === $id) {
                    throw new \RuntimeException("Section '{$id}' already exists on page '{$slug}'.");
                }
            }

            $section = new stdClass;
            $section->id = $id;
            $section->type = (string) $input['type'];
            foreach (['config', 'content'] as $key) {
                if (array_key_exists($key, $input)) {
                    $section->{$key} = $this->toObject($input[$key]);
                }
            }
            $page->sections[] = $section;
        });
    }

    /** @param array<string, mixed> $input */
    private function updateSection(string $host, string $slug, string $sectionId, array $input): array
    {
        return $this->modifyConfig($host, function (stdClass $config) use ($slug, $sectionId, $input): void {
            $page = $this->findPage($config, $slug)
                ?? throw new \RuntimeException("Page '{$slug}' not found.");
            $found = false;
            foreach ($this->sections($page) as $section) {
                if (($section->id ?? null) === $sectionId) {
                    foreach (['type', 'config', 'content'] as $key) {
                        if (array_key_exists($key, $input)) {
                            $section->{$key} = $this->toObject($input[$key]);
                        }
                    }
                    $found = true;
                    break;
                }
            }
            if (! $found) {
                throw new \RuntimeException("Section '{$sectionId}' not found on page '{$slug}'.");
            }
        });
    }

    private function destroySection(string $host, string $slug, string $sectionId): array
    {
        return $this->modifyConfig($host, function (stdClass $config) use ($slug, $sectionId): void {
            $page = $this->findPage($config, $slug)
                ?? throw new \RuntimeException("Page '{$slug}' not found.");
            $before = count($this->sections($page));
            $page->sections = array_values(array_filter(
                $this->sections($page),
                fn ($s) => ($s->id ?? null) !== $sectionId
            ));
            if (count($page->sections) === $before) {
                throw new \RuntimeException("Section '{$sectionId}' not found on page '{$slug}'.");
            }
        });
    }

    // ------------------------------------------------------------------
    // Design tokens
    // ------------------------------------------------------------------

    /** @return array{status: int, body: mixed} */
    private function showDesignTokens(string $host): array
    {
        $config = $this->sites->objectForDomain($host);
        // Definitions keep tokens at site.designTokens; fall back to a
        // top-level designTokens for Laravel-shaped configs.
        $tokens = $config->site->designTokens ?? $config->designTokens ?? new stdClass;

        return $this->ok(['design_tokens' => $tokens]);
    }

    /** @param array<string, mixed> $input */
    private function updateDesignTokens(string $host, array $input): array
    {
        $tokens = $input['design_tokens'] ?? null;
        if (! is_array($tokens)) {
            return $this->error('design_tokens is required', 422);
        }

        return $this->modifyConfig($host, function (stdClass $config) use ($tokens): void {
            if (! isset($config->site) || ! $config->site instanceof stdClass) {
                $config->site = new stdClass;
            }
            $config->site->designTokens = $this->toObject($tokens);
        });
    }

    // ------------------------------------------------------------------
    // Section content rows
    // ------------------------------------------------------------------

    /** @param array<string, mixed> $input */
    private function createContent(array $input): array
    {
        if (($input['page_slug'] ?? '') === '' || ($input['section_id'] ?? '') === '') {
            return $this->error('page_slug and section_id are required', 422);
        }
        $id = $this->store->createSectionContent($input);
        $row = $this->store->findSectionContent($id);

        return $this->ok($row, 201);
    }

    /** @param array<string, mixed> $input */
    private function updateContent(int $id, array $input): array
    {
        if (! $this->store->updateSectionContent($id, $input)) {
            return $this->error('Not found', 404);
        }

        return $this->ok($this->store->findSectionContent($id));
    }

    private function deleteContent(int $id): array
    {
        return $this->store->deleteSectionContent($id)
            ? $this->ok(['ok' => true])
            : $this->error('Not found', 404);
    }

    // ------------------------------------------------------------------
    // Object-tree helpers
    // ------------------------------------------------------------------

    /**
     * Load → mutate → validate-ish → persist → return fresh config.
     *
     * @param  \Closure(stdClass): void  $mutate
     * @return array{status: int, body: mixed}
     */
    private function modifyConfig(string $host, \Closure $mutate): array
    {
        try {
            $config = $this->sites->objectForDomain($host);
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage(), 404);
        }

        try {
            $mutate($config);
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage(), 422);
        }

        try {
            $this->sites->saveForDomain($host, $config);
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage(), 500);
        }

        return $this->ok($config);
    }

    /** @return array<int, stdClass> */
    private function pages(stdClass $config): array
    {
        if (! isset($config->pages) || ! is_array($config->pages)) {
            $config->pages = [];
        }

        return $config->pages;
    }

    private function findPage(stdClass $config, string $slug): ?stdClass
    {
        foreach ($this->pages($config) as $page) {
            if ($page instanceof stdClass && ($page->slug ?? null) === $slug) {
                return $page;
            }
        }

        return null;
    }

    /** @return array<int, stdClass> */
    private function sections(stdClass $page): array
    {
        if (! isset($page->sections) || ! is_array($page->sections)) {
            $page->sections = [];
        }

        return $page->sections;
    }

    /**
     * Recursively merge an incoming object tree into the base, preserving
     * stdClass objects (Laravel array_replace_recursive semantics for maps;
     * lists replace wholesale).
     */
    private function mergeInto(stdClass $base, stdClass $incoming): void
    {
        foreach (get_object_vars($incoming) as $key => $value) {
            $existing = $base->{$key} ?? null;
            if ($existing instanceof stdClass && $value instanceof stdClass) {
                $this->mergeInto($existing, $value);
            } else {
                $base->{$key} = $value;
            }
        }
    }

    /**
     * Convert a decoded-JSON value (arrays/objects/scalars) into the
     * object-preserving tree shape: assoc arrays → stdClass, lists stay lists.
     */
    private function toObject(mixed $value): mixed
    {
        if (is_array($value)) {
            if ($value === [] || array_is_list($value)) {
                return array_map(fn ($v) => $this->toObject($v), $value);
            }
            $obj = new stdClass;
            foreach ($value as $k => $v) {
                $obj->{$k} = $this->toObject($v);
            }

            return $obj;
        }

        return $value;
    }
}
