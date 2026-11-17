<?php

declare(strict_types=1);

namespace Trellis\Node\Api;

use Trellis\Node\Content\ContentStore;
use Trellis\Node\Site\SiteConfigStore;

/**
 * Sub-tenant provisioning (H.3 primitive 12).
 *
 * A tenant is a named overlay on a parent site-definition: the node
 * keeps one canonical site-def per domain, and each tenant gets its
 * own slug → deep-merged config (overrides win) plus independent
 * feature flags. Provisioning is admin-only; the merged config is
 * served at /api/tenants/{slug}/site-config so a tenant frontend can
 * boot without a dedicated site-definition file.
 *
 * Routes (all under /api/tenants):
 *   GET    /                     list tenants
 *   POST   /                     create/update {slug,name,base_domain,overrides?,feature_flags?}
 *   GET    /{slug}               detail
 *   PUT    /{slug}/status        {status: active|suspended}
 *   GET    /{slug}/site-config   merged parent config + overrides
 */
final class TenancyApi
{
    public function __construct(
        private readonly ContentStore $store,
        private readonly SiteConfigStore $sites,
    ) {}

    /** @return array{status: int, body: mixed} */
    public function handle(string $method, string $path, array $query, array $input, ?array $actor): array
    {
        $rest = substr($path, strlen('/api/tenants'));
        $rest = $rest === '' ? '/' : $rest;

        if ($rest === '/' && $method === 'GET') {
            return $this->ok(['tenants' => $this->store->tenants($query['status'] ?? null)]);
        }
        if ($rest === '/' && $method === 'POST') {
            return $this->upsert($actor, $input);
        }
        if (preg_match('#^/([a-z0-9][a-z0-9-]*)/site-config$#', $rest, $m) === 1 && $method === 'GET') {
            return $this->tenantSiteConfig($m[1]);
        }
        if (preg_match('#^/([a-z0-9][a-z0-9-]*)/status$#', $rest, $m) === 1 && $method === 'PUT') {
            return $this->setStatus($actor, $m[1], $input);
        }
        if (preg_match('#^/([a-z0-9][a-z0-9-]*)$#', $rest, $m) === 1 && $method === 'GET') {
            $tenant = $this->store->findTenant($m[1]);
            if ($tenant === null) {
                return $this->error('Tenant not found.', 404);
            }

            return $this->ok(['tenant' => $tenant]);
        }

        return $this->error('Not found.', 404);
    }

    private function isAdmin(?array $actor): bool
    {
        return $actor !== null && in_array($actor['role'] ?? '', ['admin', 'superAdmin'], true);
    }

    /** @param  array<string, mixed>|null  $actor  @param  array<string, mixed>  $input */
    private function upsert(?array $actor, array $input): array
    {
        if (! $this->isAdmin($actor)) {
            return $this->error('Admin role required.', 403);
        }
        $slug = strtolower(trim((string) ($input['slug'] ?? '')));
        $name = trim((string) ($input['name'] ?? ''));
        $base = trim((string) ($input['base_domain'] ?? ''));
        if (! preg_match('/^[a-z0-9][a-z0-9-]{1,62}$/', $slug)
            || $name === '' || $base === '') {
            return $this->error('slug, name, and base_domain are required.', 422);
        }
        $overrides = $input['overrides'] ?? [];
        if (! is_array($overrides)) {
            return $this->error('overrides must be an object.', 422);
        }
        $flags = $input['feature_flags'] ?? null;
        $id = $this->store->upsertTenant(
            $slug, $name, $base, $overrides,
            is_array($flags) ? $flags : null,
            $actor['user_id'] ?? null
        );

        return $this->ok(['tenant' => $this->store->findTenant($slug)], isset($input['id']) ? 200 : 201);
    }

    /** @param  array<string, mixed>|null  $actor  @param  array<string, mixed>  $input */
    private function setStatus(?array $actor, string $slug, array $input): array
    {
        if (! $this->isAdmin($actor)) {
            return $this->error('Admin role required.', 403);
        }
        $status = (string) ($input['status'] ?? '');
        if (! in_array($status, ['active', 'suspended'], true)) {
            return $this->error('status must be active or suspended.', 422);
        }
        if ($this->store->findTenant($slug) === null) {
            return $this->error('Tenant not found.', 404);
        }
        $this->store->setTenantStatus($slug, $status);

        return $this->ok(['tenant' => $this->store->findTenant($slug)]);
    }

    /** Merged parent site-definition + tenant overrides. */
    private function tenantSiteConfig(string $slug): array
    {
        $tenant = $this->store->findTenant($slug);
        if ($tenant === null || ($tenant['status'] ?? '') !== 'active') {
            return $this->error('Tenant not found.', 404);
        }
        try {
            $base = $this->sites->forDomain($tenant['base_domain']);
        } catch (\RuntimeException) {
            return $this->error('Base site definition not found.', 404);
        }
        $merged = $this->deepMerge($base, $tenant['overrides'] ?? []);
        $merged['tenant'] = [
            'slug' => $tenant['slug'],
            'name' => $tenant['name'],
            'feature_flags' => $tenant['feature_flags'] ?? [],
        ];

        return $this->ok(['site' => $merged]);
    }

    /**
     * Recursive merge: override scalars/arrays replace base values;
     * associative arrays merge key-by-key. Lists replace wholesale.
     *
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function deepMerge(array $base, array $overrides): array
    {
        foreach ($overrides as $key => $value) {
            if (is_array($value) && isset($base[$key]) && is_array($base[$key])
                && $this->isAssoc($base[$key]) && $this->isAssoc($value)) {
                $base[$key] = $this->deepMerge($base[$key], $value);
            } else {
                $base[$key] = $value;
            }
        }

        return $base;
    }

    /** @param array<mixed> $arr */
    private function isAssoc(array $arr): bool
    {
        return $arr !== [] && array_keys($arr) !== range(0, count($arr) - 1);
    }

    /** @return array{status: int, body: mixed} */
    private function ok(mixed $body, int $status = 200): array
    {
        return ['status' => $status, 'body' => $body];
    }

    private function error(string $message, int $status = 400): array
    {
        return ['status' => $status, 'body' => ['error' => $message]];
    }
}
