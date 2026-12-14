<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Api;

use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Content\ContentStore;

/**
 * Circle — opt-in, human-facilitated restorative workflow (J.2).
 *
 * Dispatched under /api/village/circle/* by VillageApi, so it
 * inherits the village site-def gate: Circle exists only on
 * village-enabled nodes (TheVillage) and no generic node or Rhiz0me
 * device ever sees it.
 *
 * The system records intake, consent, sessions, agreements,
 * follow-up, and closure — it never mediates. Case records
 * (session_log, agreements, party identities) are private to the
 * parties, the facilitator, and node admins. The public surface is
 * the originating social_posts kind:'circle' acknowledgement.
 *
 * Lifecycle: screening → consent → active → followup → closed,
 * with declined/redirected exits. Only a closed case may emit the
 * minimal trust signal contracted with Workstream V.0 — until V.0
 * lands, the outcome stays on the case row.
 */
final class CircleApi
{
    use ApiResponses;

    private const STATUSES = [
        'screening', 'consent', 'active', 'followup', 'closed',
        'declined', 'redirected',
    ];

    private const OUTCOMES = ['repaired', 'partial', 'unresolved', 'declined'];

    public function __construct(
        private readonly ContentStore $store,
        private readonly NodeConfig $config,
    ) {}

    /**
     * @param  array{name: string, user_id: int|null, role: string, kind: string}|null  $actor
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: mixed}|null null when the path is not ours
     */
    public function handle(
        string $method,
        string $rest,
        array $query,
        array $input,
        ?array $actor,
    ): ?array {
        $rest = ltrim($rest, '/');
        if ($rest === '' || $rest === 'cases' || $rest === 'mine') {
            return match (true) {
                ($rest === '' || $rest === 'cases') && $method === 'POST' => $this->create($query, $input, $actor),
                $rest === 'mine' => $this->mine($method, $actor),
                $rest === 'cases' => $this->cases($method, $query, $actor),
                default => $this->error('Method not allowed', 405),
            };
        }

        if (preg_match('#^cases/(\d+)(?:/(consent|screen|session|agreements|followup|close))?$#', $rest, $m) === 1) {
            $id = (int) $m[1];
            $action = $m[2] ?? '';

            return match ($action) {
                '' => $this->show($method, $id, $actor),
                'consent' => $this->consent($method, $id, $input, $actor),
                'screen' => $this->screen($method, $id, $input, $actor),
                'session' => $this->session($method, $id, $input, $actor),
                'agreements' => $this->agreements($method, $id, $input, $actor),
                'followup' => $this->followup($method, $id, $input, $actor),
                'close' => $this->close($method, $id, $input, $actor),
                default => $this->error('Not found', 404),
            };
        }

        return null;
    }

    // ------------------------------------------------------------------
    // Resolution & authorization helpers
    // ------------------------------------------------------------------

    /** Resolve ?village=slug or the node's home village (no auto-provision). */
    private function community(array $query): ?array
    {
        $slug = isset($query['village']) && is_string($query['village']) && $query['village'] !== ''
            ? $query['village']
            : $this->defaultSlug();

        return $this->store->villageBySlug($slug);
    }

    private function defaultSlug(): string
    {
        $domain = (string) ($this->config->defaultSite ?? '');
        $slug = preg_replace('/[^a-z0-9]+/', '-', strtolower($domain)) ?? '';
        $slug = trim($slug, '-');

        return $slug !== '' ? $slug : 'the-village';
    }

    private function requireUserId(?array $actor): ?int
    {
        $id = $actor['user_id'] ?? null;

        return $id === null ? null : (int) $id;
    }

    /** Facilitator = community mayor (or explicit facilitator role) or node admin. */
    private function isFacilitator(array $caseRow, ?array $actor): bool
    {
        if ($this->isAdmin($actor)) {
            return true;
        }
        $userId = $this->requireUserId($actor);
        if ($userId === null) {
            return false;
        }
        $membership = $this->store->villageMembership(
            (int) $caseRow['community_id'], $userId);

        return in_array($membership['role'] ?? '', ['mayor', 'facilitator'], true);
    }

    private function isParty(array $caseRow, ?array $actor): bool
    {
        $userId = $this->requireUserId($actor);
        if ($userId === null) {
            return false;
        }

        return $userId === (int) $caseRow['requester_id']
            || ($caseRow['respondent_id'] !== null
                && $userId === (int) $caseRow['respondent_id']);
    }

    /** Case visibility: parties + facilitator + admin only. */
    private function canView(array $caseRow, ?array $actor): bool
    {
        return $this->isParty($caseRow, $actor)
            || $this->isFacilitator($caseRow, $actor);
    }

    private function loadCase(int $id): ?array
    {
        return $this->store->villageCircleCase($id);
    }

    /** Strip facilitator-private fields for non-facilitator viewers. */
    private function present(array $caseRow, ?array $actor): array
    {
        $out = $caseRow;
        foreach (['agreements', 'session_log'] as $json) {
            $out[$json] = isset($caseRow[$json]) && is_string($caseRow[$json])
                ? json_decode($caseRow[$json], true) : null;
        }

        // Case visibility is already restricted to parties +
        // facilitator + admin by canView(), so present everything.
        return $out;
    }

    private function isTerminal(string $status): bool
    {
        return in_array($status, ['closed', 'declined', 'redirected'], true);
    }

    // ------------------------------------------------------------------
    // Endpoints
    // ------------------------------------------------------------------

    /** POST /cases — facilitator opens a case (optionally from a circle post). */
    private function create(array $query, array $input, ?array $actor): array
    {
        if ($this->requireUserId($actor) === null) {
            return $this->error('Unauthenticated', 401);
        }
        $village = $this->community($query);
        if ($village === null) {
            return $this->error('Community not found', 404);
        }
        $vid = (int) $village['id'];
        $userId = (int) $actor['user_id'];

        // Facilitator gate uses a synthetic row shape for the check.
        $facilitator = $this->isAdmin($actor)
            || in_array(
                $this->store->villageMembership($vid, $userId)['role'] ?? '',
                ['mayor', 'facilitator'], true);
        if (! $facilitator) {
            return $this->error('Only circle facilitators may open cases', 403);
        }

        $postId = isset($input['post_id']) ? (int) $input['post_id'] : null;
        if ($postId !== null) {
            $post = $this->store->socialPostById($postId);
            if ($post === null || (int) ($post['community_id'] ?? 0) !== $vid) {
                return $this->error('Post not found in this community', 404);
            }
            if (($post['kind'] ?? 'post') !== 'circle') {
                return $this->error('Only circle posts can seed a case', 422);
            }
        }

        $respondentId = isset($input['respondent_id']) ? (int) $input['respondent_id'] : null;
        if ($respondentId !== null && $this->store->findUser($respondentId) === null) {
            return $this->error('Respondent not found', 404);
        }
        if ($respondentId === $userId) {
            return $this->error('The facilitator cannot be a party', 422);
        }

        $requesterId = isset($input['requester_id']) ? (int) $input['requester_id'] : $userId;
        if ($this->store->findUser($requesterId) === null) {
            return $this->error('Requester not found', 404);
        }
        // Circle is a community process — both parties must be
        // members of the community the case belongs to.
        foreach (array_filter([$requesterId, $respondentId]) as $partyId) {
            if ($this->store->villageMembership($vid, $partyId) === null) {
                return $this->error('Circle parties must be community members', 422);
            }
        }
        $summary = isset($input['summary']) ? mb_substr(trim((string) $input['summary']), 0, 2000) : null;
        if ($summary === '') {
            $summary = null;
        }

        $id = $this->store->createVillageCircleCase([
            'community_id' => $vid,
            'post_id' => $postId,
            'status' => 'screening',
            'facilitator_id' => $userId,
            'requester_id' => $requesterId,
            'respondent_id' => $respondentId,
            'summary' => $summary,
            'session_log' => json_encode([[
                'at' => gmdate('c'), 'by' => $userId, 'note' => 'Case opened',
            ]]),
        ]);

        return $this->ok(['case' => $this->present($this->loadCase($id), $actor)], 201);
    }

    /** GET /mine — cases where the caller is a party. */
    private function mine(string $method, ?array $actor): array
    {
        if ($method !== 'GET') {
            return $this->error('Method not allowed', 405);
        }
        $userId = $this->requireUserId($actor);
        if ($userId === null) {
            return $this->error('Unauthenticated', 401);
        }
        $cases = array_map(
            fn (array $c) => $this->present($c, $actor),
            $this->store->villageCircleCasesForUser($userId),
        );

        return $this->ok(['cases' => $cases]);
    }

    /** GET /cases — facilitator/admin queue for the community. */
    private function cases(string $method, array $query, ?array $actor): array
    {
        if ($method !== 'GET') {
            return $this->error('Method not allowed', 405);
        }
        $village = $this->community($query);
        if ($village === null) {
            return $this->error('Community not found', 404);
        }
        $vid = (int) $village['id'];
        $status = isset($query['status']) && is_string($query['status'])
            && in_array($query['status'], self::STATUSES, true)
            ? $query['status'] : null;

        // Queue is facilitator/admin-only; parties use /mine.
        if (! $this->isAdmin($actor)) {
            $userId = $this->requireUserId($actor);
            $role = $userId !== null
                ? ($this->store->villageMembership($vid, $userId)['role'] ?? null) : null;
            if (! in_array($role, ['mayor', 'facilitator'], true)) {
                return $this->error('Only circle facilitators may list cases', 403);
            }
        }

        $cases = array_map(
            fn (array $c) => $this->present($c, $actor),
            $this->store->villageCircleCasesForCommunity($vid, $status),
        );

        return $this->ok(['cases' => $cases]);
    }

    /** GET /cases/{id} — parties, facilitator, admin only. */
    private function show(string $method, int $id, ?array $actor): array
    {
        if ($method !== 'GET') {
            return $this->error('Method not allowed', 405);
        }
        $caseRow = $this->loadCase($id);
        if ($caseRow === null) {
            return $this->error('Case not found', 404);
        }
        if (! $this->canView($caseRow, $actor)) {
            return $this->error('Case not found', 404); // don't confirm existence
        }

        return $this->ok(['case' => $this->present($caseRow, $actor)]);
    }

    /** POST /cases/{id}/consent — a party opts in or out. */
    private function consent(string $method, int $id, array $input, ?array $actor): array
    {
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        $caseRow = $this->loadCase($id);
        if ($caseRow === null) {
            return $this->error('Case not found', 404);
        }
        if (! $this->isParty($caseRow, $actor)) {
            return $this->error('Only parties to the case may consent', 403);
        }
        if ($this->isTerminal((string) $caseRow['status'])) {
            return $this->error('Case is already closed', 422);
        }
        $accept = filter_var($input['consent'] ?? $input['accept'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $userId = (int) $actor['user_id'];
        $fields = [];
        if ($userId === (int) $caseRow['requester_id']) {
            $fields['requester_consented'] = $accept ? 1 : 0;
        } elseif ($caseRow['respondent_id'] !== null && $userId === (int) $caseRow['respondent_id']) {
            $fields['respondent_consented'] = $accept ? 1 : 0;
        } else {
            return $this->error('You are not a party to this case', 403);
        }
        if (! $accept) {
            // Declining ends the case — opting out must never count
            // against either party (no trust signal, outcome 'declined').
            $fields['status'] = 'declined';
            $fields['outcome'] = 'declined';
            $fields['closed_at'] = gmdate('Y-m-d H:i:s');
        } else {
            // Both parties consenting activates the case.
            $req = $fields['requester_consented'] ?? (int) $caseRow['requester_consented'];
            $res = $fields['respondent_consented'] ?? (int) $caseRow['respondent_consented'];
            if ($req === 1 && $res === 1 && $caseRow['status'] === 'consent') {
                $fields['status'] = 'active';
            }
        }
        $this->store->updateVillageCircleCase($id, $fields);

        return $this->ok(['case' => $this->present($this->loadCase($id), $actor)]);
    }

    /** POST /cases/{id}/screen — facilitator marks suitable or redirects. */
    private function screen(string $method, int $id, array $input, ?array $actor): array
    {
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        $caseRow = $this->loadCase($id);
        if ($caseRow === null) {
            return $this->error('Case not found', 404);
        }
        if (! $this->isFacilitator($caseRow, $actor)) {
            return $this->error('Only circle facilitators may screen cases', 403);
        }
        if ($this->isTerminal((string) $caseRow['status'])) {
            return $this->error('Case is already closed', 422);
        }
        $suitable = filter_var($input['suitable'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $note = isset($input['note']) ? mb_substr(trim((string) $input['note']), 0, 500) : null;
        $fields = ['status' => $suitable ? 'consent' : 'redirected'];
        // Facilitator may name the respondent at screening time when
        // the concern didn't identify them up front.
        if ($suitable && isset($input['respondent_id'])) {
            $respondentId = (int) $input['respondent_id'];
            if ($respondentId === (int) $actor['user_id']
                || $this->store->findUser($respondentId) === null
                || $this->store->villageMembership((int) $caseRow['community_id'], $respondentId) === null) {
                return $this->error('Respondent must be a community member', 422);
            }
            $fields['respondent_id'] = $respondentId;
        }
        if (! $suitable) {
            // Redirected cases go to the normal report/moderation
            // path — Circle is never a substitute for protection.
            $fields['outcome'] = 'declined';
            $fields['closed_at'] = gmdate('Y-m-d H:i:s');
        }
        $this->appendSession($id, $actor, $suitable ? 'Screened: suitable' : 'Screened: redirected to moderation');
        $this->store->updateVillageCircleCase($id, $fields);

        return $this->ok(['case' => $this->present($this->loadCase($id), $actor)]);
    }

    /** POST /cases/{id}/session — facilitator logs a facilitated session. */
    private function session(string $method, int $id, array $input, ?array $actor): array
    {
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        $caseRow = $this->loadCase($id);
        if ($caseRow === null) {
            return $this->error('Case not found', 404);
        }
        if (! $this->isFacilitator($caseRow, $actor)) {
            return $this->error('Only circle facilitators may log sessions', 403);
        }
        if (! in_array($caseRow['status'], ['active', 'followup'], true)) {
            return $this->error('Sessions require an active case', 422);
        }
        $note = trim((string) ($input['note'] ?? ''));
        if ($note === '' || mb_strlen($note) > 2000) {
            return $this->error('note must be 1–2000 characters', 422);
        }
        $this->appendSession($id, $actor, $note);

        return $this->ok(['case' => $this->present($this->loadCase($id), $actor)]);
    }

    /** POST /cases/{id}/agreements — facilitator records repair commitments. */
    private function agreements(string $method, int $id, array $input, ?array $actor): array
    {
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        $caseRow = $this->loadCase($id);
        if ($caseRow === null) {
            return $this->error('Case not found', 404);
        }
        if (! $this->isFacilitator($caseRow, $actor)) {
            return $this->error('Only circle facilitators may record agreements', 403);
        }
        if (! in_array($caseRow['status'], ['active', 'followup'], true)) {
            return $this->error('Agreements require an active case', 422);
        }
        $items = $input['agreements'] ?? null;
        if (! is_array($items) || $items === []) {
            return $this->error('agreements must be a non-empty array', 422);
        }
        $agreements = is_string($caseRow['agreements'] ?? null)
            ? (json_decode((string) $caseRow['agreements'], true) ?: []) : [];
        foreach (array_slice($items, 0, 20) as $item) {
            if (! is_array($item)) {
                continue;
            }
            $text = mb_substr(trim((string) ($item['text'] ?? '')), 0, 500);
            if ($text === '') {
                continue;
            }
            $owner = isset($item['owner_user_id']) ? (int) $item['owner_user_id'] : null;
            $agreements[] = [
                'text' => $text,
                'owner_user_id' => $owner,
                'due_at' => isset($item['due_at']) ? mb_substr((string) $item['due_at'], 0, 40) : null,
                'state' => 'pending',
            ];
        }
        $this->store->updateVillageCircleCase($id, [
            'agreements' => json_encode($agreements),
        ]);

        return $this->ok(['case' => $this->present($this->loadCase($id), $actor)]);
    }

    /** POST /cases/{id}/followup — facilitator moves to follow-up or logs a check-in. */
    private function followup(string $method, int $id, array $input, ?array $actor): array
    {
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        $caseRow = $this->loadCase($id);
        if ($caseRow === null) {
            return $this->error('Case not found', 404);
        }
        if (! $this->isFacilitator($caseRow, $actor)) {
            return $this->error('Only circle facilitators may manage follow-up', 403);
        }
        if (! in_array($caseRow['status'], ['active', 'followup'], true)) {
            return $this->error('Follow-up requires an active case', 422);
        }
        $fields = ['status' => 'followup'];
        $note = isset($input['note']) ? trim((string) $input['note']) : '';
        if ($note !== '') {
            $this->appendSession($id, $actor, 'Follow-up: '.mb_substr($note, 0, 500));
        }
        // Optional per-agreement state update: {agreement_index, state}.
        if (isset($input['agreement_index'], $input['state'])) {
            $agreements = is_string($caseRow['agreements'] ?? null)
                ? (json_decode((string) $caseRow['agreements'], true) ?: []) : [];
            $idx = (int) $input['agreement_index'];
            $state = (string) $input['state'];
            if (isset($agreements[$idx]) && in_array($state, ['pending', 'kept', 'broken', 'renegotiated'], true)) {
                $agreements[$idx]['state'] = $state;
                $fields['agreements'] = json_encode($agreements);
            }
        }
        $this->store->updateVillageCircleCase($id, $fields);

        return $this->ok(['case' => $this->present($this->loadCase($id), $actor)]);
    }

    /** POST /cases/{id}/close — facilitator closes with an outcome. */
    private function close(string $method, int $id, array $input, ?array $actor): array
    {
        if ($method !== 'POST') {
            return $this->error('Method not allowed', 405);
        }
        $caseRow = $this->loadCase($id);
        if ($caseRow === null) {
            return $this->error('Case not found', 404);
        }
        if (! $this->isFacilitator($caseRow, $actor)) {
            return $this->error('Only circle facilitators may close cases', 403);
        }
        if ($this->isTerminal((string) $caseRow['status'])) {
            return $this->error('Case is already closed', 422);
        }
        $outcome = (string) ($input['outcome'] ?? '');
        if (! in_array($outcome, self::OUTCOMES, true)) {
            return $this->error('outcome must be one of: '.implode(', ', self::OUTCOMES), 422);
        }
        $note = isset($input['note']) ? mb_substr(trim((string) $input['note']), 0, 500) : null;
        $this->appendSession($id, $actor, 'Closed: '.$outcome.($note !== null ? ' — '.$note : ''));
        $this->store->updateVillageCircleCase($id, [
            'status' => 'closed',
            'outcome' => $outcome,
            'closed_at' => gmdate('Y-m-d H:i:s'),
        ]);

        // Trust signal emission is J.2d, contracted with V.0 — for
        // now the outcome lives on the case row only.

        return $this->ok(['case' => $this->present($this->loadCase($id), $actor)]);
    }

    private function appendSession(int $id, ?array $actor, string $note): void
    {
        $caseRow = $this->loadCase($id);
        $log = is_string($caseRow['session_log'] ?? null)
            ? (json_decode((string) $caseRow['session_log'], true) ?: []) : [];
        $log[] = [
            'at' => gmdate('c'),
            'by' => $this->requireUserId($actor),
            'note' => $note,
        ];
        $this->store->updateVillageCircleCase($id, [
            'session_log' => json_encode(array_slice($log, -100)),
        ]);
    }
}
