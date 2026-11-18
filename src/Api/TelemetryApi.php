<?php

declare(strict_types=1);

namespace Trellis\Node\Api;

use Trellis\Node\Content\ContentStore;

/**
 * Telemetry ingest + threshold alerting (wildcard IoT pillar).
 *
 * Devices/sensors POST readings; each is stored and evaluated against
 * admin-defined rules (source/metric/op/threshold). Breaches emit the
 * rule's event (default `telemetry.alert`) through the outbound
 * webhook bridge — so a freezer hitting -10°C can page staff via any
 * subscribed endpoint without node-specific code.
 *
 * Ingest auth: an authenticated admin, or a `ct_*` capability token
 * whose `capability` is `telemetry.ingest` (issue via
 * /api/capabilities). Readings themselves are cheap and append-only.
 *
 * Routes:
 *   POST /api/telemetry                      ingest {source, metric, value, unit?, payload?, token?}
 *   GET  /api/admin/telemetry/readings       ?source&metric&limit
 *   GET  /api/admin/telemetry/rules          list
 *   POST /api/admin/telemetry/rules          {source, metric, op, threshold, event?, active?}
 *   PATCH /api/admin/telemetry/rules/{id}    {active}
 */
final class TelemetryApi
{
    private const OPS = ['gt', 'gte', 'lt', 'lte', 'eq'];

    public function __construct(
        private readonly ContentStore $store,
        private readonly ?WebhooksApi $webhooks = null,
    ) {}

    /** @return array{status: int, body: mixed} */
    public function handle(string $method, string $path, array $query, array $input, ?array $actor, ?string $rawToken = null): array
    {
        if ($path === '/api/telemetry' && $method === 'POST') {
            return $this->ingest($input, $actor, $rawToken);
        }

        $prefix = '/api/admin/telemetry';
        if (! str_starts_with($path, $prefix)) {
            return $this->error('Not found.', 404);
        }
        $rest = substr($path, strlen($prefix));
        $rest = $rest === '' ? '/' : $rest;

        if ($actor === null || ! in_array($actor['role'] ?? '', ['admin', 'superAdmin'], true)) {
            return $this->error('Admin role required.', 403);
        }

        return match (true) {
            $rest === '/readings' && $method === 'GET' => $this->ok(['readings' => $this->store->telemetryReadings(
                isset($query['source']) ? (string) $query['source'] : null,
                isset($query['metric']) ? (string) $query['metric'] : null,
                isset($query['limit']) ? (int) $query['limit'] : 100,
            )]),
            $rest === '/rules' && $method === 'GET' => $this->ok([
                'rules' => $this->store->telemetryRules(isset($query['all']) ? false : true),
            ]),
            $rest === '/rules' && $method === 'POST' => $this->createRule($input),
            preg_match('#^/rules/(\d+)$#', $rest, $m) === 1 && $method === 'PATCH' => $this->setRule((int) $m[1], $input),
            default => $this->error('Not found.', 404),
        };
    }

    private function ingest(array $input, ?array $actor, ?string $rawToken): array
    {
        $isAdmin = $actor !== null && in_array($actor['role'] ?? '', ['admin', 'superAdmin'], true);
        if (! $isAdmin) {
            // Capability-token path: ct_* token in body or Bearer header.
            $token = trim((string) ($input['token'] ?? ''));
            if ($token === '' && $rawToken !== null && str_starts_with($rawToken, 'ct_')) {
                $token = $rawToken;
            }
            $cap = $token === '' ? null : $this->store->redeemCapabilityToken($token);
            if ($cap === null || ($cap['capability'] ?? '') !== 'telemetry.ingest') {
                return $this->error('Admin or telemetry.ingest capability token required.', 403);
            }
        }

        $source = trim((string) ($input['source'] ?? ''));
        $metric = trim((string) ($input['metric'] ?? ''));
        $value = $input['value'] ?? null;
        if ($source === '' || $metric === '' || ! is_numeric($value)) {
            return $this->error('source, metric, and numeric value are required.', 422);
        }
        $value = (float) $value;

        $id = $this->store->recordTelemetryReading(
            $source, $metric, $value,
            isset($input['unit']) ? (string) $input['unit'] : null,
            is_array($input['payload'] ?? null) ? $input['payload'] : null,
        );

        $alerts = [];
        foreach ($this->store->telemetryBreaches($source, $metric, $value) as $rule) {
            $event = (string) $rule['event'];
            $this->webhooks?->emit($event, [
                'reading_id' => $id,
                'source' => $source,
                'metric' => $metric,
                'value' => $value,
                'unit' => $input['unit'] ?? null,
                'threshold' => (float) $rule['threshold'],
                'op' => $rule['op'],
                'rule_id' => (int) $rule['id'],
            ]);
            $alerts[] = ['rule_id' => (int) $rule['id'], 'event' => $event];
        }

        return $this->ok(['id' => $id, 'alerts' => $alerts], 201);
    }

    private function createRule(array $input): array
    {
        $source = trim((string) ($input['source'] ?? ''));
        $metric = trim((string) ($input['metric'] ?? ''));
        $op = (string) ($input['op'] ?? 'gt');
        $threshold = $input['threshold'] ?? null;
        if ($source === '' || $metric === '' || ! is_numeric($threshold) || ! in_array($op, self::OPS, true)) {
            return $this->error('source, metric, numeric threshold, and op ('.implode('|', self::OPS).') required.', 422);
        }
        $id = $this->store->createTelemetryRule([
            'source' => $source,
            'metric' => $metric,
            'op' => $op,
            'threshold' => (float) $threshold,
            'event' => trim((string) ($input['event'] ?? 'telemetry.alert')) ?: 'telemetry.alert',
            'active' => array_key_exists('active', $input) ? (int) (bool) $input['active'] : 1,
        ]);

        return $this->ok(['id' => $id], 201);
    }

    private function setRule(int $id, array $input): array
    {
        $this->store->setTelemetryRuleActive($id, (bool) ($input['active'] ?? true));

        return $this->ok(['id' => $id, 'active' => (bool) ($input['active'] ?? true)]);
    }

    /** @return array{status: int, body: mixed} */
    private function ok(mixed $body, int $status = 200): array
    {
        return ['status' => $status, 'body' => $body];
    }

    /** @return array{status: int, body: mixed} */
    private function error(string $message, int $status): array
    {
        return ['status' => $status, 'body' => ['error' => $message]];
    }
}
