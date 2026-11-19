<?php

declare(strict_types=1);

namespace Trellis\Node\Auth;

use Trellis\Node\Content\ContentStore;

/**
 * User authentication for the node — register, login, token refresh,
 * profile updates.
 *
 * Mirrors the contract the Dart AuthService expects (same shapes as
 * trellis-control's AuthController): login/register return
 * {user, token, refresh_token}; /auth/me returns the bare user object;
 * /auth/refresh rotates the pair when called with the refresh token as
 * the bearer credential.
 */
final class AuthService
{
    /** Access tokens live 24h; refresh tokens 30 days. */
    private const ACCESS_TTL = 86400;

    private const REFRESH_TTL = 2592000;

    public function __construct(private readonly ContentStore $store) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function register(array $input): array
    {
        $name = trim((string) ($input['name'] ?? ''));
        $email = strtolower(trim((string) ($input['email'] ?? '')));
        $password = (string) ($input['password'] ?? '');

        if ($name === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->error('Name and a valid email are required.');
        }
        if (strlen($password) < 8) {
            return $this->error('Password must be at least 8 characters.');
        }
        if ($this->store->findUserByEmail($email) !== null) {
            return $this->error('That email is already registered.', 422);
        }

        $userId = $this->store->createUser($name, $email, password_hash($password, PASSWORD_DEFAULT));
        $user = $this->store->findUser($userId);

        return $this->tokenResponse($user, 201);
    }

    /**
     * Magic-link guest access: issue a single-use login token for an
     * email, creating a passwordless account on first sight. There is
     * no mailer on nodes, so the token is returned in the response —
     * clients POST it to /api/auth/magic-login to complete sign-in.
     *
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function magicLink(array $input): array
    {
        $email = strtolower(trim((string) ($input['email'] ?? '')));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->error('A valid email is required.');
        }

        $user = $this->store->findUserByEmailFull($email);
        if ($user === null) {
            $local = strstr($email, '@', true);
            $this->store->createUser(
                $local !== false && $local !== '' ? ucfirst($local) : 'Guest',
                $email,
                '!magic!',
                'user'
            );
            $user = $this->store->findUserByEmailFull($email);
        }
        if ($user === null) {
            return $this->error('Could not create account.', 500);
        }

        $token = $this->store->issueTokenForUser((int) $user['id'], 'magic-link', 'magic_link', 900);

        return [
            'status' => 200,
            'body' => ['sent' => true, 'token' => $token, 'expires_in' => 900],
        ];
    }

    /**
     * Redeem a magic-link token for a full access+refresh session.
     * Tokens are single-use and expire after 15 minutes.
     *
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function magicLogin(array $input): array
    {
        $token = trim((string) ($input['token'] ?? ''));
        if ($token === '') {
            return $this->error('token is required.');
        }

        $userId = $this->store->consumeMagicToken($token);
        if ($userId === null) {
            return $this->error('Invalid or expired magic link.', 401);
        }

        return $this->tokenResponse($this->store->findUser($userId));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function login(array $input): array
    {
        $email = strtolower(trim((string) ($input['email'] ?? '')));
        $password = (string) ($input['password'] ?? '');

        $row = $this->store->credentialsForEmail($email);
        if ($row === null || ! password_verify($password, (string) $row['password_hash'])) {
            return $this->error('The provided credentials are incorrect.', 401);
        }

        // Multiple sessions are allowed — login issues a fresh pair
        // without revoking existing tokens (matches the Control fix;
        // refresh-token rotation still invalidates the used token).
        $user = $this->store->findUser((int) $row['id']);

        return $this->tokenResponse($user);
    }

    /**
     * Rotate a refresh token into a new access+refresh pair.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function refresh(string $refreshToken): array
    {
        $pair = $this->store->exchangeRefreshToken($refreshToken);
        if ($pair === null) {
            return $this->error('Invalid or expired refresh token.', 401);
        }

        return [
            'status' => 200,
            'body' => [
                'token' => $pair['access'],
                'refresh_token' => $pair['refresh'],
            ],
        ];
    }

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    public function me(?string $authorization, ApiAuth $auth): array
    {
        $actor = $auth->actor($authorization);
        if ($actor === null) {
            return $this->error('Unauthenticated.', 401);
        }

        $userId = $actor['user_id'] ?? null;
        if ($userId === null) {
            // Env/service token — no user profile, report the actor name
            return ['status' => 200, 'body' => [
                'id' => null,
                'name' => $actor['name'],
                'email' => null,
                'role' => $actor['role'],
            ]];
        }

        $user = $this->store->findUser((int) $userId);

        return $user === null
            ? $this->error('User not found.', 404)
            : ['status' => 200, 'body' => $user];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function updateProfile(array $actor, array $input): array
    {
        $userId = $actor['user_id'] ?? null;
        if ($userId === null) {
            return $this->error('Profile updates require a user account.', 403);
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
            if ($existing !== null && (int) $existing['id'] !== (int) $userId) {
                return $this->error('That email is already in use.', 422);
            }
            $updates['email'] = $email;
        }
        if (isset($input['password']) && (string) $input['password'] !== '') {
            if (strlen((string) $input['password']) < 8) {
                return $this->error('Password must be at least 8 characters.');
            }
            $updates['password_hash'] = password_hash((string) $input['password'], PASSWORD_DEFAULT);
        }
        if (isset($input['preferences']) && is_array($input['preferences'])) {
            // Merge over the stored preferences so partial updates don't
            // clobber keys owned by other features.
            $existing = $this->store->findUser((int) $userId);
            $current = is_array($existing['preferences'] ?? null)
                ? $existing['preferences']
                : [];
            $updates['preferences'] = json_encode(array_merge($current, $input['preferences']));
        }

        if ($updates !== []) {
            $this->store->updateUser((int) $userId, $updates);
        }

        $user = $this->store->findUser((int) $userId);

        return $user === null
            ? $this->error('User not found.', 404)
            : ['status' => 200, 'body' => $user];
    }

    /**
     * @param  array<string, mixed>|null  $user
     * @return array{status: int, body: array<string, mixed>}
     */
    private function tokenResponse(?array $user, int $status = 200): array
    {
        if ($user === null) {
            return $this->error('User not found.', 404);
        }

        $userId = (int) $user['id'];
        $access = $this->store->issueTokenForUser($userId, 'access-token', 'access', self::ACCESS_TTL);
        $refresh = $this->store->issueTokenForUser($userId, 'refresh-token', 'refresh', self::REFRESH_TTL);

        return [
            'status' => $status,
            'body' => [
                'user' => $user,
                'token' => $access,
                'refresh_token' => $refresh,
            ],
        ];
    }

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    private function error(string $message, int $status = 400): array
    {
        return ['status' => $status, 'body' => ['error' => $message]];
    }
}
