<?php

declare(strict_types=1);

namespace Trellis\Node\Api;

use Trellis\Node\Config\NodeConfig;
use Trellis\Node\Content\ContentStore;

/**
 * Dashboard-facing API: profile, user management, and user assets.
 *
 * Mirrors the endpoints the shared dashboard widgets call
 * (/users, /profile, /assets/user, /profile/avatar*) so the WASM
 * dashboard works against a standalone node. User-management routes
 * require the admin role; profile/asset routes require any user actor.
 */
final class DashboardApi
{
    // Node roles are user|admin only — superAdmin is a Trellis-Control
    // (network admin) role and is never assigned on a node.
    private const ALLOWED_ROLES = ['user', 'admin'];

    private const AVATAR_MIMES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
    ];

    /**
     * General media uploads — mime => [extension, asset_type]. The
     * declared `asset_type` query param may override the derived type
     * (used to file e.g. an mp4 under a chosen library filter).
     */
    private const MEDIA_MIMES = [
        'image/jpeg' => ['jpg', 'image'],
        'image/png' => ['png', 'image'],
        'image/webp' => ['webp', 'image'],
        'image/gif' => ['gif', 'image'],
        'image/svg+xml' => ['svg', 'image'],
        'video/mp4' => ['mp4', 'video'],
        'video/webm' => ['webm', 'video'],
        'video/quicktime' => ['mov', 'video'],
        'audio/mpeg' => ['mp3', 'audio'],
        'audio/mp3' => ['mp3', 'audio'],
        'audio/wav' => ['wav', 'audio'],
        'audio/x-wav' => ['wav', 'audio'],
        'audio/ogg' => ['ogg', 'audio'],
        'audio/mp4' => ['m4a', 'audio'],
        'audio/x-m4a' => ['m4a', 'audio'],
        'audio/flac' => ['flac', 'audio'],
        'application/pdf' => ['pdf', 'file'],
    ];

    private const ASSET_TYPES = ['image', 'video', 'audio', 'file'];

    public function __construct(
        private readonly ContentStore $store,
        private readonly NodeConfig $config,
    ) {}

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

    private function isAdmin(array $actor): bool
    {
        return ($actor['role'] ?? '') === 'admin' || ($actor['role'] ?? '') === 'superAdmin';
    }

    // ------------------------------------------------------------------
    // Profile
    // ------------------------------------------------------------------

    /** @return array{status: int, body: mixed} */
    public function profile(array $actor): array
    {
        $userId = $actor['user_id'] ?? null;
        if ($userId === null) {
            return $this->ok([
                'id' => null,
                'name' => $actor['name'],
                'email' => null,
                'role' => $actor['role'],
            ]);
        }

        $user = $this->store->findUser((int) $userId);
        if ($user === null) {
            return $this->error('User not found.', 404);
        }
        $user['avatar_url'] = $user['avatar_path'] ?? null;
        unset($user['avatar_path']);
        $user['permissions'] = $this->store->userPermissions((int) $userId);
        $user['badges'] = array_map(
            fn (array $b) => $b['badge'],
            $this->store->badgesForUser((int) $userId)
        );

        return $this->ok($user);
    }

    /**
     * @param  array<string, mixed>  $file  One entry of $_FILES
     * @return array{status: int, body: array<string, mixed>}
     */
    public function avatarUpload(array $actor, array $file): array
    {
        $userId = $actor['user_id'] ?? null;
        if ($userId === null) {
            return $this->error('Avatar upload requires a user account.', 403);
        }
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || empty($file['tmp_name'])) {
            return $this->error('No file uploaded.');
        }

        $mime = (string) ($file['type'] ?? '');
        $ext = self::AVATAR_MIMES[$mime] ?? null;
        if ($ext === null || ! is_uploaded_file((string) $file['tmp_name'])) {
            return $this->error('Avatar must be a JPG, PNG, WebP or GIF image.');
        }

        $dir = rtrim($this->config->storagePath, '/').'/wasm/user-assets';
        is_dir($dir) or mkdir($dir, 0755, true);

        $filename = "u{$userId}-".bin2hex(random_bytes(6)).".{$ext}";
        $relPath = "user-assets/{$filename}";
        move_uploaded_file((string) $file['tmp_name'], "{$dir}/{$filename}");

        $name = (string) ($file['name'] ?? 'avatar');
        $assetId = $this->store->addUserAsset((int) $userId, $name, $relPath, 'image');
        $avatarUrl = '/wasm/'.$relPath;
        $this->store->setAvatarPath((int) $userId, $avatarUrl);

        return $this->ok(['avatar_url' => $avatarUrl, 'asset_id' => $assetId]);
    }

    /**
     * General image upload for content editing — stores the file as a
     * user asset WITHOUT touching the user's avatar. Used by the OPA
     * image picker in content modals.
     *
     * @param  array<string, mixed>  $file  One entry of $_FILES
     * @return array{status: int, body: array<string, mixed>}
     */
    public function userAssetUpload(array $actor, array $file, ?string $assetType = null): array
    {
        $userId = $actor['user_id'] ?? null;
        if ($userId === null) {
            return $this->error('Asset upload requires a user account.', 403);
        }
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || empty($file['tmp_name'])) {
            return $this->error('No file uploaded.');
        }

        $mime = (string) ($file['type'] ?? '');
        $meta = self::MEDIA_MIMES[$mime] ?? null;
        if ($meta === null || ! is_uploaded_file((string) $file['tmp_name'])) {
            return $this->error('Unsupported file type — images, video, audio and PDF only.');
        }
        [$ext, $derivedType] = $meta;
        $type = in_array($assetType, self::ASSET_TYPES, true) ? $assetType : $derivedType;

        $dir = rtrim($this->config->storagePath, '/').'/wasm/user-assets';
        is_dir($dir) or mkdir($dir, 0755, true);

        $filename = "u{$userId}-".bin2hex(random_bytes(6)).".{$ext}";
        $relPath = "user-assets/{$filename}";
        move_uploaded_file((string) $file['tmp_name'], "{$dir}/{$filename}");

        $name = (string) ($file['name'] ?? 'upload');
        $assetId = $this->store->addUserAsset((int) $userId, $name, $relPath, $type);

        return $this->ok([
            'id' => $assetId,
            'name' => $name,
            'url' => '/wasm/'.$relPath,
        ]);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public function avatarSet(array $actor, array $input): array
    {
        $userId = $actor['user_id'] ?? null;
        $assetId = (int) ($input['asset_id'] ?? 0);
        if ($userId === null || $assetId <= 0) {
            return $this->error('A user account and asset_id are required.', 422);
        }

        $asset = $this->store->findUserAsset($assetId, (int) $userId);
        if ($asset === null) {
            return $this->error('Asset not found.', 404);
        }

        $avatarUrl = '/wasm/'.$asset['path'];
        $this->store->setAvatarPath((int) $userId, $avatarUrl);

        return $this->ok(['avatar_url' => $avatarUrl]);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public function avatarDelete(array $actor): array
    {
        $userId = $actor['user_id'] ?? null;
        if ($userId === null) {
            return $this->error('Requires a user account.', 403);
        }
        $this->store->setAvatarPath((int) $userId, null);

        return $this->ok(['message' => 'Avatar deleted']);
    }

    /** @return array{status: int, body: mixed} */
    public function userAssets(array $actor, ?string $type): array
    {
        $userId = $actor['user_id'] ?? null;
        if ($userId === null) {
            return $this->error('Requires a user account.', 403);
        }

        return $this->ok($this->store->userAssets((int) $userId, $type));
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public function deleteUserAsset(array $actor, int $assetId): array
    {
        $userId = $actor['user_id'] ?? null;
        if ($userId === null) {
            return $this->error('Requires a user account.', 403);
        }

        $asset = $this->store->findUserAsset($assetId, (int) $userId);
        if ($asset === null) {
            return $this->error('Asset not found.', 404);
        }

        $this->store->deleteUserAsset($assetId, (int) $userId);
        $file = rtrim($this->config->storagePath, '/').'/wasm/'.$asset['path'];
        if (is_file($file)) {
            unlink($file);
        }
        // Clear avatar if it pointed at this asset
        $user = $this->store->findUser((int) $userId);
        if (($user['avatar_path'] ?? null) === '/wasm/'.$asset['path']) {
            $this->store->setAvatarPath((int) $userId, null);
        }

        return $this->ok(['message' => 'Asset deleted']);
    }

    // ------------------------------------------------------------------
    // User management (admin)
    // ------------------------------------------------------------------

    /** @param array<string, mixed> $query @return array{status: int, body: mixed} */
    public function usersPage(array $actor, array $query): array
    {
        if (! $this->isAdmin($actor)) {
            return $this->error('Admin role required.', 403);
        }

        $page = $this->store->usersPage(
            isset($query['search']) ? (string) $query['search'] : null,
            isset($query['role']) ? (string) $query['role'] : null,
            (int) ($query['per_page'] ?? 20),
            (int) ($query['page'] ?? 1),
        );

        // Assignable roles + per-user option lists for server-driven
        // widget templates (the WASM side has no role logic).
        $roles = self::ALLOWED_ROLES;
        foreach ($page['data'] as &$u) {
            $u['role_options'] = array_map(
                fn (string $r) => ['value' => $r, 'selected' => ($u['role'] ?? null) === $r],
                $roles
            );
        }
        unset($u);
        $page['assignable_roles'] = $roles;

        return $this->ok($page);
    }

    /** @param array<string, mixed> $input @return array{status: int, body: array<string, mixed>} */
    public function createUser(array $actor, array $input): array
    {
        if (! $this->isAdmin($actor)) {
            return $this->error('Admin role required.', 403);
        }

        $name = trim((string) ($input['name'] ?? ''));
        $email = strtolower(trim((string) ($input['email'] ?? '')));
        $password = (string) ($input['password'] ?? '');
        $role = (string) ($input['role'] ?? 'user');
        if ($role === '') {
            $role = 'user';
        }

        if ($name === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->error('Name and a valid email are required.');
        }
        if (strlen($password) < 8) {
            return $this->error('Password must be at least 8 characters.');
        }
        if (! in_array($role, self::ALLOWED_ROLES, true)) {
            return $this->error('Invalid role.');
        }
        if ($this->store->findUserByEmail($email) !== null) {
            return $this->error('That email is already registered.', 422);
        }

        $id = $this->store->createUser($name, $email, password_hash($password, PASSWORD_DEFAULT), $role);

        return $this->ok($this->store->findUser($id), 201);
    }

    /** @param array<string, mixed> $input @return array{status: int, body: array<string, mixed>} */
    public function updateUser(array $actor, int $id, array $input): array
    {
        if (! $this->isAdmin($actor)) {
            return $this->error('Admin role required.', 403);
        }
        $target = $this->store->findUser($id);
        if ($target === null) {
            return $this->error('User not found.', 404);
        }

        $updates = [];
        if (isset($input['name']) && trim((string) $input['name']) !== '') {
            $updates['name'] = trim((string) $input['name']);
        }
        if (isset($input['email'])) {
            $email = strtolower(trim((string) $input['email']));
            if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return $this->error('A valid email is required.');
            }
            $existing = $this->store->findUserByEmail($email);
            if ($existing !== null && (int) $existing['id'] !== $id) {
                return $this->error('That email is already in use.', 422);
            }
            $updates['email'] = $email;
        }
        if ($updates !== []) {
            $this->store->updateUser($id, $updates);
        }

        return $this->ok($this->store->findUser($id));
    }

    /** @param array<string, mixed> $input @return array{status: int, body: array<string, mixed>} */
    public function setUserPassword(array $actor, int $id, array $input): array
    {
        if (! $this->isAdmin($actor)) {
            return $this->error('Admin role required.', 403);
        }
        if ($this->store->findUser($id) === null) {
            return $this->error('User not found.', 404);
        }
        $password = (string) ($input['password'] ?? '');
        if (strlen($password) < 8) {
            return $this->error('Password must be at least 8 characters.');
        }
        $this->store->updateUser($id, ['password_hash' => password_hash($password, PASSWORD_DEFAULT)]);
        // Force re-login everywhere — old sessions/tokens die with the reset.
        $this->store->revokeUserTokens($id);

        return $this->ok(['ok' => true]);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public function setUserRole(array $actor, int $id, array $input): array
    {
        if (! $this->isAdmin($actor)) {
            return $this->error('Admin role required.', 403);
        }
        $role = (string) ($input['role'] ?? '');
        if (! in_array($role, self::ALLOWED_ROLES, true)) {
            return $this->error('Invalid role.');
        }
        if ($this->store->findUser($id) === null) {
            return $this->error('User not found.', 404);
        }
        $this->store->setUserRole($id, $role);

        return $this->ok($this->store->findUser($id));
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public function deleteUser(array $actor, int $id): array
    {
        if (! $this->isAdmin($actor)) {
            return $this->error('Admin role required.', 403);
        }
        if (($actor['user_id'] ?? null) !== null && (int) $actor['user_id'] === $id) {
            return $this->error('You cannot delete your own account.', 422);
        }
        if (! $this->store->deleteUser($id)) {
            return $this->error('User not found.', 404);
        }

        return $this->ok(['message' => 'User deleted']);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public function userPermissions(array $actor, int $id): array
    {
        if (! $this->isAdmin($actor)) {
            return $this->error('Admin role required.', 403);
        }
        $user = $this->store->findUser($id);
        if ($user === null) {
            return $this->error('User not found.', 404);
        }

        return $this->ok([
            'permissions' => array_merge([$user['role']], $this->store->userPermissions($id)),
        ]);
    }

    /** @param array<string, mixed> $input @return array{status: int, body: array<string, mixed>} */
    public function setUserPermissions(array $actor, int $id, array $input): array
    {
        if (! $this->isAdmin($actor)) {
            return $this->error('Admin role required.', 403);
        }
        if ($this->store->findUser($id) === null) {
            return $this->error('User not found.', 404);
        }

        // Accept a comma-separated string too — template widgets submit
        // prompt text verbatim rather than JSON arrays.
        $permissions = $input['permissions'] ?? [];
        if (is_string($permissions)) {
            $permissions = array_values(array_filter(
                array_map('trim', explode(',', $permissions)),
                fn (string $p) => $p !== ''
            ));
        }
        if (! is_array($permissions)) {
            return $this->error('permissions must be an array of strings.', 422);
        }

        $permissions = array_values(array_unique(array_map(
            fn ($p) => trim((string) $p), $permissions
        )));
        $this->store->setUserPermissions($id, $permissions, $actor['user_id'] ?? null);

        return $this->ok(['permissions' => $permissions]);
    }

    /**
     * Badge grants for a user. GET lists active badges; PUT replaces
     * the badge set — input may be {"badges": ["laser_cutter_101"]} or
     * {"badge": "x", "expires_at": "2027-01-01"} to grant one.
     *
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function userBadges(array $actor, int $id, ?array $input = null): array
    {
        if (! $this->isAdmin($actor)) {
            return $this->error('Admin role required.', 403);
        }
        if ($this->store->findUser($id) === null) {
            return $this->error('User not found.', 404);
        }

        if ($input === null) {
            return $this->ok(['badges' => $this->store->badgesForUser($id, false)]);
        }

        $badges = $input['badges'] ?? null;
        if (is_array($badges)) {
            // Replace set: revoke all then grant listed.
            foreach ($this->store->badgesForUser($id, false) as $existing) {
                $this->store->revokeBadge($id, (string) $existing['badge']);
            }
            $expiresAt = isset($input['expires_at']) ? (string) $input['expires_at'] : null;
            foreach ($badges as $badge) {
                $badge = trim((string) $badge);
                if ($badge !== '') {
                    $this->store->grantBadge($id, $badge, $actor['user_id'] ?? null, $expiresAt);
                }
            }

            return $this->ok(['badges' => $this->store->badgesForUser($id, false)]);
        }

        $badge = trim((string) ($input['badge'] ?? ''));
        if ($badge === '') {
            return $this->error('badge is required.', 422);
        }
        $expiresAt = isset($input['expires_at']) ? (string) $input['expires_at'] : null;
        $this->store->grantBadge($id, $badge, $actor['user_id'] ?? null, $expiresAt);

        return $this->ok(['badges' => $this->store->badgesForUser($id, false)]);
    }

    /** Revoke one badge: DELETE /api/users/{id}/badges with {"badge": "x"}. */
    public function revokeUserBadge(array $actor, int $id, array $input): array
    {
        if (! $this->isAdmin($actor)) {
            return $this->error('Admin role required.', 403);
        }
        $badge = trim((string) ($input['badge'] ?? ''));
        if ($badge === '') {
            return $this->error('badge is required.', 422);
        }
        $removed = $this->store->revokeBadge($id, $badge);

        return $this->ok(['removed' => $removed, 'badges' => $this->store->badgesForUser($id, false)]);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public function profileSchema(): array
    {
        return $this->ok(['profile_fields' => []]);
    }
}
