<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Identity;

/**
 * Mutable holder for the node's current peer identity (W.1).
 *
 * NodeIdentity is immutable — rotation produces a new instance. This
 * registry is the single swappable reference shared by the kernel,
 * gossip client, and any future consumers, so an operator-initiated
 * rotation takes effect without a restart.
 */
final class PeerIdentityRegistry
{
    private NodeIdentity $current;

    public function __construct(NodeIdentity $initial)
    {
        $this->current = $initial;
    }

    public function get(): NodeIdentity
    {
        return $this->current;
    }

    /**
     * Rotate the current identity and swap the reference atomically.
     * Returns the new identity.
     */
    public function rotate(int $graceSeconds = NodeIdentity::DEFAULT_GRACE_SECONDS): NodeIdentity
    {
        return $this->current = $this->current->rotate($graceSeconds);
    }
}
