<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Config;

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
        // Opt-in to remote administration from TendrilMesh-Control — set by
        // TENDRILMESH_REMOTE_ADMIN or any site definition carrying
        // "remote_admin": true. Default off: a node is only controllable
        // from Control when it explicitly opts in.
        public readonly bool $remoteAdmin = false,
        // Mesh participation (gossip fan-out, control-plane registration,
        // peer federation pulls). Default on; opt out with
        // TENDRILMESH_MESH=false or "mesh": false in a site definition.
        public readonly bool $meshEnabled = true,
        // W.1 cutover: require a valid ed25519 peer_sig on every gossip/
        // mailbox envelope. Default off during the HMAC transition —
        // shared-key peers keep working. Enable per-node once the mesh
        // has converged on peer-signed traffic; the shared HMAC remains
        // as a compatibility signature until the final removal step.
        public readonly bool $requirePeerSig = false,
        // Xylem device peers (Workstream S): accept peer_sig-only
        // envelopes (no shared-HMAC signature) from device-held keys,
        // and sponsor pull-based device mailboxes. Default off —
        // enabling admits a new class of mesh traffic, so it is an
        // explicit per-node opt-in via TENDRILMESH_DEVICE_PEERS or a
        // site definition carrying "device_peers": true.
        public readonly bool $devicePeers = false,
        // Bootstrap peers (W.3): well-known node base URLs the node
        // gossips discovery to even when it knows no peers and Control
        // is unreachable. TENDRILMESH_MESH_SEEDS (comma-separated) wins;
        // otherwise site definitions may carry "mesh_seeds": [...].
        public readonly array $meshSeeds = [],
        // W.4 replicated-state merge policies: record_type → 'lww'|'reject'
        // ('*' sets the default). TENDRILMESH_REPLICATION_POLICIES as a
        // JSON object wins; otherwise site definitions may carry
        // "replication_policies": {...} which are merged.
        public readonly array $replicationPolicies = [],
        // W.5 service capabilities this node offers to the mesh
        // (e.g. "village.presence", "bulletin.federated") — advertised
        // in gossip attestations so peers can discover us by
        // capability rather than fixed endpoint. Env
        // TENDRILMESH_MESH_CAPABILITIES (comma-separated) wins;
        // otherwise site definitions' "mesh_capabilities" merge.
        public readonly array $meshCapabilities = [],
        // W.5.4 workload admission limits: per_peer_concurrent,
        // global_concurrent (accepted offers outstanding) and
        // per_peer_offers_24h (inbound offer volume bound).
        // TENDRILMESH_WORKLOAD_LIMITS as a JSON object wins;
        // otherwise site definitions' "workload_limits" merge.
        public readonly array $workloadLimits = [],
        // W.5.6 approval gates: capability → 'auto'|'manual'|'deny'
        // ('*' sets the default; absent = 'manual'). 'auto' accepts
        // and executes on receipt without an operator decision;
        // 'deny' rejects on receipt. Both still pass admission
        // limits. TENDRILMESH_WORKLOAD_APPROVAL JSON wins;
        // site-def "workload_approval" merges when env is unset.
        public readonly array $workloadApproval = [],
        // W.5.8 WASM sandbox: capability → module path map executed
        // in a subprocess (WasmWorkloadHandler). Shape:
        // {"runtime": ["wasmtime","run","{module}"],
        //  "modules": {"cap.name": "/abs/mod.wasm"},
        //  "timeout_seconds": 5, "max_output_bytes": 65536}.
        // {module}/{module_dir} placeholders substitute per run.
        // TENDRILMESH_WORKLOAD_SANDBOX JSON wins; site-def
        // "workload_sandbox" merges when env is unset.
        public readonly array $workloadSandbox = [],
        // W.6.3 replica cache policy: {"max_resources":N,
        // "max_bytes":N, "allow":[globs], "deny":[globs]} — 0/absent
        // caps mean unlimited; allow/deny fnmatch against license +
        // permission at ingest; empty allow = any. Eviction removes
        // oldest-ingested replicas (partial first), never origins.
        // TENDRILMESH_RESOURCE_CACHE JSON wins; site-def
        // "resource_cache" merges when env is unset.
        public readonly array $resourceCache = [],
        // W.7.0 governance authorities: peer signing key_ids
        // ('pk:ed25519:...') whose signed revocation claims this node
        // honors mesh-wide. Self-revocations (a key revoking itself)
        // are always honored; third-party claims from non-authority
        // keys are ignored. TENDRILMESH_GOVERNANCE_AUTHORITIES
        // (comma-separated) wins; site-def
        // "governance_authorities" merges when env is unset.
        public readonly array $governanceAuthorities = [],
        // W.7.1 capability grants: capability → 'require'|'optional'
        // ('*' sets the default; absent = 'optional'). 'require'
        // refuses offers whose mesh.capgrant/1 grant is missing,
        // unverifiable, expired, or bound to a different capability —
        // authorization precedes the approval gate. Grants are
        // verified against recorded peer-key evidence (TOFU).
        // TENDRILMESH_WORKLOAD_GRANTS JSON wins; site-def
        // "workload_grants" merges when env is unset.
        public readonly array $workloadGrants = [],
        // W.1.1 trusted attesters: peer signing key_ids whose
        // PeerAttestation documents this node verifies and records
        // mesh-wide (attestation claims + recovery_of succession).
        // Self-issued attestations remain TOFU evidence as before.
        // TENDRILMESH_TRUSTED_ATTESTERS (comma-separated) wins;
        // site-def "trusted_attesters" merges when env is unset.
        public readonly array $trustedAttesters = [],
        // W.1.1 issuer attestation this node advertises in gossip
        // payloads (payload.issuer_attestation) — a third-party
        // attestation document obtained out-of-band from a trusted
        // attester (e.g. via `bin/node attest:issue`). Stored as the
        // decoded array; receivers verify it self-contained.
        // TENDRILMESH_ISSUER_ATTESTATION (JSON) wins; site-def
        // "issuer_attestation" object merges when env is unset.
        public readonly ?array $issuerAttestation = null,
        // The village server — set by any site definition carrying
        // "village": true; advertised in hello metadata so Control can
        // scope village-only surfaces (e.g. social report review).
        public readonly bool $village = false,
        // Shared HMAC secret for signed proxy identity headers — used to
        // re-assert the caller's identity when forwarding admin calls
        // to the village hub.
        public readonly ?string $proxySecret = null,
        // CORS origin allowlist (TENDRILMESH_CORS_ORIGINS, comma-separated).
        // Null keeps the historical permissive `*` for standalone/dev
        // nodes; production nodes should pin this to their frontends.
        public readonly ?array $corsOrigins = null,
        // TURN relay for video calls (coturn `use-auth-secret` mode):
        // TENDRILMESH_TURN_URLS is a comma-separated list of turn:/turns:
        // URLs; TENDRILMESH_TURN_AUTH_SECRET is the shared secret coturn
        // verifies ephemeral credentials against. Both must be set —
        // credentials are minted per site-config request and expire.
        public readonly ?array $turnUrls = null,
        public readonly ?string $turnAuthSecret = null,
    ) {}

    public static function fromEnv(): self
    {
        // TENDRILMESH_* is canonical; TRELLIS_* remains a legacy alias so
        // existing .env files keep working (X.11 rebrand).
        $env = static function (string $key, ?string $default = null): ?string {
            $read = static function (string $k): ?string {
                $value = $_ENV[$k] ?? $_SERVER[$k] ?? getenv($k);

                return is_string($value) ? $value : null;
            };
            $value = $read($key);
            if ($value === null && str_starts_with($key, 'TENDRILMESH_')) {
                $value = $read('TRELLIS_'.substr($key, 12));
            }

            return $value ?? $default;
        };

        $signingKey = (string) $env('TENDRILMESH_SIGNING_KEY', '');
        if ($signingKey === '') {
            throw new \RuntimeException('TENDRILMESH_SIGNING_KEY is required — it must match the control server signing key.');
        }

        $storagePath = (string) $env('TENDRILMESH_STORAGE_PATH', dirname(__DIR__, 2).'/storage');
        $remoteAdmin = self::envFlag('TENDRILMESH_REMOTE_ADMIN') || self::remoteAdminEnabled($storagePath);
        $meshEnabled = self::meshEnabled($storagePath);
        $requirePeerSig = self::envFlag('TENDRILMESH_REQUIRE_PEER_SIG')
            || self::requirePeerSigEnabled($storagePath);
        $devicePeers = self::envFlag('TENDRILMESH_DEVICE_PEERS')
            || self::devicePeersEnabled($storagePath);
        $village = self::villageEnabled($storagePath);
        $meshSeeds = self::meshSeeds($storagePath);
        $replicationPolicies = self::replicationPolicies($storagePath);
        $meshCapabilities = self::meshCapabilities($storagePath);
        $workloadLimits = self::workloadLimits($storagePath);
        $workloadApproval = self::workloadApproval($storagePath);
        $workloadSandbox = self::workloadSandbox($storagePath);
        $resourceCache = self::resourceCache($storagePath);
        $governanceAuthorities = self::governanceAuthorities($storagePath);
        $workloadGrants = self::workloadGrants($storagePath);
        $trustedAttesters = self::trustedAttesters($storagePath);
        $issuerAttestation = self::issuerAttestation($storagePath);

        return new self(
            controlUrl: rtrim((string) $env('TENDRILMESH_CONTROL_URL', 'http://localhost:8000'), '/'),
            publicKey: (string) $env('TENDRILMESH_NODE_PUBLIC_KEY', ''),
            displayName: (string) $env('TENDRILMESH_NODE_NAME', gethostname() ?: 'tendrilmesh-node'),
            signingKey: $signingKey,
            address: (string) $env('TENDRILMESH_NODE_ADDRESS', 'http://localhost:3000'),
            port: (int) $env('PORT', '3000'),
            region: $env('TENDRILMESH_NODE_REGION'),
            storagePath: $storagePath,
            defaultSite: $env('TENDRILMESH_SITE_DOMAIN'),
            contentDbPath: $env('TENDRILMESH_CONTENT_DB')
                ? (string) $env('TENDRILMESH_CONTENT_DB')
                : null,
            adminToken: $env('TENDRILMESH_ADMIN_TOKEN'),
            publicPath: (string) $env('TENDRILMESH_PUBLIC_PATH', dirname(__DIR__, 2).'/public'),
            villageHubUrl: ($hub = $env('TENDRILMESH_VILLAGE_HUB_URL')) ? rtrim((string) $hub, '/') : null,
            remoteAdmin: $remoteAdmin,
            meshEnabled: $meshEnabled,
            requirePeerSig: $requirePeerSig,
            devicePeers: $devicePeers,
            meshSeeds: $meshSeeds,
            replicationPolicies: $replicationPolicies,
            meshCapabilities: $meshCapabilities,
            workloadLimits: $workloadLimits,
            workloadApproval: $workloadApproval,
            workloadSandbox: $workloadSandbox,
            resourceCache: $resourceCache,
            governanceAuthorities: $governanceAuthorities,
            workloadGrants: $workloadGrants,
            trustedAttesters: $trustedAttesters,
            issuerAttestation: $issuerAttestation,
            village: $village,
            proxySecret: ($proxy = $env('TENDRILMESH_VILLAGE_PROXY_SECRET')) ? (string) $proxy : null,
            corsOrigins: ($cors = $env('TENDRILMESH_CORS_ORIGINS'))
                ? array_values(array_filter(array_map('trim', explode(',', (string) $cors))))
                : null,
            turnUrls: ($turn = $env('TENDRILMESH_TURN_URLS'))
                ? array_values(array_filter(array_map('trim', explode(',', (string) $turn))))
                : null,
            turnAuthSecret: ($ts = $env('TENDRILMESH_TURN_AUTH_SECRET')) ? (string) $ts : null,
        );
    }

    /**
     * Truthy env flag (1/true/yes/on). Used for opt-in booleans like
     * TENDRILMESH_REMOTE_ADMIN.
     */
    private static function envFlag(string $key): bool
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
        if (! is_string($value) && str_starts_with($key, 'TENDRILMESH_')) {
            $legacy = 'TRELLIS_'.substr($key, 12);
            $value = $_ENV[$legacy] ?? $_SERVER[$legacy] ?? getenv($legacy);
        }

        return is_string($value) && in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * Mesh participation: on by default. TENDRILMESH_MESH (when set) wins;
     * otherwise any site definition carrying `"mesh": false` opts the
     * whole node out of gossip, control registration, and peer pulls.
     */
    private static function meshEnabled(string $storagePath): bool
    {
        $env = $_ENV['TENDRILMESH_MESH'] ?? $_SERVER['TENDRILMESH_MESH'] ?? getenv('TENDRILMESH_MESH');
        // Legacy TRELLIS_MESH alias — only when the new name is unset
        // (getenv() returns false, and '0' is a real value here).
        if (! is_string($env)) {
            $env = $_ENV['TRELLIS_MESH'] ?? $_SERVER['TRELLIS_MESH'] ?? getenv('TRELLIS_MESH');
        }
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
     * Mesh bootstrap seeds (W.3): TENDRILMESH_MESH_SEEDS comma-separated
     * list wins; otherwise "mesh_seeds" arrays across site definitions
     * are merged. Established operation never depends on these — they
     * only seed the initial peer set.
     *
     * @return array<int, string>
     */
    private static function meshSeeds(string $storagePath): array
    {
        $env = $_ENV['TENDRILMESH_MESH_SEEDS'] ?? $_SERVER['TENDRILMESH_MESH_SEEDS'] ?? getenv('TENDRILMESH_MESH_SEEDS');
        if (is_string($env) && $env !== '') {
            return array_values(array_filter(array_map(
                static fn (string $s) => rtrim(trim($s), '/'),
                explode(',', $env)
            )));
        }

        $seeds = [];
        $dir = rtrim($storagePath, '/').'/site-definitions';
        foreach (glob($dir.'/*.json') ?: [] as $file) {
            $def = json_decode((string) @file_get_contents($file), true);
            $list = is_array($def) ? ($def['mesh_seeds'] ?? null) : null;
            if (is_array($list)) {
                foreach ($list as $seed) {
                    if (is_string($seed) && trim($seed) !== '') {
                        $seeds[] = rtrim(trim($seed), '/');
                    }
                }
            }
        }

        return array_values(array_unique($seeds));
    }

    /**
     * W.4 merge-policy map: TENDRILMESH_REPLICATION_POLICIES as a JSON
     * object ({"note":"reject","*":"lww"}) wins; otherwise
     * "replication_policies" objects across site definitions merge.
     * Only 'lww'/'reject' values are kept — anything else falls back
     * to the store's LWW default.
     *
     * @return array<string, string>
     */
    private static function replicationPolicies(string $storagePath): array
    {
        $valid = static fn (string $v): bool => in_array($v, ['lww', 'reject'], true);

        $env = $_ENV['TENDRILMESH_REPLICATION_POLICIES'] ?? $_SERVER['TENDRILMESH_REPLICATION_POLICIES'] ?? getenv('TENDRILMESH_REPLICATION_POLICIES');
        if (is_string($env) && $env !== '') {
            $decoded = json_decode($env, true);
            if (is_array($decoded)) {
                $out = [];
                foreach ($decoded as $type => $policy) {
                    if (is_string($type) && is_string($policy) && $valid($policy)) {
                        $out[$type] = $policy;
                    }
                }

                return $out;
            }
        }

        $policies = [];
        $dir = rtrim($storagePath, '/').'/site-definitions';
        foreach (glob($dir.'/*.json') ?: [] as $file) {
            $def = json_decode((string) @file_get_contents($file), true);
            $map = is_array($def) ? ($def['replication_policies'] ?? null) : null;
            if (is_array($map)) {
                foreach ($map as $type => $policy) {
                    if (is_string($type) && is_string($policy) && $valid($policy)) {
                        $policies[$type] = $policy;
                    }
                }
            }
        }

        return $policies;
    }

    /**
     * W.5 service capabilities: TENDRILMESH_MESH_CAPABILITIES
     * (comma-separated) wins; otherwise "mesh_capabilities" arrays
     * across site definitions merge. Advertised via gossip attestation
     * caps — evidence for capability routing, never authorization.
     *
     * @return array<int, string>
     */
    private static function meshCapabilities(string $storagePath): array
    {
        $env = $_ENV['TENDRILMESH_MESH_CAPABILITIES'] ?? $_SERVER['TENDRILMESH_MESH_CAPABILITIES'] ?? getenv('TENDRILMESH_MESH_CAPABILITIES');
        if (is_string($env) && $env !== '') {
            return array_values(array_unique(array_filter(array_map(
                static fn (string $s) => trim($s),
                explode(',', $env)
            ))));
        }

        $caps = [];
        $dir = rtrim($storagePath, '/').'/site-definitions';
        foreach (glob($dir.'/*.json') ?: [] as $file) {
            $def = json_decode((string) @file_get_contents($file), true);
            $list = is_array($def) ? ($def['mesh_capabilities'] ?? null) : null;
            if (is_array($list)) {
                foreach ($list as $cap) {
                    if (is_string($cap) && trim($cap) !== '') {
                        $caps[] = trim($cap);
                    }
                }
            }
        }

        return array_values(array_unique($caps));
    }

    /**
     * W.5.4 workload admission limits: TENDRILMESH_WORKLOAD_LIMITS as a
     * JSON object ({"per_peer_concurrent":4,...}) wins; otherwise
     * "workload_limits" objects across site definitions merge. Only
     * the three known non-negative-integer keys are kept — anything
     * else falls back to the store's defaults.
     *
     * @return array<string, int>
     */
    private static function workloadLimits(string $storagePath): array
    {
        $keys = ['per_peer_concurrent', 'global_concurrent', 'per_peer_offers_24h'];
        $clean = static function (array $map) use ($keys): array {
            $out = [];
            foreach ($keys as $key) {
                $value = $map[$key] ?? null;
                if (is_int($value) && $value >= 0) {
                    $out[$key] = $value;
                } elseif (is_string($value) && ctype_digit($value)) {
                    $out[$key] = (int) $value;
                }
            }

            return $out;
        };

        $env = $_ENV['TENDRILMESH_WORKLOAD_LIMITS'] ?? $_SERVER['TENDRILMESH_WORKLOAD_LIMITS'] ?? getenv('TENDRILMESH_WORKLOAD_LIMITS');
        if (is_string($env) && $env !== '') {
            $decoded = json_decode($env, true);
            if (is_array($decoded)) {
                return $clean($decoded);
            }
        }

        $limits = [];
        $dir = rtrim($storagePath, '/').'/site-definitions';
        foreach (glob($dir.'/*.json') ?: [] as $file) {
            $def = json_decode((string) @file_get_contents($file), true);
            $map = is_array($def) ? ($def['workload_limits'] ?? null) : null;
            if (is_array($map)) {
                $limits = array_merge($limits, $clean($map));
            }
        }

        return $limits;
    }

    /**
     * W.5.6 approval-gate policy: TENDRILMESH_WORKLOAD_APPROVAL as a
     * JSON object ({"mesh.ping":"auto","*":"manual"}) wins;
     * otherwise "workload_approval" objects across site definitions
     * merge. Only 'auto'/'manual'/'deny' values are kept.
     *
     * @return array<string, string>
     */
    private static function workloadApproval(string $storagePath): array
    {
        $valid = static fn (string $v): bool => in_array($v, ['auto', 'manual', 'deny'], true);

        $env = $_ENV['TENDRILMESH_WORKLOAD_APPROVAL'] ?? $_SERVER['TENDRILMESH_WORKLOAD_APPROVAL'] ?? getenv('TENDRILMESH_WORKLOAD_APPROVAL');
        if (is_string($env) && $env !== '') {
            $decoded = json_decode($env, true);
            if (is_array($decoded)) {
                $out = [];
                foreach ($decoded as $cap => $policy) {
                    if (is_string($cap) && is_string($policy) && $valid($policy)) {
                        $out[$cap] = $policy;
                    }
                }

                return $out;
            }
        }

        $policies = [];
        $dir = rtrim($storagePath, '/').'/site-definitions';
        foreach (glob($dir.'/*.json') ?: [] as $file) {
            $def = json_decode((string) @file_get_contents($file), true);
            $map = is_array($def) ? ($def['workload_approval'] ?? null) : null;
            if (is_array($map)) {
                foreach ($map as $cap => $policy) {
                    if (is_string($cap) && is_string($policy) && $valid($policy)) {
                        $policies[$cap] = $policy;
                    }
                }
            }
        }

        return $policies;
    }

    /**
     * W.5.8 WASM sandbox config: TENDRILMESH_WORKLOAD_SANDBOX as a
     * JSON object wins; otherwise "workload_sandbox" objects across
     * site definitions merge — scalar keys later-win, the modules
     * capability map merges per entry. Only well-formed values are
     * kept: runtime = list of strings, modules = string→string map,
     * timeout_seconds/max_output_bytes = positive ints.
     *
     * @return array{runtime?: list<string>, modules?: array<string, string>, timeout_seconds?: int, max_output_bytes?: int}
     */
    private static function workloadSandbox(string $storagePath): array
    {
        $clean = static function (array $map): array {
            $out = [];
            if (isset($map['runtime']) && is_array($map['runtime'])) {
                $runtime = array_values(array_filter($map['runtime'], 'is_string'));
                if ($runtime !== []) {
                    $out['runtime'] = $runtime;
                }
            }
            if (isset($map['modules']) && is_array($map['modules'])) {
                $modules = [];
                foreach ($map['modules'] as $cap => $path) {
                    if (is_string($cap) && is_string($path) && $path !== '') {
                        $modules[$cap] = $path;
                    }
                }
                if ($modules !== []) {
                    $out['modules'] = $modules;
                }
            }
            foreach (['timeout_seconds' => 60, 'max_output_bytes' => 1048576] as $key => $max) {
                $value = $map[$key] ?? null;
                if (is_int($value) && $value > 0 && $value <= $max) {
                    $out[$key] = $value;
                } elseif (is_string($value) && ctype_digit($value) && (int) $value > 0 && (int) $value <= $max) {
                    $out[$key] = (int) $value;
                }
            }

            return $out;
        };

        $env = $_ENV['TENDRILMESH_WORKLOAD_SANDBOX'] ?? $_SERVER['TENDRILMESH_WORKLOAD_SANDBOX'] ?? getenv('TENDRILMESH_WORKLOAD_SANDBOX');
        if (is_string($env) && $env !== '') {
            $decoded = json_decode($env, true);
            if (is_array($decoded)) {
                return $clean($decoded);
            }
        }

        $merged = [];
        $dir = rtrim($storagePath, '/').'/site-definitions';
        foreach (glob($dir.'/*.json') ?: [] as $file) {
            $def = json_decode((string) @file_get_contents($file), true);
            $map = is_array($def) ? ($def['workload_sandbox'] ?? null) : null;
            if (! is_array($map)) {
                continue;
            }
            $cleaned = $clean($map);
            foreach ($cleaned as $key => $value) {
                if ($key === 'modules' && isset($merged['modules']) && is_array($merged['modules'])) {
                    $merged['modules'] = $value + $merged['modules'];
                } else {
                    $merged[$key] = $value;
                }
            }
        }

        return $merged;
    }

    /**
     * W.6.3 replica cache policy: TENDRILMESH_RESOURCE_CACHE as a
     * JSON object ({"max_resources":N,"max_bytes":N,"allow":[...],
     * "deny":[...]}) wins; otherwise "resource_cache" objects across
     * site definitions merge — scalar caps later-win, allow/deny
     * glob lists union. Only non-negative ints and string lists are
     * kept; anything else falls back to unlimited/no-policy.
     *
     * @return array{max_resources?: int, max_bytes?: int, allow?: list<string>, deny?: list<string>}
     */
    private static function resourceCache(string $storagePath): array
    {
        $clean = static function (array $map): array {
            $out = [];
            foreach (['max_resources', 'max_bytes'] as $key) {
                $value = $map[$key] ?? null;
                if (is_int($value) && $value >= 0) {
                    $out[$key] = $value;
                } elseif (is_string($value) && ctype_digit($value)) {
                    $out[$key] = (int) $value;
                }
            }
            foreach (['allow', 'deny'] as $key) {
                $value = $map[$key] ?? null;
                if (is_array($value)) {
                    $globs = array_values(array_unique(array_filter($value, 'is_string')));
                    if ($globs !== []) {
                        $out[$key] = $globs;
                    }
                }
            }

            return $out;
        };

        $env = $_ENV['TENDRILMESH_RESOURCE_CACHE'] ?? $_SERVER['TENDRILMESH_RESOURCE_CACHE'] ?? getenv('TENDRILMESH_RESOURCE_CACHE');
        if (is_string($env) && $env !== '') {
            $decoded = json_decode($env, true);
            if (is_array($decoded)) {
                return $clean($decoded);
            }
        }

        $merged = [];
        $dir = rtrim($storagePath, '/').'/site-definitions';
        foreach (glob($dir.'/*.json') ?: [] as $file) {
            $def = json_decode((string) @file_get_contents($file), true);
            $map = is_array($def) ? ($def['resource_cache'] ?? null) : null;
            if (! is_array($map)) {
                continue;
            }
            foreach ($clean($map) as $key => $value) {
                if (in_array($key, ['allow', 'deny'], true) && isset($merged[$key]) && is_array($merged[$key])) {
                    $merged[$key] = array_values(array_unique(array_merge($merged[$key], $value)));
                } else {
                    $merged[$key] = $value;
                }
            }
        }

        return $merged;
    }

    /**
     * W.7.0 governance authorities: TENDRILMESH_GOVERNANCE_AUTHORITIES
     * as a comma-separated list of peer signing key_ids wins;
     * otherwise "governance_authorities" arrays across site
     * definitions merge. Entries are opaque key-id strings.
     *
     * @return list<string>
     */
    private static function governanceAuthorities(string $storagePath): array
    {
        $env = $_ENV['TENDRILMESH_GOVERNANCE_AUTHORITIES'] ?? $_SERVER['TENDRILMESH_GOVERNANCE_AUTHORITIES'] ?? getenv('TENDRILMESH_GOVERNANCE_AUTHORITIES');
        if (is_string($env) && $env !== '') {
            return array_values(array_unique(array_filter(array_map(
                static fn (string $s) => trim($s),
                explode(',', $env)
            ))));
        }

        $keys = [];
        $dir = rtrim($storagePath, '/').'/site-definitions';
        foreach (glob($dir.'/*.json') ?: [] as $file) {
            $def = json_decode((string) @file_get_contents($file), true);
            $list = is_array($def) ? ($def['governance_authorities'] ?? null) : null;
            if (is_array($list)) {
                foreach ($list as $keyId) {
                    if (is_string($keyId) && trim($keyId) !== '') {
                        $keys[] = trim($keyId);
                    }
                }
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * W.1.1 trusted attesters: TENDRILMESH_TRUSTED_ATTESTERS as a
     * comma-separated list of peer signing key_ids wins; otherwise
     * "trusted_attesters" arrays across site definitions merge.
     * Same resolution contract as governance_authorities.
     *
     * @return list<string>
     */
    private static function trustedAttesters(string $storagePath): array
    {
        $env = $_ENV['TENDRILMESH_TRUSTED_ATTESTERS'] ?? $_SERVER['TENDRILMESH_TRUSTED_ATTESTERS'] ?? getenv('TENDRILMESH_TRUSTED_ATTESTERS');
        if (is_string($env) && $env !== '') {
            return array_values(array_unique(array_filter(array_map(
                static fn (string $s) => trim($s),
                explode(',', $env)
            ))));
        }

        $keys = [];
        $dir = rtrim($storagePath, '/').'/site-definitions';
        foreach (glob($dir.'/*.json') ?: [] as $file) {
            $def = json_decode((string) @file_get_contents($file), true);
            $list = is_array($def) ? ($def['trusted_attesters'] ?? null) : null;
            if (is_array($list)) {
                foreach ($list as $keyId) {
                    if (is_string($keyId) && trim($keyId) !== '') {
                        $keys[] = trim($keyId);
                    }
                }
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * W.1.1 issuer attestation advertised in gossip: env JSON wins;
     * otherwise the first "issuer_attestation" object found across
     * site definitions (a single document — no merge semantics).
     *
     * @return array<string, mixed>|null
     */
    private static function issuerAttestation(string $storagePath): ?array
    {
        $env = $_ENV['TENDRILMESH_ISSUER_ATTESTATION'] ?? $_SERVER['TENDRILMESH_ISSUER_ATTESTATION'] ?? getenv('TENDRILMESH_ISSUER_ATTESTATION');
        if (is_string($env) && $env !== '') {
            $decoded = json_decode($env, true);

            return is_array($decoded) ? $decoded : null;
        }

        $dir = rtrim($storagePath, '/').'/site-definitions';
        foreach (glob($dir.'/*.json') ?: [] as $file) {
            $def = json_decode((string) @file_get_contents($file), true);
            $att = is_array($def) ? ($def['issuer_attestation'] ?? null) : null;
            if (is_array($att)) {
                return $att;
            }
        }

        return null;
    }

    /**
     * W.7.1 grant-requirement policy: TENDRILMESH_WORKLOAD_GRANTS as
     * a JSON object ({"mesh.ping":"require","*":"optional"}) wins;
     * otherwise "workload_grants" objects across site definitions
     * merge. Only 'require'/'optional' values are kept.
     *
     * @return array<string, string>
     */
    private static function workloadGrants(string $storagePath): array
    {
        $valid = static fn (string $v): bool => in_array($v, ['require', 'optional'], true);

        $env = $_ENV['TENDRILMESH_WORKLOAD_GRANTS'] ?? $_SERVER['TENDRILMESH_WORKLOAD_GRANTS'] ?? getenv('TENDRILMESH_WORKLOAD_GRANTS');
        if (is_string($env) && $env !== '') {
            $decoded = json_decode($env, true);
            if (is_array($decoded)) {
                $out = [];
                foreach ($decoded as $cap => $policy) {
                    if (is_string($cap) && is_string($policy) && $valid($policy)) {
                        $out[$cap] = $policy;
                    }
                }

                return $out;
            }
        }

        $policies = [];
        $dir = rtrim($storagePath, '/').'/site-definitions';
        foreach (glob($dir.'/*.json') ?: [] as $file) {
            $def = json_decode((string) @file_get_contents($file), true);
            $map = is_array($def) ? ($def['workload_grants'] ?? null) : null;
            if (is_array($map)) {
                foreach ($map as $cap => $policy) {
                    if (is_string($cap) && is_string($policy) && $valid($policy)) {
                        $policies[$cap] = $policy;
                    }
                }
            }
        }

        return $policies;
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

    /**
     * W.1 peer-signature requirement opt-in: any site definition in
     * storage/site-definitions carrying `"require_peer_sig": true`
     * makes this node reject gossip/mailbox envelopes that lack a
     * valid ed25519 peer_sig. Env TENDRILMESH_REQUIRE_PEER_SIG wins
     * when set (checked by the caller).
     */
    private static function requirePeerSigEnabled(string $storagePath): bool
    {
        $dir = rtrim($storagePath, '/').'/site-definitions';
        foreach (glob($dir.'/*.json') ?: [] as $file) {
            $json = (string) @file_get_contents($file);
            if (preg_match('/"require_peer_sig"\s*:\s*true/', $json) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Xylem device-peer opt-in: any site definition in
     * storage/site-definitions carrying `"device_peers": true` lets
     * this node accept peer_sig-only envelopes and sponsor device
     * mailboxes. Env TENDRILMESH_DEVICE_PEERS wins when set.
     */
    private static function devicePeersEnabled(string $storagePath): bool
    {
        $dir = rtrim($storagePath, '/').'/site-definitions';
        foreach (glob($dir.'/*.json') ?: [] as $file) {
            $json = (string) @file_get_contents($file);
            if (preg_match('/"device_peers"\s*:\s*true/', $json) === 1) {
                return true;
            }
        }

        return false;
    }
}
