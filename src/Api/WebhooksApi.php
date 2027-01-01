<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use TendrilMesh\Node\Content\ContentStore;

/**
 * Outbound webhooks / IoT bridge (wildcard hardware pillar).
 *
 * Domain events (invoice.paid, tenancy.suspended, gate.pin_issue, …)
 * fan out to registered HTTPS endpoints. Each delivery is an HMAC-
 * SHA256-signed POST of the event payload; receivers verify
 * `X-TendrilMesh-Signature` against the webhook secret shown once at
 * creation. Deliveries queue durably and retry via /drain — a slow or
 * dead receiver never blocks the emitting request.
 *
 * Routes (admin):
 *   GET    /api/admin/webhooks                 list (secrets hidden)
 *   POST   /api/admin/webhooks                 {url, events[], description?} → secret once
 *   PATCH  /api/admin/webhooks/{id}            {active}
 *   DELETE /api/admin/webhooks/{id}
 *   GET    /api/admin/webhooks/deliveries      ?status=
 *   POST   /api/admin/webhooks/deliveries/{id}/retry
 *   POST   /api/admin/webhooks/drain           attempt pending deliveries
 *   POST   /api/admin/webhooks/test            {event, payload?} dry-run queue+deliver
 */
final class WebhooksApi
{
    use ApiResponses;

    private readonly Client $http;

    public function __construct(
        private readonly ContentStore $store,
    ) {
        $this->http = new Client(['timeout' => 5, 'connect_timeout' => 2]);
    }

    /** @return array{status: int, body: mixed} */
    public function handle(string $method, string $path, array $query, array $input, ?array $actor): array
    {
        $prefix = '/api/admin/webhooks';
        if (! str_starts_with($path, $prefix)) {
            return $this->error('Not found.', 404);
        }
        $rest = substr($path, strlen($prefix));
        $rest = $rest === '' ? '/' : $rest;

        if ($actor === null || ! in_array($actor['role'] ?? '', ['admin', 'superAdmin'], true)) {
            return $this->error('Admin role required.', 403);
        }

        return match (true) {
            $rest === '/' && $method === 'GET' => $this->ok(['webhooks' => $this->store->outgoingWebhooks()]),
            $rest === '/' && $method === 'POST' => $this->create($input),
            $rest === '/deliveries' && $method === 'GET' => $this->ok([
                'deliveries' => $this->store->webhookDeliveries(
                    isset($query['status']) ? (string) $query['status'] : null,
                ),
            ]),
            $rest === '/drain' && $method === 'POST' => $this->drain(),
            $rest === '/test' && $method === 'POST' => $this->test($input),
            preg_match('#^/(\d+)/deliveries$#', $rest, $m) === 1 && $method === 'GET' => $this->deliveriesFor((int) $m[1]),
            preg_match('#^/deliveries/(\d+)/retry$#', $rest, $m) === 1 && $method === 'POST' => $this->retry((int) $m[1]),
            preg_match('#^/(\d+)$#', $rest, $m) === 1 && $method === 'PATCH' => $this->setActive((int) $m[1], $input),
            preg_match('#^/(\d+)$#', $rest, $m) === 1 && $method === 'DELETE' => $this->delete((int) $m[1]),
            default => $this->error('Not found.', 404),
        };
    }

    private function create(array $input): array
    {
        $url = trim((string) ($input['url'] ?? ''));
        $events = $input['events'] ?? null;
        if ($url === '' || ! filter_var($url, FILTER_VALIDATE_URL)) {
            return $this->error('A valid https url is required.', 422);
        }
        // Payloads carry an HMAC signature — never send them over
        // cleartext. Plain http is tolerated only for loopback dev
        // receivers.
        $scheme = strtolower((string) (parse_url($url, PHP_URL_SCHEME) ?? ''));
        $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?? ''));
        $loopback = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
        if ($scheme !== 'https' && ! ($scheme === 'http' && $loopback)) {
            return $this->error('Webhook url must use https (http allowed for localhost only).', 422);
        }
        if (! is_array($events) || $events === []) {
            return $this->error('events[] is required (use ["*"] for all).', 422);
        }
        $result = $this->store->createOutgoingWebhook(
            $url, array_map('strval', $events),
            isset($input['description']) ? (string) $input['description'] : null,
        );

        return $this->ok($result, 201);
    }

    private function setActive(int $id, array $input): array
    {
        $this->store->setWebhookActive($id, (bool) ($input['active'] ?? true));

        return $this->ok(['id' => $id, 'active' => (bool) ($input['active'] ?? true)]);
    }

    private function delete(int $id): array
    {
        $this->store->deleteOutgoingWebhook($id);

        return $this->ok(['deleted' => true]);
    }

    private function deliveriesFor(int $webhookId): array
    {
        $all = $this->store->webhookDeliveries();

        return $this->ok(['deliveries' => array_values(array_filter(
            $all, fn ($d) => (int) $d['webhook_id'] === $webhookId
        ))]);
    }

    private function retry(int $deliveryId): array
    {
        $delivery = $this->store->webhookDelivery($deliveryId);
        if ($delivery === null) {
            return $this->error('Delivery not found.', 404);
        }
        $this->store->markWebhookDelivery($deliveryId, 'pending', null, null);
        // markWebhookDelivery increments attempts; reset status cleanly:
        $this->store->db()->prepare("UPDATE webhook_deliveries SET status='pending' WHERE id=:i")
            ->execute(['i' => $deliveryId]);

        return $this->drainOne($deliveryId) ?? $this->error('Delivery vanished.', 404);
    }

    /** Attempt all pending deliveries. Returns counts. */
    private function drain(): array
    {
        $delivered = 0;
        $failed = 0;
        foreach ($this->store->pendingWebhookDeliveries(50) as $d) {
            $result = $this->attemptDelivery($d);
            $result ? $delivered++ : $failed++;
        }

        return $this->ok(['delivered' => $delivered, 'failed' => $failed]);
    }

    private function test(array $input): array
    {
        $event = trim((string) ($input['event'] ?? 'webhook.test'));
        $payload = is_array($input['payload'] ?? null) ? $input['payload'] : ['message' => 'test'];
        // Fan out to every active webhook subscribed to the event.
        $queued = 0;
        foreach ($this->store->webhooksForEvent($event) as $wh) {
            $id = $this->store->queueWebhookDelivery((int) $wh['id'], $event, $payload);
            $this->attemptDelivery($this->store->webhookDelivery($id));
            $queued++;
        }

        return $this->ok(['event' => $event, 'deliveries_queued' => $queued], $queued > 0 ? 200 : 422);
    }

    /** Emit a domain event to all subscribed webhooks (called by other APIs). */
    public function emit(string $event, array $payload): int
    {
        $queued = 0;
        foreach ($this->store->webhooksForEvent($event) as $wh) {
            $this->store->queueWebhookDelivery((int) $wh['id'], $event, $payload + [
                'event' => $event,
                'emitted_at' => date('c'),
            ]);
            $queued++;
        }
        if ($queued > 0) {
            $this->drain();
        }

        return $queued;
    }

    private function drainOne(int $deliveryId): ?array
    {
        $delivery = $this->store->webhookDelivery($deliveryId);
        if ($delivery === null) {
            return null;
        }
        $ok = $this->attemptDelivery($delivery);

        return $this->ok(['delivery' => $this->store->webhookDelivery($deliveryId), 'delivered' => $ok]);
    }

    /** @param  array<string, mixed>  $delivery */
    private function attemptDelivery(array $delivery): bool
    {
        $id = (int) $delivery['id'];
        $webhookId = (int) $delivery['webhook_id'];
        $webhook = null;
        foreach ($this->store->db()->query('SELECT * FROM outgoing_webhooks WHERE id = '.$webhookId)->fetchAll(\PDO::FETCH_ASSOC) as $w) {
            $webhook = $w;
        }
        if ($webhook === null) {
            $this->store->markWebhookDelivery($id, 'failed', null, 'webhook deleted');

            return false;
        }
        $body = (string) $delivery['payload'];
        $signature = hash_hmac('sha256', $body, (string) $webhook['secret']);
        try {
            $response = $this->http->post((string) $webhook['url'], [
                'body' => $body,
                'headers' => [
                    'Content-Type' => 'application/json',
                    'X-TendrilMesh-Event' => (string) $delivery['event'],
                    'X-TendrilMesh-Signature' => 'sha256='.$signature,
                    'X-TendrilMesh-Delivery' => (string) $id,
                ],
            ]);
            $code = $response->getStatusCode();
            $ok = $code >= 200 && $code < 300;
            $this->store->markWebhookDelivery($id, $ok ? 'delivered' : 'failed', $code, $ok ? null : 'HTTP '.$code);

            return $ok;
        } catch (GuzzleException $e) {
            $this->store->markWebhookDelivery($id, 'failed', null, $e->getMessage());

            return false;
        }
    }
}
