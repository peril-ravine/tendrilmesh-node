<?php

declare(strict_types=1);

namespace Trellis\Node\Realtime;

use GuzzleHttp\ClientInterface;
use Psr\Log\LoggerInterface;

/**
 * Publishes events to a Reverb server over its Pusher-protocol HTTP API.
 *
 * Reverb accepts server-side event pushes at
 * POST {scheme}://{host}:{port}/apps/{app_id}/events authenticated with
 * an HMAC-SHA256 signature derived from the app secret — the same scheme
 * Laravel's broadcast driver uses, so no Laravel app is required on the
 * publishing side.
 *
 * All broadcasts are fire-and-forget: failures are logged, never thrown,
 * so a down Reverb server can't break request handling.
 */
final class ReverbBroadcaster
{
    public function __construct(
        private readonly string $appId,
        private readonly string $key,
        private readonly string $secret,
        private readonly string $host,
        private readonly int $port,
        private readonly string $scheme,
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

        return new self(
            appId: (string) $env('REVERB_APP_ID', 'trellis'),
            key: $key,
            secret: $secret,
            host: (string) $env('REVERB_HOST', 'localhost'),
            port: (int) $env('REVERB_PORT', '8080'),
            scheme: strtolower((string) $env('REVERB_SCHEME', 'http')) === 'https' ? 'https' : 'http',
            http: $http,
            logger: $logger,
        );
    }

    /**
     * Broadcast one event to each channel.
     *
     * @param  array<int, string>  $channels
     * @param  array<string, mixed>  $data
     */
    public function broadcast(string $event, array $channels, array $data = []): void
    {
        foreach ($channels as $channel) {
            $this->trigger($event, $channel, $data);
        }
    }

    /** @param array<string, mixed> $data */
    private function trigger(string $event, string $channel, array $data): void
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
        $path = "/apps/{$this->appId}/events";

        $authParams = [
            'auth_key' => $this->key,
            'auth_timestamp' => $timestamp,
            'auth_version' => '1.0',
            'body_md5' => md5($body),
        ];
        ksort($authParams);
        $query = http_build_query($authParams);
        $stringToSign = "POST\n{$path}\n{$query}";
        $authParams['auth_signature'] = hash_hmac('sha256', $stringToSign, $this->secret);
        $query = http_build_query($authParams);

        try {
            $this->http->request('POST', "{$this->scheme}://{$this->host}:{$this->port}{$path}?{$query}", [
                'body' => $body,
                'headers' => ['Content-Type' => 'application/json'],
                'timeout' => 2,
            ]);
        } catch (\Throwable $e) {
            $this->logger->warning('Reverb broadcast failed', [
                'event' => $event,
                'channel' => $channel,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
