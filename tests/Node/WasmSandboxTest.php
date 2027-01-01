<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Gossip\GossipClient;
use TendrilMesh\Node\Gossip\GossipStore;
use TendrilMesh\Node\Tests\Support\KernelFactory;
use TendrilMesh\Node\Workload\Handlers\WasmWorkloadHandler;

function wasmStorage(string $tag): string
{
    return sys_get_temp_dir().'/tendrilmesh-wasm-'.$tag.'-'.getmypid().'-'.bin2hex(random_bytes(4));
}

/** A stand-in WASM runtime: reads the JSON envelope on stdin, echoes a result. */
function wasmStubRuntime(string $code): array
{
    return [PHP_BINARY, '-r', $code];
}

function wasmEchoCode(): string
{
    return '$in=json_decode(stream_get_contents(STDIN),true);'
        .'echo json_encode(["pong"=>true,"echo"=>$in["payload"]["echo"]??null,"offer"=>$in["context"]["offer_id"]??null]);';
}

it('wasm handler round-trips payload+context and returns module JSON', function () {
    $module = wasmStorage('mod').'/stub.wasm';
    @mkdir(dirname($module), 0755, true);
    file_put_contents($module, 'fake');

    $handler = new WasmWorkloadHandler(
        wasmStubRuntime(wasmEchoCode()),
        $module,
    );

    $result = $handler->execute(['echo' => 'hello'], [
        'offer_id' => 'off-1', 'from_peer_id' => 'pk:x', 'deadline' => time() + 60, 'lease_seconds' => 30,
    ]);

    expect($result['pong'])->toBeTrue()
        ->and($result['echo'])->toBe('hello')
        ->and($result['offer'])->toBe('off-1');
});

it('wasm handler reports sandbox failures as data, never throws', function () {
    $dir = wasmStorage('fails');
    @mkdir($dir, 0755, true);
    $module = $dir.'/stub.wasm';
    file_put_contents($module, 'fake');

    $ctx = ['offer_id' => 'o', 'from_peer_id' => 'pk', 'deadline' => time() + 60, 'lease_seconds' => 0];

    // Missing module file.
    $missing = new WasmWorkloadHandler(wasmStubRuntime('echo "{}";'), $dir.'/nope.wasm');
    expect($missing->execute([], $ctx)['error'])->toBe('module_not_found');

    // Non-zero exit → runtime_failed with exit code.
    $crash = new WasmWorkloadHandler(wasmStubRuntime('exit(3);'), $module);
    $r = $crash->execute([], $ctx);
    expect($r['error'])->toBe('runtime_failed')->and($r['exit_code'])->toBe(3);

    // Exit 0 but non-JSON stdout → invalid_output.
    $garbage = new WasmWorkloadHandler(wasmStubRuntime('echo "not json";'), $module);
    expect($garbage->execute([], $ctx)['error'])->toBe('invalid_output');

    // Oversize stdout → output_too_large before parsing.
    $big = new WasmWorkloadHandler(
        wasmStubRuntime('echo str_repeat("x", 70000);'),
        $module, 5, 1024
    );
    expect($big->execute([], $ctx)['error'])->toBe('output_too_large');

    // Timeout → killed, reported.
    $slow = new WasmWorkloadHandler(wasmStubRuntime('sleep(5);'), $module, 1);
    expect($slow->execute([], $ctx)['error'])->toBe('timeout');
});

it('sandboxed capability executes end to end through the workload loop', function () {
    $module = wasmStorage('e2e').'/sandbox.wasm';
    @mkdir(dirname($module), 0755, true);
    file_put_contents($module, 'fake');

    [$kernel] = KernelFactory::make('wasme2e', null, [], [], null, null, [
        'workloadApproval' => ['sandbox.echo' => 'auto'],
        'workloadSandbox' => [
            'runtime' => wasmStubRuntime(wasmEchoCode()),
            'modules' => ['sandbox.echo' => $module],
            'timeout_seconds' => 5,
        ],
    ]);

    // Offer arrives over the wire; auto policy executes the WASM
    // handler in a subprocess.
    $storageX = wasmStorage('wasmx');
    $history = [];
    $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{"accepted":true}')]));
    $stack->push(Middleware::history($history));
    $configX = new NodeConfig(
        controlUrl: 'http://control.test', publicKey: 'pk-x', displayName: 'x',
        signingKey: 'shared-signing-key', address: 'http://x.test:3000', port: 3000,
        region: 'us', storagePath: $storageX, meshEnabled: true,
    );
    $clientX = new GossipClient(
        $configX, new Client(['handler' => $stack]), new Logger('t', [new NullHandler]),
        new GossipStore($storageX.'/gossip.sqlite')
    );
    $clientX->sendWorkload([
        'capability' => 'sandbox.echo', 'deadline' => time() + 600,
        'payload' => ['echo' => 'from-wasm'],
    ], ['http://wasme2e.test:3000']);
    $wire = json_decode((string) $history[0]['request']->getBody(), true);

    $rx = json_decode($kernel->handle('POST', '/api/p2p/workload', json_encode($wire), 'wasme2e.test')->body, true);
    expect($rx['accepted'])->toBeTrue()
        ->and($rx['decided'])->toBeTrue()
        ->and($rx['execution']['ran'])->toBeTrue()
        ->and($rx['execution']['result']['pong'])->toBeTrue()
        ->and($rx['execution']['result']['echo'])->toBe('from-wasm');
});
