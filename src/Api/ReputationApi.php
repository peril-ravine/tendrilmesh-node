<?php

declare(strict_types=1);

namespace Trellis\Node\Api;

use Trellis\Core\Reputation\ReputationToken;
use Trellis\Core\Trust\TrustProof;
use Trellis\Node\Config\NodeConfig;
use Trellis\Node\Content\ContentStore;

/**
 * Reputation & trust API backing the reputation_trust dashboard widget.
 *
 * Mirrors the trellis-control P2P endpoints (/reputation/*, /trust/*)
 * using the node's own users table and trellis-core token/proof
 * primitives signed with the node signing key.
 */
final class ReputationApi
{
    /** Minimum score required to establish trust / access P2P resources. */
    private const P2P_MIN_SCORE = 10.0;

    public function __construct(
        private readonly ContentStore $store,
        private readonly NodeConfig $config,
    ) {}

    /**
     * @param  array{name: string, user_id: int|null, role: string, kind: string}|null  $actor
     * @return array{status: int, body: mixed}|null null when the path is not ours
     */
    public function handle(
        string $method,
        string $path,
        array $query,
        array $input,
        ?array $actor,
    ): ?array {
        if (str_starts_with($path, '/api/reputation/')) {
            return $this->reputation($method, substr($path, strlen('/api/reputation/')), $query, $input, $actor);
        }

        if (str_starts_with($path, '/api/trust/')) {
            return $this->trust($method, substr($path, strlen('/api/trust/')), $query, $input, $actor);
        }

        return null;
    }

    // ------------------------------------------------------------------
    // Reputation
    // ------------------------------------------------------------------

    /** @return array{status: int, body: mixed} */
    private function reputation(string $method, string $rest, array $query, array $input, ?array $actor): array
    {
        // /reputation/me(+ /history) resolves the actor — templates
        // can't inject the current user id into endpoint paths.
        if ($rest === 'me' && $method === 'GET') {
            $uid = $actor['user_id'] ?? null;

            return $uid === null
                ? ['status' => 401, 'body' => ['error' => 'Unauthenticated']]
                : $this->show((int) $uid);
        }
        if ($rest === 'me/history' && $method === 'GET') {
            $uid = $actor['user_id'] ?? null;

            return $uid === null
                ? ['status' => 401, 'body' => ['error' => 'Unauthenticated']]
                : $this->history((int) $uid, $query, $actor);
        }

        if ($rest === 'token' && $method === 'GET') {
            return $this->generateToken($actor);
        }

        if ($rest === 'verify' && $method === 'POST') {
            return $this->verifyToken($input);
        }

        if (preg_match('#^(\d+)(?:/(history|update))?$#', $rest, $m)) {
            $userId = (int) $m[1];
            $sub = $m[2] ?? '';

            if ($sub === '' && $method === 'GET') {
                return $this->show($userId);
            }

            if ($sub === 'history' && $method === 'GET') {
                return $this->history($userId, $query, $actor);
            }

            if ($sub === 'update' && $method === 'POST') {
                return $this->update($userId, $input, $actor);
            }
        }

        return ['status' => 404, 'body' => ['error' => 'Not found']];
    }

    /** @return array{status: int, body: mixed} */
    private function show(int $userId): array
    {
        $user = $this->store->findUser($userId);
        if ($user === null) {
            return ['status' => 404, 'body' => ['error' => 'User not found']];
        }

        $score = (float) ($user['reputation_score'] ?? 0.0);

        return ['status' => 200, 'body' => [
            'user_id' => $userId,
            'reputation_score' => $score,
            'access_level' => $this->accessLevel($score),
            'can_access_p2p' => $score >= self::P2P_MIN_SCORE,
            'activity_status' => $this->activityStatus($user),
            'stats' => [
                'successful_tasks' => 0,
                'failed_tasks' => 0,
                'uptime_percentage' => 0.0,
                'user_satisfaction' => 0.0,
                'network_contributions' => 0,
            ],
            // List-shaped rows for templates (maps can't be iterated).
            'stats_rows' => [
                ['label' => 'successful tasks', 'value' => 0],
                ['label' => 'failed tasks', 'value' => 0],
                ['label' => 'uptime percentage', 'value' => 0.0],
                ['label' => 'user satisfaction', 'value' => 0.0],
                ['label' => 'network contributions', 'value' => 0],
            ],
            'last_activity' => $user['last_activity'] ?? null,
        ]];
    }

    /** @return array{status: int, body: mixed} */
    private function history(int $userId, array $query, ?array $actor): array
    {
        if ($userId === 0) {
            return ['status' => 404, 'body' => ['error' => 'User not found']];
        }

        if ($actor === null) {
            return ['status' => 401, 'body' => ['error' => 'Unauthenticated']];
        }

        $isSelf = ($actor['user_id'] ?? null) === $userId;
        if (! $isSelf && ! $this->isAdmin($actor)) {
            return ['status' => 403, 'body' => ['error' => 'Forbidden.']];
        }

        if ($this->store->findUser($userId) === null) {
            return ['status' => 404, 'body' => ['error' => 'User not found']];
        }

        return ['status' => 200, 'body' => $this->store->reputationHistoryPage(
            $userId,
            (int) ($query['per_page'] ?? 20),
            (int) ($query['page'] ?? 1),
        )];
    }

    /** @return array{status: int, body: mixed} */
    private function generateToken(?array $actor): array
    {
        if ($actor === null || $actor['user_id'] === null) {
            return ['status' => 401, 'body' => ['error' => 'Unauthenticated']];
        }

        $user = $this->store->findUser((int) $actor['user_id']);
        if ($user === null) {
            return ['status' => 404, 'body' => ['error' => 'User not found']];
        }

        $score = (float) ($user['reputation_score'] ?? 0.0);

        return ['status' => 200, 'body' => [
            'token' => $this->token()->generate((int) $user['id'], $score),
            'expires_in' => ReputationToken::TTL,
            'score' => $score,
            'access_level' => $this->accessLevel($score),
        ]];
    }

    /** @param array<string, mixed> $input @return array{status: int, body: mixed} */
    private function verifyToken(array $input): array
    {
        $token = $input['token'] ?? null;
        if (! is_string($token) || $token === '') {
            return ['status' => 422, 'body' => ['valid' => false, 'error' => 'Token is required']];
        }

        $result = $this->validateToken($token, (bool) ($input['strict'] ?? false));
        if (! $result['valid']) {
            return ['status' => 422, 'body' => ['valid' => false, 'error' => $result['error']]];
        }

        return ['status' => 200, 'body' => [
            'valid' => true,
            'score' => $result['score'],
            'user_id' => $result['user_id'],
            'access_level' => $this->accessLevel((float) $result['score']),
        ]];
    }

    /** @param array<string, mixed> $input @return array{status: int, body: mixed} */
    private function update(int $userId, array $input, ?array $actor): array
    {
        if ($actor === null) {
            return ['status' => 401, 'body' => ['error' => 'Unauthenticated']];
        }
        if (! $this->isAdmin($actor)) {
            return ['status' => 403, 'body' => ['error' => 'Forbidden.']];
        }

        $delta = $input['score_change'] ?? null;
        $reason = $input['reason'] ?? null;
        if (! is_numeric($delta) || ! is_string($reason) || $reason === '') {
            return ['status' => 422, 'body' => ['error' => 'score_change and reason are required']];
        }

        $delta = (float) $delta;
        if (abs($delta) > 50.0) {
            return ['status' => 422, 'body' => ['error' => 'score_change must be between -50 and 50']];
        }

        if ($this->store->findUser($userId) === null) {
            return ['status' => 404, 'body' => ['error' => 'User not found']];
        }

        $witnesses = $input['witness_peer_ids'] ?? [];
        if (abs($delta) > 1.0 && (! is_array($witnesses) || count($witnesses) < 2)) {
            return ['status' => 422, 'body' => ['error' => 'Changes greater than 1.0 in magnitude require at least 2 witness peer IDs.']];
        }

        $newScore = $this->store->applyReputationDelta(
            $userId,
            $delta,
            'admin_adjustment',
            (int) $actor['user_id'],
            array_filter([
                'admin_reason' => $reason,
                'witness_peers' => is_array($witnesses) ? $witnesses : null,
                'notes' => $input['notes'] ?? null,
            ]),
        );

        return ['status' => 200, 'body' => [
            'user_id' => $userId,
            'score_change' => $delta,
            'new_score' => $newScore,
            'access_level' => $this->accessLevel($newScore),
        ]];
    }

    // ------------------------------------------------------------------
    // Trust relationships
    // ------------------------------------------------------------------

    /** @return array{status: int, body: mixed} */
    private function trust(string $method, string $rest, array $query, array $input, ?array $actor): array
    {
        if ($rest === 'establish' && $method === 'POST') {
            return $this->establish($input, $actor);
        }

        if ($rest === 'verify' && $method === 'POST') {
            return $this->verifyProof($input);
        }

        if ($rest === 'relationships' && $method === 'GET') {
            return $this->relationships($query, $actor);
        }

        if (preg_match('#^(\d+)$#', $rest, $m) && $method === 'DELETE') {
            return $this->revoke((int) $m[1], $actor);
        }

        return ['status' => 404, 'body' => ['error' => 'Not found']];
    }

    /** @param array<string, mixed> $input @return array{status: int, body: mixed} */
    private function establish(array $input, ?array $actor): array
    {
        if ($actor === null || $actor['user_id'] === null) {
            return ['status' => 401, 'body' => ['error' => 'Unauthenticated']];
        }

        $peerId = $input['peer_id'] ?? null;
        $peerToken = $input['peer_reputation_token'] ?? null;
        if (! is_int($peerId) && ! (is_string($peerId) && ctype_digit($peerId))) {
            return ['status' => 422, 'body' => ['error' => 'peer_id is required']];
        }
        if (! is_string($peerToken) || $peerToken === '') {
            return ['status' => 422, 'body' => ['error' => 'peer_reputation_token is required']];
        }

        $selfId = (int) $actor['user_id'];
        $peerId = (int) $peerId;
        if ($peerId === $selfId) {
            return ['status' => 422, 'body' => ['error' => 'Cannot establish trust with yourself.']];
        }

        $peer = $this->store->findUser($peerId);
        if ($peer === null) {
            return ['status' => 422, 'body' => ['error' => 'Peer not found.']];
        }

        $tokenResult = $this->validateToken($peerToken, false);
        if (! $tokenResult['valid']) {
            return ['status' => 422, 'body' => ['error' => 'Peer reputation token invalid: '.$tokenResult['error']]];
        }
        if ((int) $tokenResult['user_id'] !== $peerId) {
            return ['status' => 422, 'body' => ['error' => 'Reputation token does not belong to the specified peer.']];
        }

        $self = $this->store->findUser($selfId);
        $selfScore = (float) ($self['reputation_score'] ?? 0.0);
        if ($selfScore < self::P2P_MIN_SCORE) {
            return ['status' => 403, 'body' => ['error' => 'Your reputation score is insufficient to establish trust relationships. Required: 10.0']];
        }
        if ((float) $tokenResult['score'] < self::P2P_MIN_SCORE) {
            return ['status' => 403, 'body' => ['error' => 'Peer reputation score is insufficient. Required: 10.0']];
        }

        $existing = $this->store->findTrustRelationship($selfId, $peerId);
        if ($existing !== null) {
            return ['status' => 200, 'body' => [
                'message' => 'Trust relationship already exists.',
                'relationship' => $existing,
            ]];
        }

        $trustLevel = round(($selfScore + (float) $tokenResult['score']) / 2, 2);
        $signature = $this->proof()->sign($selfId, $peerId, $trustLevel);

        $relationship = $this->store->createTrustRelationship($selfId, $peerId, $trustLevel, $signature);

        return ['status' => 201, 'body' => [
            'relationship' => $relationship,
            'trust_proof' => [
                'peer1_id' => $selfId,
                'peer2_id' => $peerId,
                'trust_level' => $trustLevel,
                'timestamp' => time(),
                'signature' => $signature,
            ],
        ]];
    }

    /** @param array<string, mixed> $input @return array{status: int, body: mixed} */
    private function verifyProof(array $input): array
    {
        $peer1 = $input['peer1_id'] ?? null;
        $peer2 = $input['peer2_id'] ?? null;
        $level = $input['trust_level'] ?? null;
        $timestamp = $input['timestamp'] ?? null;
        $signature = $input['signature'] ?? null;

        if (! is_numeric($peer1) || ! is_numeric($peer2) || ! is_numeric($level)
            || ! is_numeric($timestamp) || ! is_string($signature)) {
            return ['status' => 422, 'body' => ['valid' => false, 'error' => 'peer1_id, peer2_id, trust_level, timestamp and signature are required']];
        }

        if (abs(time() - (int) $timestamp) > TrustProof::TTL) {
            return ['status' => 422, 'body' => ['valid' => false, 'error' => 'Trust proof expired.']];
        }

        $expected = $this->proof()->sign((int) $peer1, (int) $peer2, (float) $level);
        if (! hash_equals($expected, $signature)) {
            return ['status' => 422, 'body' => ['valid' => false, 'error' => 'Invalid trust proof signature.']];
        }

        $relationship = $this->store->findTrustRelationship((int) $peer1, (int) $peer2);
        if ($relationship !== null) {
            $this->store->touchTrustRelationship((int) $relationship['id']);
        }

        return ['status' => 200, 'body' => [
            'valid' => $relationship !== null,
            'relationship' => $relationship,
        ]];
    }

    /** @return array{status: int, body: mixed} */
    private function relationships(array $query, ?array $actor): array
    {
        if ($actor === null || $actor['user_id'] === null) {
            return ['status' => 401, 'body' => ['error' => 'Unauthenticated']];
        }

        $result = $this->store->trustRelationshipsForUser(
            (int) $actor['user_id'],
            (string) ($query['status'] ?? 'active'),
            (int) ($query['per_page'] ?? 50),
            (int) ($query['page'] ?? 1),
        );
        // Flat peer fields for templates (peer is already the "other"
        // user relative to the viewer, resolved in decodeTrustRow).
        foreach ($result['data'] as &$row) {
            $peer = $row['peer'] ?? null;
            $row['peer_id'] = $peer['id'] ?? null;
            $row['peer_name'] = $peer['name'] ?? 'User #'.($peer['id'] ?? '?');
            $row['trust_label'] = $row['trust_level'] > 0
                ? $this->fmtTrust($row['trust_level'])
                : '—';
        }
        unset($row);

        return ['status' => 200, 'body' => $result];
    }

    private function fmtTrust(float $level): string
    {
        return $level == floor($level)
            ? (string) (int) $level
            : number_format($level, 1);
    }

    /** @return array{status: int, body: mixed} */
    private function revoke(int $id, ?array $actor): array
    {
        if ($actor === null || $actor['user_id'] === null) {
            return ['status' => 401, 'body' => ['error' => 'Unauthenticated']];
        }

        $relationship = $this->store->findTrustRelationshipById($id);
        if ($relationship === null) {
            return ['status' => 404, 'body' => ['error' => 'Not found']];
        }

        $userId = (int) $actor['user_id'];
        if ($relationship['peer1_id'] !== $userId && $relationship['peer2_id'] !== $userId) {
            return ['status' => 403, 'body' => ['error' => 'Forbidden.']];
        }

        $this->store->setTrustRelationshipStatus($id, 'revoked');

        return ['status' => 200, 'body' => ['message' => 'Trust relationship revoked.']];
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function token(): ReputationToken
    {
        return new ReputationToken($this->config->signingKey);
    }

    private function proof(): TrustProof
    {
        return new TrustProof($this->config->signingKey);
    }

    /** @return array{valid: bool, score: float, user_id: int|string|null, error: string|null} */
    private function validateToken(string $token, bool $strict): array
    {
        $result = $this->token()->validate($token);
        $result['user_id'] = $result['user_id'] !== null ? (int) $result['user_id'] : null;

        if (! $result['valid'] || ! $strict) {
            return $result;
        }

        $user = $this->store->findUser((int) $result['user_id']);
        if ($user === null) {
            return ['valid' => false, 'score' => 0.0, 'user_id' => null, 'error' => 'User not found.'];
        }

        if (abs((float) ($user['reputation_score'] ?? 0.0) - (float) $result['score']) > 5.0) {
            return ['valid' => false, 'score' => 0.0, 'user_id' => null, 'error' => 'Token score mismatch — please refresh your token.'];
        }

        return $result;
    }

    private function isAdmin(array $actor): bool
    {
        return ($actor['role'] ?? '') === 'admin' || ($actor['role'] ?? '') === 'superAdmin';
    }

    private function accessLevel(float $score): string
    {
        return match (true) {
            $score >= 75.0 => 'elite',
            $score >= 50.0 => 'highly_trusted',
            $score >= 25.0 => 'trusted',
            $score >= 10.0 => 'standard',
            $score >= 5.0 => 'limited',
            default => 'restricted',
        };
    }

    /** @param array<string, mixed> $user */
    private function activityStatus(array $user): string
    {
        $last = $user['last_activity'] ?? null;
        if ($last === null) {
            return 'inactive';
        }

        $ts = strtotime((string) $last);
        if ($ts === false) {
            return 'inactive';
        }

        $days = (time() - $ts) / 86400;

        return match (true) {
            $days < 1 => 'active',
            $days < 7 => 'recent',
            $days < 30 => 'dormant',
            default => 'inactive',
        };
    }
}
