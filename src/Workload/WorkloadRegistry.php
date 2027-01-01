<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Workload;

/**
 * Capability → handler registry (W.5). A node "serves" a capability
 * when a handler is registered for it; advertised meshCapabilities
 * should match registered handlers so peers don't route work nowhere.
 */
final class WorkloadRegistry
{
    /** @var array<string, WorkloadHandler> */
    private array $handlers = [];

    public function register(string $capability, WorkloadHandler $handler): void
    {
        $this->handlers[$capability] = $handler;
    }

    public function handlerFor(string $capability): ?WorkloadHandler
    {
        return $this->handlers[$capability] ?? null;
    }

    /** @return array<int, string> */
    public function capabilities(): array
    {
        return array_keys($this->handlers);
    }
}
