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
 * and an X25519 box key, persisted to storage/peer-identity.json with
 * 0600 permissions. The file holds secret key material — it is
 * operator-managed, must never be logged, and is the unit of key-loss:
 * losing it means a new peer_id (per MeshRuntime §6 key-loss semantics;
 * there is deliberately no self-service recovery yet).
 *
 * peer_id = the signing key id ('pk:ed25519:...'). This is distinct
 * from NodeConfig::publicKey, which remains the control-plane identity
 * used by hello/reputation until the W.3 addressing work reconciles
 * the two namespaces.
 */
final class NodeIdentity
{
    private const KEY_FILE = 'peer-identity.json';

    private function __construct(
        private readonly PeerSigningKey $signing,
        private readonly PeerBoxKey $box,
        public readonly string $nodeId,
        public readonly string $endpoint,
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

        [$signing, $box] = self::readKeyFile($file)
            ?? self::generateAndStore($dir, $file);

        return new self($signing, $box, $nodeId, $endpoint);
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

    /**
     * Public identity document — safe to gossip, serve, and log.
     * Contains key ids and claims only, never secret material.
     *
     * @return array<string, mixed>
     */
    public function publicDocument(): array
    {
        return [
            'peer_id' => $this->peerId(),
            'node_id' => $this->nodeId,
            'endpoint' => $this->endpoint,
            'signing' => $this->signing->keyId(),
            'encryption' => $this->box->keyId(),
        ];
    }

    /**
     * Fresh self-issued attestation binding peer_id → node_id →
     * endpoint → capabilities → validity window. Self-issued: valid
     * evidence, but carries no third-party endorsement — receivers
     * apply their own peer-trust policy (MeshRuntime §5).
     *
     * @param  array<int, string>  $caps
     * @return array<string, mixed>
     */
    public function attestation(array $caps = ['tm.gossip/1']): array
    {
        return PeerAttestation::issue($this->signing, [
            'peer_id' => $this->peerId(),
            'node_id' => $this->nodeId,
            'endpoint' => $this->endpoint,
            'caps' => $caps,
        ]);
    }

    /** Sign arbitrary canonical bytes with this node's peer key. */
    public function sign(string $bytes): string
    {
        return PeerSigningKey::base64UrlEncode($this->signing->sign($bytes));
    }

    /**
     * @return array{0: PeerSigningKey, 1: PeerBoxKey}|null
     */
    private static function readKeyFile(string $file): ?array
    {
        if (! is_file($file)) {
            return null;
        }
        $json = json_decode((string) @file_get_contents($file), true);
        if (! is_array($json) || ($json['v'] ?? null) !== 1) {
            return null;
        }
        $signingSk = PeerSigningKey::base64UrlDecode((string) ($json['signing_secret'] ?? ''));
        $boxSk = PeerSigningKey::base64UrlDecode((string) ($json['box_secret'] ?? ''));
        if ($signingSk === null || $boxSk === null) {
            return null;
        }

        try {
            return [PeerSigningKey::fromSecretKey($signingSk), PeerBoxKey::fromSecretKey($boxSk)];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array{0: PeerSigningKey, 1: PeerBoxKey}
     */
    private static function generateAndStore(string $dir, string $file): array
    {
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }

        $signing = PeerSigningKey::generate();
        $box = PeerBoxKey::generate();

        $json = json_encode([
            'v' => 1,
            'signing_secret' => PeerSigningKey::base64UrlEncode($signing->secretKey()),
            'box_secret' => PeerSigningKey::base64UrlEncode($box->secretKey()),
        ], JSON_THROW_ON_ERROR);

        // 0600 — secret key material. Write-then-rename so a crash
        // mid-write can't leave a truncated key file.
        $tmp = $file.'.tmp';
        file_put_contents($tmp, $json);
        chmod($tmp, 0600);
        rename($tmp, $file);

        return [$signing, $box];
    }
}
