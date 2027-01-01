<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Auth;

use Illuminate\Support\Facades\Mail;
use TendrilMesh\Node\Content\ContentStore;

/**
 * User authentication for the node — register, login, token refresh,
 * profile updates.
 *
 * Mirrors the contract the Dart AuthService expects (same shapes as
 * tendrilmesh-control's AuthController): login/register return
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
     * email, creating a passwordless account on first sight, and email
     * the sign-in URL when a real mail transport is configured.
     *
     * When mail cannot be delivered (no Laravel app, log/array mailer,
     * or SMTP failure) the response carries `dev_url` so development
     * and tests can complete the flow without a mailbox.
     *
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function magicLink(array $input, ?string $host = null): array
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
        $url = $this->magicUrl($token, $host);
        $delivered = $this->sendMagicLinkEmail($email, $url, $host);

        $body = ['sent' => true, 'expires_in' => 900, 'delivered' => $delivered];
        // dev_url carries a redeemable login token — exposing it in the
        // API response is an account-takeover primitive on any node
        // without a working mailer. Dev-only escape hatch:
        // TENDRILMESH_DEV_MAGIC_LINK=true.
        if (! $delivered && self::devMagicLinkEnabled()) {
            $body['dev_url'] = $url;
        }

        return ['status' => 200, 'body' => $body];
    }

    /**
     * Build the redeem URL the emailed link points at. The frontend
     * reads `magic_token` on boot and exchanges it via magic-login.
     */
    private function magicUrl(string $token, ?string $host): string
    {
        $host = $host !== null && $host !== '' ? $host : 'localhost';
        $scheme = preg_match('/^(localhost|127\.|::1|0\.0\.0\.0)/', $host) === 1
            ? 'http' : 'https';

        return "{$scheme}://{$host}/?magic_token=".rawurlencode($token);
    }

    /**
     * Deliver the sign-in email through Laravel's mailer when the node
     * runs inside the Laravel app with a real transport. The 'log' and
     * 'array' mailers count as undelivered so dev gets dev_url instead
     * of a message nobody can read. Any failure is swallowed — the
     * caller falls back to dev_url.
     */
    private function sendMagicLinkEmail(string $to, string $url, ?string $host): bool
    {
        try {
            if (! class_exists(Mail::class)
                || ! function_exists('config')) {
                return false;
            }
            $mailer = (string) config('mail.default', '');
            if (in_array($mailer, ['log', 'array', 'null', ''], true)) {
                return false;
            }

            $site = (string) (config('app.name') ?: $host ?: 'TendrilMesh');
            $subject = "Your sign-in link for {$site}";
            $body = "Sign in to {$site}:\n\n{$url}\n\n"
                ."This link works once and expires in 15 minutes.\n"
                ."If you didn't request it, you can ignore this email.";

            Mail::raw($body, function ($message) use ($to, $subject) {
                $message->to($to)->subject($subject);
            });

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Whether undelivered magic links may echo their redeem URL back in
     * the API response. Off unless TENDRILMESH_DEV_MAGIC_LINK is truthy —
     * never enable on a production node.
     */
    private static function devMagicLinkEnabled(): bool
    {
        $raw = $_ENV['TENDRILMESH_DEV_MAGIC_LINK']
            ?? $_SERVER['TENDRILMESH_DEV_MAGIC_LINK']
            ?? getenv('TENDRILMESH_DEV_MAGIC_LINK');
        // Legacy TRELLIS_DEV_MAGIC_LINK alias (X.11 rebrand).
        if (! is_string($raw)) {
            $raw = $_ENV['TRELLIS_DEV_MAGIC_LINK']
                ?? $_SERVER['TRELLIS_DEV_MAGIC_LINK']
                ?? getenv('TRELLIS_DEV_MAGIC_LINK');
        }

        return filter_var($raw, FILTER_VALIDATE_BOOLEAN);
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
        $passwordChanged = false;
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
            $passwordChanged = true;
        }
        if (isset($input['bio'])) {
            $updates['bio'] = mb_substr(trim((string) $input['bio']), 0, 500);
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
        if ($passwordChanged) {
            // A new password invalidates every existing session — the
            // caller re-authenticates with the new credentials. Scoped
            // to access/refresh kinds so capability tokens survive.
            $this->store->revokeUserAuthTokens((int) $userId);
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
