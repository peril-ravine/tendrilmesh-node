<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Api;

use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Content\ContentStore;
use TendrilMesh\Node\Realtime\ReverbBroadcaster;

/**
 * Governance ballots (H.3 primitive 9).
 *
 * Proposals with options; one vote per user (revocable, weighted),
 * optional required permission for the electorate, quorum-gated close
 * with plurality winner. Admins create and close ballots; every vote
 * broadcasts on `governance.{ballot_id}`.
 *
 * Routes (all under /api/governance):
 *   GET    /ballots                    list (?status)
 *   POST   /ballots                    create (admin)
 *   GET    /ballots/{id}               detail + tally + my vote
 *   POST   /ballots/{id}/vote          {option, weight?} — cast/revise
 *   DELETE /ballots/{id}/vote          retract my vote
 *   POST   /ballots/{id}/close         close + compute results (admin)
 *   POST   /ballots/{id}/proxy         {proxy_email} delegate my vote
 *   DELETE /ballots/{id}/proxy         revoke my delegation
 *   GET    /scorecards[?status]        list blind scorecards
 *   POST   /scorecards                 create {title,criteria[],closes_at?} (admin)
 *   GET    /scorecards/{id}            detail + blind results
 *   POST   /scorecards/{id}/entries    {submission_ref,scores{}} review
 *   POST   /scorecards/{id}/close      close + deanonymized results (admin)
 */
final class GovernanceApi
{
    use ApiResponses;
    use ApiResponses;

    public function __construct(
        private readonly ContentStore $store,
        private readonly ?ReverbBroadcaster $realtime = null,
        private readonly ?NodeConfig $config = null,
    ) {}

    /** @return array{status: int, body: mixed} */
    public function handle(string $method, string $path, array $query, array $input, ?array $actor): array
    {
        $rest = substr($path, strlen('/api/governance'));
        $rest = $rest === '' ? '/' : $rest;

        if ($rest === '/ballots' && $method === 'GET') {
            return $this->ok(['ballots' => $this->store->ballots($query['status'] ?? null)]);
        }
        if ($rest === '/ballots' && $method === 'POST') {
            return $this->createBallot($actor, $input);
        }
        if (preg_match('#^/ballots/(\d+)$#', $rest, $m) === 1 && $method === 'GET') {
            return $this->ballotDetail((int) $m[1], $actor);
        }
        if (preg_match('#^/ballots/(\d+)/vote$#', $rest, $m) === 1 && $method === 'POST') {
            return $this->vote($actor, (int) $m[1], $input);
        }
        if (preg_match('#^/ballots/(\d+)/vote$#', $rest, $m) === 1 && $method === 'DELETE') {
            return $this->retract($actor, (int) $m[1]);
        }
        if (preg_match('#^/ballots/(\d+)/close$#', $rest, $m) === 1 && $method === 'POST') {
            return $this->close($actor, (int) $m[1]);
        }
        if (preg_match('#^/ballots/(\d+)/proxy$#', $rest, $m) === 1 && $method === 'POST') {
            return $this->delegate($actor, (int) $m[1], $input);
        }
        if (preg_match('#^/ballots/(\d+)/proxy$#', $rest, $m) === 1 && $method === 'DELETE') {
            return $this->undelegate($actor, (int) $m[1]);
        }

        if ($rest === '/scorecards' && $method === 'GET') {
            return $this->ok(['scorecards' => $this->store->scorecards($query['status'] ?? null)]);
        }
        if ($rest === '/scorecards' && $method === 'POST') {
            return $this->createScorecard($actor, $input);
        }
        if (preg_match('#^/scorecards/(\d+)$#', $rest, $m) === 1 && $method === 'GET') {
            return $this->scorecardDetail((int) $m[1], $actor);
        }
        if (preg_match('#^/scorecards/(\d+)/entries$#', $rest, $m) === 1 && $method === 'POST') {
            return $this->scoreEntry($actor, (int) $m[1], $input);
        }
        if (preg_match('#^/scorecards/(\d+)/close$#', $rest, $m) === 1 && $method === 'POST') {
            return $this->closeScorecard($actor, (int) $m[1]);
        }

        return $this->error('Not found.', 404);
    }

    /** @param  array<string, mixed>  $actor  @param  array<string, mixed>  $input */
    private function createBallot(?array $actor, array $input): array
    {
        if ($actor === null || ! $this->isAdmin($actor)) {
            return $this->error('Admin role required.', 403);
        }
        $title = trim((string) ($input['title'] ?? ''));
        $options = $input['options'] ?? null;
        if ($title === '' || ! is_array($options) || count($options) < 2) {
            return $this->error('title and at least two options are required.', 422);
        }
        // Normalize options: [{key,label}] or plain strings.
        $normalized = [];
        foreach ($options as $i => $opt) {
            if (is_string($opt)) {
                $key = strtolower(trim((string) preg_replace('/[^a-zA-Z0-9]+/', '-', $opt), '-'));
                $normalized[] = ['key' => $key !== '' ? $key : 'opt'.$i, 'label' => $opt];
            } elseif (is_array($opt) && isset($opt['key'])) {
                $normalized[] = ['key' => (string) $opt['key'], 'label' => (string) ($opt['label'] ?? $opt['key'])];
            }
        }
        if (count($normalized) < 2) {
            return $this->error('At least two valid options are required.', 422);
        }
        $quorum = max(0, (int) ($input['quorum'] ?? 0));
        $id = $this->store->createBallot(
            $title,
            isset($input['description']) ? (string) $input['description'] : null,
            $normalized,
            isset($input['closes_at']) ? (string) $input['closes_at'] : null,
            $quorum,
            isset($input['required_permission']) ? (string) $input['required_permission'] : null,
            $actor['user_id'] ?? null,
        );
        $this->broadcast($id, 'governance.ballot.created', $this->store->findBallot($id));

        return $this->ok(['ballot' => $this->store->findBallot($id)], 201);
    }

    private function ballotDetail(int $id, ?array $actor): array
    {
        $ballot = $this->store->findBallot($id);
        if ($ballot === null) {
            return $this->error('Ballot not found.', 404);
        }
        $ballot['my_vote'] = $actor !== null
            ? $this->store->ballotVoteOf($id, (int) $actor['user_id'])
            : null;
        $ballot['can_vote'] = $this->canVote($ballot, $actor);

        return $this->ok(['ballot' => $ballot]);
    }

    private function canVote(array $ballot, ?array $actor): bool
    {
        if ($actor === null || ($ballot['status'] ?? '') !== 'open') {
            return false;
        }
        if (! empty($ballot['closes_at']) && strtotime((string) $ballot['closes_at']) <= time()) {
            return false;
        }
        $perm = $ballot['required_permission'] ?? null;
        if ($perm !== null && $perm !== '') {
            $uid = (int) ($actor['user_id'] ?? 0);
            if (! in_array((string) $perm, $this->store->userPermissions($uid), true)) {
                return false;
            }
        }

        return true;
    }

    /** @param  array<string, mixed>  $actor  @param  array<string, mixed>  $input */
    private function vote(?array $actor, int $id, array $input): array
    {
        $ballot = $this->store->findBallot($id);
        if ($ballot === null) {
            return $this->error('Ballot not found.', 404);
        }
        if (! $this->canVote($ballot, $actor)) {
            return $this->error('Voting is not open to you.', 403);
        }
        $option = (string) ($input['option'] ?? '');
        $validKeys = array_column($ballot['options'], 'key');
        if (! in_array($option, $validKeys, true)) {
            return $this->error('Invalid option.', 422);
        }
        // Proxy delegations add weight: 1 own vote + 1 per active delegation.
        $proxyBonus = $actor !== null
            ? $this->store->proxyWeightFor($id, (int) $actor['user_id'])
            : 0;
        $weight = max(1, min(100, (int) ($input['weight'] ?? 1))) + $proxyBonus;
        $this->store->castBallotVote($id, (int) $actor['user_id'], $option, $weight);
        $this->broadcast($id, 'governance.vote.cast', [
            'ballot_id' => $id, 'user_id' => $actor['user_id'], 'option' => $option, 'weight' => $weight,
        ]);

        return $this->ballotDetail($id, $actor);
    }

    /** @param  array<string, mixed>  $actor */
    private function retract(?array $actor, int $id): array
    {
        if ($actor === null) {
            return $this->error('Authentication required.', 401);
        }
        $ballot = $this->store->findBallot($id);
        if ($ballot === null) {
            return $this->error('Ballot not found.', 404);
        }
        if (($ballot['status'] ?? '') !== 'open') {
            return $this->error('Ballot is closed.', 409);
        }
        $this->store->retractBallotVote($id, (int) $actor['user_id']);

        return $this->ballotDetail($id, $actor);
    }

    /** @param  array<string, mixed>  $actor */
    private function close(?array $actor, int $id): array
    {
        if ($actor === null || ! $this->isAdmin($actor)) {
            return $this->error('Admin role required.', 403);
        }
        $result = $this->store->closeBallot($id);
        if (($result['status'] ?? '') === 'missing') {
            return $this->error('Ballot not found.', 404);
        }
        $this->broadcast($id, 'governance.ballot.closed', [
            'ballot_id' => $id, 'status' => $result['status'], 'results' => $result['results'],
        ]);

        return $this->ballotDetail($id, $actor);
    }

    /** Delegate my vote on a ballot to another member. */
    private function delegate(?array $actor, int $id, array $input): array
    {
        if ($actor === null) {
            return $this->error('Authentication required.', 401);
        }
        $ballot = $this->store->findBallot($id);
        if ($ballot === null || ($ballot['status'] ?? '') !== 'open') {
            return $this->error('Ballot not found or closed.', 404);
        }
        $email = strtolower(trim((string) ($input['proxy_email'] ?? '')));
        $proxy = $email !== '' ? $this->store->findUserByEmail($email) : null;
        if ($proxy === null || (int) $proxy['id'] === (int) $actor['user_id']) {
            return $this->error('A different proxy member is required.', 422);
        }
        $this->store->delegateProxy($id, (int) $actor['user_id'], (int) $proxy['id']);
        $this->broadcast($id, 'governance.proxy.delegated', [
            'ballot_id' => $id, 'delegator_id' => $actor['user_id'], 'proxy_id' => $proxy['id'],
        ]);

        return $this->ballotDetail($id, $actor);
    }

    /** @param  array<string, mixed>  $actor */
    private function undelegate(?array $actor, int $id): array
    {
        if ($actor === null) {
            return $this->error('Authentication required.', 401);
        }
        $this->store->revokeProxy($id, (int) $actor['user_id']);

        return $this->ballotDetail($id, $actor);
    }

    // ------------------------------------------------------------------
    // Blind scorecards
    // ------------------------------------------------------------------

    /** @param  array<string, mixed>|null  $actor  @param  array<string, mixed>  $input */
    private function createScorecard(?array $actor, array $input): array
    {
        if ($actor === null || ! $this->isAdmin($actor)) {
            return $this->error('Admin role required.', 403);
        }
        $title = trim((string) ($input['title'] ?? ''));
        $criteria = $input['criteria'] ?? null;
        if ($title === '' || ! is_array($criteria) || $criteria === []) {
            return $this->error('title and at least one criterion are required.', 422);
        }
        $normalized = [];
        foreach ($criteria as $c) {
            $key = is_array($c) ? trim((string) ($c['key'] ?? $c['label'] ?? '')) : '';
            if ($key === '') {
                return $this->error('Each criterion needs a key/label.', 422);
            }
            $normalized[] = [
                'key' => $key,
                'label' => is_array($c) ? (string) ($c['label'] ?? $key) : $key,
                'weight' => max(0.1, (float) (is_array($c) ? ($c['weight'] ?? 1) : 1)),
            ];
        }
        $id = $this->store->createScorecard(
            $title,
            isset($input['description']) ? (string) $input['description'] : null,
            $normalized,
            isset($input['closes_at']) ? (string) $input['closes_at'] : null,
            $actor['user_id'] ?? null,
        );

        return $this->ok(['scorecard' => $this->store->findScorecard($id)], 201);
    }

    private function scorecardDetail(int $id, ?array $actor): array
    {
        $card = $this->store->findScorecard($id);
        if ($card === null) {
            return $this->error('Scorecard not found.', 404);
        }
        // Blind until close: reviewer identities hidden for everyone;
        // deanonymized results only after close.
        $deanon = ($card['status'] ?? '') === 'closed';
        $card['results_view'] = $this->store->scorecardResults($id, deanonymize: $deanon);

        return $this->ok(['scorecard' => $card]);
    }

    /** @param  array<string, mixed>|null  $actor  @param  array<string, mixed>  $input */
    private function scoreEntry(?array $actor, int $id, array $input): array
    {
        if ($actor === null) {
            return $this->error('Authentication required.', 401);
        }
        $card = $this->store->findScorecard($id);
        if ($card === null || ($card['status'] ?? '') !== 'open') {
            return $this->error('Scorecard not found or closed.', 404);
        }
        $ref = trim((string) ($input['submission_ref'] ?? ''));
        $scores = $input['scores'] ?? null;
        if ($ref === '' || ! is_array($scores) || $scores === []) {
            return $this->error('submission_ref and scores are required.', 422);
        }
        $validKeys = array_column($card['criteria'], 'key');
        foreach ($scores as $k => $v) {
            if (! in_array($k, $validKeys, true) || ! is_numeric($v)) {
                return $this->error("Invalid score for criterion '{$k}'.", 422);
            }
        }
        $this->store->submitScore($id, $ref, (int) $actor['user_id'], $scores);
        $this->broadcastScorecard($id, 'governance.score.submitted', ['scorecard_id' => $id]);

        return $this->scorecardDetail($id, $actor);
    }

    /** @param  array<string, mixed>|null  $actor */
    private function closeScorecard(?array $actor, int $id): array
    {
        if ($actor === null || ! $this->isAdmin($actor)) {
            return $this->error('Admin role required.', 403);
        }
        $card = $this->store->findScorecard($id);
        if ($card === null) {
            return $this->error('Scorecard not found.', 404);
        }
        if (($card['status'] ?? '') === 'open') {
            $this->store->closeScorecard($id);
            $this->broadcastScorecard($id, 'governance.scorecard.closed', ['scorecard_id' => $id]);
        }

        return $this->scorecardDetail($id, $actor);
    }

    private function broadcastScorecard(int $id, string $event, array $data): void
    {
        $this->realtime?->broadcast($event, ['governance.scorecard.'.$id.'.'.$this->channelDomain()], $data);
    }

    private function broadcast(int $ballotId, string $event, mixed $data): void
    {
        $this->realtime?->broadcast($event, ['governance.'.$ballotId.'.'.$this->channelDomain()], is_array($data) ? $data : []);
    }

    /** @return array{status: int, body: mixed} */
    private function ok(mixed $body): array
    {
        return ['status' => 200, 'body' => $body];
    }

    /** Channel domain suffix — matches the node's site domain so
     *  fan-out Reverb endpoints can't cross-deliver between nodes. */
    private function channelDomain(): string
    {
        return (string) ($this->config?->defaultSite ?? 'local');
    }
}
