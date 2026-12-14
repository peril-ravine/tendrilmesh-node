<?php

declare(strict_types=1);

namespace Trellis\Node\Config;

/**
 * Node configuration, resolved from environment variables.
 *
 * A node needs to know: who it is (public key, display name), where the
 * control server is, and its shared signing key (must match the control
 * server's APP_KEY-derived key so reputation tokens + gossip signatures verify).
 */
final class NodeConfig
{
    public function __construct(
        public readonly string $controlUrl,
        public readonly string $publicKey,
        public readonly string $displayName,
        public readonly string $signingKey,
        public readonly string $address,
        public readonly int $port,
        public readonly ?string $region,
        public readonly string $storagePath,
        public readonly ?string $defaultSite = null,
        public readonly ?string $contentDbPath = null,
        public readonly ?string $adminToken = null,
        public readonly ?string $publicPath = null,
        // / Hub node that collates village gap reports (The Village).
        public readonly ?string $villageHubUrl = null,
        // Opt-in to remote administration from Trellis-Control — set by
        // TRELLIS_REMOTE_ADMIN or any site definition carrying
        // "remote_admin": true. Default off: a node is only controllable
        // from Control when it explicitly opts in.
        public readonly bool $remoteAdmin = false,
        // Mesh participation (gossip fan-out, control-plane registration,
        // peer federation pulls). Default on; opt out with
        // TRELLIS_MESH=false or "mesh": false in a site definition.
        public readonly bool $meshEnabled = true,
        // The village server — set by any site definition carrying
        // "village": true; advertised in hello metadata so Control can
        // scope village-only surfaces (e.g. social report review).
        public readonly bool $village = false,
        // Shared HMAC secret for signed proxy identity headers — used to
        // re-assert the caller's identity when forwarding admin calls
        // to the village hub.
        public readonly ?string $proxySecret = null,
        // CORS origin allowlist (TRELLIS_CORS_ORIGINS, comma-separated).
        // Null keeps the historical permissive `*` for standalone/dev
        // nodes; production nodes should pin this to their frontends.
        public readonly ?array $corsOrigins = null,
        // TURN relay for video calls (coturn `use-auth-secret` mode):
        // TRELLIS_TURN_URLS is a comma-separated list of turn:/turns:
        // URLs; TRELLIS_TURN_AUTH_SECRET is the shared secret coturn
        // verifies ephemeral credentials against. Both must be set —
        // credentials are minted per site-config request and expire.
        public readonly ?array $turnUrls = null,
        public readonly ?string $turnAuthSecret = null,
    ) {}

    public static function fromEnv(): self
    {
        $env = static fn (string $key, ?string $default = null): ?string => $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key) ?: $default;

        $signingKey = (string) $env('TRELLIS_SIGNING_KEY', '');
        if ($signingKey === '') {
            throw new \RuntimeException('TRELLIS_SIGNING_KEY is required — it must match the control server signing key.');
        }

        $storagePath = (string) $env('TRELLIS_STORAGE_PATH', dirname(__DIR__, 2).'/storage');
        $remoteAdmin = self::envFlag('TRELLIS_REMOTE_ADMIN') || self::remoteAdminEnabled($storagePath);
        $meshEnabled = self::meshEnabled($storagePath);
        $village = self::villageEnabled($storagePath);

        return new self(
            controlUrl: rtrim((string) $env('TRELLIS_CONTROL_URL', 'http://localhost:8000'), '/'),
            publicKey: (string) $env('TRELLIS_NODE_PUBLIC_KEY', ''),
            displayName: (string) $env('TRELLIS_NODE_NAME', gethostname() ?: 'trellis-node'),
            signingKey: $signingKey,
            address: (string) $env('TRELLIS_NODE_ADDRESS', 'http://localhost:3000'),
            port: (int) $env('PORT', '3000'),
            region: $env('TRELLIS_NODE_REGION'),
            storagePath: $storagePath,
            defaultSite: $env('TRELLIS_SITE_DOMAIN'),
            contentDbPath: $env('TRELLIS_CONTENT_DB')
                ? (string) $env('TRELLIS_CONTENT_DB')
                : null,
            adminToken: $env('TRELLIS_ADMIN_TOKEN'),
            publicPath: (string) $env('TRELLIS_PUBLIC_PATH', dirname(__DIR__, 2).'/public'),
            villageHubUrl: ($hub = $env('TRELLIS_VILLAGE_HUB_URL')) ? rtrim((string) $hub, '/') : null,
            remoteAdmin: $remoteAdmin,
            meshEnabled: $meshEnabled,
            village: $village,
            proxySecret: ($proxy = $env('TRELLIS_VILLAGE_PROXY_SECRET')) ? (string) $proxy : null,
            corsOrigins: ($cors = $env('TRELLIS_CORS_ORIGINS'))
                ? array_values(array_filter(array_map('trim', explode(',', (string) $cors))))
                : null,
            turnUrls: ($turn = $env('TRELLIS_TURN_URLS'))
                ? array_values(array_filter(array_map('trim', explode(',', (string) $turn))))
                : null,
            turnAuthSecret: ($ts = $env('TRELLIS_TURN_AUTH_SECRET')) ? (string) $ts : null,
        );
    }

    /**
     * Truthy env flag (1/true/yes/on). Used for opt-in booleans like
     * TRELLIS_REMOTE_ADMIN.
     */
    private static function envFlag(string $key): bool
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);

        return is_string($value) && in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * Mesh participation: on by default. TRELLIS_MESH (when set) wins;
     * otherwise any site definition carrying `"mesh": false` opts the
     * whole node out of gossip, control registration, and peer pulls.
     */
    private static function meshEnabled(string $storagePath): bool
    {
        $env = $_ENV['TRELLIS_MESH'] ?? $_SERVER['TRELLIS_MESH'] ?? getenv('TRELLIS_MESH');
        if (is_string($env) && $env !== '') {
            return ! in_array(strtolower($env), ['0', 'false', 'no', 'off'], true);
        }

        $dir = rtrim($storagePath, '/').'/site-definitions';
        foreach (glob($dir.'/*.json') ?: [] as $file) {
            $json = (string) @file_get_contents($file);
            if (preg_match('/"mesh"\s*:\s*false/', $json) === 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * Remote-admin opt-in: any site definition in
     * storage/site-definitions carrying `"remote_admin": true` (or the
     * camelCase `remoteAdmin`) advertises the capability to Control in
     * the P2P hello metadata.
     */
    private static function remoteAdminEnabled(string $storagePath): bool
    {
        $dir = rtrim($storagePath, '/').'/site-definitions';
        foreach (glob($dir.'/*.json') ?: [] as $file) {
            $json = (string) @file_get_contents($file);
            if (preg_match('/"remote_?[aA]dmin"\s*:\s*true/', $json) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Village-server opt-in: any site definition in
     * storage/site-definitions carrying `"village": true` advertises the
     * capability to Control in the P2P hello metadata.
     */
    private static function villageEnabled(string $storagePath): bool
    {
        $dir = rtrim($storagePath, '/').'/site-definitions';
        foreach (glob($dir.'/*.json') ?: [] as $file) {
            $json = (string) @file_get_contents($file);
            if (preg_match('/"village"\s*:\s*true/', $json) === 1) {
                return true;
            }
        }

        return false;
    }
}
