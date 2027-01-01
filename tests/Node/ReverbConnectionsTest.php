<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use TendrilMesh\Node\Realtime\ReverbBroadcaster;

function withReverbTestEnvironment(array $values, callable $callback): mixed
{
    $previous = [];
    foreach ($values as $key => $value) {
        $previous[$key] = [
            'process' => getenv($key),
            'env_exists' => array_key_exists($key, $_ENV),
            'env' => $_ENV[$key] ?? null,
            'server_exists' => array_key_exists($key, $_SERVER),
            'server' => $_SERVER[$key] ?? null,
        ];
        putenv("{$key}={$value}");
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }

    try {
        return $callback();
    } finally {
        foreach ($previous as $key => $state) {
            if ($state['process'] === false) {
                putenv($key);
            } else {
                putenv("{$key}={$state['process']}");
            }
            if ($state['env_exists']) {
                $_ENV[$key] = $state['env'];
            } else {
                unset($_ENV[$key]);
            }
            if ($state['server_exists']) {
                $_SERVER[$key] = $state['server'];
            } else {
                unset($_SERVER[$key]);
            }
        }
    }
}

test('connection count uses the internal Reverb endpoint and a signed Pusher request', function () {
    withReverbTestEnvironment([
        'REVERB_APP_ID' => 'test-app',
        'REVERB_APP_KEY' => 'test-key',
        'REVERB_APP_SECRET' => 'test-secret',
        'REVERB_HOST' => 'socket.example.test',
        'REVERB_PORT' => '443',
        'REVERB_SCHEME' => 'https',
        'REVERB_SERVER_HOST' => '127.0.0.1',
        'REVERB_SERVER_PORT' => '8188',
        'REVERB_SERVER_SCHEME' => '',
        'REVERB_ENDPOINTS' => '',
        'REVERB_FANOUT_HOSTS' => '',
    ], function () {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{"connections":4}')]));
        $stack->push(Middleware::history($history));
        $logger = new Logger('test', [new NullHandler]);
        $broadcaster = ReverbBroadcaster::fromEnv(new Client(['handler' => $stack]), $logger);

        expect($broadcaster)->not->toBeNull()
            ->and($broadcaster->connectionCount())->toBe(4)
            ->and(count($history))->toBe(1);

        $request = $history[0]['request'];
        $uri = $request->getUri();
        parse_str($uri->getQuery(), $params);
        $signature = $params['auth_signature'];
        unset($params['auth_signature']);
        ksort($params);
        $expected = hash_hmac(
            'sha256',
            "GET\n/apps/test-app/connections\n".http_build_query($params),
            'test-secret'
        );

        expect($uri->getScheme())->toBe('http')
            ->and($uri->getHost())->toBe('127.0.0.1')
            ->and($uri->getPort())->toBe(8188)
            ->and($signature)->toBe($expected);
    });
});

test('connection count is explicitly unavailable when Reverb cannot answer', function () {
    $stack = HandlerStack::create(new MockHandler([new Response(503)]));
    $logger = new Logger('test', [new NullHandler]);
    $broadcaster = new ReverbBroadcaster([[
        'app_id' => 'test-app',
        'key' => 'test-key',
        'secret' => 'test-secret',
        'host' => '127.0.0.1',
        'port' => 8080,
        'scheme' => 'http',
    ]], new Client(['handler' => $stack]), $logger);

    expect($broadcaster->connectionCount())->toBeNull();
});
