<?php

declare(strict_types=1);

namespace Trellis\Node\Http;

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

        return is_array($claims) ? $claims : null;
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
        $secret = $nodeCredential
            ?? (string) ($server['TRELLIS_VILLAGE_PROXY_SECRET']
                ?? getenv('TRELLIS_VILLAGE_PROXY_SECRET') ?: '');

        return self::verify(
            isset($server['HTTP_X_VILLAGE_ACTOR']) ? (string) $server['HTTP_X_VILLAGE_ACTOR'] : null,
            isset($server['HTTP_X_VILLAGE_SIG']) ? (string) $server['HTTP_X_VILLAGE_SIG'] : null,
            $secret,
        );
    }
}
