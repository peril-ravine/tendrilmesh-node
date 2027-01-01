<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Security;

/**
 * Application-level field encryption for sensitive health-record data
 * (treatment note bodies, intake payloads, document titles).
 *
 * AES-256-GCM with a random 12-byte nonce per value. Ciphertext is
 * stored inline as `enc:v1:<base64 nonce>:<base64 tag>:<base64 ct>` so
 * rows written before a key was configured remain readable and fields
 * can be encrypted selectively without a schema migration.
 *
 * Resolution order for the key: TENDRILMESH_ENCRYPTION_KEY env var
 * (64-char hex or any passphrase — hashed to 32 bytes). When unset the
 * encryptor is a passthrough so development/test environments work
 * without secrets; production nodes MUST set the key.
 */
final class FieldEncryptor
{
    private const PREFIX = 'enc:v1:';

    private const NONCE_LEN = 12;

    private const TAG_LEN = 16;

    private ?string $key = null;

    public function __construct(?string $keyMaterial = null)
    {
        $keyMaterial = trim((string) $keyMaterial);
        if ($keyMaterial === '') {
            return;
        }
        // Accept 64-char hex directly, otherwise derive via SHA-256.
        $this->key = preg_match('/^[a-f0-9]{64}$/i', $keyMaterial)
            ? hex2bin(strtolower($keyMaterial))
            : hash('sha256', $keyMaterial, true);
    }

    public static function fromEnv(): self
    {
        // TENDRILMESH_* canonical; TRELLIS_* legacy alias (X.11 rebrand).
        $env = static function (string $k): ?string {
            $value = $_ENV[$k] ?? $_SERVER[$k] ?? getenv($k);
            if (! is_string($value) && str_starts_with($k, 'TENDRILMESH_')) {
                $legacy = 'TRELLIS_'.substr($k, 12);
                $value = $_ENV[$legacy] ?? $_SERVER[$legacy] ?? getenv($legacy);
            }

            return is_string($value) ? $value : null;
        };

        return new self($env('TENDRILMESH_ENCRYPTION_KEY'));
    }

    public function isEnabled(): bool
    {
        return $this->key !== null;
    }

    /** Encrypt a plaintext value; returns ciphertext or the input unchanged. */
    public function encrypt(?string $plaintext): ?string
    {
        if ($plaintext === null || $plaintext === '' || $this->key === null) {
            return $plaintext;
        }
        if (str_starts_with($plaintext, self::PREFIX)) {
            return $plaintext; // already encrypted
        }

        $nonce = random_bytes(self::NONCE_LEN);
        $tag = '';
        $ciphertext = openssl_encrypt(
            $plaintext,
            'aes-256-gcm',
            $this->key,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            '',
            self::TAG_LEN
        );
        if ($ciphertext === false) {
            throw new \RuntimeException('Field encryption failed.');
        }

        return self::PREFIX
            .base64_encode($nonce).':'
            .base64_encode($tag).':'
            .base64_encode($ciphertext);
    }

    /** Decrypt a stored value; plaintext and legacy rows pass through. */
    public function decrypt(?string $stored): ?string
    {
        if ($stored === null || $this->key === null
            || ! str_starts_with($stored, self::PREFIX)) {
            return $stored;
        }
        $parts = explode(':', substr($stored, strlen(self::PREFIX)), 3);
        if (count($parts) !== 3) {
            return $stored; // malformed — return as-is rather than data-loss
        }
        [$nonce, $tag, $ct] = array_map('base64_decode', $parts);
        if ($nonce === false || $tag === false || $ct === false) {
            return $stored;
        }
        $plain = openssl_decrypt(
            $ct,
            'aes-256-gcm',
            $this->key,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag
        );

        return $plain === false ? $stored : $plain;
    }
}
