<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Workload\Handlers;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use TendrilMesh\Node\Workload\WorkloadHandler;

/**
 * W.5.8 sandboxed workload handler: executes a WASM module in a
 * subprocess instead of in-process. The module boundary is the
 * process — no ambient PHP state, no node credentials, no shared
 * memory. The runtime command is operator-configured (wasmtime,
 * wasmer, a shim) and receives the offer as JSON on stdin, returns
 * the result as JSON on stdout.
 *
 * Trust posture: the capability→module map and runtime template are
 * node configuration, never peer-controlled. A compromised or buggy
 * module can burn its timeout and emit garbage — it cannot touch
 * the node's authority. Resource limits beyond the timeout (memory,
 * fuel) are the runtime's job — pass them as args in the template
 * (e.g. wasmtime `--fuel`, `-W max-memory-size=...`).
 */
final class WasmWorkloadHandler implements WorkloadHandler
{
    /**
     * @param  list<string>  $runtime  command template args; the
     *                                 literals {module} and {module_dir}
     *                                 are substituted per invocation
     * @param  string  $modulePath  absolute path to the .wasm module
     */
    public function __construct(
        private readonly array $runtime,
        private readonly string $modulePath,
        private readonly int $timeoutSeconds = 5,
        private readonly int $maxOutputBytes = 65536,
    ) {}

    public function execute(array $payload, array $context): array
    {
        if ($this->runtime === []) {
            return ['error' => 'runtime_not_configured'];
        }
        if (! is_file($this->modulePath)) {
            return ['error' => 'module_not_found'];
        }

        $moduleDir = dirname($this->modulePath);
        $modulePath = $this->modulePath;
        $args = array_map(
            static fn (string $arg): string => str_replace(
                ['{module_dir}', '{module}'],
                [$moduleDir, $modulePath],
                $arg
            ),
            $this->runtime
        );

        $input = json_encode([
            'payload' => $payload,
            'context' => $context,
        ], JSON_UNESCAPED_SLASHES);
        if ($input === false) {
            return ['error' => 'payload_not_encodable'];
        }

        $process = new Process($args);
        $process->setTimeout($this->timeoutSeconds);
        $process->setInput($input);

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            return ['error' => 'timeout', 'timeout_seconds' => $this->timeoutSeconds];
        }

        $stdout = $process->getOutput();
        if (strlen($stdout) > $this->maxOutputBytes) {
            return ['error' => 'output_too_large', 'max_output_bytes' => $this->maxOutputBytes];
        }

        if ($process->getExitCode() !== 0) {
            return [
                'error' => 'runtime_failed',
                'exit_code' => $process->getExitCode(),
                'stderr' => mb_substr($process->getErrorOutput(), 0, 4096),
            ];
        }

        $decoded = json_decode($stdout, true);
        if (! is_array($decoded)) {
            return [
                'error' => 'invalid_output',
                'exit_code' => $process->getExitCode(),
            ];
        }

        return $decoded;
    }
}
