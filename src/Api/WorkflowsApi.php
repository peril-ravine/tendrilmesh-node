<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Api;

use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Content\ContentStore;
use TendrilMesh\Node\Realtime\ReverbBroadcaster;

/**
 * Generic state-machine workflow engine (H.3 primitive 4).
 *
 * Pipelines are JSON definitions: ordered stages plus an explicit
 * transition map. Stages may require a permission grant, role, or
 * badge; transitions are recorded immutably as the audit trail.
 *
 * Definition shape:
 *   {
 *     "stages": [
 *       {"key": "pitch",    "label": "Pitch"},
 *       {"key": "draft",    "label": "Draft", "required_permission": "contributor"},
 *       {"key": "review",   "label": "Legal Review", "required_permission": "legal"},
 *       {"key": "published","label": "Published", "terminal": true}
 *     ],
 *     "transitions": [
 *       {"from": "pitch",    "to": "draft"},
 *       {"from": "draft",    "to": "review"},
 *       {"from": "review",   "to": "published"},
 *       {"from": "review",   "to": "draft", "note": "returned for revision"}
 *     ]
 *   }
 * "from"/"to" accept "*" as wildcard; omitted transitions list means
 * strictly linear next-stage movement.
 *
 * Routes (all under /api/workflows):
 *   GET    /                          list definitions
 *   POST   /                          create/update a definition {key,name,definition}
 *   GET    /instances                 list instances (?workflow=&subject_type=&subject_id=&status=)
 *   POST   /instances                 start {workflow,subject_type?,subject_id?,data?}
 *   GET    /instances/{id}            detail + transition history
 *   POST   /instances/{id}/transition advance {to,note?}
 *   PATCH  /instances/{id}/data       merge instance data
 *
 * Read access requires any authenticated actor; definition writes and
 * gated transitions require admin or the stage's required_permission /
 * required_badge.
 */
final class WorkflowsApi
{
    use ApiResponses;
    use ApiResponses;

    public function __construct(
        private readonly ContentStore $store,
        private readonly ?ReverbBroadcaster $realtime = null,
        private readonly ?WebhooksApi $webhooks = null,
        private readonly ?NodeConfig $config = null,
    ) {}

    /** @return array{status: int, body: mixed} */
    public function handle(string $method, string $path, array $query, array $input, ?array $actor): array
    {
        $rest = substr($path, strlen('/api/workflows'));
        $rest = $rest === '' ? '/' : $rest;

        if ($actor === null) {
            return $this->error('Authentication required.', 401);
        }

        if ($rest === '/' && $method === 'GET') {
            return $this->ok(['workflows' => $this->store->workflows()]);
        }
        if ($rest === '/' && $method === 'POST') {
            return $this->saveDefinition($actor, $input);
        }
        if ($rest === '/board' && $method === 'GET') {
            return $this->ok(['board' => $this->board($actor)]);
        }
        if ($rest === '/sweep' && $method === 'POST') {
            if (! $this->isAdmin($actor)) {
                return $this->error('Admin role required.', 403);
            }

            return $this->ok(['swept' => $this->sweep()]);
        }
        if ($rest === '/instances' && $method === 'GET') {
            return $this->ok(['instances' => $this->store->workflowInstances($query)]);
        }
        if ($rest === '/instances' && $method === 'POST') {
            return $this->startInstance($actor, $input);
        }
        if (preg_match('#^/instances/(\d+)$#', $rest, $m) === 1 && $method === 'GET') {
            return $this->instanceDetail((int) $m[1]);
        }
        if (preg_match('#^/instances/(\d+)/data$#', $rest, $m) === 1 && $method === 'PATCH') {
            return $this->updateData($actor, (int) $m[1], $input);
        }
        if (preg_match('#^/instances/(\d+)/transition$#', $rest, $m) === 1 && $method === 'POST') {
            return $this->transition($actor, (int) $m[1], $input);
        }

        return $this->error('Not found.', 404);
    }

    /** Effective capability set for an actor: role + permissions + badges. */
    private function capabilities(array $actor): array
    {
        $caps = [$actor['role'] ?? 'user'];
        $userId = $actor['user_id'] ?? null;
        if ($userId !== null) {
            $caps = array_merge($caps, $this->store->userPermissions((int) $userId));
            foreach ($this->store->badgesForUser((int) $userId) as $badge) {
                $caps[] = 'badge:'.$badge['badge'];
            }
        }

        return $caps;
    }

    private function canAccessStage(array $stage, array $caps, bool $isAdmin): bool
    {
        if ($isAdmin) {
            return true;
        }
        if (isset($stage['required_permission']) && $stage['required_permission'] !== '') {
            return in_array((string) $stage['required_permission'], $caps, true);
        }
        if (isset($stage['required_badge']) && $stage['required_badge'] !== '') {
            return in_array('badge:'.$stage['required_badge'], $caps, true);
        }
        if (isset($stage['required_role']) && $stage['required_role'] !== '') {
            return in_array((string) $stage['required_role'], $caps, true);
        }

        return true;
    }

    private function findStage(array $definition, string $key): ?array
    {
        foreach ($definition['stages'] ?? [] as $stage) {
            if (($stage['key'] ?? null) === $key) {
                return $stage;
            }
        }

        return null;
    }

    /** Allowed next stages from $from, honoring the transition map. */
    private function allowedTargets(array $definition, string $from): array
    {
        $transitions = $definition['transitions'] ?? null;
        $targets = [];
        if (is_array($transitions) && $transitions !== []) {
            foreach ($transitions as $t) {
                $tFrom = (string) ($t['from'] ?? '');
                if ($tFrom === $from || $tFrom === '*') {
                    $targets[] = (string) ($t['to'] ?? '');
                }
            }

            return array_values(array_unique($targets));
        }

        // No transition map: linear progression in stage order.
        $keys = array_map(fn ($s) => (string) ($s['key'] ?? ''), $definition['stages'] ?? []);
        $idx = array_search($from, $keys, true);
        if ($idx === false || ! isset($keys[$idx + 1])) {
            return [];
        }

        return [$keys[$idx + 1]];
    }

    /** @param  array<string, mixed>  $actor @param  array<string, mixed>  $input */
    private function saveDefinition(array $actor, array $input): array
    {
        if (! $this->isAdmin($actor)) {
            return $this->error('Admin role required.', 403);
        }
        $key = trim((string) ($input['key'] ?? ''));
        $name = trim((string) ($input['name'] ?? ''));
        $definition = $input['definition'] ?? null;
        if ($key === '' || $name === '' || ! is_array($definition)) {
            return $this->error('key, name, and definition are required.', 422);
        }
        $stageKeys = [];
        foreach (($definition['stages'] ?? []) as $stage) {
            if (! isset($stage['key']) || $stage['key'] === '') {
                return $this->error('Every stage needs a key.', 422);
            }
            $stageKeys[] = (string) $stage['key'];
        }
        if (count($stageKeys) < 2) {
            return $this->error('A workflow needs at least two stages.', 422);
        }

        $id = $this->store->upsertWorkflow($key, $name, $definition);

        return $this->ok(['id' => $id, 'key' => $key]);
    }

    /** @param  array<string, mixed>  $actor @param  array<string, mixed>  $input */
    private function startInstance(array $actor, array $input): array
    {
        $key = trim((string) ($input['workflow'] ?? ''));
        $def = $this->store->findWorkflowByKey($key);
        if ($def === null) {
            return $this->error('Unknown workflow.', 404);
        }
        $stages = $def['definition']['stages'] ?? [];
        $first = $stages[0]['key'] ?? null;
        if ($first === null) {
            return $this->error('Workflow has no stages.', 422);
        }

        $caps = $this->capabilities($actor);
        $isAdmin = $this->isAdmin($actor);
        if (! $this->canAccessStage($stages[0], $caps, $isAdmin)) {
            return $this->error('You do not have access to the first stage.', 403);
        }

        $data = $input['data'] ?? [];
        $id = $this->store->createWorkflowInstance(
            (int) $def['id'],
            (string) $first,
            (string) ($input['subject_type'] ?? 'generic'),
            isset($input['subject_id']) ? (string) $input['subject_id'] : null,
            is_array($data) ? $data : [],
            $actor['user_id'] ?? null,
        );
        $this->store->addWorkflowTransition($id, null, (string) $first, $actor['user_id'] ?? null, 'created');
        $this->realtime?->broadcast('workflow.instance.created', ['workflows.'.$key.'.'.$this->channelDomain()], [
            'instance_id' => $id, 'workflow' => $key, 'stage' => $first,
            'subject_type' => (string) ($input['subject_type'] ?? 'generic'),
            'subject_id' => $input['subject_id'] ?? null, 'at' => gmdate('c'),
        ]);

        return $this->ok(['id' => $id, 'current_stage' => $first, 'status' => 'active']);
    }

    private function instanceDetail(int $id): array
    {
        $instance = $this->store->findWorkflowInstance($id);
        if ($instance === null) {
            return $this->error('Instance not found.', 404);
        }
        $workflow = $this->store->findWorkflowById((int) $instance['workflow_id']);
        $instance['workflow'] = $workflow['key'] ?? null;
        $instance['definition'] = $workflow['definition'] ?? null;
        $instance['transitions'] = $this->store->workflowTransitions($id);

        return $this->ok($instance);
    }

    /** @param  array<string, mixed>  $actor @param  array<string, mixed>  $input */
    private function updateData(array $actor, int $id, array $input): array
    {
        $instance = $this->store->findWorkflowInstance($id);
        if ($instance === null) {
            return $this->error('Instance not found.', 404);
        }
        if ($instance['status'] !== 'active') {
            return $this->error('Instance is not active.', 409);
        }
        $patch = $input['data'] ?? null;
        if (! is_array($patch)) {
            return $this->error('data must be an object.', 422);
        }
        $data = array_merge($instance['data'], $patch);
        $this->store->updateWorkflowInstance($id, (string) $instance['current_stage'], 'active', $data);
        $this->store->addWorkflowTransition($id, (string) $instance['current_stage'], (string) $instance['current_stage'], $actor['user_id'] ?? null, 'data update');

        return $this->ok(['data' => $data]);
    }

    /** @param  array<string, mixed>  $actor @param  array<string, mixed>  $input */
    private function transition(array $actor, int $id, array $input): array
    {
        $instance = $this->store->findWorkflowInstance($id);
        if ($instance === null) {
            return $this->error('Instance not found.', 404);
        }
        if ($instance['status'] !== 'active') {
            return $this->error('Instance is not active.', 409);
        }
        $workflow = $this->store->findWorkflowById((int) $instance['workflow_id']);
        if ($workflow === null) {
            return $this->error('Workflow definition missing.', 500);
        }
        $definition = $workflow['definition'];
        $from = (string) $instance['current_stage'];
        $to = trim((string) ($input['to'] ?? ''));
        if ($to === '') {
            return $this->error('to is required.', 422);
        }
        if (! in_array($to, $this->allowedTargets($definition, $from), true)) {
            return $this->error("Transition {$from} → {$to} is not allowed.", 409);
        }
        $targetStage = $this->findStage($definition, $to);
        if ($targetStage === null) {
            return $this->error("Unknown stage {$to}.", 422);
        }

        $caps = $this->capabilities($actor);
        if (! $this->canAccessStage($targetStage, $caps, $this->isAdmin($actor))) {
            return $this->error('You do not have permission to enter that stage.', 403);
        }

        $terminal = ! empty($targetStage['terminal']);
        $note = isset($input['note']) ? (string) $input['note'] : null;
        $status = $terminal ? 'completed' : 'active';

        $this->store->updateWorkflowInstance(
            $id, $to, $status,
            array_merge($instance['data'], isset($input['data']) && is_array($input['data']) ? $input['data'] : []),
            true
        );
        $this->store->addWorkflowTransition($id, $from, $to, $actor['user_id'] ?? null, $note);
        $this->realtime?->broadcast('workflow.transition', ['workflows.'.$workflow['key'].'.'.$this->channelDomain()], [
            'instance_id' => $id, 'workflow' => $workflow['key'],
            'from' => $from, 'to' => $to, 'status' => $status,
            'actor' => $actor['user_id'] ?? null, 'note' => $note, 'at' => gmdate('c'),
        ]);

        return $this->ok([
            'id' => $id,
            'current_stage' => $to,
            'status' => $status,
            'allowed_next' => $terminal ? [] : $this->allowedTargets($definition, $to),
        ]);
    }

    /**
     * Temporal FSM sweeper: fire stage timeouts. A stage may declare
     * `"timeout": {"after_seconds": N, "to": "stage_key", "note"?: "..."}`.
     * Instances idle in that stage past the deadline auto-transition
     * (actor NULL, transition note "timeout"). Loops until stable so
     * chained instant timeouts resolve in one sweep. Each fired timeout
     * emits `workflow.timeout` through the webhook bridge.
     *
     * @return array{fired: int, transitions: list<array<string, mixed>>}
     */
    private function sweep(): array
    {
        $fired = [];
        // Cap passes so a pathological definition can't loop forever.
        for ($pass = 0; $pass < 50; $pass++) {
            $changed = false;
            foreach ($this->store->activeWorkflowInstances() as $inst) {
                $workflow = $this->store->findWorkflowById((int) $inst['workflow_id']);
                if ($workflow === null) {
                    continue;
                }
                $definition = $workflow['definition'];
                $stage = $this->findStage($definition, (string) $inst['current_stage']);
                $timeout = is_array($stage) ? ($stage['timeout'] ?? null) : null;
                if (! is_array($timeout)) {
                    continue;
                }
                $after = (int) ($timeout['after_seconds'] ?? 0);
                $to = trim((string) ($timeout['to'] ?? ''));
                if ($after <= 0 || $to === '') {
                    continue;
                }
                // stage_entered_at is stored as SQLite datetime('now')
                // (UTC, 'Y-m-d H:i:s') — normalize to ISO+Z for strtotime.
                $rawTs = str_replace(' ', 'T', (string) ($inst['stage_entered_at'] ?? ''));
                $entered = $rawTs === '' ? false : strtotime($rawTs.'Z');
                if ($entered === false || (time() - $entered) < $after) {
                    continue;
                }
                // Timeout target must be a legal transition.
                if (! in_array($to, $this->allowedTargets($definition, (string) $inst['current_stage']), true)) {
                    continue;
                }
                $targetStage = $this->findStage($definition, $to);
                if ($targetStage === null) {
                    continue;
                }
                $terminal = ! empty($targetStage['terminal']);
                $note = 'timeout: '.($timeout['note'] ?? "auto after {$after}s");
                $this->store->updateWorkflowInstance(
                    (int) $inst['id'], $to, $terminal ? 'completed' : 'active',
                    json_decode((string) $inst['data'], true) ?: [], true
                );
                $this->store->addWorkflowTransition(
                    (int) $inst['id'], (string) $inst['current_stage'], $to, null, $note
                );
                $this->realtime?->broadcast('workflow.transition', ['workflows.'.$workflow['key'].'.'.$this->channelDomain()], [
                    'instance_id' => (int) $inst['id'], 'workflow' => $workflow['key'],
                    'from' => $inst['current_stage'], 'to' => $to,
                    'status' => $terminal ? 'completed' : 'active',
                    'actor' => null, 'note' => $note, 'at' => gmdate('c'),
                ]);
                $this->webhooks?->emit('workflow.timeout', [
                    'instance_id' => (int) $inst['id'],
                    'workflow' => $workflow['key'],
                    'from' => $inst['current_stage'],
                    'to' => $to,
                    'subject_type' => $inst['subject_type'],
                    'subject_id' => $inst['subject_id'],
                ]);
                $fired[] = [
                    'instance_id' => (int) $inst['id'],
                    'workflow' => $workflow['key'],
                    'from' => $inst['current_stage'],
                    'to' => $to,
                ];
                $changed = true;
            }
            if (! $changed) {
                break;
            }
        }

        return ['fired' => count($fired), 'transitions' => $fired];
    }

    /**
     * Board view for the workflow widget: every definition with its
     * stages and active instances, each instance carrying the
     * transitions THIS actor may take (permission/badge filtered).
     *
     * @param  array<string, mixed>  $actor
     * @return list<array<string, mixed>>
     */
    private function board(array $actor): array
    {
        $caps = $this->capabilities($actor);
        $isAdmin = $this->isAdmin($actor);
        $board = [];

        foreach ($this->store->workflows() as $workflow) {
            $definition = $workflow['definition'] ?? [];
            $labelOf = [];
            $stages = [];
            foreach (($definition['stages'] ?? []) as $stage) {
                $key = (string) ($stage['key'] ?? '');
                $label = (string) ($stage['label'] ?? $key);
                $labelOf[$key] = $label;
                $stages[] = [
                    'key' => $key,
                    'label' => $label,
                    'terminal' => ! empty($stage['terminal']),
                ];
            }

            $instances = [];
            foreach ($this->store->workflowInstances(['workflow_id' => (int) $workflow['id']]) as $instance) {
                if ($instance['status'] !== 'active') {
                    continue;
                }
                $from = (string) $instance['current_stage'];
                $targets = [];
                foreach ($this->allowedTargets($definition, $from) as $to) {
                    $stage = $this->findStage($definition, $to);
                    if ($stage === null || ! $this->canAccessStage($stage, $caps, $isAdmin)) {
                        continue;
                    }
                    $targets[] = [
                        'to' => $to,
                        'label' => (string) ($stage['label'] ?? $to),
                    ];
                }
                $instances[] = [
                    'id' => (int) $instance['id'],
                    'subject_type' => (string) ($instance['subject_type'] ?? 'generic'),
                    'subject_id' => $instance['subject_id'] ?? null,
                    'stage' => $from,
                    'stage_label' => $labelOf[$from] ?? $from,
                    'allowed_targets' => $targets,
                    'updated_at' => $instance['updated_at'] ?? null,
                ];
            }

            $board[] = [
                'id' => (int) $workflow['id'],
                'key' => (string) $workflow['key'],
                'name' => (string) $workflow['name'],
                'stages' => $stages,
                'instances' => $instances,
            ];
        }

        return $board;
    }

    /** @return array{status: int, body: array<string, mixed>} */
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
