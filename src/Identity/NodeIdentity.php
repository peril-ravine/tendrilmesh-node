<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Identity;

use TendrilMesh\Core\Identity\PeerAttestation;
use TendrilMesh\Core\Identity\PeerBoxKey;
use TendrilMesh\Core\Identity\PeerSigningKey;

/**
 * This node's mesh peer identity (Workstream W.1).
 *
 * Provisioning: on first boot a node generates an ed25519 signing key
 * and an X25519 box key, persisted to storage/identity/peer-identity.json
 * with 0600 permissions. The file holds secret key material — it is
 * operator-managed, must never be logged, and is the unit of key-loss:
 * losing it means a new peer_id (per MeshRuntime §6 key-loss semantics;
 * there is deliberately no self-service recovery yet).
 *
 * Rotation: rotate() generates a fresh keypair and demotes the old
 * signing key to `previous` with a grace window — messages signed by
 * the old key remain acceptable until grace_until so in-flight mail
 * isn't lost. Grace is advertised in the public document and
 * attestation; receivers enforce it (self-asserted — real issuer
 * trust is W.7 scope).
 *
 * peer_id = the signing key id ('pk:ed25519:...'). This is distinct
 * from NodeConfig::publicKey, which remains the control-plane identity
 * used by hello/reputation until the W.3 addressing work reconciles
 * the two namespaces.
 */
final class NodeIdentity
{
    private const KEY_FILE = 'peer-identity.json';

    /** Default rotation grace — 30 days for in-flight mail to drain. */
    public const DEFAULT_GRACE_SECONDS = 2592000;

    private function __construct(
        private readonly PeerSigningKey $signing,
        private readonly PeerBoxKey $box,
        public readonly string $nodeId,
        public readonly string $endpoint,
        private readonly ?PeerSigningKey $previousSigning = null,
        private readonly ?int $previousGraceUntil = null,
        private readonly string $keyDir = '',
    ) {}

    /**
     * Load the persisted identity or provision a new one.
     *
     * nodeId/endpoint are attestation claims, not key material — they
     * may change (renames, address changes) without rotating keys.
     */
    public static function loadOrCreate(string $storagePath, string $nodeId, string $endpoint): self
    {
        $dir = rtrim($storagePath, '/').'/identity';
        $file = $dir.'/'.self::KEY_FILE;

        [$signing, $box, $prevSigning, $graceUntil] = self::readKeyFile($file)
            ?? self::generateAndStore($dir, $file);

        return new self($signing, $box, $nodeId, $endpoint, $prevSigning, $graceUntil, $dir);
    }

    public function peerId(): string
    {
        return $this->signing->keyId();
    }

    public function signingKey(): PeerSigningKey
    {
        return $this->signing;
    }

    public function boxKey(): PeerBoxKey
    {
        return $this->box;
    }

    /** Previous signing key id while its grace window is open, else null. */
    public function previousKeyId(): ?string
    {
        if ($this->previousSigning === null || $this->previousGraceUntil === null) {
            return null;
        }
        if (time() >= $this->previousGraceUntil) {
            return null;
        }

        return $this->previousSigning->keyId();
    }

    /**
     * Resolve a signing key this node can still sign with: the current
     * key, or the previous key inside its grace window. Used by W.7.0
     * self-revocation — a retiring key signs its own retirement.
     */
    public function signingKeyFor(string $keyId): ?PeerSigningKey
    {
        if ($this->signing->keyId() === $keyId) {
            return $this->signing;
        }
        if ($this->previousKeyId() !== null && $this->previousSigning?->keyId() === $keyId) {
            return $this->previousSigning;
        }

        return null;
    }

    /**
     * Signing key ids this node currently accepts on inbound envelopes:
     * the current key plus the previous key inside its grace window.
     *
     * @return array<int, string>
     */
    public function acceptedSigningKeyIds(): array
    {
        $ids = [$this->peerId()];
        $prev = $this->previousKeyId();
        if ($prev !== null) {
            $ids[] = $prev;
        }

        return $ids;
    }

    /**
     * Rotate to a fresh keypair. The outgoing signing key stays valid
     * for $graceSeconds (pass 0 for immediate revocation). Persists the
     * new identity file and returns a new NodeIdentity — callers swap
     * their reference (or restart to pick it up).
     */
    public function rotate(int $graceSeconds = self::DEFAULT_GRACE_SECONDS): self
    {
        if ($this->keyDir === '') {
            throw new \RuntimeException('Cannot rotate an identity without a key directory');
        }

        $signing = PeerSigningKey::generate();
        $box = PeerBoxKey::generate();
        $prevSigning = $this->signing;
        $graceUntil = $graceSeconds > 0 ? time() + $graceSeconds : null;

        self::writeKeyFile(
            $this->keyDir.'/'.self::KEY_FILE,
            $signing, $box,
            $graceUntil === null ? null : $prevSigning,
            $graceUntil
        );

        return new self($signing, $box, $this->nodeId, $this->endpoint, $prevSigning, $graceUntil, $this->keyDir);
    }

    /**
     * Public identity document — safe to gossip, serve, and log.
     * Contains key ids and claims only, never secret material.
     *
     * @return array<string, mixed>
     */
    public function publicDocument(): array
    {
        $doc = [
            'peer_id' => $this->peerId(),
            'node_id' => $this->nodeId,
            'endpoint' => $this->endpoint,
            'signing' => $this->signing->keyId(),
            'encryption' => $this->box->keyId(),
        ];
        $prev = $this->previousKeyId();
        if ($prev !== null && $this->previousGraceUntil !== null) {
            $doc['signing_prev'] = ['key_id' => $prev, 'grace_until' => $this->previousGraceUntil];
        }

        return $doc;
    }

    /**
     * Fresh self-issued attestation binding peer_id → node_id →
     * endpoint → capabilities → validity window. Self-issued: valid
     * evidence, but carries no third-party endorsement — receivers
     * apply their own peer-trust policy (MeshRuntime §5). During a
     * rotation grace window the previous signing key is bound here.
     *
     * @param  array<int, string>  $caps
     * @return array<string, mixed>
     */
    public function attestation(array $caps = ['tm.gossip/1']): array
    {
        $claims = [
            'peer_id' => $this->peerId(),
            'node_id' => $this->nodeId,
            'endpoint' => $this->endpoint,
            'caps' => $caps,
        ];
        $prev = $this->previousKeyId();
        if ($prev !== null && $this->previousGraceUntil !== null) {
            $claims['extra'] = [
                'prev_signing' => ['key_id' => $prev, 'grace_until' => $this->previousGraceUntil],
            ];
        }

        return PeerAttestation::issue($this->signing, $claims);
    }

    /** Sign arbitrary canonical bytes with this node's peer key. */
    public function sign(string $bytes): string
    {
        return PeerSigningKey::base64UrlEncode($this->signing->sign($bytes));
    }

    /**
     * @return array{0: PeerSigningKey, 1: PeerBoxKey, 2: ?PeerSigningKey, 3: ?int}|null
     */
    private static function readKeyFile(string $file): ?array
    {
        if (! is_file($file)) {
            return null;
        }
        $json = json_decode((string) @file_get_contents($file), true);
        if (! is_array($json) || ! in_array($json['v'] ?? null, [1, 2], true)) {
            return null;
        }
        $signingSk = PeerSigningKey::base64UrlDecode((string) ($json['signing_secret'] ?? ''));
        $boxSk = PeerSigningKey::base64UrlDecode((string) ($json['box_secret'] ?? ''));
        if ($signingSk === null || $boxSk === null) {
            return null;
        }

        try {
            $signing = PeerSigningKey::fromSecretKey($signingSk);
            $box = PeerBoxKey::fromSecretKey($boxSk);
        } catch (\Throwable) {
            return null;
        }

        // v2 rotation state: previous signing key + grace deadline.
        $prevSigning = null;
        $graceUntil = isset($json['prev_grace_until']) ? (int) $json['prev_grace_until'] : null;
        $prevSk = PeerSigningKey::base64UrlDecode((string) ($json['prev_signing_secret'] ?? ''));
        if ($prevSk !== null && $graceUntil !== null && $graceUntil > time()) {
            try {
                $prevSigning = PeerSigningKey::fromSecretKey($prevSk);
            } catch (\Throwable) {
                $prevSigning = null;
            }
        }

        return [$signing, $box, $prevSigning, $prevSigning === null ? null : $graceUntil];
    }

    /**
     * @return array{0: PeerSigningKey, 1: PeerBoxKey, 2: null, 3: null}
     */
    private static function generateAndStore(string $dir, string $file): array
    {
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }

        $signing = PeerSigningKey::generate();
        $box = PeerBoxKey::generate();
        self::writeKeyFile($file, $signing, $box, null, null);

        return [$signing, $box, null, null];
    }

    private static function writeKeyFile(string $file, PeerSigningKey $signing, PeerBoxKey $box, ?PeerSigningKey $prevSigning, ?int $graceUntil): void
    {
        $doc = [
            'v' => 2,
            'signing_secret' => PeerSigningKey::base64UrlEncode($signing->secretKey()),
            'box_secret' => PeerSigningKey::base64UrlEncode($box->secretKey()),
        ];
        if ($prevSigning !== null && $graceUntil !== null) {
            $doc['prev_signing_secret'] = PeerSigningKey::base64UrlEncode($prevSigning->secretKey());
            $doc['prev_grace_until'] = $graceUntil;
        }

        $dir = dirname($file);
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }

        // 0600 — secret key material. Write-then-rename so a crash
        // mid-write can't leave a truncated key file.
        $tmp = $file.'.tmp';
        file_put_contents($tmp, json_encode($doc, JSON_THROW_ON_ERROR));
        chmod($tmp, 0600);
        rename($tmp, $file);
    }
}
