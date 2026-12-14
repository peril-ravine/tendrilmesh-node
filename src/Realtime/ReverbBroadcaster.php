<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Realtime;

use GuzzleHttp\ClientInterface;
use Psr\Log\LoggerInterface;

/**
 * Publishes events to Reverb server(s) over the Pusher-protocol HTTP API.
 *
 * Reverb accepts server-side event pushes at
 * POST {scheme}://{host}:{port}/apps/{app_id}/events authenticated with
 * an HMAC-SHA256 signature derived from the app secret — the same scheme
 * Laravel's broadcast driver uses, so no Laravel app is required on the
 * publishing side.
 *
 * Fan-out: every broadcast is pushed to ALL configured endpoints, so a
 * client connected to any reachable Reverb sees the same events. That is
 * the resilience story — if the primary websocket server dies, clients
 * fail over to the next advertised ws_url and keep receiving live
 * updates because the node kept publishing everywhere.
 *
 * Endpoint configuration (first match wins):
 *   REVERB_ENDPOINTS  JSON array of full endpoint objects:
 *                     [{"scheme":"http","host":"reverb1","port":8080,
 *                       "app_id":"tendrilmesh","key":"...","secret":"..."}]
 *   REVERB_HOST + REVERB_FANOUT_HOSTS
 *                     primary from REVERB_* env; FANOUT_HOSTS is a
 *                     comma list of "scheme://host:port" entries that
 *                     share the primary app credentials — the cheap way
 *                     to add a backup (e.g. the Control node's Reverb).
 *
 * All broadcasts are fire-and-forget: failures are logged, never thrown,
 * so a down Reverb server can't break request handling.
 */
final class ReverbBroadcaster
{
    /**
     * @param  array<int, array{app_id: string, key: string, secret: string, host: string, port: int, scheme: string}>  $endpoints
     */
    public function __construct(
        private readonly array $endpoints,
        private readonly ClientInterface $http,
        private readonly LoggerInterface $logger,
    ) {}

    public static function fromEnv(ClientInterface $http, LoggerInterface $logger): ?self
    {
        $env = static fn (string $k, ?string $d = null): ?string => $_ENV[$k] ?? $_SERVER[$k] ?? getenv($k) ?: $d;

        $key = (string) $env('REVERB_APP_KEY', '');
        $secret = (string) $env('REVERB_APP_SECRET', '');
        if ($key === '' || $secret === '') {
            return null;
        }

        $primary = [
            'app_id' => (string) $env('REVERB_APP_ID', 'tendrilmesh'),
            'key' => $key,
            'secret' => $secret,
            'host' => (string) $env('REVERB_HOST', 'localhost'),
            'port' => (int) $env('REVERB_PORT', '8080'),
            'scheme' => strtolower((string) $env('REVERB_SCHEME', 'http')) === 'https' ? 'https' : 'http',
        ];

        $endpoints = [];

        // Explicit endpoint list wins — full per-endpoint credentials.
        $raw = (string) $env('REVERB_ENDPOINTS', '');
        if ($raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                foreach ($decoded as $ep) {
                    if (! is_array($ep)) {
                        continue;
                    }
                    $epKey = (string) ($ep['key'] ?? $key);
                    $epSecret = (string) ($ep['secret'] ?? $secret);
                    if ($epKey === '' || $epSecret === '') {
                        continue;
                    }
                    $endpoints[] = [
                        'app_id' => (string) ($ep['app_id'] ?? $ep['appId'] ?? $primary['app_id']),
                        'key' => $epKey,
                        'secret' => $epSecret,
                        'host' => (string) ($ep['host'] ?? ''),
                        'port' => (int) ($ep['port'] ?? 8080),
                        'scheme' => strtolower((string) ($ep['scheme'] ?? 'http')) === 'https' ? 'https' : 'http',
                    ];
                }
            }
        }

        // Fan-out hosts share the primary credentials.
        foreach (array_filter(array_map('trim', explode(',', (string) $env('REVERB_FANOUT_HOSTS', '')))) as $target) {
            $parts = parse_url($target);
            $host = (string) ($parts['host'] ?? '');
            if ($host === '') {
                continue;
            }
            $endpoints[] = [
                'app_id' => $primary['app_id'],
                'key' => $key,
                'secret' => $secret,
                'host' => $host,
                'port' => (int) ($parts['port'] ?? (($parts['scheme'] ?? '') === 'https' ? 443 : 8080)),
                'scheme' => ($parts['scheme'] ?? 'http') === 'https' ? 'https' : 'http',
            ];
        }

        // Primary is always included (and first) unless the explicit
        // endpoint list already covered it.
        $covered = false;
        foreach ($endpoints as $ep) {
            if ($ep['host'] === $primary['host'] && $ep['port'] === $primary['port']) {
                $covered = true;
                break;
            }
        }
        if (! $covered) {
            array_unshift($endpoints, $primary);
        }

        if ($endpoints === []) {
            return null;
        }

        return new self($endpoints, $http, $logger);
    }

    /**
     * Broadcast one event to each channel on every configured endpoint.
     *
     * @param  array<int, string>  $channels
     * @param  array<string, mixed>  $data
     */
    public function broadcast(string $event, array $channels, array $data = []): void
    {
        foreach ($channels as $channel) {
            foreach ($this->endpoints as $endpoint) {
                $this->trigger($endpoint, $event, $channel, $data);
            }
        }
    }

    /**
     * @param  array{app_id: string, key: string, secret: string, host: string, port: int, scheme: string}  $ep
     * @param  array<string, mixed>  $data
     */
    private function trigger(array $ep, string $event, string $channel, array $data): void
    {
        $body = json_encode([
            'name' => $event,
            'channels' => [$channel],
            'data' => json_encode($data),
        ]);
        if ($body === false) {
            return;
        }

        $timestamp = (string) time();
        $path = "/apps/{$ep['app_id']}/events";

        $authParams = [
            'auth_key' => $ep['key'],
            'auth_timestamp' => $timestamp,
            'auth_version' => '1.0',
            'body_md5' => md5($body),
        ];
        ksort($authParams);
        $query = http_build_query($authParams);
        $stringToSign = "POST\n{$path}\n{$query}";
        $authParams['auth_signature'] = hash_hmac('sha256', $stringToSign, $ep['secret']);
        $query = http_build_query($authParams);

        try {
            $this->http->request('POST', "{$ep['scheme']}://{$ep['host']}:{$ep['port']}{$path}?{$query}", [
                'body' => $body,
                'headers' => ['Content-Type' => 'application/json'],
                'timeout' => 2,
            ]);
        } catch (\Throwable $e) {
            $this->logger->warning('Reverb broadcast failed', [
                'event' => $event,
                'channel' => $channel,
                'endpoint' => "{$ep['scheme']}://{$ep['host']}:{$ep['port']}",
                'error' => $e->getMessage(),
            ]);
        }
    }
}
