<?php

declare(strict_types=1);

namespace Trellis\Node\Api;

use Trellis\Node\Content\ContentStore;
use Trellis\Node\Security\FieldEncryptor;

/**
 * Privacy vault (H.3 primitive 10): field-encrypted records for any
 * PII kind, immutable access log, retention expiry, and expiring
 * share links.
 *
 * Routes (all under /api/vault):
 *   GET    /items[?kind]              list metadata (never decrypted)
 *   POST   /items                     {kind,label?,fields{},retention_days?}
 *   GET    /items/{id}                decrypted fields + access logged
 *   PATCH  /items/{id}                replace fields (logged)
 *   DELETE /items/{id}                purge item (logged)
 *   GET    /items/{id}/access-log     audit trail (owner/admin)
 *   POST   /items/{id}/share          {expires_at?,max_uses?} → token
 *   GET    /shares                    my share links
 *   DELETE /shares/{id}               revoke own link (or admin)
 *   GET    /s/{token}                 redeem share link → resource payload
 *   POST   /purge                     hard-delete expired items (admin)
 *
 * `fields` is JSON-encrypted at rest via FieldEncryptor; without
 * TRELLIS_ENCRYPTION_KEY it passes through (dev mode). Every read,
 * write, delete, and share redemption is appended to the immutable
 * vault_access_log.
 */
final class VaultApi
{
    public function __construct(
        private readonly ContentStore $store,
        private readonly FieldEncryptor $encryptor,
    ) {}

    /** @return array{status: int, body: mixed} */
    public function handle(string $method, string $path, array $query, array $input, ?array $actor): array
    {
        $rest = substr($path, strlen('/api/vault'));
        $rest = $rest === '' ? '/' : $rest;

        if ($rest === '/s' && $method === 'GET') {
            // Share redemption is token-authed, not user-authed.
            return $this->redeemShare((string) ($query['token'] ?? ''));
        }
        if ($rest === '/purge' && $method === 'POST') {
            return $this->purge($actor);
        }
        if ($actor === null) {
            return $this->error('Authentication required.', 401);
        }
        if ($rest === '/items' && $method === 'GET') {
            return $this->ok(['items' => $this->store->vaultItems((int) $actor['user_id'], $query['kind'] ?? null)]);
        }
        if ($rest === '/conflicts' && $method === 'GET') {
            return $this->conflicts($actor, $query);
        }
        if ($rest === '/items' && $method === 'POST') {
            return $this->createItem($actor, $input);
        }
        if (preg_match('#^/items/(\d+)/reveal$#', $rest, $m) === 1 && $method === 'POST') {
            return $this->revealItem($actor, (int) $m[1]);
        }
        if (preg_match('#^/items/(\d+)/access-log$#', $rest, $m) === 1 && $method === 'GET') {
            return $this->accessLog($actor, (int) $m[1]);
        }
        if (preg_match('#^/items/(\d+)/share$#', $rest, $m) === 1 && $method === 'POST') {
            return $this->share($actor, (int) $m[1], $input);
        }
        if (preg_match('#^/items/(\d+)$#', $rest, $m) === 1 && $method === 'GET') {
            return $this->readItem($actor, (int) $m[1], isset($query['reveal']) && $query['reveal'] !== '0' && $query['reveal'] !== 'false');
        }
        if (preg_match('#^/items/(\d+)$#', $rest, $m) === 1 && $method === 'PATCH') {
            return $this->updateItem($actor, (int) $m[1], $input);
        }
        if (preg_match('#^/items/(\d+)$#', $rest, $m) === 1 && $method === 'DELETE') {
            return $this->deleteItem($actor, (int) $m[1]);
        }
        if ($rest === '/shares' && $method === 'GET') {
            return $this->myShares($actor);
        }
        if (preg_match('#^/shares/(\d+)$#', $rest, $m) === 1 && $method === 'DELETE') {
            return $this->revokeShare($actor, (int) $m[1]);
        }

        return $this->error('Not found.', 404);
    }

    private function isAdmin(array $actor): bool
    {
        return in_array($actor['role'] ?? '', ['admin', 'superAdmin'], true);
    }

    /** @param  array<string, mixed>  $actor  @param  array<string, mixed>  $input */
    private function createItem(array $actor, array $input): array
    {
        $kind = trim((string) ($input['kind'] ?? 'document'));
        $fields = $input['fields'] ?? null;
        if (! is_array($fields) || $fields === []) {
            return $this->error('fields object is required.', 422);
        }
        $retention = isset($input['retention_days']) ? max(0, (int) $input['retention_days']) : null;
        if ($retention === 0) {
            $retention = null;
        }
        $id = $this->store->createVaultItem(
            (int) $actor['user_id'], $kind,
            isset($input['label']) ? (string) $input['label'] : null,
            (string) $this->encryptor->encrypt((string) json_encode($fields)),
            $retention
        );
        if (isset($input['parties']) && is_array($input['parties'])) {
            $this->store->addVaultParties($id, $input['parties']);
        }
        if (isset($input['restricted_fields']) && is_array($input['restricted_fields'])) {
            $this->store->setVaultRestrictedFields($id, $input['restricted_fields']);
        }
        $this->store->logVaultAccess($id, (int) $actor['user_id'], $actor['name'] ?? null, 'create');

        return $this->ok(['id' => $id], 201);
    }

    /** COI check: which vault items involve a party matching q? Admin only. */
    private function conflicts(?array $actor, array $query): array
    {
        if ($actor === null || ! $this->isAdmin($actor)) {
            return $this->error('Admin role required.', 403);
        }
        $q = trim((string) ($query['q'] ?? ''));
        if ($q === '') {
            return $this->error('q is required.', 422);
        }
        $this->store->logVaultAccess(0, (int) $actor['user_id'], $actor['name'] ?? null, 'conflict_check');

        return $this->ok(['conflicts' => $this->store->vaultPartyConflicts($q)]);
    }

    /** @param  array<string, mixed>  $actor */
    private function readItem(array $actor, int $id, bool $reveal = false): array
    {
        $item = $this->thisItem($actor, $id);
        if ($item === null) {
            return $this->error('Not found.', 404);
        }
        $restricted = ContentStore::vaultRestrictedFields($item);
        $canReveal = $this->canReveal($actor, $item);
        $fields = $this->decryptFields($item);
        $masked = [];
        if (! $canReveal && $restricted !== [] && is_array($fields)) {
            foreach ($restricted as $f) {
                if (array_key_exists($f, $fields)) {
                    $masked[] = $f;
                    $fields[$f] = '•••restricted•••';
                }
            }
        }
        $action = $reveal && $canReveal && $restricted !== [] ? 'reveal' : 'read';
        // 'reveal' implies the reader explicitly asked for sensitive
        // fields; log it distinctly for the clinical-access audit trail.
        $this->store->logVaultAccess($id, (int) $actor['user_id'], $actor['name'] ?? null, $action);

        return $this->ok([
            'item' => $this->publicMeta($item),
            'fields' => $fields,
            'restricted_fields' => $restricted,
            'masked_fields' => $masked,
        ]);
    }

    /** Explicit reveal endpoint — same masking rules, distinct audit action. */
    private function revealItem(array $actor, int $id): array
    {
        return $this->readItem($actor, $id, true);
    }

    /** Owner, admin, or holder of the vault.reveal permission. */
    private function canReveal(array $actor, array $item): bool
    {
        if ((int) $item['owner_id'] === (int) $actor['user_id']) {
            return true;
        }
        if ($this->isAdmin($actor)) {
            return true;
        }
        $uid = $actor['user_id'] ?? null;

        return $uid !== null && in_array('vault.reveal', $this->store->userPermissions((int) $uid), true);
    }

    /** Owner-or-admin gate for mutations — vault.read must not write. */
    private function writableItem(array $actor, int $id): ?array
    {
        $item = $this->store->findVaultItem($id);
        if ($item === null || ($item['status'] ?? '') !== 'active') {
            return null;
        }
        if ((int) $item['owner_id'] !== (int) $actor['user_id'] && ! $this->isAdmin($actor)) {
            return null;
        }

        return $item;
    }

    /** @param  array<string, mixed>  $actor  @param  array<string, mixed>  $input */
    private function updateItem(array $actor, int $id, array $input): array
    {
        $item = $this->writableItem($actor, $id);
        if ($item === null) {
            return $this->error('Not found.', 404);
        }
        $merge = $input['fields_merge'] ?? null;
        if (is_array($merge)) {
            // Granular patch (e.g. one odontogram tooth, one note field):
            // deep-merge into the decrypted fields and re-encrypt whole.
            $current = $this->decryptFields($item);
            $merged = $this->mergeFields(is_array($current) ? $current : [], $merge);
            $this->store->updateVaultItemFields($id, (string) $this->encryptor->encrypt((string) json_encode($merged)));
            $this->store->logVaultAccess($id, (int) $actor['user_id'], $actor['name'] ?? null, 'update');

            return $this->readItem($actor, $id);
        }
        $fields = $input['fields'] ?? null;
        if (! is_array($fields)) {
            return $this->error('fields or fields_merge object is required.', 422);
        }
        $this->store->updateVaultItemFields($id, (string) $this->encryptor->encrypt((string) json_encode($fields)));
        $this->store->logVaultAccess($id, (int) $actor['user_id'], $actor['name'] ?? null, 'update');

        return $this->readItem($actor, $id);
    }

    /**
     * Recursive merge for fields_merge: nested maps merge, scalars
     * overwrite, null deletes the key.
     *
     * @param  array<string, mixed>  $base  @param  array<string, mixed>  $patch
     * @return array<string, mixed>
     */
    private function mergeFields(array $base, array $patch): array
    {
        foreach ($patch as $k => $v) {
            if ($v === null) {
                unset($base[$k]);
            } elseif (is_array($v) && isset($base[$k]) && is_array($base[$k])) {
                $base[$k] = $this->mergeFields($base[$k], $v);
            } else {
                $base[$k] = $v;
            }
        }

        return $base;
    }

    /** @param  array<string, mixed>  $actor */
    private function deleteItem(array $actor, int $id): array
    {
        $item = $this->writableItem($actor, $id);
        if ($item === null) {
            return $this->error('Not found.', 404);
        }
        $this->store->setVaultItemStatus($id, 'purged');
        $this->store->logVaultAccess($id, (int) $actor['user_id'], $actor['name'] ?? null, 'delete');

        return $this->ok(['purged' => $id]);
    }

    /** @param  array<string, mixed>  $actor */
    private function accessLog(array $actor, int $id): array
    {
        $item = $this->store->findVaultItem($id);
        if ($item === null || ((int) $item['owner_id'] !== (int) $actor['user_id'] && ! $this->isAdmin($actor))) {
            return $this->error('Not found.', 404);
        }

        return $this->ok(['log' => $this->store->vaultAccessLog($id)]);
    }

    /** @param  array<string, mixed>  $actor  @param  array<string, mixed>  $input */
    private function share(array $actor, int $id, array $input): array
    {
        $item = $this->writableItem($actor, $id);
        if ($item === null) {
            return $this->error('Not found.', 404);
        }
        $expires = isset($input['expires_at']) ? (string) $input['expires_at'] : null;
        $maxUses = isset($input['max_uses']) ? max(1, (int) $input['max_uses']) : null;
        $token = $this->store->createShareLink('vault', (string) $id, (int) $actor['user_id'], $expires, $maxUses);
        $this->store->logVaultAccess($id, (int) $actor['user_id'], $actor['name'] ?? null, 'share');

        return $this->ok(['token' => $token, 'url' => "/api/vault/s?token={$token}"], 201);
    }

    /** Redeem a share token → decrypted vault fields (logged). */
    private function redeemShare(string $token): array
    {
        if ($token === '') {
            return $this->error('token is required.', 422);
        }
        $link = $this->store->redeemShareLink($token);
        if ($link === null || ($link['resource_type'] ?? '') !== 'vault') {
            return $this->error('Invalid or expired share link.', 404);
        }
        $item = $this->store->findVaultItem((int) $link['resource_id']);
        if ($item === null || ($item['status'] ?? '') !== 'active') {
            return $this->error('Resource no longer available.', 410);
        }
        $this->store->logVaultAccess((int) $item['id'], null, 'share-link', 'share-read');

        return $this->ok([
            'item' => $this->publicMeta($item),
            'fields' => $this->decryptFields($item),
        ]);
    }

    /** @param  array<string, mixed>  $actor */
    private function myShares(array $actor): array
    {
        $stmt = $this->store->db()->prepare(
            'SELECT * FROM share_links WHERE created_by = :u ORDER BY id DESC LIMIT 200'
        );
        $stmt->execute(['u' => (int) $actor['user_id']]);
        $links = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        return $this->ok(['shares' => $links]);
    }

    /** @param  array<string, mixed>  $actor */
    private function revokeShare(array $actor, int $id): array
    {
        $stmt = $this->store->db()->prepare('SELECT * FROM share_links WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $link = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($link === false) {
            return $this->error('Share link not found.', 404);
        }
        $isAdmin = $this->isAdmin($actor);
        $isOwner = (int) $link['created_by'] === (int) $actor['user_id'];
        if (! $isAdmin && ! $isOwner) {
            return $this->error('Not your share link.', 403);
        }
        $this->store->revokeShareLink($id);

        return $this->ok(['revoked' => $id]);
    }

    /** @param  array<string, mixed>|null  $actor */
    private function purge(?array $actor): array
    {
        if ($actor === null || ! $this->isAdmin($actor)) {
            return $this->error('Admin role required.', 403);
        }
        $count = $this->store->purgeExpiredVaultItems();

        return $this->ok(['purged' => $count]);
    }

    /**
     * Fetch item enforcing ownership (admin bypass); null when missing
     * or not the caller's.
     *
     * @param  array<string, mixed>  $actor
     * @return array<string, mixed>|null
     */
    private function thisItem(array $actor, int $id): ?array
    {
        $item = $this->store->findVaultItem($id);
        if ($item === null || ($item['status'] ?? '') !== 'active') {
            return null;
        }
        if ((int) $item['owner_id'] !== (int) $actor['user_id'] && ! $this->isAdmin($actor)) {
            // Shared-read access: vault.read permission sees the item
            // with restricted_fields masked unless vault.reveal held.
            $uid = $actor['user_id'] ?? null;
            $perms = $uid === null ? [] : $this->store->userPermissions((int) $uid);
            if (! in_array('vault.read', $perms, true)) {
                return null;
            }
        }

        return $item;
    }

    /** @param  array<string, mixed>  $item  @return array<string, mixed> */
    private function publicMeta(array $item): array
    {
        unset($item['fields']);
        $item['id'] = (int) $item['id'];
        $item['owner_id'] = (int) $item['owner_id'];
        $item['retention_days'] = $item['retention_days'] !== null ? (int) $item['retention_days'] : null;

        return $item;
    }

    /** @param  array<string, mixed>  $item  @return array<string, mixed>|null */
    private function decryptFields(array $item): ?array
    {
        $plain = $this->encryptor->decrypt((string) ($item['fields'] ?? ''));
        $decoded = $plain !== null ? json_decode($plain, true) : null;

        return is_array($decoded) ? $decoded : null;
    }

    /** @return array{status: int, body: mixed} */
    private function ok(mixed $body): array
    {
        return ['status' => 200, 'body' => $body];
    }

    private function error(string $message, int $status = 400): array
    {
        return ['status' => $status, 'body' => ['error' => $message]];
    }
}
