<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Api;

use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Content\ContentStore;
use TendrilMesh\Node\Site\SiteConfigStore;

/**
 * Digital commons API backing the digital_commons dashboard widget.
 *
 * Covers the routes the widget actually calls: resource browse/search/
 * CRUD, file upload/download, rating, share, and tag/category/trending
 * listings. Access requires reputation >= 10 (admins and service tokens
 * bypass), matching the tendrilmesh-control enforcement.
 */
final class DigitalCommonsApi
{
    private const MIN_REPUTATION = 10.0;

    private const MAX_UPLOAD_BYTES = 50 * 1024 * 1024;

    private ?string $requestHost = null;

    /** @var array<string, bool> hosts already scanned for declared groups */
    private array $declaredGroupsChecked = [];

    public function __construct(
        private readonly ContentStore $store,
        private readonly NodeConfig $config,
        private readonly ?SiteConfigStore $sites = null,
    ) {}

    /**
     * @param  array{name: string, user_id: int|null, role: string, kind: string}|null  $actor
     * @param  array<string, mixed>  $files
     * @return array{status: int, body: mixed}|null null when the path is not ours
     */
    public function handle(
        string $method,
        string $path,
        array $query,
        array $input,
        ?array $actor,
        array $files = [],
        ?string $host = null,
    ): ?array {
        if (! str_starts_with($path, '/api/digital-commons/')) {
            return null;
        }
        $this->requestHost = $host;

        $rest = substr($path, strlen('/api/digital-commons/'));

        // Participation flag — readable by anyone (the dashboard's
        // dependency probes need it for every role), writable by admins
        // only via Settings → Commons. A node that doesn't participate
        // 404s every other commons route, and clients hide the widget
        // and any commons-backed OPA tab.
        if ($rest === 'enabled') {
            if ($method === 'GET') {
                return ['status' => 200, 'body' => ['enabled' => $this->enabled()]];
            }
            if ($method === 'POST') {
                return $this->setEnabled($input, $actor);
            }

            return ['status' => 405, 'body' => ['error' => 'Method not allowed']];
        }

        if (! $this->enabled()) {
            return ['status' => 404, 'body' => ['error' => 'Digital commons is not enabled on this node.']];
        }

        // Public-ish listings still require an actor with sufficient reputation.
        $denied = $this->accessCheck($actor);
        if ($denied !== null) {
            return $denied;
        }

        return match (true) {
            $rest === 'resources' && $method === 'GET' => $this->listResources($query),
            $rest === 'resources' && $method === 'POST' => $this->createResource($input, $actor, $files),
            $rest === 'search' && $method === 'GET' => $this->search($query),
            $rest === 'trending' && $method === 'GET' => $this->trending(),
            $rest === 'tags' && $method === 'GET' => $this->tags(),
            $rest === 'categories' && $method === 'GET' => $this->categories(),
            $rest === 'groups' && $method === 'GET' => $this->groups(),
            $rest === 'groups' && $method === 'POST' => $this->createGroup($input, $actor),
            str_starts_with($rest, 'groups/') => $this->groupAction($method, $rest, $query, $input, $actor),
            str_starts_with($rest, 'proposals/') => $this->proposalAction($method, $rest, $actor),
            default => $this->resourceAction($method, $rest, $input, $actor, $files, $query),
        };
    }

    // ------------------------------------------------------------------
    // Edit proposals (PR-style merge flow)
    // ------------------------------------------------------------------

    /** @param array<string, mixed> $input @return array{status: int, body: mixed} */
    private function listProposals(int $resourceId, ?string $status): array
    {
        return ['status' => 200, 'body' => ['proposals' => $this->store->dcProposals($resourceId, $status)]];
    }

    /** @param array<string, mixed> $input @param array<string, mixed>|null $actor */
    private function createProposal(int $resourceId, array $input, ?array $actor, array $resource): array
    {
        if ($actor === null) {
            return ['status' => 401, 'body' => ['error' => 'Authentication required']];
        }
        $kind = (string) ($input['kind'] ?? 'metadata');
        if (! in_array($kind, ['metadata', 'dataset'], true)) {
            return ['status' => 422, 'body' => ['error' => 'kind must be metadata or dataset']];
        }
        $payload = $input['payload'] ?? $input['changes'] ?? null;
        if (! is_array($payload)) {
            return ['status' => 422, 'body' => ['error' => 'payload object is required']];
        }
        // Don't allow proposing on behalf of privileged-only fields.
        unset($payload['owner_id'], $payload['status'], $payload['rating_avg'], $payload['downloads']);

        $id = $this->store->createDcProposal(
            $resourceId,
            $actor['user_id'] ?? null,
            $kind,
            $payload
        );

        return ['status' => 201, 'body' => $this->store->findDcProposal($id)];
    }

    /** @param array<string, mixed>|null $actor @return array{status: int, body: mixed} */
    private function proposalAction(string $method, string $rest, ?array $actor): array
    {
        if (! preg_match('#^proposals/(\d+)(?:/(merge|decline))?$#', $rest, $m)) {
            return ['status' => 404, 'body' => ['error' => 'Not found']];
        }
        $id = (int) $m[1];
        $action = $m[2] ?? '';
        $proposal = $this->store->findDcProposal($id);
        if ($proposal === null) {
            return ['status' => 404, 'body' => ['error' => 'Proposal not found']];
        }
        if ($action === '' && $method === 'GET') {
            return ['status' => 200, 'body' => $proposal];
        }

        $resource = $this->store->findDcResource((int) $proposal['resource_id']);
        if ($resource === null || ! $this->canModify($actor, $resource)) {
            return ['status' => 403, 'body' => ['error' => 'Forbidden']];
        }
        if ($proposal['status'] !== 'open') {
            return ['status' => 409, 'body' => ['error' => 'Proposal already resolved']];
        }

        if ($action === 'merge' && $method === 'POST') {
            $result = $this->store->applyDcProposal($proposal, $actor['user_id'] ?? null);
            if (! ($result['ok'] ?? false)) {
                return ['status' => 422, 'body' => ['error' => $result['error'] ?? 'Merge failed']];
            }

            return ['status' => 200, 'body' => $this->store->findDcProposal($id)];
        }
        if ($action === 'decline' && $method === 'POST') {
            $this->store->resolveDcProposal($id, 'declined', $actor['user_id'] ?? null);

            return ['status' => 200, 'body' => $this->store->findDcProposal($id)];
        }

        return ['status' => 404, 'body' => ['error' => 'Not found']];
    }

    // ------------------------------------------------------------------
    // Collections
    // ------------------------------------------------------------------

    /** @return array{status: int, body: mixed} */
    private function listResources(array $query): array
    {
        return ['status' => 200, 'body' => $this->store->dcResourcesPage(
            isset($query['type']) ? (string) $query['type'] : null,
            isset($query['category']) ? (string) $query['category'] : null,
            (int) ($query['per_page'] ?? 20),
            (int) ($query['page'] ?? 1),
            isset($query['group']) ? (string) $query['group'] : null,
        )];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $files
     * @return array{status: int, body: mixed}
     */
    private function createResource(array $input, ?array $actor, array $files = []): array
    {
        if (($input['name'] ?? '') === '' || ($input['type'] ?? '') === '') {
            return ['status' => 422, 'body' => ['error' => 'name and type are required']];
        }
        foreach (['description', 'license', 'category'] as $key) {
            if (($input[$key] ?? null) === '') {
                $input[$key] = null;
            }
        }
        $groupError = $this->resolveGroupSlug($input);
        if ($groupError !== null) {
            return ['status' => 422, 'body' => ['error' => $groupError]];
        }
        $dsError = $this->validateDataset($input);
        if ($dsError !== null) {
            return ['status' => 422, 'body' => ['error' => $dsError]];
        }

        $id = $this->store->createDcResource($input, $actor['user_id'] ?? null);

        // Multipart create may carry the file in the same request.
        $file = $files['file'] ?? null;
        if (is_array($file) && ! empty($file['tmp_name'])) {
            $stored = $this->storeDcFile($id, $file);
            if ($stored['status'] !== 200) {
                return $stored;
            }
        }

        return ['status' => 201, 'body' => $this->store->findDcResource($id)];
    }

    /** @return array{status: int, body: mixed} */
    private function search(array $query): array
    {
        $filters = [];
        foreach (['q', 'type', 'tags', 'license', 'min_rating'] as $key) {
            if (isset($query[$key]) && $query[$key] !== '') {
                $filters[$key] = $query[$key];
            }
        }

        return ['status' => 200, 'body' => ['results' => $this->store->dcSearch($filters)]];
    }

    /** @return array{status: int, body: mixed} */
    private function trending(): array
    {
        return ['status' => 200, 'body' => ['trending' => $this->store->dcTrending()]];
    }

    /** @return array{status: int, body: mixed} */
    private function tags(): array
    {
        return ['status' => 200, 'body' => ['tags' => $this->store->dcTags()]];
    }

    /** @return array{status: int, body: mixed} */
    private function categories(): array
    {
        return ['status' => 200, 'body' => ['categories' => $this->store->dcCategories()]];
    }

    /** @return array{status: int, body: mixed} */
    private function groups(): array
    {
        $this->ensureDeclaredGroups();

        return ['status' => 200, 'body' => ['groups' => $this->store->dcGroups()]];
    }

    /** @param array<string, mixed> $input @return array{status: int, body: mixed} */
    private function createGroup(array $input, ?array $actor): array
    {
        if (($input['name'] ?? '') === '') {
            return ['status' => 422, 'body' => ['error' => 'name is required']];
        }
        $id = $this->store->createDcGroup($input, $actor['user_id'] ?? null);
        if ($id === null) {
            return ['status' => 422, 'body' => ['error' => 'A group with that name or slug already exists']];
        }
        $slug = (string) ($input['slug'] ?? '');
        $group = $this->store->findDcGroup($slug !== '' ? $slug : $this->slugifyGroupName((string) $input['name']));

        return ['status' => 201, 'body' => $group];
    }

    /**
     * Group detail + membership actions:
     * GET /groups/{slug} — group with its published resources.
     * POST /groups/{slug}/join|leave — toggle membership.
     *
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: mixed}
     */
    private function groupAction(string $method, string $rest, array $query, array $input, ?array $actor): array
    {
        if (! preg_match('#^groups/([a-z0-9][a-z0-9-]*)(?:/(join|leave))?$#', $rest, $m)) {
            return ['status' => 404, 'body' => ['error' => 'Not found']];
        }
        $slug = $m[1];
        $action = $m[2] ?? '';
        $this->ensureDeclaredGroups();
        $group = $this->store->findDcGroup($slug);
        if ($group === null) {
            return ['status' => 404, 'body' => ['error' => 'Group not found']];
        }

        if ($action === '' && $method === 'GET') {
            $group['resources'] = $this->store->dcResourcesPage(null, null, 50, 1, $slug)['data'];
            $group['viewer_is_member'] = $actor !== null
                && in_array((int) $actor['user_id'], $this->store->dcGroupMemberIds($slug), true);

            return ['status' => 200, 'body' => $group];
        }
        if (($action === 'join' || $action === 'leave') && $method === 'POST') {
            if ($actor === null || $actor['user_id'] === null) {
                return ['status' => 401, 'body' => ['error' => 'Authentication required']];
            }
            if ($action === 'join') {
                $this->store->dcGroupJoin($slug, (int) $actor['user_id']);
            } else {
                $this->store->dcGroupLeave($slug, (int) $actor['user_id']);
            }
            $fresh = $this->store->findDcGroup($slug);
            $fresh['viewer_is_member'] = $action === 'join';

            return ['status' => 200, 'body' => $fresh];
        }

        return ['status' => 404, 'body' => ['error' => 'Not found']];
    }

    /**
     * Provision groups declared in the request site's definition
     * (site.commons.groups) — the site-definition-driven way a node
     * publishes standing collections like a health-professionals
     * group. Runs once per host per process.
     */
    private function ensureDeclaredGroups(): void
    {
        $host = $this->requestHost;
        if ($this->sites === null || $host === null || isset($this->declaredGroupsChecked[$host])) {
            return;
        }
        $this->declaredGroupsChecked[$host] = true;
        try {
            $site = $this->sites->forDomain($host);
        } catch (\Throwable) {
            return;
        }
        $groups = $site['site']['commons']['groups'] ?? null;
        if (! is_array($groups)) {
            return;
        }
        foreach ($groups as $group) {
            if (is_array($group)) {
                $this->store->ensureDcGroup($group);
            }
        }
    }

    /**
     * Map a friendly `group` input field onto `group_slug`, validating
     * the slug names a real group. Returns an error string or null.
     *
     * @param  array<string, mixed>  $input
     */
    private function resolveGroupSlug(array &$input): ?string
    {
        if (! array_key_exists('group', $input)) {
            return null;
        }
        $slug = trim((string) $input['group']);
        unset($input['group']);
        if ($slug === '') {
            $input['group_slug'] = null;

            return null;
        }
        $this->ensureDeclaredGroups();
        if ($this->store->findDcGroup($slug) === null) {
            return "unknown group '{$slug}'";
        }
        $input['group_slug'] = $slug;

        return null;
    }

    private function slugifyGroupName(string $name): string
    {
        return strtolower(trim((string) preg_replace('/[^a-zA-Z0-9]+/', '-', $name), '-'));
    }

    // ------------------------------------------------------------------
    // Single resource actions: /resources/{id}[/upload|/download|/rate|/share|...]
    // ------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $files
     * @return array{status: int, body: mixed}
     */
    private function resourceAction(string $method, string $rest, array $input, ?array $actor, array $files, array $query = []): array
    {
        if (! preg_match('#^resources/(\d+)(?:/([a-z-]+))?$#', $rest, $m)) {
            return ['status' => 404, 'body' => ['error' => 'Not found']];
        }

        $id = (int) $m[1];
        $action = $m[2] ?? '';
        $resource = $this->store->findDcResource($id);

        if ($resource === null) {
            return ['status' => 404, 'body' => ['error' => 'Resource not found']];
        }

        return match (true) {
            $action === '' && $method === 'GET' => ['status' => 200, 'body' => $resource],
            $action === '' && $method === 'PUT' => $this->updateResource($id, $input, $actor, $resource),
            $action === '' && $method === 'DELETE' => $this->deleteResource($id, $actor, $resource),
            $action === 'upload' && $method === 'POST' => $this->upload($id, $files),
            $action === 'rate' && $method === 'POST' => $this->rate($id, $input, $actor),
            $action === 'share' && $method === 'POST' => $this->share($id, $resource),
            $action === 'permissions' => ['status' => 200, 'body' => ['permissions' => $resource['permission_level']]],
            $action === 'verify' => ['status' => 200, 'body' => $this->verifyResource($resource)],
            $action === 'proposals' && $method === 'GET' => $this->listProposals($id, isset($query['status']) ? (string) $query['status'] : null),
            $action === 'proposals' && $method === 'POST' => $this->createProposal($id, $input, $actor, $resource),
            default => ['status' => 404, 'body' => ['error' => 'Not found']],
        };
    }

    /**
     * Content-addressed attestation: recompute the canonical hash over
     * the stored resource fields and compare to the stamped hash. Any
     * node (or downstream copy) can verify integrity without trusting
     * the publisher — the hash IS the attestation.
     *
     * @param  array<string, mixed>  $resource
     * @return array<string, mixed>
     */
    private function verifyResource(array $resource): array
    {
        // decodeDcResource already json_decodes payload/tags for API
        // output; the store hash was computed over the raw row, so
        // re-stamp semantics: compare against a fresh raw read.
        $raw = $this->store->db()
            ->query('SELECT * FROM dc_resources WHERE id = '.(int) $resource['id'])
            ->fetch(\PDO::FETCH_ASSOC);
        $stored = $raw['content_hash'] ?? null;
        $computed = $raw === false ? null : $this->store->dcContentHash($raw);

        return [
            'id' => (int) $resource['id'],
            'name' => $resource['name'] ?? null,
            'content_hash' => $stored,
            'computed_hash' => $computed,
            'verified' => $stored !== null && $computed !== null && hash_equals((string) $stored, (string) $computed),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $resource
     * @return array{status: int, body: mixed}
     */
    private function updateResource(int $id, array $input, ?array $actor, array $resource): array
    {
        if (! $this->canModify($actor, $resource)) {
            return ['status' => 403, 'body' => ['error' => 'Forbidden']];
        }

        $groupError = $this->resolveGroupSlug($input);
        if ($groupError !== null) {
            return ['status' => 422, 'body' => ['error' => $groupError]];
        }
        $merged = array_merge($resource, $input);
        $dsError = $this->validateDataset($merged);
        if ($dsError !== null) {
            return ['status' => 422, 'body' => ['error' => $dsError]];
        }
        $this->store->updateDcResource($id, $input);

        return ['status' => 200, 'body' => $this->store->findDcResource($id)];
    }

    /**
     * Dataset resources (type 'dataset') carry a typed tabular payload:
     * {"columns":[{"key","label","type"}],"rows":[{...}]}. Returns an
     * error string or null.
     *
     * @param  array<string, mixed>  $input
     */
    private function validateDataset(array $input): ?string
    {
        if (($input['type'] ?? '') !== 'dataset') {
            return null;
        }
        $payload = $input['payload'] ?? null;
        if (is_string($payload)) {
            $payload = json_decode($payload, true);
        }
        $dataset = is_array($payload) ? ($payload['dataset'] ?? $payload) : null;
        if (! is_array($dataset) || ! isset($dataset['rows']) || ! is_array($dataset['rows'])) {
            return 'dataset resources require payload.rows (array of row objects)';
        }
        $columns = $dataset['columns'] ?? null;
        // Columns may be strings, {key,label,type} objects, or absent.
        $colKeys = null;
        $colCount = null;
        if (is_array($columns) && $columns !== []) {
            $colKeys = [];
            foreach ($columns as $c) {
                if (is_string($c)) {
                    $colKeys[] = $c;
                } elseif (is_array($c) && isset($c['key'])) {
                    $colKeys[] = (string) $c['key'];
                }
            }
            $colCount = count($columns);
        }
        foreach ($dataset['rows'] as $i => $row) {
            if (! is_array($row)) {
                return "dataset row {$i} must be an array";
            }
            $isPositional = array_keys($row) === range(0, count($row) - 1);
            if ($isPositional) {
                if ($colCount !== null && count($row) > $colCount) {
                    return "dataset row {$i} has more values than columns";
                }

                continue;
            }
            if ($colKeys !== null) {
                foreach (array_keys($row) as $rk) {
                    if (! in_array($rk, $colKeys, true)) {
                        return "dataset row {$i} has unknown column '{$rk}'";
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $resource
     * @return array{status: int, body: mixed}
     */
    private function deleteResource(int $id, ?array $actor, array $resource): array
    {
        if (! $this->canModify($actor, $resource)) {
            return ['status' => 403, 'body' => ['error' => 'Forbidden']];
        }

        $this->store->deleteDcResource($id);

        return ['status' => 200, 'body' => ['deleted' => true]];
    }

    /** @param array<string, mixed> $files @return array{status: int, body: mixed} */
    private function upload(int $id, array $files): array
    {
        $file = $files['file'] ?? null;
        if (! is_array($file) || empty($file['tmp_name']) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return ['status' => 422, 'body' => ['error' => 'No file uploaded']];
        }

        return $this->storeDcFile($id, $file);
    }

    /**
     * @param  array<string, mixed>  $file
     * @return array{status: int, body: mixed}
     */
    private function storeDcFile(int $id, array $file): array
    {
        $size = (int) ($file['size'] ?? 0);
        if ($size > self::MAX_UPLOAD_BYTES) {
            return ['status' => 422, 'body' => ['error' => 'File exceeds 50MB limit']];
        }

        $dir = rtrim($this->config->storagePath, '/').'/dc-files';
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', basename((string) ($file['name'] ?? 'file')));
        $storedName = $id.'-'.bin2hex(random_bytes(6)).'-'.$safeName;
        $target = $dir.'/'.$storedName;

        if (! move_uploaded_file((string) $file['tmp_name'], $target) && ! rename((string) $file['tmp_name'], $target)) {
            return ['status' => 500, 'body' => ['error' => 'Failed to store file']];
        }

        // Real bytes over client-declared type — the stored mime is
        // served back to downloaders.
        $realMime = (new \finfo(FILEINFO_MIME_TYPE))->file((string) $file['tmp_name']);
        $mime = is_string($realMime) && $realMime !== ''
            ? $realMime
            : 'application/octet-stream';
        $this->store->attachDcFile($id, $storedName, (string) ($file['name'] ?? $safeName), $size, $mime);

        return ['status' => 200, 'body' => $this->store->findDcResource($id)];
    }

    /**
     * Resolve a resource's stored file for download. Returns null when the
     * resource has no file.
     *
     * @return array{path: string, mime: string, name: string}|null
     */
    public function downloadFile(int $id): ?array
    {
        $resource = $this->store->findDcResource($id);
        if ($resource === null || empty($resource['file_path'])) {
            return null;
        }

        $path = rtrim($this->config->storagePath, '/').'/dc-files/'.$resource['file_path'];
        if (! is_file($path)) {
            return null;
        }

        $this->store->incrementDcDownloads($id);

        return [
            'path' => $path,
            'mime' => (string) ($resource['mime'] ?? 'application/octet-stream'),
            'name' => (string) ($resource['original_name'] ?? basename($path)),
        ];
    }

    /** @param array<string, mixed> $input @return array{status: int, body: mixed} */
    private function rate(int $id, array $input, ?array $actor): array
    {
        $rating = $input['rating'] ?? null;
        if (! is_int($rating) && ! (is_string($rating) && ctype_digit($rating))) {
            return ['status' => 422, 'body' => ['error' => 'rating (1-5) is required']];
        }
        $rating = (int) $rating;
        if ($rating < 1 || $rating > 5) {
            return ['status' => 422, 'body' => ['error' => 'rating must be between 1 and 5']];
        }

        $this->store->rateDcResource($id, (int) ($actor['user_id'] ?? 0), $rating);

        return ['status' => 200, 'body' => ['rated' => true, 'rating' => $rating]];
    }

    /** @param array<string, mixed> $resource @return array{status: int, body: mixed} */
    private function share(int $id, array $resource): array
    {
        return ['status' => 200, 'body' => [
            'resource' => $resource,
            'share_url' => '/api/digital-commons/resources/'.$id,
            'shared_at' => date('c'),
        ]];
    }

    // ------------------------------------------------------------------
    // Participation flag
    // ------------------------------------------------------------------

    /**
     * Whether this node participates in the digital commons. Absent flag
     * means enabled — existing nodes keep their commons until an admin
     * explicitly opts out.
     */
    private function enabled(): bool
    {
        $v = $this->store->kvGet('dc_enabled');

        return $v === null || $v === '1' || $v === 'true';
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array{name: string, user_id: int|null, role: string, kind: string}|null  $actor
     * @return array{status: int, body: mixed}
     */
    private function setEnabled(array $input, ?array $actor): array
    {
        if ($actor === null || ! $this->isPrivileged($actor)) {
            return ['status' => 403, 'body' => ['error' => 'Admin access required']];
        }

        $enabled = (bool) ($input['enabled'] ?? false);
        $this->store->kvSet('dc_enabled', $enabled ? '1' : '0');

        return ['status' => 200, 'body' => ['enabled' => $enabled]];
    }

    // ------------------------------------------------------------------
    // Access control
    // ------------------------------------------------------------------

    /** @return array{status: int, body: mixed}|null */
    private function accessCheck(?array $actor): ?array
    {
        if ($actor === null) {
            return ['status' => 401, 'body' => ['error' => 'Unauthenticated']];
        }

        if ($this->isPrivileged($actor)) {
            return null;
        }

        $user = $actor['user_id'] !== null ? $this->store->findUser((int) $actor['user_id']) : null;
        $score = (float) ($user['reputation_score'] ?? 0.0);
        if ($score < self::MIN_REPUTATION) {
            return ['status' => 403, 'body' => ['error' => 'Reputation score too low for digital commons access. Required: 10.0']];
        }

        return null;
    }

    /** @param array<string, mixed> $actor */
    private function isPrivileged(array $actor): bool
    {
        return ($actor['role'] ?? '') === 'admin'
            || ($actor['role'] ?? '') === 'superAdmin'
            || ($actor['kind'] ?? '') === 'service';
    }

    /**
     * @param  array<string, mixed>|null  $actor
     * @param  array<string, mixed>  $resource
     */
    private function canModify(?array $actor, array $resource): bool
    {
        if ($actor === null) {
            return false;
        }
        if ($this->isPrivileged($actor)) {
            return true;
        }

        return $actor['user_id'] !== null && (int) $resource['owner_id'] === (int) $actor['user_id'];
    }
}
