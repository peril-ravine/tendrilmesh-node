<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Http;

/**
 * Verifies the control plane's signed proxy identity
 * (X-Village-Actor / X-Village-Sig HMAC headers) for entry points that
 * do not go through the Laravel bridge — the framework-free
 * public/index.php front controllers used by artisan serve.
 */
final class ProxyIdentity
{
    /**
     * @return array<string, mixed>|null decoded claims, or null when the
     *                                   secret is unset or the signature fails
     */
    public static function verify(?string $encoded, ?string $sig, string $secret): ?array
    {
        if ($secret === '' || $encoded === null || $sig === null) {
            return null;
        }
        if (! hash_equals(hash_hmac('sha256', $encoded, $secret), $sig)) {
            return null;
        }
        $claims = json_decode((string) base64_decode($encoded, true), true);
        if (! is_array($claims)) {
            return null;
        }
        // Expiry is enforced when the signer includes it — assertions
        // are minted per-request with a 5-minute window, so a captured
        // X-Village-Actor header can't be replayed later. Legacy
        // assertions without `exp` are still accepted during rollout.
        $exp = $claims['exp'] ?? null;
        if (is_numeric($exp) && (int) $exp < time()) {
            return null;
        }

        return $claims;
    }

    /**
     * $_SERVER variant for the framework-free front controller: reads
     * HTTP_X_VILLAGE_ACTOR / HTTP_X_VILLAGE_SIG and the proxy secret
     * that Dotenv placed into the server environment.
     *
     * @param  array<string, mixed>  $server
     * @return array<string, mixed>|null
     */
    public static function fromServer(array $server, ?string $nodeCredential = null): ?array
    {
        // A contracted node verifies proxy assertions with its own
        // Control-issued credential — the shared env secret is only a
        // fallback for nodes that have not completed a credentialed
        // hello yet.
        // TENDRILMESH_* canonical; TRELLIS_* legacy alias (X.11 rebrand).
        // getenv() returns false when unset — normalize to null so the
        // ?? chain keeps falling through.
        $readEnv = static fn (string $k): ?string => $_ENV[$k] ?? $_SERVER[$k]
            ?? ((($v = getenv($k)) === false) ? null : $v);
        $secret = $nodeCredential
            ?? (string) ($server['TENDRILMESH_VILLAGE_PROXY_SECRET']
                ?? $readEnv('TENDRILMESH_VILLAGE_PROXY_SECRET')
                ?? $readEnv('TRELLIS_VILLAGE_PROXY_SECRET')
                ?? '');

        return self::verify(
            isset($server['HTTP_X_VILLAGE_ACTOR']) ? (string) $server['HTTP_X_VILLAGE_ACTOR'] : null,
            isset($server['HTTP_X_VILLAGE_SIG']) ? (string) $server['HTTP_X_VILLAGE_SIG'] : null,
            $secret,
        );
    }
}
