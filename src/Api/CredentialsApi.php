<?php

declare(strict_types=1);

namespace Trellis\Node\Api;

use Trellis\Node\Content\ContentStore;

/**
 * Verifiable credentials for guild federation (H.3 primitive 2).
 *
 * Nodes issue attested claims about subjects (verified registrant,
 * WFR-holding guide, certified technician…). Other nodes verify via
 * the public /api/credentials/verify endpoint; expiry and revocation
 * are enforced at read time so status stays in sync without pushes.
 *
 * Routes (all under /api/credentials):
 *   GET    /verify?subject=&type=   public federation check
 *   GET    /?subject=&type=         list (self or admin)
 *   POST   /                       issue {subject,type,payload?,expires_at?}
 *   POST   /{id}/revoke            {reason} (issuer or admin)
 */
final class CredentialsApi
{
    public function __construct(private readonly ContentStore $store) {}

    /** @return array{status: int, body: mixed} */
    public function handle(string $method, string $path, array $query, array $input, ?array $actor): array
    {
        $rest = substr($path, strlen('/api/credentials'));
        $rest = $rest === '' ? '/' : $rest;

        if ($rest === '/verify' && $method === 'GET') {
            return $this->verify($query);
        }
        if ($rest === '/' && $method === 'GET') {
            return $this->list($query, $actor);
        }
        if ($rest === '/' && $method === 'POST') {
            return $this->issue($actor, $input);
        }
        if (preg_match('#^/(\d+)/revoke$#', $rest, $m) === 1 && $method === 'POST') {
            return $this->revoke($actor, (int) $m[1], $input);
        }

        return $this->error('Not found.', 404);
    }

    private function isAdmin(?array $actor): bool
    {
        return $actor !== null && in_array($actor['role'] ?? '', ['admin', 'superAdmin'], true);
    }

    /** Stable subject identifier for the actor (email preferred). */
    private function actorSubject(?array $actor): string
    {
        if ($actor === null) {
            return '';
        }
        if (isset($actor['email']) && $actor['email'] !== '') {
            return (string) $actor['email'];
        }
        $uid = $actor['user_id'] ?? null;
        if ($uid !== null) {
            $user = $this->store->findUser((int) $uid);
            if ($user !== null && ($user['email'] ?? '') !== '') {
                return (string) $user['email'];
            }
        }

        return (string) ($actor['name'] ?? '');
    }

    /** Public: does subject hold a currently-valid credential of type? */
    private function verify(array $query): array
    {
        $subject = trim((string) ($query['subject'] ?? ''));
        $type = trim((string) ($query['type'] ?? ''));
        if ($subject === '' || $type === '') {
            return $this->error('subject and type are required.', 422);
        }
        $creds = $this->store->credentialsFor($subject, $type);

        return $this->ok([
            'subject' => $subject,
            'type' => $type,
            'verified' => $creds !== [],
            'credentials' => array_map(
                fn (array $c) => [
                    'id' => $c['id'], 'issuer' => $c['issuer'],
                    'expires_at' => $c['expires_at'], 'payload' => $c['payload'],
                ],
                $creds
            ),
        ]);
    }

    /** @param  array<string, mixed>  $query  @param  array<string, mixed>|null  $actor */
    private function list(array $query, ?array $actor): array
    {
        if ($actor === null) {
            return $this->error('Authentication required.', 401);
        }
        $subject = trim((string) ($query['subject'] ?? $this->actorSubject($actor)));
        if (! $this->isAdmin($actor) && $subject !== $this->actorSubject($actor)) {
            return $this->error('Cannot list credentials for another subject.', 403);
        }

        return $this->ok([
            'credentials' => $this->store->credentialsFor(
                $subject, $query['type'] ?? null, ($query['all'] ?? '') !== '1'
            ),
        ]);
    }

    /** @param  array<string, mixed>|null  $actor  @param  array<string, mixed>  $input */
    private function issue(?array $actor, array $input): array
    {
        if ($actor === null) {
            return $this->error('Authentication required.', 401);
        }
        $subject = trim((string) ($input['subject'] ?? ''));
        $type = trim((string) ($input['type'] ?? ''));
        if ($subject === '' || $type === '') {
            return $this->error('subject and type are required.', 422);
        }
        // Users may only attest for themselves unless admin.
        if (! $this->isAdmin($actor) && $subject !== $this->actorSubject($actor)) {
            return $this->error('Can only issue credentials for your own subject.', 403);
        }
        $payload = $input['payload'] ?? [];
        if (! is_array($payload)) {
            return $this->error('payload must be an object.', 422);
        }
        $expires = isset($input['expires_at']) ? (string) $input['expires_at'] : null;
        $id = $this->store->issueCredential(
            $subject, $type, $this->actorSubject($actor) !== '' ? $this->actorSubject($actor) : 'unknown',
            $payload, $expires, $actor['user_id'] ?? null
        );

        return $this->ok(['credential' => $this->store->findCredential($id)], 201);
    }

    /** @param  array<string, mixed>|null  $actor  @param  array<string, mixed>  $input */
    private function revoke(?array $actor, int $id, array $input): array
    {
        if ($actor === null) {
            return $this->error('Authentication required.', 401);
        }
        $cred = $this->store->findCredential($id);
        if ($cred === null) {
            return $this->error('Credential not found.', 404);
        }
        $isIssuer = ($cred['issuer'] ?? '') === $this->actorSubject($actor);
        if (! $isIssuer && ! $this->isAdmin($actor)) {
            return $this->error('Only the issuer or an admin can revoke.', 403);
        }
        $this->store->revokeCredential($id, (string) ($input['reason'] ?? 'revoked'));

        return $this->ok(['credential' => $this->store->findCredential($id)]);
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
