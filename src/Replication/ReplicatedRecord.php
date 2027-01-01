<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Replication;

/**
 * A single replicated state record (W.4): node-local data that opts
 * into mesh replication. Carries origin/owner/expiry/audit metadata
 * per the replication API contract — records replicate, authority
 * does not.
 */
final class ReplicatedRecord
{
    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, int>  $vclock
     */
    public function __construct(
        public readonly string $recordType,
        public readonly string $recordId,
        public readonly Causality $causality,
        public readonly array $payload,
        public readonly bool $tombstone = false,
        public readonly ?string $origin = null,
        public readonly ?string $owner = null,
        public readonly ?int $expiresAt = null,
        public readonly ?string $updatedBy = null,
    ) {}

    public function isExpired(int $now): bool
    {
        return $this->expiresAt !== null && $this->expiresAt <= $now;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'record_type' => $this->recordType,
            'record_id' => $this->recordId,
            'causality' => $this->causality->toArray(),
            'payload' => $this->payload,
            'tombstone' => $this->tombstone,
            'origin' => $this->origin,
            'owner' => $this->owner,
            'expires_at' => $this->expiresAt,
            'updated_by' => $this->updatedBy,
        ];
    }

    /** @return array<string, mixed>|null */
    public static function fromArray(array $data): ?self
    {
        $type = $data['record_type'] ?? null;
        $id = $data['record_id'] ?? null;
        $causality = $data['causality'] ?? null;
        if (! is_string($type) || $type === '' || ! is_string($id) || $id === '' || ! is_array($causality)) {
            return null;
        }

        return new self(
            recordType: $type,
            recordId: $id,
            causality: Causality::fromArray($causality),
            payload: is_array($data['payload'] ?? null) ? $data['payload'] : [],
            tombstone: (bool) ($data['tombstone'] ?? false),
            origin: isset($data['origin']) && is_string($data['origin']) ? $data['origin'] : null,
            owner: isset($data['owner']) && is_string($data['owner']) ? $data['owner'] : null,
            expiresAt: isset($data['expires_at']) && is_numeric($data['expires_at']) ? (int) $data['expires_at'] : null,
            updatedBy: isset($data['updated_by']) && is_string($data['updated_by']) ? $data['updated_by'] : null,
        );
    }
}
