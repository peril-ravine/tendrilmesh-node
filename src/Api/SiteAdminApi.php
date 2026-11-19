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
     * @return array{status: int, body: mixed}|null null when not our path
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
                $method === 'GET' && preg_match('#^/api/admin/pages/([^/]+)/sections$#', $path, $m) === 1 => $this->listSections($host, rawurldecode($m[1]), $query),
                $method === 'POST' && preg_match('#^/api/admin/pages/([^/]+)/sections$#', $path, $m) === 1 => $this->storeSection($host, rawurldecode($m[1]), $input),
                $method === 'PUT' && preg_match('#^/api/admin/pages/([^/]+)/sections/([^/]+)$#', $path, $m) === 1 => $this->updateSection($host, rawurldecode($m[1]), rawurldecode($m[2]), $input),
                $method === 'DELETE' && preg_match('#^/api/admin/pages/([^/]+)/sections/([^/]+)$#', $path, $m) === 1 => $this->destroySection($host, rawurldecode($m[1]), rawurldecode($m[2])),
                $method === 'PUT' && preg_match('#^/api/admin/pages/([^/]+)$#', $path, $m) === 1 => $this->updatePage($host, rawurldecode($m[1]), $input),
                $method === 'DELETE' && preg_match('#^/api/admin/pages/([^/]+)$#', $path, $m) === 1 => $this->destroyPage($host, rawurldecode($m[1])),
                $method === 'GET' && $path === '/api/admin/website-requests' => $this->websiteRequests($query),
                $method === 'PUT' && preg_match('#^/api/admin/website-requests/(\d+)/approve$#', $path, $m) === 1 => $this->approveRequest((int) $m[1], $input, $actor),
                $method === 'PUT' && preg_match('#^/api/admin/website-requests/(\d+)/reject$#', $path, $m) === 1 => $this->rejectRequest((int) $m[1], $input, $actor),
                $method === 'GET' && $path === '/api/admin/messages' => $this->ok($this->store->messagesPage(
                    (string) ($query['status'] ?? 'new'),
                    (int) ($query['per_page'] ?? 50),
                )),
                $method === 'PUT' && preg_match('#^/api/admin/messages/(\d+)/status$#', $path, $m) === 1 => $this->setMessageStatus((int) $m[1], $input),
                $method === 'GET' && $path === '/api/admin/newsletter-subscribers' => $this->ok(['subscribers' => array_map(
                    static fn (array $row): array => $row + [
                        'date_label' => substr((string) ($row['created_at'] ?? ''), 0, 10),
                    ],
                    $this->store->newsletterSubscribers(),
                )]),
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
    private function listSections(string $host, string $slug, array $query = []): array
    {
        $config = $this->sites->objectForDomain($host);
        $page = $this->findPage($config, $slug);
        if ($page === null) {
            return $this->error("Page '{$slug}' not found.", 404);
        }

        // Optional ?types=body,hero filter + display-ready preview —
        // server-driven templates can't strip HTML or filter lists.
        $types = isset($query['types']) && $query['types'] !== ''
            ? array_filter(array_map('trim', explode(',', (string) $query['types'])))
            : [];
        $sections = [];
        foreach ($page->sections ?? [] as $section) {
            if ($types !== [] && ! in_array((string) ($section->type ?? ''), $types, true)) {
                continue;
            }
            $sections[] = $this->sectionListItem($section);
        }

        return $this->ok(['page' => $slug, 'sections' => $sections]);
    }

    /** List-shaped section row with a text preview of content.html. */
    private function sectionListItem(object $section): array
    {
        $item = json_decode(json_encode($section), true) ?: [];
        $html = (string) ($item['content']['html'] ?? '');
        $flat = trim((string) preg_replace('/\s+/', ' ', strip_tags($html)));
        $item['preview'] = mb_strlen($flat) > 90 ? mb_substr($flat, 0, 90).'…' : $flat;

        return $item;
    }

    /** @param array<string, mixed> $input */
    private function storeSection(string $host, string $slug, array $input): array
    {
        $id = (string) ($input['id'] ?? '');
        // Templates send a flat {id, html} body — type defaults to the
        // common 'body' section and html folds into content.html.
        $type = (string) ($input['type'] ?? 'body');
        if ($id === '' || $type === '') {
            return $this->error('id and type are required', 422);
        }
        if (! isset($input['content']) && isset($input['html'])) {
            $input['content'] = ['html' => (string) $input['html']];
        }
        unset($input['html']);
        $input['type'] = $type;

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
                    // Flat `html` field merges into content.html without
                    // disturbing sibling content keys (template forms).
                    if (array_key_exists('html', $input)) {
                        $content = $section->content ?? new stdClass;
                        if (is_array($content)) {
                            $content = $this->toObject($content);
                        }
                        $content->html = (string) $input['html'];
                        $section->content = $content;
                    }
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
    // Website requests (public wizard submit + admin review/provisioning)
    // ------------------------------------------------------------------

    /**
     * POST /api/wizard/submit — public, rate-limited to 5/hour per IP
     * (counted via the request log, mirroring trellis-control's limiter).
     *
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: mixed}
     */
    public function wizardSubmit(array $input, ?string $ip): array
    {
        if ($this->store->countRequestsSince('POST', '/api/wizard/submit', $ip, '-1 hour') >= 5) {
            return $this->error('Too many requests. Please try again later.', 429);
        }

        foreach (['contact_name', 'contact_email', 'business_name'] as $field) {
            if (($input[$field] ?? '') === '') {
                return $this->error("{$field} is required", 422);
            }
        }
        if (! filter_var($input['contact_email'], FILTER_VALIDATE_EMAIL)) {
            return $this->error('contact_email must be a valid email', 422);
        }
        $type = (string) ($input['website_type'] ?? 'single');
        if (! in_array($type, ['single', 'cms', 'corporate'], true)) {
            return $this->error('website_type must be single, cms or corporate', 422);
        }

        $request = $this->store->createWebsiteRequest($input);

        return $this->ok([
            'message' => 'Your request has been received. We will be in touch soon.',
            'token' => $request['token'],
        ], 201);
    }

    /** @param array<string, mixed> $query */
    private function websiteRequests(array $query): array
    {
        $status = (string) ($query['status'] ?? 'pending');
        $perPage = (int) ($query['per_page'] ?? 20);
        $page = (int) ($query['page'] ?? 1);

        return $this->ok($this->store->websiteRequestsPage($status, $perPage, $page));
    }

    /** @param array<string, mixed> $input @param array{name: string, user_id: int|null, role: string, kind: string} $actor */
    private function approveRequest(int $id, array $input, array $actor): array
    {
        $request = $this->store->findWebsiteRequest($id);
        if ($request === null) {
            return $this->error('Not found', 404);
        }
        if (($request['status'] ?? '') !== 'pending') {
            return $this->error('Request is not pending.', 422);
        }

        $domain = strtolower(trim((string) ($input['domain'] ?? '')));
        if ($domain === '') {
            return $this->error('domain is required', 422);
        }

        try {
            $this->sites->createForDomain($domain, $this->siteDefinitionFor($request, $domain));
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage(), 422);
        }

        $updated = $this->store->reviewWebsiteRequest(
            $id, 'approved', $input['notes'] ?? null, $actor['user_id'] ?? null, $domain
        );

        return $this->ok([
            'request' => $updated,
            'site' => ['domain' => $domain, 'config_path' => "site-definitions/{$domain}.json"],
        ]);
    }

    /** @param array<string, mixed> $input @param array{name: string, user_id: int|null, role: string, kind: string} $actor */
    private function rejectRequest(int $id, array $input, array $actor): array
    {
        $request = $this->store->findWebsiteRequest($id);
        if ($request === null) {
            return $this->error('Not found', 404);
        }
        if (($request['status'] ?? '') !== 'pending') {
            return $this->error('Request is not pending.', 422);
        }

        return $this->ok($this->store->reviewWebsiteRequest(
            $id, 'rejected', $input['notes'] ?? null, $actor['user_id'] ?? null
        ));
    }

    /**
     * Generate a minimal site definition for an approved request: header +
     * hero + body + footer on the home page, plus a body page per requested
     * page name. requested_config.colors feeds colorScheme/designTokens.
     *
     * @param  array<string, mixed>  $request
     */
    // ------------------------------------------------------------------
    // Public form endpoints: contact messages + newsletter signup
    // ------------------------------------------------------------------

    /** @param array<string, mixed> $input */
    public function contactSubmit(array $input, ?string $ip): array
    {
        if ($this->store->countRequestsSince('POST', '/api/contact', $ip, '-1 hour') >= 10) {
            return $this->error('Too many messages — please try again later', 429);
        }

        $name = trim((string) ($input['name'] ?? ''));
        $email = trim((string) ($input['email'] ?? ''));
        $body = trim((string) ($input['body'] ?? $input['message'] ?? ''));

        if ($name === '' || $body === '') {
            return $this->error('name and message are required', 422);
        }
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return $this->error('Invalid email address', 422);
        }

        $id = $this->store->createMessage([
            'name' => $name,
            'email' => $email,
            'subject' => $input['subject'] ?? null,
            'body' => $body,
        ]);

        return $this->ok(['ok' => true, 'id' => $id], 201);
    }

    /** @param array<string, mixed> $input */
    public function newsletterSubscribe(array $input): array
    {
        $email = strtolower(trim((string) ($input['email'] ?? '')));
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return $this->error('A valid email is required', 422);
        }

        $added = $this->store->subscribeNewsletter([
            'email' => $email,
            'name' => $input['name'] ?? null,
            'source' => $input['source'] ?? 'site',
        ]);

        return $this->ok(['ok' => true, 'subscribed' => $added]);
    }

    /**
     * Public analytics ingest — mirrors Control's /analytics/event.
     * Whitelisted event types only; fire-and-forget from the client.
     *
     * @param  array<string, mixed>  $input
     */
    public function analyticsEvent(array $input, ?string $ip): array
    {
        $type = (string) ($input['event_type'] ?? '');
        if (! in_array($type, ['pageview', 'click', 'session_start', 'session_end'], true)) {
            return $this->error('Unknown event_type', 422);
        }

        $this->store->recordAnalyticsEvent([
            'event_type' => $type,
            'session_id' => isset($input['session_id']) ? substr((string) $input['session_id'], 0, 64) : null,
            'page_slug' => isset($input['page_slug']) ? substr((string) $input['page_slug'], 0, 500) : null,
            'referrer' => isset($input['referrer']) ? substr((string) $input['referrer'], 0, 500) : null,
            'metadata' => is_array($input['metadata'] ?? null) ? $input['metadata'] : null,
        ], $ip);

        return $this->ok(['ok' => true]);
    }

    /** @param array<string, mixed> $input */
    private function setMessageStatus(int $id, array $input): array
    {
        $status = (string) ($input['status'] ?? '');
        if (! in_array($status, ['new', 'read', 'archived'], true)) {
            return $this->error('status must be new, read or archived', 422);
        }
        if (! $this->store->setMessageStatus($id, $status)) {
            return $this->error('Message not found', 404);
        }

        return $this->ok(['ok' => true]);
    }

    private function siteDefinitionFor(array $request, string $domain): stdClass
    {
        $cfg = is_array($request['requested_config'] ?? null) ? $request['requested_config'] : [];
        $business = (string) $request['business_name'];
        $colors = is_array($cfg['colors'] ?? null) ? $this->toObject($cfg['colors']) : new stdClass;

        $site = new stdClass;
        $site->title = $business;
        $site->description = (string) ($cfg['description'] ?? '');
        $site->domain = $domain;
        $site->colorScheme = $colors;
        $site->designTokens = new stdClass;
        $site->seo = new stdClass;

        $nav = [];
        $pages = [];

        $homeSections = $this->generatedSections($business, $cfg, true, $nav);
        $pages[] = $this->generatedPage('home', 'Home', '/', $homeSections);

        foreach ((array) ($cfg['pages'] ?? []) as $pageName) {
            if (! is_string($pageName) || trim($pageName) === '') {
                continue;
            }
            $slug = $this->slugify($pageName);
            if ($slug === '' || $slug === 'home') {
                continue;
            }
            $title = ucfirst($pageName);
            $nav[] = ['text' => $title, 'link' => "/{$slug}"];
            $pages[] = $this->generatedPage($slug, $title, "/{$slug}",
                $this->generatedSections($title, $cfg, false, $nav));
        }

        // Rebuild header nav now that all pages are known
        foreach ($pages as $page) {
            foreach ($page->sections ?? [] as $section) {
                if (($section->type ?? null) === 'header') {
                    $section->content = $this->toObject(['navigation' => $nav]);
                }
            }
        }

        $config = new stdClass;
        $config->site = $site;
        $config->pages = $pages;

        return $config;
    }

    /**
     * @param  array<string, mixed>  $cfg
     * @param  array<int, array{text: string, link: string}>  $nav
     * @return array<int, stdClass>
     */
    private function generatedSections(string $title, array $cfg, bool $isHome, array &$nav): array
    {
        $nav[] = ['text' => $isHome ? 'Home' : $title, 'link' => $isHome ? '/' : '/'.$this->slugify($title)];

        $header = new stdClass;
        $header->id = 'header-main';
        $header->type = 'header';
        $header->config = new stdClass;
        $header->content = new stdClass;

        $hero = new stdClass;
        $hero->id = 'hero-main';
        $hero->type = 'hero';
        $hero->config = new stdClass;
        $heroContent = new stdClass;
        $heroContent->heading = $title;
        $heroContent->subheading = (string) ($cfg['tagline'] ?? '');
        $hero->content = $heroContent;

        $body = new stdClass;
        $body->id = 'body-main';
        $body->type = 'body';
        $body->config = new stdClass;
        $body->content = '<div style="max-width:800px;margin:2rem auto;padding:0 1rem">'
            .'<h2>'.htmlspecialchars($title).'</h2>'
            .'<p>'.htmlspecialchars((string) ($cfg['description'] ?? 'Content coming soon.')).'</p></div>';

        $footer = new stdClass;
        $footer->id = 'footer-main';
        $footer->type = 'footer';
        $footer->config = new stdClass;
        $footerContent = new stdClass;
        $footerContent->text = '© '.date('Y').' '.$title;
        $footer->content = $footerContent;

        return [$header, $hero, $body, $footer];
    }

    /** @param  array<int, stdClass>  $sections */
    private function generatedPage(string $slug, string $title, string $route, array $sections): stdClass
    {
        $page = new stdClass;
        $page->slug = $slug;
        $page->title = $title;
        $page->route = $route;
        $page->sections = $sections;

        return $page;
    }

    private function slugify(string $value): string
    {
        $slug = strtolower(trim($value));
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';

        return trim($slug, '-');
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
