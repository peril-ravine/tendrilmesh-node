<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Content;

use PDO;
use stdClass;
use TendrilMesh\Node\Db\DbFactory;
use TendrilMesh\Node\Db\SqlDialect;
use TendrilMesh\Node\Security\FieldEncryptor;

/**
 * SQLite-backed content store for the node.
 *
 * A node is provisioned by JSON site definitions, but real sites need
 * content that changes after launch — blog posts, events, tracks,
 * products, gallery pieces. This store keeps them in a local SQLite
 * database (storage/content.sqlite by default), grouped into named
 * collections that site-definition sections reference via
 * config.contentSource.
 *
 * Deliberately framework-free: plain PDO, one table, JSON payloads.
 */
final class ContentStore
{
    private PDO $db;

    private SqlDialect $dialect;

    private string $dbPath;

    /** Bump when ensureSchema() changes — see constructor. */
    private const SCHEMA_VERSION = 51;

    public function __construct(
        string $dbPath,
        private readonly ?FieldEncryptor $encryptor = null,
        private readonly int $recordRetentionYears = 10,
    ) {
        $this->dbPath = $dbPath;
        // Y.1: path-or-DSN — TENDRILMESH_DB_DSN[_CONTENT] selects a
        // server driver; bare paths keep the sqlite file contract.
        $spec = DbFactory::specFor('content', $dbPath);
        if (! DbFactory::isDsn($spec)) {
            $dir = dirname($spec);
            if (! is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
        }

        [$this->db, $this->dialect] = DbFactory::connection($spec);
        // Schema DDL below is ~1000 lines of CREATE/ALTER and this store
        // is rebuilt on every node request — gate it behind the dialect's
        // schema version so steady-state requests skip it entirely.
        // Bump SCHEMA_VERSION whenever ensureSchema() gains or changes
        // a table/column/index.
        if ($this->dialect->schemaVersion($this->db) < self::SCHEMA_VERSION) {
            $this->ensureSchema();
            $this->dialect->setSchemaVersion($this->db, self::SCHEMA_VERSION);
        }
    }

    /**
     * Y.1 dialect-routed query entry points — every SQL string passes
     * through SqlDialect::translate so canonical (SQLite-shaped)
     * statements run on sqlite/mysql/pgsql identically.
     */
    private function prepare(string $sql): \PDOStatement
    {
        return $this->db->prepare($this->dialect->translate($sql));
    }

    private function query(string $sql): \PDOStatement|false
    {
        return $this->db->query($this->dialect->translate($sql));
    }

    private function exec(string $sql): int|false
    {
        return $this->dialect->exec($this->db, $sql);
    }

    /**
     * Create/upgrade every table, index, and column. Runs once per
     * SCHEMA_VERSION bump, not per request.
     */
    private function ensureSchema(): void
    {
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS content_items (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                collection TEXT NOT NULL,
                slug TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'published',
                position INTEGER NOT NULL DEFAULT 0,
                data TEXT NOT NULL,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now')),
                UNIQUE (collection, slug)
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_content_collection ON content_items (collection, status, position)');
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS api_tokens (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                token_hash TEXT NOT NULL UNIQUE,
                user_id INTEGER,
                kind TEXT NOT NULL DEFAULT 'service',
                capability TEXT,
                subject_type TEXT,
                subject_id TEXT,
                uses INTEGER NOT NULL DEFAULT 0,
                max_uses INTEGER,
                expires_at TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                last_used_at TEXT
            )
        SQL);
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                email TEXT NOT NULL UNIQUE,
                password_hash TEXT NOT NULL,
                role TEXT NOT NULL DEFAULT 'user',
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);

        // Migrate older api_tokens tables that predate user accounts
        $columns = array_column(
            $this->dialect->tableColumns($this->db, 'api_tokens'),
            'name'
        );
        foreach ([
            'user_id' => 'INTEGER',
            'kind' => "TEXT NOT NULL DEFAULT 'service'",
            'capability' => 'TEXT',
            'subject_type' => 'TEXT',
            'subject_id' => 'TEXT',
            'uses' => 'INTEGER NOT NULL DEFAULT 0',
            'max_uses' => 'INTEGER',
            'expires_at' => 'TEXT',
        ] as $col => $type) {
            if (! in_array($col, $columns, true)) {
                $this->exec("ALTER TABLE api_tokens ADD COLUMN {$col} {$type}");
            }
        }

        $userColumns = array_column(
            $this->dialect->tableColumns($this->db, 'users'),
            'name'
        );
        if (! in_array('avatar_path', $userColumns, true)) {
            $this->exec('ALTER TABLE users ADD COLUMN avatar_path TEXT');
        }
        if (! in_array('bio', $userColumns, true)) {
            $this->exec('ALTER TABLE users ADD COLUMN bio TEXT');
        }

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS user_assets (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                name TEXT NOT NULL,
                path TEXT NOT NULL,
                asset_type TEXT NOT NULL DEFAULT 'file',
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_user_assets_user ON user_assets (user_id)');

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS request_log (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                ts TEXT NOT NULL DEFAULT (datetime('now')),
                method TEXT NOT NULL,
                path TEXT NOT NULL,
                status INTEGER NOT NULL,
                level TEXT NOT NULL DEFAULT 'INFO',
                duration_ms INTEGER NOT NULL DEFAULT 0,
                ip TEXT,
                referrer TEXT
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_request_log_ts ON request_log (ts)');

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS node_kv (
                `key` TEXT PRIMARY KEY,
                value TEXT NOT NULL
            )
        SQL);

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS peers (
                peer_id TEXT PRIMARY KEY,
                address TEXT,
                reputation_score REAL NOT NULL DEFAULT 0,
                trust_level REAL NOT NULL DEFAULT 0,
                trust_source TEXT,
                trusted_at TEXT,
                first_seen TEXT NOT NULL DEFAULT (datetime('now')),
                last_seen TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);

        // Migrate peers tables created before node-level trust existed.
        $peerColumns = array_column(
            $this->dialect->tableColumns($this->db, 'peers'),
            'name'
        );
        foreach ([
            'trust_level' => 'REAL NOT NULL DEFAULT 0',
            'trust_source' => 'TEXT',
            'trusted_at' => 'TEXT',
            'caps' => 'TEXT',
            'stale' => 'INTEGER NOT NULL DEFAULT 0',
        ] as $col => $type) {
            if (! in_array($col, $peerColumns, true)) {
                $this->exec("ALTER TABLE peers ADD COLUMN {$col} {$type}");
            }
        }

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS section_contents (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                page_slug TEXT NOT NULL,
                section_id TEXT NOT NULL,
                type TEXT NOT NULL DEFAULT 'text',
                data TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'published',
                share_scope TEXT NOT NULL DEFAULT 'public',
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_section_contents_page ON section_contents (page_slug, section_id, status)');

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS website_requests (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                token TEXT NOT NULL UNIQUE,
                contact_name TEXT NOT NULL,
                contact_email TEXT NOT NULL,
                business_name TEXT NOT NULL,
                website_type TEXT NOT NULL DEFAULT 'single',
                requested_config TEXT NOT NULL DEFAULT '{}',
                domain TEXT,
                status TEXT NOT NULL DEFAULT 'pending',
                notes TEXT,
                reviewed_by INTEGER,
                reviewed_at TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_website_requests_status ON website_requests (status, id)');

        if (! in_array('reputation_score', $userColumns, true)) {
            $this->exec('ALTER TABLE users ADD COLUMN reputation_score REAL NOT NULL DEFAULT 0');
        }
        if (! in_array('last_activity', $userColumns, true)) {
            $this->exec('ALTER TABLE users ADD COLUMN last_activity TEXT');
        }
        if (! in_array('preferences', $userColumns, true)) {
            $this->exec('ALTER TABLE users ADD COLUMN preferences TEXT');
        }
        if (! in_array('parent_id', $userColumns, true)) {
            $this->exec('ALTER TABLE users ADD COLUMN parent_id INTEGER');
        }
        if (! in_array('org_tier', $userColumns, true)) {
            $this->exec('ALTER TABLE users ADD COLUMN org_tier INTEGER NOT NULL DEFAULT 100');
        }

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS user_permissions (
                user_id INTEGER NOT NULL,
                permission TEXT NOT NULL,
                granted_by INTEGER,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                PRIMARY KEY (user_id, permission)
            )
        SQL);

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS user_badges (
                user_id INTEGER NOT NULL,
                badge TEXT NOT NULL,
                granted_by INTEGER,
                expires_at TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                PRIMARY KEY (user_id, badge)
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_user_badges_badge ON user_badges (badge)');

        // H.3 primitive 4 — generic state-machine workflows. Definitions
        // are JSON pipelines; instances carry subject + mutable data;
        // transitions are the immutable audit trail.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS workflows (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                key TEXT NOT NULL UNIQUE,
                name TEXT NOT NULL,
                definition TEXT NOT NULL,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS workflow_instances (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                workflow_id INTEGER NOT NULL,
                subject_type TEXT NOT NULL DEFAULT 'generic',
                subject_id TEXT,
                current_stage TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'active',
                data TEXT NOT NULL DEFAULT '{}',
                stage_entered_at TEXT NOT NULL DEFAULT (datetime('now')),
                created_by INTEGER,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_wf_instances_subject ON workflow_instances (subject_type, subject_id)');
        $this->exec('CREATE INDEX IF NOT EXISTS idx_wf_instances_status ON workflow_instances (status, current_stage)');
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS workflow_transitions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                instance_id INTEGER NOT NULL,
                from_stage TEXT,
                to_stage TEXT NOT NULL,
                actor_id INTEGER,
                note TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_wf_transitions_instance ON workflow_transitions (instance_id, id)');
        // Temporal FSM: track when the instance entered its current
        // stage so timeout sweeps can fire automatic transitions.
        $wfCols = array_column(
            $this->dialect->tableColumns($this->db, 'workflow_instances'),
            'name'
        );
        if (! in_array('stage_entered_at', $wfCols, true)) {
            $this->exec("ALTER TABLE workflow_instances ADD COLUMN stage_entered_at TEXT NOT NULL DEFAULT ''");
            $this->exec("UPDATE workflow_instances SET stage_entered_at = updated_at WHERE stage_entered_at = ''");
        }

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS reputation_history (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                score_change REAL NOT NULL,
                previous_score REAL NOT NULL,
                new_score REAL NOT NULL,
                reason TEXT NOT NULL,
                changed_by TEXT,
                metadata TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_reputation_history_user ON reputation_history (user_id, id DESC)');

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS trust_relationships (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                peer1_id INTEGER NOT NULL,
                peer2_id INTEGER NOT NULL,
                trust_level REAL NOT NULL DEFAULT 0,
                status TEXT NOT NULL DEFAULT 'active',
                signature TEXT NOT NULL,
                established_at TEXT NOT NULL DEFAULT (datetime('now')),
                last_verified TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now')),
                UNIQUE (peer1_id, peer2_id)
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_trust_relationships_peer ON trust_relationships (peer1_id, peer2_id)');

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS dc_resources (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                owner_id INTEGER,
                name TEXT NOT NULL,
                type TEXT NOT NULL DEFAULT 'file',
                category TEXT,
                description TEXT,
                license TEXT,
                permission_level TEXT NOT NULL DEFAULT 'public',
                tags TEXT NOT NULL DEFAULT '[]',
                rating_avg REAL NOT NULL DEFAULT 0,
                rating_count INTEGER NOT NULL DEFAULT 0,
                downloads INTEGER NOT NULL DEFAULT 0,
                file_path TEXT,
                original_name TEXT,
                file_size INTEGER,
                mime TEXT,
                status TEXT NOT NULL DEFAULT 'published',
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_dc_resources_type ON dc_resources (type, status)');

        // Structured dataset payloads (P3): JSON {"columns":[...],"rows":[...]}
        // for type='dataset' resources; also carries proposal patches.
        $dcCols = array_column(
            $this->dialect->tableColumns($this->db, 'dc_resources'),
            'name'
        );
        if (! in_array('payload', $dcCols, true)) {
            $this->exec('ALTER TABLE dc_resources ADD COLUMN payload TEXT');
        }
        // Content-addressed attestation (X.5): sha256 over the canonical
        // resource content so downstream copies are tamper-evident.
        if (! in_array('content_hash', $dcCols, true)) {
            $this->exec('ALTER TABLE dc_resources ADD COLUMN content_hash TEXT');
        }

        // Pull-request style edit proposals (P3): community members
        // propose metadata/dataset changes; owner or admin merges.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS dc_proposals (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                resource_id INTEGER NOT NULL,
                proposer_id INTEGER,
                kind TEXT NOT NULL DEFAULT 'metadata',
                payload TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'open',
                reviewer_id INTEGER,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                resolved_at TEXT
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_dc_proposals_resource ON dc_proposals (resource_id, status)');

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS dc_ratings (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                resource_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                rating INTEGER NOT NULL,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                UNIQUE (resource_id, user_id)
            )
        SQL);

        // Commons groups: named collections resources can be filed
        // under. Groups may be declared per-site in the site
        // definition (site.commons.groups) or created via the API.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS dc_groups (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                slug TEXT NOT NULL UNIQUE,
                name TEXT NOT NULL,
                description TEXT,
                created_by INTEGER,
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS dc_group_members (
                group_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                joined_at TEXT NOT NULL DEFAULT (datetime('now')),
                UNIQUE (group_id, user_id)
            )
        SQL);
        $dcGroupCols = array_column(
            $this->dialect->tableColumns($this->db, 'dc_groups'),
            'name'
        );
        if (! in_array('org_id', $dcGroupCols, true)) {
            // Workstream O: link a commons group to its organization so
            // org-owned resources ride the existing permission model.
            $this->exec('ALTER TABLE dc_groups ADD COLUMN org_id INTEGER');
        }
        $dcCols = array_column(
            $this->dialect->tableColumns($this->db, 'dc_resources'),
            'name'
        );
        if (! in_array('group_slug', $dcCols, true)) {
            $this->exec('ALTER TABLE dc_resources ADD COLUMN group_slug TEXT');
        }
        $this->exec('CREATE INDEX IF NOT EXISTS idx_dc_resources_group ON dc_resources (group_slug, status)');

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS messages (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                email TEXT NOT NULL,
                subject TEXT,
                body TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'new',
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS newsletter_subscribers (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                email TEXT NOT NULL UNIQUE,
                name TEXT,
                source TEXT NOT NULL DEFAULT 'site',
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS analytics_events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                event_type TEXT NOT NULL,
                session_id TEXT,
                page_slug TEXT,
                referrer TEXT,
                metadata TEXT,
                ip TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS mesh_telemetry_events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                event_type TEXT NOT NULL,
                occurred_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_mesh_telemetry_time ON mesh_telemetry_events (occurred_at, event_type)');

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS fans (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                email TEXT NOT NULL UNIQUE,
                city TEXT,
                phone TEXT,
                is_subscribed INTEGER NOT NULL DEFAULT 1,
                join_date TEXT NOT NULL DEFAULT (datetime('now')),
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS comments (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                collection TEXT NOT NULL,
                slug TEXT NOT NULL,
                author_name TEXT NOT NULL,
                author_email TEXT,
                user_id INTEGER,
                body TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'pending',
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_comments_target ON comments (collection, slug, status)');

        // Fan groups: named communities of fans with optional dynamic-
        // membership criteria (ported from PerilRavine FanGroup).
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS fan_groups (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                slug TEXT NOT NULL UNIQUE,
                description TEXT,
                criteria TEXT,
                status TEXT NOT NULL DEFAULT 'active',
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_fan_groups_status ON fan_groups (status)');

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS fan_group_members (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                fan_group_id INTEGER NOT NULL,
                fan_id INTEGER NOT NULL,
                joined_at TEXT NOT NULL DEFAULT (datetime('now')),
                UNIQUE(fan_group_id, fan_id)
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_fgm_fan ON fan_group_members (fan_id)');

        // Music: songs stay in content_items; these tables add the
        // PerilRavine SongTrack / project milestone / song-project link
        // structure on top (references are content slugs, not FKs, so
        // static site-definition content works too).
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS song_tracks (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                song_slug TEXT NOT NULL,
                track_type TEXT NOT NULL DEFAULT 'master',
                title TEXT,
                file_path TEXT NOT NULL,
                duration INTEGER,
                bpm INTEGER,
                musical_key TEXT,
                time_signature TEXT,
                sample_rate INTEGER,
                bit_depth INTEGER,
                waveform_data TEXT,
                position INTEGER NOT NULL DEFAULT 0,
                status TEXT NOT NULL DEFAULT 'active',
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_song_tracks_song ON song_tracks (song_slug, status)');

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS milestones (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                project_slug TEXT NOT NULL,
                title TEXT NOT NULL,
                description TEXT,
                due_date TEXT,
                status TEXT NOT NULL DEFAULT 'pending',
                position INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_milestones_project ON milestones (project_slug, status)');

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS song_projects (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                song_slug TEXT NOT NULL,
                project_slug TEXT NOT NULL,
                role TEXT,
                sort_order INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                UNIQUE(song_slug, project_slug)
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_song_projects_project ON song_projects (project_slug)');

        // Booking & scheduling — generic appointment engine (providers,
        // services, availability blocks, appointments, intake forms).
        // Reusable by any node that needs bookable time (clinics, studios,
        // consultants). All timestamps stored UTC; provider timezone lives
        // on the provider row.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS booking_providers (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER,
                name TEXT NOT NULL,
                timezone TEXT NOT NULL DEFAULT 'America/Vancouver',
                active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_booking_providers_user ON booking_providers (user_id)');

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS booking_services (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                provider_id INTEGER NOT NULL,
                name TEXT NOT NULL,
                description TEXT,
                duration_min INTEGER NOT NULL DEFAULT 60,
                reset_min INTEGER NOT NULL DEFAULT 0,
                notes_min INTEGER NOT NULL DEFAULT 0,
                price_cents INTEGER,
                color TEXT,
                active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_booking_services_provider ON booking_services (provider_id, active)');

        // Availability rules. kind 'open' = bookable time, 'off' = blocked.
        // Recurring rules set weekday (0=Sun..6=Sat) with date NULL;
        // one-off rules set date (YYYY-MM-DD) with weekday NULL.
        // start_min/end_min are minutes since midnight in the provider's
        // timezone. service_id NULL means the block accepts any service.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS booking_blocks (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                provider_id INTEGER NOT NULL,
                kind TEXT NOT NULL DEFAULT 'open',
                service_id INTEGER,
                service_ids TEXT,
                weekday INTEGER,
                date TEXT,
                start_min INTEGER NOT NULL,
                end_min INTEGER NOT NULL,
                active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_booking_blocks_provider ON booking_blocks (provider_id, active)');

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS booking_appointments (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                provider_id INTEGER NOT NULL,
                client_user_id INTEGER,
                service_id INTEGER,
                starts_at TEXT NOT NULL,
                ends_at TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'booked',
                price_cents INTEGER,
                manage_token TEXT,
                intake_status TEXT NOT NULL DEFAULT 'none',
                notes TEXT,
                guest_name TEXT,
                guest_email TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_booking_appts_provider ON booking_appointments (provider_id, starts_at)');
        $this->exec('CREATE INDEX IF NOT EXISTS idx_booking_appts_client ON booking_appointments (client_user_id, starts_at)');
        $this->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_booking_appts_token ON booking_appointments (manage_token)');

        // Guest bookings: client_user_id became nullable and guest
        // identity columns were added — rebuild pre-guest tables.
        $apptColumns = array_column(
            $this->dialect->tableColumns($this->db, 'booking_appointments'),
            'name'
        );
        if (! in_array('guest_email', $apptColumns, true)) {
            $this->exec(<<<'SQL'
                CREATE TABLE booking_appointments__new (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    provider_id INTEGER NOT NULL,
                    client_user_id INTEGER,
                    service_id INTEGER,
                    starts_at TEXT NOT NULL,
                    ends_at TEXT NOT NULL,
                    status TEXT NOT NULL DEFAULT 'booked',
                    price_cents INTEGER,
                    manage_token TEXT,
                    intake_status TEXT NOT NULL DEFAULT 'none',
                    notes TEXT,
                    guest_name TEXT,
                    guest_email TEXT,
                    created_at TEXT NOT NULL DEFAULT (datetime('now')),
                    updated_at TEXT NOT NULL DEFAULT (datetime('now'))
                )
            SQL);
            $this->exec(
                'INSERT INTO booking_appointments__new
                 (id, provider_id, client_user_id, service_id, starts_at, ends_at,
                  status, price_cents, manage_token, intake_status, notes,
                  created_at, updated_at)
                 SELECT id, provider_id, client_user_id, service_id, starts_at, ends_at,
                        status, price_cents, manage_token, intake_status, notes,
                        created_at, updated_at
                 FROM booking_appointments'
            );
            $this->exec('DROP TABLE booking_appointments');
            $this->exec('ALTER TABLE booking_appointments__new RENAME TO booking_appointments');
            $this->exec('CREATE INDEX IF NOT EXISTS idx_booking_appts_provider ON booking_appointments (provider_id, starts_at)');
            $this->exec('CREATE INDEX IF NOT EXISTS idx_booking_appts_client ON booking_appointments (client_user_id, starts_at)');
            $this->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_booking_appts_token ON booking_appointments (manage_token)');
        }

        // Serialized asset scheduling (P5): bookable resources
        // (equipment, rooms, vehicles) with per-asset buffer padding,
        // plus staff shift rosters. A booking holds an asset for
        // [starts_at, ends_at]; conflicts are checked against
        // buffer-padded windows so back-to-back jobs can't collide.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS schedule_assets (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                key TEXT NOT NULL UNIQUE,
                name TEXT NOT NULL,
                kind TEXT NOT NULL DEFAULT 'equipment',
                buffer_min INTEGER NOT NULL DEFAULT 0,
                capacity INTEGER NOT NULL DEFAULT 1,
                meta TEXT,
                active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS schedule_bookings (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                asset_id INTEGER NOT NULL,
                starts_at TEXT NOT NULL,
                ends_at TEXT NOT NULL,
                holder_user_id INTEGER,
                holder_label TEXT,
                ref_type TEXT,
                ref_id TEXT,
                status TEXT NOT NULL DEFAULT 'confirmed',
                note TEXT,
                created_by INTEGER,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_schedule_bookings_asset ON schedule_bookings (asset_id, starts_at)');
        $this->exec('CREATE INDEX IF NOT EXISTS idx_schedule_bookings_holder ON schedule_bookings (holder_user_id, starts_at)');
        // Multi-asset group bookings (constraint scheduling: e.g. dental
        // triple-lock room+provider+equipment). A group atomically holds
        // one booking per asset for the same window.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS booking_groups (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                note TEXT,
                created_by INTEGER,
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $cols = array_column(
            $this->dialect->tableColumns($this->db, 'schedule_bookings'),
            'name'
        );
        if (! in_array('group_id', $cols, true)) {
            $this->exec('ALTER TABLE schedule_bookings ADD COLUMN group_id INTEGER');
        }
        $this->exec('CREATE INDEX IF NOT EXISTS idx_schedule_bookings_group ON schedule_bookings (group_id)');

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS schedule_shifts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER,
                label TEXT,
                role TEXT,
                starts_at TEXT NOT NULL,
                ends_at TEXT NOT NULL,
                note TEXT,
                active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_schedule_shifts_range ON schedule_shifts (starts_at, ends_at)');

        // Atomic first-come-first-served claims (P7): one active claim
        // per (resource_type, resource_id); expired claims are ignored.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS claims (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                resource_type TEXT NOT NULL,
                resource_id TEXT NOT NULL,
                claimant_user_id INTEGER NOT NULL,
                claimant_label TEXT,
                status TEXT NOT NULL DEFAULT 'active',
                claimed_at TEXT NOT NULL DEFAULT (datetime('now')),
                expires_at TEXT,
                released_at TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_claims_resource ON claims (resource_type, resource_id) WHERE status = \'active\'');
        $this->exec('CREATE INDEX IF NOT EXISTS idx_claims_claimant ON claims (claimant_user_id, status)');

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS booking_intake_forms (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                client_user_id INTEGER NOT NULL,
                appointment_id INTEGER,
                status TEXT NOT NULL DEFAULT 'draft',
                payload TEXT,
                submitted_at TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now')),
                UNIQUE(client_user_id)
            )
        SQL);

        // Practitioner↔client documents (intake scans, home-care sheets,
        // shared resources). Files live on disk under documentsDir(); this
        // table holds metadata only. client_user_id NULL = practice-wide.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS booking_documents (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                provider_id INTEGER NOT NULL,
                client_user_id INTEGER,
                title TEXT NOT NULL,
                filename TEXT NOT NULL,
                mime TEXT NOT NULL,
                size_bytes INTEGER NOT NULL DEFAULT 0,
                storage_path TEXT NOT NULL,
                shared_with_client INTEGER NOT NULL DEFAULT 0,
                uploaded_by INTEGER,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_booking_docs_provider ON booking_documents (provider_id, client_user_id)');

        // Treatment notes — practitioner-authored session records linked to
        // a client and optionally an appointment. visibility='practitioner'
        // is the default; 'client_summary' opts the note into the client
        // portal. Dedicated table (not a content collection) per the
        // health-record hardening plan.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS treatment_notes (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                provider_id INTEGER NOT NULL,
                client_user_id INTEGER NOT NULL,
                appointment_id INTEGER,
                author_user_id INTEGER,
                body TEXT NOT NULL,
                visibility TEXT NOT NULL DEFAULT 'practitioner',
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_treatment_notes_client ON treatment_notes (provider_id, client_user_id)');
        $this->exec('CREATE INDEX IF NOT EXISTS idx_treatment_notes_appointment ON treatment_notes (appointment_id)');

        // Append-only revision history for treatment notes — every body
        // version is preserved (encrypted like the live row).
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS treatment_note_revisions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                note_id INTEGER NOT NULL,
                revision_no INTEGER NOT NULL,
                body TEXT NOT NULL,
                visibility TEXT NOT NULL,
                appointment_id INTEGER,
                author_user_id INTEGER,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                UNIQUE(note_id, revision_no)
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_note_revisions_note ON treatment_note_revisions (note_id)');

        // Health-record audit log — append-only record of who viewed or
        // modified sensitive data. detail holds metadata only (field
        // names, counts), never record content.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS health_audit_log (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                actor_user_id INTEGER,
                actor_role TEXT,
                action TEXT NOT NULL,
                record_type TEXT NOT NULL,
                record_id INTEGER,
                client_user_id INTEGER,
                provider_id INTEGER,
                detail TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_audit_client ON health_audit_log (client_user_id, created_at)');
        $this->exec('CREATE INDEX IF NOT EXISTS idx_audit_record ON health_audit_log (record_type, record_id)');

        // Retention + policy versioning (added after initial rollout —
        // idempotent ALTERs for existing databases).
        foreach ([
            'treatment_notes' => ['retention_until' => 'TEXT'],
            'treatment_note_revisions' => ['retention_until' => 'TEXT'],
            'booking_intake_forms' => ['retention_until' => 'TEXT', 'policy_version' => 'TEXT'],
            'booking_documents' => ['retention_until' => 'TEXT'],
            'booking_appointments' => ['policy_version' => 'TEXT', 'policy_acknowledged_at' => 'TEXT', 'idempotency_key' => 'TEXT', 'reminder_sent_at' => 'TEXT'],
            'booking_blocks' => ['service_ids' => 'TEXT'],
            'booking_services' => [
                'reset_min' => 'INTEGER NOT NULL DEFAULT 0',
                'notes_min' => 'INTEGER NOT NULL DEFAULT 0',
            ],
        ] as $table => $cols) {
            $existing = array_column(
                $this->dialect->tableColumns($this->db, $table),
                'name'
            );
            foreach ($cols as $col => $type) {
                if (! in_array($col, $existing, true)) {
                    $this->exec("ALTER TABLE {$table} ADD COLUMN {$col} {$type}");
                }
            }
        }

        // Messaging & notifications — ported from PerilRavine's
        // conversations/messages/participants + notifications tables.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS conversations (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                subject TEXT,
                type TEXT NOT NULL DEFAULT 'direct',
                created_by INTEGER NOT NULL,
                status TEXT NOT NULL DEFAULT 'active',
                last_message_at TEXT,
                tags TEXT,
                archived_at TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_conversations_status ON conversations (status, type)');
        // O.1 org channels: a conversation bound to an org slug —
        // roster membership syncs participants (OrgsApi owns the
        // lifecycle; type='org' rows are never E2EE).
        $convCols = array_column(
            $this->dialect->tableColumns($this->db, 'conversations'),
            'name'
        );
        if (! in_array('org_slug', $convCols, true)) {
            $this->exec('ALTER TABLE conversations ADD COLUMN org_slug TEXT');
        }
        $this->exec('CREATE INDEX IF NOT EXISTS idx_conversations_org ON conversations (org_slug)');

        // NOTE: named conversation_messages — `messages` is already the
        // contact-form inbox table.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS conversation_messages (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                conversation_id INTEGER NOT NULL,
                sender_id INTEGER NOT NULL,
                body TEXT,
                message_type TEXT NOT NULL DEFAULT 'text',
                media_id INTEGER,
                read_at TEXT,
                pinned_at TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_conv_messages ON conversation_messages (conversation_id, id)');

        // Chat upgrades: replies, media attachments, polls.
        $msgColumns = array_column(
            $this->dialect->tableColumns($this->db, 'conversation_messages'),
            'name'
        );
        foreach ([
            'reply_to_id' => 'INTEGER',
            'attachment_url' => 'TEXT',
            'attachment_type' => 'TEXT',
        ] as $col => $type) {
            if (! in_array($col, $msgColumns, true)) {
                $this->exec("ALTER TABLE conversation_messages ADD COLUMN {$col} {$type}");
            }
        }

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS message_poll_options (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                message_id INTEGER NOT NULL,
                label TEXT NOT NULL,
                position INTEGER NOT NULL DEFAULT 0
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_poll_opts_msg ON message_poll_options (message_id)');

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS message_poll_votes (
                message_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                option_id INTEGER NOT NULL,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                PRIMARY KEY (message_id, user_id)
            )
        SQL);

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS message_reactions (
                message_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                emoji TEXT NOT NULL,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                PRIMARY KEY (message_id, user_id, emoji)
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_msg_reactions_msg ON message_reactions (message_id)');

        // E2EE: per-device X25519 identity public keys and per-device
        // wrapped conversation keys. The node stores ONLY public keys
        // and wrapped blobs — conversation keys never touch the server.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS user_e2ee_keys (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                device_id TEXT NOT NULL,
                public_key TEXT NOT NULL,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                last_seen_at TEXT,
                UNIQUE(user_id, device_id)
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_e2ee_keys_user ON user_e2ee_keys (user_id)');

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS conversation_key_envelopes (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                conversation_id INTEGER NOT NULL,
                target_user_id INTEGER NOT NULL,
                target_device_id TEXT NOT NULL,
                wrapped_by_user_id INTEGER NOT NULL,
                wrapped_by_device_id TEXT,
                wrapped_key TEXT NOT NULL,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                epoch INTEGER NOT NULL DEFAULT 0,
                UNIQUE(conversation_id, target_user_id, target_device_id, epoch)
            )
        SQL);
        // v41→v42: existing tables lack `epoch` and have a 3-column UNIQUE
        // that can't hold multiple key epochs — rebuild preserving rows.
        $envCols = array_column(
            $this->dialect->tableColumns($this->db, 'conversation_key_envelopes'),
            'name'
        );
        if ($envCols !== [] && ! in_array('epoch', $envCols, true)) {
            $this->exec('ALTER TABLE conversation_key_envelopes RENAME TO conversation_key_envelopes_v41');
            $this->exec(<<<'SQL'
                CREATE TABLE conversation_key_envelopes (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    conversation_id INTEGER NOT NULL,
                    target_user_id INTEGER NOT NULL,
                    target_device_id TEXT NOT NULL,
                    wrapped_by_user_id INTEGER NOT NULL,
                    wrapped_by_device_id TEXT,
                    wrapped_key TEXT NOT NULL,
                    created_at TEXT NOT NULL DEFAULT (datetime('now')),
                    epoch INTEGER NOT NULL DEFAULT 0,
                    UNIQUE(conversation_id, target_user_id, target_device_id, epoch)
                )
            SQL);
            $this->exec(
                'INSERT INTO conversation_key_envelopes
                    (conversation_id, target_user_id, target_device_id,
                     wrapped_by_user_id, wrapped_by_device_id, wrapped_key,
                     created_at, epoch)
                 SELECT conversation_id, target_user_id, target_device_id,
                     wrapped_by_user_id, wrapped_by_device_id, wrapped_key,
                     created_at, 0
                 FROM conversation_key_envelopes_v41'
            );
            $this->exec('DROP TABLE conversation_key_envelopes_v41');
        }
        $this->exec('CREATE INDEX IF NOT EXISTS idx_conv_env ON conversation_key_envelopes (conversation_id, target_user_id)');

        // conversations.e2ee flag — added via ALTER for existing DBs.
        $convColumns = array_column(
            $this->dialect->tableColumns($this->db, 'conversations'),
            'name'
        );
        if (! in_array('e2ee', $convColumns, true)) {
            $this->exec('ALTER TABLE conversations ADD COLUMN e2ee INTEGER NOT NULL DEFAULT 0');
        }

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS conversation_participants (
                conversation_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                joined_at TEXT NOT NULL DEFAULT (datetime('now')),
                last_read_at TEXT,
                PRIMARY KEY (conversation_id, user_id)
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_cp_user ON conversation_participants (user_id)');

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS notifications (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                type TEXT NOT NULL,
                data TEXT,
                read_at TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_notifications_user ON notifications (user_id, read_at)');

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS notification_preferences (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL UNIQUE,
                in_app_enabled INTEGER NOT NULL DEFAULT 1,
                email_enabled INTEGER NOT NULL DEFAULT 1,
                push_enabled INTEGER NOT NULL DEFAULT 0,
                comments_enabled INTEGER NOT NULL DEFAULT 1,
                contacts_enabled INTEGER NOT NULL DEFAULT 1,
                messages_enabled INTEGER NOT NULL DEFAULT 1,
                booking_enabled INTEGER NOT NULL DEFAULT 1,
                booking_reminders_enabled INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $prefCols = array_column(
            $this->dialect->tableColumns($this->db, 'notification_preferences'),
            'name'
        );
        if (! in_array('booking_enabled', $prefCols, true)) {
            $this->exec('ALTER TABLE notification_preferences ADD COLUMN booking_enabled INTEGER NOT NULL DEFAULT 1');
        }
        if (! in_array('booking_reminders_enabled', $prefCols, true)) {
            $this->exec('ALTER TABLE notification_preferences ADD COLUMN booking_reminders_enabled INTEGER NOT NULL DEFAULT 1');
        }

        // Commerce (light model): no payment processing — sales and
        // donations are recorded locally and settled via external
        // checkout links (bandcamp/cdbaby/paypal/etc.). Ported from
        // PerilRavine's merch_sales/donations/payment_settings.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS merch_sales (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                merch_slug TEXT NOT NULL,
                quantity INTEGER NOT NULL DEFAULT 1,
                total REAL NOT NULL DEFAULT 0,
                tax_amount REAL,
                platform TEXT,
                external_order_id TEXT,
                customer_info TEXT,
                status TEXT NOT NULL DEFAULT 'pending',
                fulfillment_status TEXT NOT NULL DEFAULT 'unfulfilled',
                shipping_tracking TEXT,
                sale_date TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_merch_sales_slug ON merch_sales (merch_slug)');
        $this->exec('CREATE INDEX IF NOT EXISTS idx_merch_sales_status ON merch_sales (status, fulfillment_status)');

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS donations (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                amount REAL NOT NULL,
                donor_info TEXT,
                message TEXT,
                payment_method TEXT,
                transaction_id TEXT,
                status TEXT NOT NULL DEFAULT 'pending',
                acknowledged INTEGER NOT NULL DEFAULT 0,
                acknowledged_at TEXT,
                donation_date TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_donations_status ON donations (status, acknowledged)');

        // Commerce ledger (P6): catalog + price books, carts → orders,
        // payments with escrow/split states, payouts, subscriptions,
        // auctions with anti-sniping, milestone billing.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS price_books (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL UNIQUE,
                rules TEXT,
                active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS catalog_items (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                sku TEXT NOT NULL UNIQUE,
                name TEXT NOT NULL,
                description TEXT,
                kind TEXT NOT NULL DEFAULT 'good',
                price_cents INTEGER NOT NULL DEFAULT 0,
                compare_at_cents INTEGER,
                currency TEXT NOT NULL DEFAULT 'CAD',
                price_book_id INTEGER,
                vendor_id INTEGER,
                stock INTEGER,
                kind_meta TEXT,
                active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_catalog_items_kind ON catalog_items (kind, active)');
        $this->exec('CREATE INDEX IF NOT EXISTS idx_catalog_items_vendor ON catalog_items (vendor_id)');

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS carts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                session_key TEXT NOT NULL,
                user_id INTEGER,
                status TEXT NOT NULL DEFAULT 'open',
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now')),
                UNIQUE(session_key)
            )
        SQL);

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS cart_items (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                cart_id INTEGER NOT NULL,
                catalog_item_id INTEGER NOT NULL,
                qty INTEGER NOT NULL DEFAULT 1,
                unit_price_cents INTEGER NOT NULL,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                UNIQUE(cart_id, catalog_item_id)
            )
        SQL);

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS orders (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                order_number TEXT NOT NULL UNIQUE,
                user_id INTEGER,
                guest_email TEXT,
                status TEXT NOT NULL DEFAULT 'pending',
                payment_terms TEXT NOT NULL DEFAULT 'prepaid',
                po_number TEXT,
                subtotal_cents INTEGER NOT NULL DEFAULT 0,
                tax_cents INTEGER NOT NULL DEFAULT 0,
                shipping_cents INTEGER NOT NULL DEFAULT 0,
                total_cents INTEGER NOT NULL DEFAULT 0,
                currency TEXT NOT NULL DEFAULT 'CAD',
                meta TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_orders_user ON orders (user_id, status)');
        $this->exec('CREATE INDEX IF NOT EXISTS idx_orders_status ON orders (status)');

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS order_items (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                order_id INTEGER NOT NULL,
                catalog_item_id INTEGER,
                description TEXT,
                qty INTEGER NOT NULL DEFAULT 1,
                unit_price_cents INTEGER NOT NULL,
                vendor_id INTEGER
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_order_items_order ON order_items (order_id)');

        // Payments ledger: status pending → authorized → captured,
        // or held_escrow → released → payout. payee enables split
        // ledgers across vendors; milestone labels support 40/40/20.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS payments (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                order_id INTEGER NOT NULL,
                milestone TEXT,
                amount_cents INTEGER NOT NULL,
                currency TEXT NOT NULL DEFAULT 'CAD',
                method TEXT,
                status TEXT NOT NULL DEFAULT 'pending',
                payee TEXT,
                escrow_until TEXT,
                reference TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_payments_order ON payments (order_id, status)');
        $this->exec('CREATE INDEX IF NOT EXISTS idx_payments_status ON payments (status)');

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS payouts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                payee TEXT NOT NULL,
                amount_cents INTEGER NOT NULL,
                currency TEXT NOT NULL DEFAULT 'CAD',
                status TEXT NOT NULL DEFAULT 'pending',
                source_payment_id INTEGER,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                paid_at TEXT
            )
        SQL);

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS subscriptions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                catalog_item_id INTEGER NOT NULL,
                status TEXT NOT NULL DEFAULT 'active',
                current_period_start TEXT,
                current_period_end TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now')),
                UNIQUE(user_id, catalog_item_id)
            )
        SQL);

        // Auctions: status open → closed → settled. Anti-sniping:
        // bids inside the last `extend_window_sec` push ends_at out.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS auctions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                catalog_item_id INTEGER NOT NULL,
                title TEXT NOT NULL,
                starts_at TEXT NOT NULL,
                ends_at TEXT NOT NULL,
                min_increment_cents INTEGER NOT NULL DEFAULT 100,
                start_price_cents INTEGER NOT NULL DEFAULT 0,
                extend_window_sec INTEGER NOT NULL DEFAULT 300,
                status TEXT NOT NULL DEFAULT 'scheduled',
                winner_user_id INTEGER,
                winning_bid_id INTEGER,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_auctions_status ON auctions (status, ends_at)');

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS auction_bids (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                auction_id INTEGER NOT NULL,
                bidder_user_id INTEGER,
                bidder_label TEXT,
                amount_cents INTEGER NOT NULL,
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_auction_bids_auction ON auction_bids (auction_id, amount_cents)');

        // Governance ballots (P9): proposals with options, one vote per
        // user (revocable), quorum-gated close with plurality winner.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS ballots (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                title TEXT NOT NULL,
                description TEXT,
                options TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'open',
                closes_at TEXT,
                quorum INTEGER NOT NULL DEFAULT 0,
                required_permission TEXT,
                results TEXT,
                created_by INTEGER,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                closed_at TEXT
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_ballots_status ON ballots (status, closes_at)');

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS ballot_votes (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                ballot_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                option_key TEXT NOT NULL,
                weight INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                UNIQUE(ballot_id, user_id)
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_ballot_votes_ballot ON ballot_votes (ballot_id, option_key)');

        // Blind rubric scorecards (P9 depth): reviewers score opaque
        // submission refs against weighted criteria; identities stay
        // hidden until close.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS scorecards (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                title TEXT NOT NULL,
                description TEXT,
                criteria TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'open',
                closes_at TEXT,
                results TEXT,
                created_by INTEGER,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                closed_at TEXT
            )
        SQL);

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS scorecard_entries (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                scorecard_id INTEGER NOT NULL,
                submission_ref TEXT NOT NULL,
                reviewer_id INTEGER NOT NULL,
                scores TEXT NOT NULL,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                UNIQUE(scorecard_id, submission_ref, reviewer_id)
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_scorecard_entries_card ON scorecard_entries (scorecard_id, submission_ref)');

        // Proxy voting (P9 depth): member delegates their ballot vote
        // to another member; the proxy's single ballot vote carries
        // aggregated weight.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS proxy_delegations (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                ballot_id INTEGER NOT NULL,
                delegator_id INTEGER NOT NULL,
                proxy_id INTEGER NOT NULL,
                active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                UNIQUE(ballot_id, delegator_id)
            )
        SQL);

        // Privacy vault (P10): field-encrypted records for any PII kind
        // (income docs, case files), immutable access log, retention
        // expiry, and expiring share links.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS vault_items (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                owner_id INTEGER NOT NULL,
                kind TEXT NOT NULL DEFAULT 'document',
                label TEXT,
                fields TEXT NOT NULL,
                retention_days INTEGER,
                expires_at TEXT,
                status TEXT NOT NULL DEFAULT 'active',
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_vault_items_owner ON vault_items (owner_id, status)');
        // Attribute-level restriction (X.4): JSON list of field names
        // masked unless the reader holds vault.reveal permission.
        $vaultCols = array_column(
            $this->dialect->tableColumns($this->db, 'vault_items'),
            'name'
        );
        if (! in_array('restricted_fields', $vaultCols, true)) {
            $this->exec('ALTER TABLE vault_items ADD COLUMN restricted_fields TEXT');
        }

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS vault_access_log (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                item_id INTEGER NOT NULL,
                actor_user_id INTEGER,
                actor_label TEXT,
                action TEXT NOT NULL,
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_vault_log_item ON vault_access_log (item_id, id)');

        // Rich media (P11): media assets + timestamped review markers.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS media_assets (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                owner_id INTEGER,
                title TEXT NOT NULL,
                kind TEXT NOT NULL DEFAULT 'video',
                path TEXT NOT NULL,
                mime TEXT,
                size_bytes INTEGER,
                duration_sec INTEGER,
                meta TEXT,
                status TEXT NOT NULL DEFAULT 'published',
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_media_assets_kind ON media_assets (kind, status)');

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS media_markers (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_id INTEGER NOT NULL,
                user_id INTEGER,
                timestamp_sec INTEGER NOT NULL,
                body TEXT NOT NULL,
                resolved INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_media_markers_media ON media_markers (media_id, timestamp_sec)');

        // Sub-tenants (P12): named overlays on a parent site-definition.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS tenants (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                slug TEXT NOT NULL UNIQUE,
                name TEXT NOT NULL,
                base_domain TEXT NOT NULL,
                overrides TEXT NOT NULL DEFAULT '{}',
                feature_flags TEXT,
                status TEXT NOT NULL DEFAULT 'active',
                created_by INTEGER,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);

        // Verifiable credentials (P2 guild federation): issuer-attested
        // claims about a subject, queryable cross-node via /api/credentials/verify.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS credentials (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                subject TEXT NOT NULL,
                type TEXT NOT NULL,
                issuer TEXT NOT NULL,
                payload TEXT NOT NULL DEFAULT '{}',
                expires_at TEXT,
                revoked INTEGER NOT NULL DEFAULT 0,
                revoked_reason TEXT,
                created_by INTEGER,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_credentials_subject ON credentials (subject, type)');

        // Geospatial content (P8): points/lines/polygons as first-class
        // features with properties — watersheds, pickup zones, pins.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS geo_features (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                collection TEXT NOT NULL DEFAULT 'default',
                kind TEXT NOT NULL,
                geojson TEXT NOT NULL,
                properties TEXT NOT NULL DEFAULT '{}',
                created_by INTEGER,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_geo_features_collection ON geo_features (collection)');

        // Group buys (P6 depth): pooled purchases that activate when a
        // quantity threshold is met before the deadline.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS group_buys (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                catalog_item_id INTEGER NOT NULL,
                title TEXT NOT NULL,
                target_qty INTEGER NOT NULL,
                price_cents INTEGER NOT NULL,
                deadline TEXT,
                status TEXT NOT NULL DEFAULT 'open',
                created_by INTEGER,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                filled_at TEXT
            )
        SQL);
        // Conflict-of-interest index (P10 depth): plaintext party names
        // linked to encrypted vault items so admins can detect
        // overlapping cases without decrypting contents.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS vault_parties (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                vault_item_id INTEGER NOT NULL,
                party_name TEXT NOT NULL,
                party_kind TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_vault_parties_name ON vault_parties (party_name)');

        $this->exec('CREATE INDEX IF NOT EXISTS idx_group_buys_status ON group_buys (status, deadline)');

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS group_buy_participants (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                group_buy_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                qty INTEGER NOT NULL DEFAULT 1,
                order_id INTEGER,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                UNIQUE(group_buy_id, user_id)
            )
        SQL);

        // B2B customer terms (P6 depth): per-customer payment terms
        // (prepaid/net30/net60), credit limit, PO requirement. Enforced
        // at checkout.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS customer_terms (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL UNIQUE,
                terms TEXT NOT NULL DEFAULT 'prepaid',
                credit_limit_cents INTEGER,
                po_required INTEGER NOT NULL DEFAULT 0,
                active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);

        // Tax + shipping rate engine (P6 depth): region-scoped rates.
        // region NULL = default/fallback rate.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS tax_rates (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                region TEXT,
                rate_percent REAL NOT NULL,
                active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_tax_rates_region ON tax_rates (region, active)');
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS shipping_rates (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                region TEXT,
                method TEXT,
                base_cents INTEGER NOT NULL DEFAULT 0,
                per_kg_cents INTEGER NOT NULL DEFAULT 0,
                free_over_cents INTEGER,
                active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_shipping_rates_region ON shipping_rates (region, method, active)');

        // Double-entry ledger (wildcard pillar): immutable journal entries.
        // Every entry's debits must equal credits — enforced in a
        // transaction at post time. Entries are never updated or deleted;
        // corrections are reversing entries.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS ledger_accounts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                code TEXT NOT NULL UNIQUE,
                name TEXT NOT NULL,
                type TEXT NOT NULL DEFAULT 'asset',
                currency TEXT NOT NULL DEFAULT 'CAD',
                active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS ledger_entries (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                memo TEXT NOT NULL,
                ref_type TEXT,
                ref_id TEXT,
                posted_by INTEGER,
                posted_at TEXT NOT NULL DEFAULT (datetime('now')),
                reversing_entry_id INTEGER,
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_ledger_entries_ref ON ledger_entries (ref_type, ref_id)');
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS ledger_lines (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                entry_id INTEGER NOT NULL REFERENCES ledger_entries(id),
                account_id INTEGER NOT NULL REFERENCES ledger_accounts(id),
                debit_cents INTEGER NOT NULL DEFAULT 0,
                credit_cents INTEGER NOT NULL DEFAULT 0,
                memo TEXT
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_ledger_lines_entry ON ledger_lines (entry_id)');
        $this->exec('CREATE INDEX IF NOT EXISTS idx_ledger_lines_account ON ledger_lines (account_id)');

        // Outbound webhooks / IoT bridge (wildcard hardware pillar):
        // domain events fan out to registered HTTPS endpoints with
        // HMAC-SHA256 signatures. Deliveries are queued then attempted;
        // failures retry via /api/admin/webhooks/drain.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS outgoing_webhooks (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                url TEXT NOT NULL,
                events TEXT NOT NULL DEFAULT '[]',
                secret TEXT NOT NULL,
                active INTEGER NOT NULL DEFAULT 1,
                description TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS webhook_deliveries (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                webhook_id INTEGER NOT NULL REFERENCES outgoing_webhooks(id),
                event TEXT NOT NULL,
                payload TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'pending',
                attempts INTEGER NOT NULL DEFAULT 0,
                response_code INTEGER,
                last_error TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                delivered_at TEXT
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_webhook_deliveries_status ON webhook_deliveries (status, created_at)');

        // Load manifests (wildcard aviation/hospitality pillar): a named
        // vehicle/aircraft/vessel with a max payload; entries are weighed
        // cargo/passengers. Center-of-gravity stays advisory — callers
        // supply per-entry moment arms when they need CG math.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS manifests (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                kind TEXT NOT NULL DEFAULT 'aircraft',
                max_payload_kg REAL NOT NULL,
                max_entries INTEGER NOT NULL DEFAULT 0,
                status TEXT NOT NULL DEFAULT 'open',
                metadata TEXT,
                created_by INTEGER,
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS manifest_entries (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                manifest_id INTEGER NOT NULL REFERENCES manifests(id) ON DELETE CASCADE,
                label TEXT NOT NULL,
                kind TEXT NOT NULL DEFAULT 'cargo',
                weight_kg REAL NOT NULL,
                moment_arm REAL,
                position TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_manifest_entries_manifest ON manifest_entries (manifest_id)');

        // Rate cards (generic quote engine): named pricing rules for
        // fares, rentals, guide rates — distance/time/unit metered.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS rate_cards (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                key TEXT NOT NULL UNIQUE,
                name TEXT NOT NULL,
                kind TEXT NOT NULL DEFAULT 'fare',
                config TEXT NOT NULL DEFAULT '{}',
                active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);

        // Telemetry ingest (IoT/sensor pillar): readings + threshold
        // rules that fan out to outbound webhooks as telemetry.alert.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS telemetry_rules (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                source TEXT NOT NULL,
                metric TEXT NOT NULL,
                op TEXT NOT NULL DEFAULT 'gt',
                threshold REAL NOT NULL,
                event TEXT NOT NULL DEFAULT 'telemetry.alert',
                active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_telemetry_rules_match ON telemetry_rules (source, metric, active)');
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS telemetry_readings (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                source TEXT NOT NULL,
                metric TEXT NOT NULL,
                value REAL NOT NULL,
                unit TEXT,
                payload TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_telemetry_readings_source ON telemetry_readings (source, metric, created_at)');

        // Generic expiring share links (P10/P11): token → resource.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS share_links (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                token TEXT NOT NULL UNIQUE,
                resource_type TEXT NOT NULL,
                resource_id TEXT NOT NULL,
                created_by INTEGER,
                expires_at TEXT,
                max_uses INTEGER,
                uses INTEGER NOT NULL DEFAULT 0,
                revoked INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS payment_settings (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                platform TEXT NOT NULL UNIQUE,
                config TEXT,
                is_active INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);

        // Series: ordered, sectioned collections of content items —
        // the PerilRavine organizing concept (galleries, events, music).
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS series (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                slug TEXT NOT NULL UNIQUE,
                title TEXT NOT NULL,
                kind TEXT NOT NULL DEFAULT 'general',
                description TEXT,
                owner_id INTEGER,
                featured_image TEXT,
                status TEXT NOT NULL DEFAULT 'published',
                publish_at TEXT,
                presentation TEXT NOT NULL DEFAULT 'page',
                theme TEXT,
                position INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_series_status ON series (status, kind, position)');

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS series_sections (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                series_id INTEGER NOT NULL,
                title TEXT NOT NULL,
                description TEXT,
                publish_at TEXT,
                theme TEXT,
                layout TEXT,
                position INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_series_sections_series ON series_sections (series_id, position)');

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS series_items (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                series_id INTEGER NOT NULL,
                section_id INTEGER,
                collection TEXT NOT NULL,
                slug TEXT NOT NULL,
                position INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                UNIQUE (series_id, collection, slug)
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_series_items_series ON series_items (series_id, position)');

        // Series staged release + presentation (added after initial
        // rollout — idempotent ALTERs for existing databases).
        foreach ([
            'series' => [
                'publish_at' => 'TEXT',
                'presentation' => "TEXT NOT NULL DEFAULT 'page'",
                'theme' => 'TEXT',
            ],
            'series_sections' => [
                'description' => 'TEXT',
                'publish_at' => 'TEXT',
                'theme' => 'TEXT',
                'layout' => 'TEXT',
            ],
        ] as $table => $cols) {
            $existing = array_column(
                $this->dialect->tableColumns($this->db, $table),
                'name'
            );
            foreach ($cols as $col => $type) {
                if (! in_array($col, $existing, true)) {
                    $this->exec("ALTER TABLE {$table} ADD COLUMN {$col} {$type}");
                }
            }
        }

        // Venues: first-class lookup domain ported from PerilRavine.
        // Events remain content_items; their payload may carry
        // `venue_slug` which the events API resolves to a venue row.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS project_links (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                project_slug TEXT NOT NULL,
                outcome TEXT NOT NULL,
                collection TEXT NOT NULL,
                slug TEXT NOT NULL,
                position INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                UNIQUE(project_slug, outcome, collection, slug)
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_project_links_project ON project_links (project_slug, outcome, position)');

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS venues (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                slug TEXT NOT NULL UNIQUE,
                name TEXT NOT NULL,
                location TEXT,
                address TEXT,
                notes TEXT,
                rating INTEGER,
                setup_notes TEXT,
                accessibility_notes TEXT,
                status TEXT NOT NULL DEFAULT 'active',
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_venues_name ON venues (name)');

        // Venue detail fields — contact, capacity, amenities, web/media
        // links. Guarded ALTERs so existing databases pick them up.
        $venueCols = array_column(
            $this->dialect->tableColumns($this->db, 'venues'), 'name');
        foreach ([
            'contact' => 'TEXT',
            'contact_name' => 'TEXT',
            'contact_email' => 'TEXT',
            'contact_phone' => 'TEXT',
            'capacity' => 'INTEGER',
            'has_bar' => 'INTEGER',
            'has_kitchen' => 'INTEGER',
            'has_stage' => 'INTEGER',
            'has_pa' => 'INTEGER',
            'website' => 'TEXT',
            'social_media' => 'TEXT',
            'floor_plan' => 'TEXT',
            'cover_image' => 'TEXT',
            'interior_images' => 'TEXT',
        ] as $col => $type) {
            if (! in_array($col, $venueCols, true)) {
                $this->exec("ALTER TABLE venues ADD COLUMN {$col} {$type}");
            }
        }

        // Community venue ratings — one rating per member per venue,
        // the accountability layer for "how was it to work with them".
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS venue_ratings (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                venue_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                user_name TEXT,
                rating INTEGER NOT NULL,
                note TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now')),
                UNIQUE(venue_id, user_id)
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_venue_ratings_venue ON venue_ratings (venue_id)');

        // Timeline entries: portfolio/work-history feed ported from
        // PerilRavine's TimelineEntry + storage/timeline/events.json.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS timeline_entries (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                slug TEXT NOT NULL UNIQUE,
                title TEXT NOT NULL,
                company_or_project TEXT,
                role TEXT,
                era TEXT,
                tagline TEXT,
                description TEXT,
                tech_stack TEXT,
                tags TEXT,
                featured_image TEXT,
                featured INTEGER NOT NULL DEFAULT 0,
                start_date TEXT,
                end_date TEXT,
                sort_order INTEGER NOT NULL DEFAULT 0,
                status TEXT NOT NULL DEFAULT 'published',
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_timeline_start ON timeline_entries (start_date)');

        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS support_tickets (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                subject TEXT NOT NULL,
                body TEXT NOT NULL,
                category TEXT NOT NULL DEFAULT 'general',
                priority TEXT NOT NULL DEFAULT 'normal',
                status TEXT NOT NULL DEFAULT 'open',
                submitter_user_id INTEGER,
                submitter_name TEXT,
                submitter_email TEXT,
                node_domain TEXT,
                admin_notes TEXT,
                assignee TEXT,
                resolved_at TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_support_tickets_status ON support_tickets (status)');

        // --- The Village domain ---
        // A node may host villages: named communities with role-gated
        // membership, staked vouching, and space content (bulletin board,
        // hall, commons, guild hall). See docs/planning/TheVillage.md.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS villages (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                slug TEXT NOT NULL UNIQUE,
                name TEXT NOT NULL,
                description TEXT,
                guidelines TEXT,
                status TEXT NOT NULL DEFAULT 'active',
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $villageColumns = array_column(
            $this->dialect->tableColumns($this->db, 'villages'),
            'name'
        );
        if (! in_array('kind', $villageColumns, true)) {
            $this->exec("ALTER TABLE villages ADD COLUMN kind TEXT NOT NULL DEFAULT 'geo'");
        }
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS village_memberships (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                village_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                role TEXT NOT NULL DEFAULT 'stranger',
                reputation REAL NOT NULL DEFAULT 0,
                decayed_amount REAL NOT NULL DEFAULT 0,
                last_activity TEXT,
                joined_at TEXT NOT NULL DEFAULT (datetime('now')),
                UNIQUE (village_id, user_id)
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_village_memberships_village ON village_memberships (village_id, role)');

        $membershipColumns = array_column(
            $this->dialect->tableColumns($this->db, 'village_memberships'),
            'name'
        );
        if (! in_array('decayed_amount', $membershipColumns, true)) {
            $this->exec('ALTER TABLE village_memberships ADD COLUMN decayed_amount REAL NOT NULL DEFAULT 0');
        }
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS vouches (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                village_id INTEGER NOT NULL,
                voucher_user_id INTEGER NOT NULL,
                vouched_user_id INTEGER NOT NULL,
                amount REAL NOT NULL,
                status TEXT NOT NULL DEFAULT 'pending',
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                resolved_at TEXT
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_vouches_village ON vouches (village_id, status)');
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS village_petitions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                village_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                message TEXT,
                status TEXT NOT NULL DEFAULT 'pending',
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                resolved_at TEXT,
                resolved_by INTEGER
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_village_petitions_village ON village_petitions (village_id, status)');
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS village_posts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                village_id INTEGER NOT NULL,
                author_user_id INTEGER NOT NULL,
                title TEXT NOT NULL,
                body TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'published',
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_village_posts_village ON village_posts (village_id, status, id)');
        // Referral board — villagers post "seeking" or "offering" cards
        // (e.g. a client looking for a specialist, a practitioner
        // offering to take referrals). status: open | filled | closed.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS village_referrals (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                village_id INTEGER NOT NULL,
                author_user_id INTEGER NOT NULL,
                kind TEXT NOT NULL DEFAULT 'seeking',
                title TEXT NOT NULL,
                body TEXT NOT NULL DEFAULT '',
                contact TEXT,
                status TEXT NOT NULL DEFAULT 'open',
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_village_referrals_village ON village_referrals (village_id, status, id)');
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS village_events (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                village_id INTEGER NOT NULL,
                author_user_id INTEGER,
                title TEXT NOT NULL,
                body TEXT,
                location TEXT,
                starts_at TEXT,
                status TEXT NOT NULL DEFAULT 'published',
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_village_events_village ON village_events (village_id, status)');
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS village_resources (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                village_id INTEGER,
                author_user_id INTEGER,
                title TEXT NOT NULL,
                description TEXT,
                kind TEXT NOT NULL DEFAULT 'link',
                url TEXT,
                status TEXT NOT NULL DEFAULT 'published',
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_village_resources ON village_resources (village_id, status)');
        // Commons claims — who has taken a shared item/service.
        $cols = array_column(
            $this->dialect->tableColumns($this->db, 'village_resources'),
            'name');
        foreach ([
            'claimed_by_user_id' => 'INTEGER',
            'claimed_by_name' => 'TEXT',
            'claimed_at' => 'TEXT',
        ] as $col => $type) {
            if (! in_array($col, $cols, true)) {
                $this->exec("ALTER TABLE village_resources ADD COLUMN {$col} {$type}");
            }
        }
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS guild_listings (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                village_id INTEGER NOT NULL,
                author_user_id INTEGER NOT NULL,
                title TEXT NOT NULL,
                description TEXT,
                kind TEXT NOT NULL DEFAULT 'showcase',
                status TEXT NOT NULL DEFAULT 'published',
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_guild_listings_village ON guild_listings (village_id, status)');
        // Guild depth: regulations on the guild row, a members-only
        // discussion thread, and per-guild classifieds riding the
        // existing listings table.
        $lcols = array_column(
            $this->dialect->tableColumns($this->db, 'guild_listings'), 'name');
        if (! in_array('guild_id', $lcols, true)) {
            $this->exec('ALTER TABLE guild_listings ADD COLUMN guild_id INTEGER');
        }
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS village_guilds (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                village_id INTEGER NOT NULL,
                name TEXT NOT NULL,
                founder_user_id INTEGER NOT NULL,
                status TEXT NOT NULL DEFAULT 'forming',
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $gcols = array_column(
            $this->dialect->tableColumns($this->db, 'village_guilds'), 'name');
        if (! in_array('rules', $gcols, true)) {
            $this->exec('ALTER TABLE village_guilds ADD COLUMN rules TEXT');
        }
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS village_guild_posts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                guild_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                body TEXT NOT NULL,
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_village_guild_posts_guild ON village_guild_posts (guild_id, id)');
        $this->exec('CREATE INDEX IF NOT EXISTS idx_village_guilds_village ON village_guilds (village_id, status)');
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS village_guild_members (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                guild_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                role TEXT NOT NULL DEFAULT 'member',
                status TEXT NOT NULL DEFAULT 'invited',
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                UNIQUE(guild_id, user_id)
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_village_guild_members_user ON village_guild_members (user_id, status)');

        // Per-player satchel: items a visitor carries in-world
        // (foraged goods, packed notes). owner_key mirrors the
        // presence identity — 'u<id>' for accounts, 'guest-<hash>'
        // for anonymous visitors.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS village_inventory (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                village_id INTEGER NOT NULL,
                owner_key TEXT NOT NULL,
                user_id INTEGER,
                kind TEXT NOT NULL DEFAULT 'misc',
                name TEXT NOT NULL,
                qty REAL NOT NULL DEFAULT 1,
                meta TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now')),
                UNIQUE(village_id, owner_key, kind, name)
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_village_inventory_owner ON village_inventory (village_id, owner_key)');

        // Circle (Workstream J.2): restorative case records. Rows only
        // ever exist on village-enabled nodes; case detail is private
        // to parties, facilitator, and admins — the public surface is
        // the originating social_posts kind:'circle' acknowledgement.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS village_circle_cases (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                community_id INTEGER NOT NULL,
                post_id INTEGER,
                status TEXT NOT NULL DEFAULT 'screening',
                outcome TEXT,
                facilitator_id INTEGER NOT NULL,
                requester_id INTEGER NOT NULL,
                respondent_id INTEGER,
                requester_consented INTEGER NOT NULL DEFAULT 0,
                respondent_consented INTEGER NOT NULL DEFAULT 0,
                summary TEXT,
                agreements TEXT,
                session_log TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now')),
                closed_at TEXT
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_village_circle_community ON village_circle_cases (community_id, status)');
        $this->exec('CREATE INDEX IF NOT EXISTS idx_village_circle_parties ON village_circle_cases (requester_id, respondent_id)');

        // Organizations (Workstream O.1): the generic Guild primitive —
        // unions, clubs, co-ops, associations. Node-local; public
        // visibility controls profile exposure, member rosters stay
        // private by default. Village guilds remain a separate
        // game-scoped consumer.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS orgs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                slug TEXT NOT NULL UNIQUE,
                name TEXT NOT NULL,
                kind TEXT NOT NULL DEFAULT 'guild',
                visibility TEXT NOT NULL DEFAULT 'private',
                join_policy TEXT NOT NULL DEFAULT 'approval',
                roster_visibility TEXT NOT NULL DEFAULT 'members',
                description TEXT,
                bylaws TEXT,
                status TEXT NOT NULL DEFAULT 'active',
                founded_by INTEGER,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_orgs_visibility ON orgs (visibility, status)');
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS org_members (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                org_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                role TEXT NOT NULL DEFAULT 'member',
                role_label TEXT,
                title TEXT,
                status TEXT NOT NULL DEFAULT 'active',
                joined_at TEXT NOT NULL DEFAULT (datetime('now')),
                UNIQUE(org_id, user_id)
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_org_members_org ON org_members (org_id, role)');
        $this->exec('CREATE INDEX IF NOT EXISTS idx_org_members_user ON org_members (user_id, status)');

        // Social graph: friend requests between users (pending →
        // accepted). Either-direction accepted edges count as friends
        // for the 3-degree feed.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS social_follows (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                follower_user_id INTEGER NOT NULL,
                followee_user_id INTEGER NOT NULL,
                status TEXT NOT NULL DEFAULT 'pending',
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                UNIQUE(follower_user_id, followee_user_id)
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_social_follows_followee ON social_follows (followee_user_id, status)');
        // Social posts: status updates (community_id NULL) or
        // community-scoped posts when set.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS social_posts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                author_user_id INTEGER NOT NULL,
                community_id INTEGER,
                kind TEXT NOT NULL DEFAULT 'post',
                body TEXT NOT NULL,
                resolved_at TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $postColumns = array_column(
            $this->dialect->tableColumns($this->db, 'social_posts'),
            'name'
        );
        if (! in_array('kind', $postColumns, true)) {
            $this->exec("ALTER TABLE social_posts ADD COLUMN kind TEXT NOT NULL DEFAULT 'post'");
        }
        if (! in_array('resolved_at', $postColumns, true)) {
            $this->exec('ALTER TABLE social_posts ADD COLUMN resolved_at TEXT');
        }
        // Bulletin board fields (Workstream O.2): additive — plain
        // social posts leave these NULL/default. `status` lifecycle
        // applies to kind='bulletin' rows; `org_id` scopes a post to
        // an organization (orgs table), `audience` controls whether it
        // also surfaces on the node-wide board.
        foreach ([
            'category' => 'TEXT',
            'org_id' => 'INTEGER',
            'location_text' => 'TEXT',
            'geo' => 'TEXT',
            'starts_at' => 'TEXT',
            'expires_at' => 'TEXT',
            'contact_pref' => "TEXT NOT NULL DEFAULT 'profile_link'",
            'status' => "TEXT NOT NULL DEFAULT 'published'",
            'audience' => "TEXT NOT NULL DEFAULT 'public'",
            'claimed_by' => 'INTEGER',
            'claimed_at' => 'TEXT',
        ] as $col => $ddl) {
            if (! in_array($col, $postColumns, true)) {
                $this->exec("ALTER TABLE social_posts ADD COLUMN {$col} {$ddl}");
            }
        }
        $this->exec('CREATE INDEX IF NOT EXISTS idx_social_posts_community ON social_posts (community_id, id)');
        $this->exec('CREATE INDEX IF NOT EXISTS idx_social_posts_kind ON social_posts (community_id, kind, id)');
        $this->exec('CREATE INDEX IF NOT EXISTS idx_social_posts_org ON social_posts (org_id, status, id)');
        $this->exec('CREATE INDEX IF NOT EXISTS idx_social_posts_expiry ON social_posts (kind, status, expires_at)');

        // Moderation: user blocks (hide their posts/directory rows)
        // and post reports (admin review queue).
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS social_blocks (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                blocker_user_id INTEGER NOT NULL,
                blocked_user_id INTEGER NOT NULL,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                UNIQUE(blocker_user_id, blocked_user_id)
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_social_blocks_blocked ON social_blocks (blocked_user_id)');
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS social_reports (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                reporter_user_id INTEGER NOT NULL,
                post_id INTEGER NOT NULL,
                reason TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_social_reports_post ON social_reports (post_id)');
        $reportColumns = array_column(
            $this->dialect->tableColumns($this->db, 'social_reports'),
            'name'
        );
        if (! in_array('reviewed_at', $reportColumns, true)) {
            $this->exec('ALTER TABLE social_reports ADD COLUMN reviewed_at TEXT');
        }
        $this->exec('CREATE INDEX IF NOT EXISTS idx_social_reports_reviewed ON social_reports (reviewed_at)');

        // Mutes (O.3): lighter than blocks — hides an author's posts
        // from your boards/feeds but their profile stays reachable.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS social_mutes (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                muter_user_id INTEGER NOT NULL,
                muted_user_id INTEGER NOT NULL,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                UNIQUE(muter_user_id, muted_user_id)
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_social_mutes_muted ON social_mutes (muted_user_id)');

        // Moderation audit trail (O.3): every status change, removal,
        // report resolution, claim, and appeal on a social post.
        $this->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS social_moderation_log (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                post_id INTEGER NOT NULL,
                actor_user_id INTEGER,
                action TEXT NOT NULL,
                from_status TEXT,
                to_status TEXT,
                reason TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
        $this->exec('CREATE INDEX IF NOT EXISTS idx_social_modlog_post ON social_moderation_log (post_id, id)');
        $this->exec('CREATE INDEX IF NOT EXISTS idx_social_modlog_action ON social_moderation_log (action, created_at)');
    }

    /**
     * Published items in a collection, ordered for display.
     *
     * @return array<int, stdClass>
     */
    public function published(string $collection): array
    {
        $stmt = $this->prepare(
            "SELECT data, updated_at, created_at FROM content_items
             WHERE collection = :collection AND status = 'published'
             ORDER BY position ASC, id ASC"
        );
        $stmt->execute(['collection' => $collection]);

        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $decoded = json_decode((string) $row['data']);
            if ($decoded instanceof stdClass) {
                // Column timestamps are authoritative — feeds sort by
                // most-recently-modified, not the display date field.
                $decoded->updated_at = $row['updated_at'];
                $decoded->created_at = $row['created_at'];
                $items[] = $decoded;
            }
        }

        return $items;
    }

    /**
     * All items in a collection regardless of status (admin views later).
     *
     * @return array<int, stdClass>
     */
    public function all(string $collection): array
    {
        $stmt = $this->prepare(
            'SELECT data, status, position, updated_at, created_at FROM content_items WHERE collection = :collection ORDER BY position ASC, id ASC'
        );
        $stmt->execute(['collection' => $collection]);

        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $decoded = json_decode((string) $row['data']);
            if ($decoded instanceof stdClass) {
                // The status/position columns are authoritative — the data
                // payload doesn't necessarily carry them.
                $decoded->status = $row['status'];
                if (! isset($decoded->position)) {
                    $decoded->position = (int) $row['position'];
                }
                $decoded->updated_at = $row['updated_at'];
                $decoded->created_at = $row['created_at'];
                $items[] = $decoded;
            }
        }

        return $items;
    }

    /**
     * Insert or update one item. The slug defaults to a slugified title.
     * Returns the resolved slug.
     *
     * @param  array<string, mixed>  $item
     */
    public function upsert(string $collection, array $item, ?string $slug = null): string
    {
        $slug = $slug ?? $this->slugFor($item);
        $status = (string) ($item['status'] ?? 'published');
        $position = (int) ($item['position'] ?? 0);

        $item['slug'] = $slug;

        $this->prepare(
            'INSERT INTO content_items (collection, slug, status, position, data)
             VALUES (:collection, :slug, :status, :position, :data)
             ON CONFLICT (collection, slug) DO UPDATE SET
                status = excluded.status,
                position = excluded.position,
                data = excluded.data,
                updated_at = datetime(\'now\')'
        )->execute([
            'collection' => $collection,
            'slug' => $slug,
            'status' => $status,
            'position' => $position,
            'data' => json_encode($item, JSON_THROW_ON_ERROR),
        ]);

        return $slug;
    }

    /**
     * Consistent online backup of the content database via SQLite's
     * VACUUM INTO — safe while the node is serving requests.
     */
    public function backupTo(string $destPath): void
    {
        $dir = dirname($destPath);
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $this->exec('VACUUM INTO '."'".str_replace("'", "''", $destPath)."'");
    }

    /**
     * Import a seed file: {"collection": "...", "items": [...]} or a bare
     * list of items when a collection is passed explicitly.
     *
     * @return int number of items imported
     */
    public function importFile(string $path, ?string $collection = null): int
    {
        $payload = json_decode((string) file_get_contents($path));
        if (! $payload instanceof stdClass) {
            throw new \RuntimeException("Invalid content file: {$path}");
        }

        $collection ??= $payload->collection ?? null;
        if (! is_string($collection) || $collection === '') {
            throw new \RuntimeException("Content file has no collection: {$path}");
        }

        $items = $payload->items ?? $payload->posts ?? null;
        // Allow {"collection": "x", "blog": [...]} style payloads too
        if (! is_array($items)) {
            foreach (get_object_vars($payload) as $key => $value) {
                if ($key !== 'collection' && is_array($value)) {
                    $items = $value;
                    break;
                }
            }
        }
        if (! is_array($items)) {
            throw new \RuntimeException("Content file has no items: {$path}");
        }

        $count = 0;
        foreach ($items as $item) {
            if (is_array($item)) {
                $this->upsert($collection, $item);
                $count++;
            } elseif ($item instanceof stdClass) {
                $this->upsert($collection, get_object_vars($item));
                $count++;
            }
        }

        return $count;
    }

    /**
     * Find one item by collection + slug (any status).
     */
    public function find(string $collection, string $slug): ?stdClass
    {
        $stmt = $this->prepare(
            'SELECT data FROM content_items WHERE collection = :collection AND slug = :slug'
        );
        $stmt->execute(['collection' => $collection, 'slug' => $slug]);
        $json = $stmt->fetchColumn();

        if ($json === false) {
            return null;
        }

        $decoded = json_decode((string) $json);

        return $decoded instanceof stdClass ? $decoded : null;
    }

    /**
     * Delete one item by collection + slug.
     */
    public function delete(string $collection, string $slug): bool
    {
        $stmt = $this->prepare(
            'DELETE FROM content_items WHERE collection = :collection AND slug = :slug'
        );
        $stmt->execute(['collection' => $collection, 'slug' => $slug]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Issue a new API token. Returns the raw token — it is shown once and
     * only its SHA-256 hash is stored. Service tokens never expire.
     */
    public function createToken(string $name): string
    {
        $token = 'tr_'.bin2hex(random_bytes(24));
        $this->prepare(
            "INSERT INTO api_tokens (name, token_hash, kind) VALUES (:name, :hash, 'service')"
        )->execute(['name' => $name, 'hash' => hash('sha256', $token)]);

        return $token;
    }

    /**
     * Validate a raw bearer token (access or service kind, unexpired).
     * Returns actor info on success, null otherwise.
     *
     * @return array{name: string, user_id: int|null, role: string, kind: string}|null
     */
    public function validateToken(string $token): ?array
    {
        $stmt = $this->prepare(
            "SELECT t.id, t.name, t.kind, t.user_id, u.role, u.name AS user_name, u.org_tier
             FROM api_tokens t LEFT JOIN users u ON u.id = t.user_id
             WHERE t.token_hash = :hash
               AND t.kind IN ('access', 'service')
               AND (t.expires_at IS NULL OR t.expires_at > datetime('now'))"
        );
        $stmt->execute(['hash' => hash('sha256', $token)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row === false) {
            return null;
        }

        $this->prepare('UPDATE api_tokens SET last_used_at = datetime(\'now\') WHERE id = :id')
            ->execute(['id' => $row['id']]);

        $userName = trim((string) ($row['user_name'] ?? ''));

        return [
            'name' => $userName !== '' ? $userName : (string) $row['name'],
            'user_id' => $row['user_id'] === null ? null : (int) $row['user_id'],
            'role' => (string) ($row['role'] ?? 'service'),
            'kind' => (string) $row['kind'],
            'org_tier' => $row['org_tier'] === null ? null : (int) $row['org_tier'],
        ];
    }

    /**
     * Issue a user-bound token of the given kind with a TTL in seconds.
     */
    public function issueTokenForUser(int $userId, string $name, string $kind, int $ttlSeconds): string
    {
        $token = 'tr_'.bin2hex(random_bytes(24));
        $this->prepare(
            'INSERT INTO api_tokens (name, token_hash, user_id, kind, expires_at)
             VALUES (:name, :hash, :user_id, :kind, :expires)'
        )->execute([
            'name' => $name,
            'hash' => hash('sha256', $token),
            'user_id' => $userId,
            'kind' => $kind,
            'expires' => $this->dialect->phpCutoff("+{$ttlSeconds} seconds"),
        ]);

        return $token;
    }

    /**
     * Consume a single-use magic-link token: returns the bound user id
     * and deletes the token, or null when invalid/expired.
     */
    public function consumeMagicToken(string $token): ?int
    {
        $stmt = $this->prepare(
            "SELECT id, user_id FROM api_tokens
             WHERE token_hash = :hash AND kind = 'magic_link'
               AND (expires_at IS NULL OR expires_at > datetime('now'))"
        );
        $stmt->execute(['hash' => hash('sha256', $token)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row === false || $row['user_id'] === null) {
            return null;
        }
        $this->prepare('DELETE FROM api_tokens WHERE id = :id')->execute(['id' => $row['id']]);

        return (int) $row['user_id'];
    }

    /**
     * Exchange a valid refresh token for a new access+refresh pair.
     * The used refresh token is revoked (rotation).
     *
     * @return array{access: string, refresh: string}|null
     */
    public function exchangeRefreshToken(string $token): ?array
    {
        $stmt = $this->prepare(
            "SELECT id, user_id FROM api_tokens
             WHERE token_hash = :hash AND kind = 'refresh'
               AND (expires_at IS NULL OR expires_at > datetime('now'))"
        );
        $stmt->execute(['hash' => hash('sha256', $token)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row === false || $row['user_id'] === null) {
            return null;
        }

        $userId = (int) $row['user_id'];
        $this->prepare('DELETE FROM api_tokens WHERE id = :id')->execute(['id' => $row['id']]);

        return [
            'access' => $this->issueTokenForUser($userId, 'access-token', 'access', 86400),
            'refresh' => $this->issueTokenForUser($userId, 'refresh-token', 'refresh', 2592000),
        ];
    }

    /**
     * Issue a scoped capability token (kind='capability'). Returns the raw
     * token — shown once; only its SHA-256 hash is stored. Optionally bound
     * to a user, a named capability, and a subject (e.g. an appointment or
     * folio). `max_uses` null = unlimited redemptions until expiry/revoke.
     */
    public function issueCapabilityToken(
        string $name,
        string $capability,
        ?string $subjectType = null,
        ?string $subjectId = null,
        ?int $userId = null,
        ?int $ttlSeconds = null,
        ?int $maxUses = null,
    ): string {
        $token = 'ct_'.bin2hex(random_bytes(24));
        $this->prepare(
            "INSERT INTO api_tokens
                (name, token_hash, user_id, kind, capability, subject_type, subject_id, max_uses, expires_at)
             VALUES (:name, :hash, :user_id, 'capability', :cap, :stype, :sid, :max_uses, :expires)"
        )->execute([
            'name' => $name,
            'hash' => hash('sha256', $token),
            'user_id' => $userId,
            'cap' => $capability,
            'stype' => $subjectType,
            'sid' => $subjectId,
            'max_uses' => $maxUses,
            'expires' => $ttlSeconds === null
                ? null
                : $this->dialect->phpCutoff("+{$ttlSeconds} seconds"),
        ]);

        return $token;
    }

    /**
     * Redeem a capability token: validates kind/expiry/use-count and
     * increments `uses`. Returns token metadata or null when invalid.
     *
     * @return array{id: int, name: string, user_id: int|null, capability: string,
     *               subject_type: string|null, subject_id: string|null}|null
     */
    public function redeemCapabilityToken(string $token): ?array
    {
        $stmt = $this->prepare(
            "SELECT id, name, user_id, capability, subject_type, subject_id, uses, max_uses
             FROM api_tokens
             WHERE token_hash = :hash AND kind = 'capability'
               AND (expires_at IS NULL OR expires_at > datetime('now'))"
        );
        $stmt->execute(['hash' => hash('sha256', $token)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row === false) {
            return null;
        }
        if ($row['max_uses'] !== null && (int) $row['uses'] >= (int) $row['max_uses']) {
            return null;
        }

        $this->prepare('UPDATE api_tokens SET uses = uses + 1, last_used_at = datetime(\'now\') WHERE id = :id')
            ->execute(['id' => $row['id']]);

        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'user_id' => $row['user_id'] === null ? null : (int) $row['user_id'],
            'capability' => (string) $row['capability'],
            'subject_type' => $row['subject_type'],
            'subject_id' => $row['subject_id'],
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public function listCapabilityTokens(): array
    {
        return $this->query(
            "SELECT id, name, user_id, capability, subject_type, subject_id,
                    uses, max_uses, expires_at, created_at, last_used_at
             FROM api_tokens WHERE kind = 'capability' ORDER BY id DESC LIMIT 500"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public function revokeCapabilityToken(int $id): void
    {
        $this->prepare("DELETE FROM api_tokens WHERE id = :id AND kind = 'capability'")
            ->execute(['id' => $id]);
    }

    /**
     * Revoke the token matching a raw bearer string (logout).
     */
    public function revokeToken(string $token): void
    {
        $this->prepare('DELETE FROM api_tokens WHERE token_hash = :hash')
            ->execute(['hash' => hash('sha256', $token)]);
    }

    /**
     * Revoke every token belonging to a user (login rotation, logout-all).
     */
    public function revokeUserTokens(int $userId): void
    {
        $this->prepare('DELETE FROM api_tokens WHERE user_id = :user_id')
            ->execute(['user_id' => $userId]);
    }

    /**
     * Revoke only session tokens (access + refresh) for a user — used on
     * password change so other sessions die while magic-link and
     * capability tokens survive.
     */
    public function revokeUserAuthTokens(int $userId): void
    {
        $this->prepare(
            "DELETE FROM api_tokens WHERE user_id = :user_id
             AND kind IN ('access', 'refresh')"
        )->execute(['user_id' => $userId]);
    }

    /**
     * Resolve a raw bearer token to its row id (any kind) without
     * mutating last_used_at — lets the member-space API flag the
     * session the request itself arrived on.
     */
    public function findTokenId(string $rawToken): ?int
    {
        $stmt = $this->prepare(
            'SELECT id FROM api_tokens WHERE token_hash = :hash'
        );
        $stmt->execute(['hash' => hash('sha256', $rawToken)]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /**
     * A member's session tokens (access + refresh) for the
     * account-sessions surface. Hashes are never returned.
     *
     * @return list<array{id: int, name: string, kind: string, created_at: ?string, last_used_at: ?string, expires_at: ?string}>
     */
    public function userSessionTokens(int $userId): array
    {
        $stmt = $this->prepare(
            "SELECT id, name, kind, created_at, last_used_at, expires_at
             FROM api_tokens
             WHERE user_id = :user_id AND kind IN ('access', 'refresh')
             ORDER BY id DESC LIMIT 100"
        );
        $stmt->execute(['user_id' => $userId]);

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'kind' => (string) $row['kind'],
            'created_at' => $row['created_at'],
            'last_used_at' => $row['last_used_at'],
            'expires_at' => $row['expires_at'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /**
     * Revoke one session token owned by the member. Returns false when
     * the token does not exist or belongs to someone else.
     */
    public function revokeUserSessionToken(int $userId, int $tokenId): bool
    {
        $stmt = $this->prepare(
            "DELETE FROM api_tokens
             WHERE id = :id AND user_id = :user_id
               AND kind IN ('access', 'refresh')"
        );
        $stmt->execute(['id' => $tokenId, 'user_id' => $userId]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Website requests filed under a contact email — the node-local
     * half of the member's site-status view (Workstream P).
     *
     * @return list<array<string, mixed>>
     */
    public function websiteRequestsByEmail(string $email): array
    {
        $stmt = $this->prepare(
            'SELECT * FROM website_requests WHERE contact_email = :email
             ORDER BY id DESC LIMIT 50'
        );
        $stmt->execute(['email' => strtolower(trim($email))]);

        return array_map(
            fn (array $row): array => $this->decodeWebsiteRequestRow($row),
            $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []
        );
    }

    public function userCount(): int
    {
        return (int) $this->query('SELECT COUNT(*) FROM users')->fetchColumn();
    }

    /**
     * Create a user. The first registered user becomes admin; everyone
     * else starts as a regular user.
     */
    public function createUser(string $name, string $email, string $passwordHash, ?string $role = null): int
    {
        $role ??= $this->userCount() === 0 ? 'admin' : 'user';
        $this->prepare(
            'INSERT INTO users (name, email, password_hash, role) VALUES (:name, :email, :hash, :role)'
        )->execute(['name' => $name, 'email' => $email, 'hash' => $passwordHash, 'role' => $role]);

        return (int) $this->db->lastInsertId();
    }

    /**
     * Create or reset the designated site administrator from an operator command.
     */
    public function ensureAdminUser(string $name, string $email, string $passwordHash): int
    {
        $name = trim($name);
        $email = strtolower(trim($email));
        if ($name === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL) || $passwordHash === '') {
            throw new \InvalidArgumentException('A name, valid email, and password hash are required.');
        }

        $stmt = $this->prepare('SELECT id FROM users WHERE LOWER(email) = :email LIMIT 1');
        $stmt->execute(['email' => $email]);
        $existingId = $stmt->fetchColumn();
        if ($existingId === false) {
            return $this->createUser($name, $email, $passwordHash, 'admin');
        }

        $userId = (int) $existingId;
        $this->prepare(
            "UPDATE users
             SET name = :name, email = :email, password_hash = :password_hash,
                 role = 'admin', updated_at = datetime('now')
             WHERE id = :id"
        )->execute([
            'name' => $name,
            'email' => $email,
            'password_hash' => $passwordHash,
            'id' => $userId,
        ]);
        $this->revokeUserAuthTokens($userId);

        return $userId;
    }

    /**
     * Resolve a control-plane identity to a node-local user, creating a
     * passwordless shadow account on first sight. Proxy-authenticated
     * users never log in locally ('!proxy!' is not a valid hash), so
     * the account exists purely to anchor village membership and roles.
     * Control admins/superadmins map to node admins.
     *
     * @return array{id: int, role: string}
     */
    public function ensureProxyUser(string $email, string $name, bool $privileged): array
    {
        $email = strtolower(trim($email));
        $row = $this->findUserByEmail($email);
        if ($row !== null) {
            $role = (string) $row['role'];
            // A privileged proxy caller elevates an existing shadow
            // account; never downgrades a real admin.
            if ($privileged && ! in_array($role, ['admin', 'superAdmin'], true)) {
                $this->prepare('UPDATE users SET role = :role WHERE id = :id')
                    ->execute(['role' => 'admin', 'id' => $row['id']]);
                $role = 'admin';
            }

            return ['id' => (int) $row['id'], 'role' => $role];
        }
        $local = strstr($email, '@', true);
        $id = $this->createUser(
            $name !== '' ? $name : ($local !== false ? $local : 'Neighbor'),
            $email,
            '!proxy!',
            $privileged ? 'admin' : 'user'
        );

        return ['id' => $id, 'role' => $privileged ? 'admin' : 'user'];
    }

    /** @return array<string, mixed>|null */
    public function findUser(int $id): ?array
    {
        $stmt = $this->prepare(
            'SELECT id, name, email, role, org_tier, avatar_path, bio, reputation_score, last_activity, preferences, parent_id, created_at, updated_at FROM users WHERE id = :id'
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row['reputation_score'] = (float) ($row['reputation_score'] ?? 0.0);
        $row['preferences'] = $this->decodePreferences($row['preferences'] ?? null);

        return $row;
    }

    /**
     * Decode the users.preferences JSON column into an array.
     *
     * @return array<string, mixed>
     */
    private function decodePreferences(mixed $raw): array
    {
        if (! is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /** @return array<string, mixed>|null */
    public function findUserByEmail(string $email): ?array
    {
        $stmt = $this->prepare(
            'SELECT id, name, email, role, created_at, updated_at FROM users WHERE email = :email'
        );
        $stmt->execute(['email' => $email]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /**
     * Login lookup including the password hash (internal use only).
     *
     * @return array<string, mixed>|null
     */
    public function credentialsForEmail(string $email): ?array
    {
        $stmt = $this->prepare('SELECT id, password_hash FROM users WHERE email = :email');
        $stmt->execute(['email' => $email]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /**
     * @param  array<string, mixed>  $updates
     */
    public function updateUser(int $id, array $updates): void
    {
        $allowed = ['name', 'email', 'password_hash', 'preferences', 'bio'];
        $sets = [];
        $params = ['id' => $id];
        foreach ($allowed as $col) {
            if (array_key_exists($col, $updates)) {
                $sets[] = "{$col} = :{$col}";
                $params[$col] = $updates[$col];
            }
        }
        if ($sets === []) {
            return;
        }
        $sets[] = "updated_at = datetime('now')";
        $this->prepare('UPDATE users SET '.implode(', ', $sets).' WHERE id = :id')
            ->execute($params);
    }

    /**
     * Paginated user list for the admin API. Returns a Laravel-paginator-
     * shaped array: {data: [...], total, per_page, current_page}.
     *
     * @return array{data: array<int, array<string, mixed>>, total: int, per_page: int, current_page: int}
     */
    public function usersPage(?string $search, ?string $role, int $perPage, int $page): array
    {
        $where = [];
        $params = [];
        if ($search !== null && $search !== '') {
            $where[] = '(name LIKE :search OR email LIKE :search)';
            $params['search'] = '%'.$search.'%';
        }
        if ($role !== null && $role !== '') {
            $where[] = 'role = :role';
            $params['role'] = $role;
        }
        $whereSql = $where === [] ? '' : 'WHERE '.implode(' AND ', $where);

        $countStmt = $this->prepare("SELECT COUNT(*) FROM users {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $perPage = max(1, min(100, $perPage));
        $page = max(1, $page);
        $offset = ($page - 1) * $perPage;

        $stmt = $this->prepare(
            "SELECT id, name, email, role, org_tier, avatar_path, created_at, updated_at
             FROM users {$whereSql} ORDER BY id ASC LIMIT :limit OFFSET :offset"
        );
        foreach ($params as $k => $v) {
            $stmt->bindValue(':'.$k, $v);
        }
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $data = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $row['avatar_url'] = $row['avatar_path'];
            unset($row['avatar_path']);
            $data[] = $row;
        }

        return [
            'data' => $data,
            'total' => $total,
            'per_page' => $perPage,
            'current_page' => $page,
        ];
    }

    public function setUserRole(int $id, string $role): void
    {
        $this->prepare("UPDATE users SET role = :role, updated_at = datetime('now') WHERE id = :id")
            ->execute(['role' => $role, 'id' => $id]);
    }

    /**
     * Set a user's organization tier (per-node role level, independent
     * of the system role). See Org\OrgTiers for the level scale.
     */
    public function setUserOrgTier(int $id, int $tier): void
    {
        $this->prepare("UPDATE users SET org_tier = :tier, updated_at = datetime('now') WHERE id = :id")
            ->execute(['tier' => $tier, 'id' => $id]);
    }

    // ------------------------------------------------------------------
    // Granular permissions, badges, and sub-accounts (H.3 primitive 1)
    // ------------------------------------------------------------------

    /**
     * Replace a user's explicit permission grants. The role still
     * applies on top — permissions are additive capability flags
     * (e.g. 'vendor', 'strata_council', 'buyer_approver').
     *
     * @param  array<int, string>  $permissions
     */
    public function setUserPermissions(int $userId, array $permissions, ?int $grantedBy = null): void
    {
        $this->prepare('DELETE FROM user_permissions WHERE user_id = :id')->execute(['id' => $userId]);
        $stmt = $this->prepare(
            'INSERT OR IGNORE INTO user_permissions (user_id, permission, granted_by) VALUES (:uid, :perm, :by)'
        );
        foreach ($permissions as $permission) {
            $permission = trim((string) $permission);
            if ($permission !== '') {
                $stmt->execute(['uid' => $userId, 'perm' => $permission, 'by' => $grantedBy]);
            }
        }
    }

    /** @return array<int, string> */
    public function userPermissions(int $userId): array
    {
        $stmt = $this->prepare('SELECT permission FROM user_permissions WHERE user_id = :id ORDER BY permission');
        $stmt->execute(['id' => $userId]);

        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    public function grantBadge(int $userId, string $badge, ?int $grantedBy = null, ?string $expiresAt = null): void
    {
        $this->prepare(
            'INSERT INTO user_badges (user_id, badge, granted_by, expires_at) VALUES (:uid, :badge, :by, :exp)
             ON CONFLICT (user_id, badge) DO UPDATE SET granted_by = :by2, expires_at = :exp2'
        )->execute([
            'uid' => $userId, 'badge' => $badge, 'by' => $grantedBy, 'exp' => $expiresAt,
            'by2' => $grantedBy, 'exp2' => $expiresAt,
        ]);
    }

    public function revokeBadge(int $userId, string $badge): bool
    {
        $stmt = $this->prepare('DELETE FROM user_badges WHERE user_id = :uid AND badge = :badge');
        $stmt->execute(['uid' => $userId, 'badge' => $badge]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Active (unexpired) badges for a user — the `has_badge` primitive.
     *
     * @return array<int, array{badge: string, granted_by: int|null, expires_at: string|null, created_at: string}>
     */
    public function badgesForUser(int $userId, bool $activeOnly = true): array
    {
        $sql = 'SELECT badge, granted_by, expires_at, created_at FROM user_badges WHERE user_id = :id';
        if ($activeOnly) {
            $sql .= " AND (expires_at IS NULL OR expires_at > datetime('now'))";
        }
        $sql .= ' ORDER BY badge';
        $stmt = $this->prepare($sql);
        $stmt->execute(['id' => $userId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** `has_badge` — true when the user holds an unexpired badge. */
    public function hasBadge(int $userId, string $badge): bool
    {
        $stmt = $this->prepare(
            "SELECT 1 FROM user_badges WHERE user_id = :uid AND badge = :badge
             AND (expires_at IS NULL OR expires_at > datetime('now')) LIMIT 1"
        );
        $stmt->execute(['uid' => $userId, 'badge' => $badge]);

        return $stmt->fetchColumn() !== false;
    }

    /** `has_any_badge` — true when the user holds any of the given badges. */
    public function hasAnyBadge(int $userId, array $badges): bool
    {
        foreach ($badges as $badge) {
            if ($this->hasBadge($userId, (string) $badge)) {
                return true;
            }
        }

        return false;
    }

    /** Link a sub-account to its parent (parent-child tenancy). */
    public function setUserParent(int $userId, ?int $parentId): void
    {
        $this->prepare("UPDATE users SET parent_id = :pid, updated_at = datetime('now') WHERE id = :id")
            ->execute(['pid' => $parentId, 'id' => $userId]);
    }

    /** @return array<int, array<string, mixed>> */
    public function subAccounts(int $parentId): array
    {
        $stmt = $this->prepare(
            'SELECT id, name, email, role, created_at FROM users WHERE parent_id = :pid ORDER BY name'
        );
        $stmt->execute(['pid' => $parentId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // ------------------------------------------------------------------
    // Workflow engine (H.3 primitive 4)
    // ------------------------------------------------------------------

    /**
     * Upsert a workflow definition. $definition is the decoded pipeline:
     * {"stages":[{"key","label","required_permission"?,"terminal"?}],
     *  "transitions":[{"from","to","note"?}]}
     *
     * @param  array<string, mixed>  $definition
     */
    public function upsertWorkflow(string $key, string $name, array $definition): int
    {
        $this->prepare(
            'INSERT INTO workflows (key, name, definition) VALUES (:key, :name, :def)
             ON CONFLICT (key) DO UPDATE SET name = :name2, definition = :def2, updated_at = datetime(\'now\')'
        )->execute([
            'key' => $key, 'name' => $name, 'def' => json_encode($definition, JSON_THROW_ON_ERROR),
            'name2' => $name, 'def2' => json_encode($definition, JSON_THROW_ON_ERROR),
        ]);

        $stmt = $this->prepare('SELECT id FROM workflows WHERE key = :key');
        $stmt->execute(['key' => $key]);

        return (int) $stmt->fetchColumn();
    }

    /** @return array<string, mixed>|null */
    public function findWorkflowByKey(string $key): ?array
    {
        $stmt = $this->prepare('SELECT * FROM workflows WHERE key = :key');
        $stmt->execute(['key' => $key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row['definition'] = json_decode((string) $row['definition'], true);

        return $row;
    }

    /** @return array<string, mixed>|null */
    public function findWorkflowById(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM workflows WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row['definition'] = json_decode((string) $row['definition'], true);

        return $row;
    }

    /** @return array<int, array<string, mixed>> */
    public function workflows(): array
    {
        $rows = $this->query('SELECT * FROM workflows ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['definition'] = json_decode((string) $row['definition'], true);
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return int instance id
     */
    public function createWorkflowInstance(int $workflowId, string $firstStage, string $subjectType, ?string $subjectId, array $data, ?int $createdBy): int
    {
        $this->prepare(
            'INSERT INTO workflow_instances (workflow_id, subject_type, subject_id, current_stage, data, created_by)
             VALUES (:wid, :stype, :sid, :stage, :data, :by)'
        )->execute([
            'wid' => $workflowId, 'stype' => $subjectType, 'sid' => $subjectId,
            'stage' => $firstStage, 'data' => json_encode($data, JSON_THROW_ON_ERROR), 'by' => $createdBy,
        ]);

        return (int) $this->db->lastInsertId();
    }

    /** @return array<string, mixed>|null */
    public function findWorkflowInstance(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM workflow_instances WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row['data'] = json_decode((string) $row['data'], true) ?: [];

        return $row;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function workflowInstances(array $filters = []): array
    {
        $sql = 'SELECT * FROM workflow_instances WHERE 1=1';
        $params = [];
        if (isset($filters['workflow_id'])) {
            $sql .= ' AND workflow_id = :wid';
            $params['wid'] = (int) $filters['workflow_id'];
        }
        if (isset($filters['subject_type'])) {
            $sql .= ' AND subject_type = :stype';
            $params['stype'] = (string) $filters['subject_type'];
        }
        if (isset($filters['subject_id'])) {
            $sql .= ' AND subject_id = :sid';
            $params['sid'] = (string) $filters['subject_id'];
        }
        if (isset($filters['status'])) {
            $sql .= ' AND status = :status';
            $params['status'] = (string) $filters['status'];
        }
        $sql .= ' ORDER BY id DESC LIMIT 200';
        $stmt = $this->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['data'] = json_decode((string) $row['data'], true) ?: [];
        }

        return $rows;
    }

    /** Record a transition — the immutable audit event. */
    public function addWorkflowTransition(int $instanceId, ?string $fromStage, string $toStage, ?int $actorId, ?string $note): void
    {
        $this->prepare(
            'INSERT INTO workflow_transitions (instance_id, from_stage, to_stage, actor_id, note)
             VALUES (:iid, :from, :to, :actor, :note)'
        )->execute([
            'iid' => $instanceId, 'from' => $fromStage, 'to' => $toStage,
            'actor' => $actorId, 'note' => $note,
        ]);
    }

    /** @return array<int, array<string, mixed>> */
    public function workflowTransitions(int $instanceId): array
    {
        $stmt = $this->prepare('SELECT * FROM workflow_transitions WHERE instance_id = :iid ORDER BY id');
        $stmt->execute(['iid' => $instanceId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function updateWorkflowInstance(int $id, string $stage, string $status, array $data, bool $touchStage = false): void
    {
        $stageTouch = $touchStage ? ", stage_entered_at = datetime('now')" : '';
        $this->prepare(
            "UPDATE workflow_instances SET current_stage = :stage, status = :status, data = :data,
             updated_at = datetime('now'){$stageTouch} WHERE id = :id"
        )->execute([
            'stage' => $stage, 'status' => $status,
            'data' => json_encode($data, JSON_THROW_ON_ERROR), 'id' => $id,
        ]);
    }

    /** Active instances with the fields the timeout sweeper needs. */
    public function activeWorkflowInstances(): array
    {
        return $this->query(
            "SELECT id, workflow_id, subject_type, subject_id, current_stage, status,
                    stage_entered_at, data, created_by
             FROM workflow_instances WHERE status = 'active' ORDER BY id"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public function deleteUser(int $id): bool
    {
        $this->prepare('DELETE FROM user_assets WHERE user_id = :id')->execute(['id' => $id]);
        $this->prepare('DELETE FROM api_tokens WHERE user_id = :id')->execute(['id' => $id]);
        $this->prepare('DELETE FROM user_permissions WHERE user_id = :id')->execute(['id' => $id]);
        $this->prepare('DELETE FROM user_badges WHERE user_id = :id')->execute(['id' => $id]);
        $this->prepare('UPDATE users SET parent_id = NULL WHERE parent_id = :id')->execute(['id' => $id]);
        $stmt = $this->prepare('DELETE FROM users WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return $stmt->rowCount() > 0;
    }

    /** @return array<string, mixed>|null */
    public function findUserByEmailFull(string $email): ?array
    {
        $stmt = $this->prepare(
            'SELECT id, name, email, role, avatar_path, created_at, updated_at FROM users WHERE email = :email'
        );
        $stmt->execute(['email' => $email]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function setAvatarPath(int $userId, ?string $path): void
    {
        $this->prepare("UPDATE users SET avatar_path = :path, updated_at = datetime('now') WHERE id = :id")
            ->execute(['path' => $path, 'id' => $userId]);
    }

    /**
     * Record an uploaded user asset.
     *
     * @return int new asset id
     */
    public function addUserAsset(int $userId, string $name, string $path, string $assetType = 'file'): int
    {
        $this->prepare(
            'INSERT INTO user_assets (user_id, name, path, asset_type) VALUES (:uid, :name, :path, :type)'
        )->execute(['uid' => $userId, 'name' => $name, 'path' => $path, 'type' => $assetType]);

        return (int) $this->db->lastInsertId();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function userAssets(int $userId, ?string $assetType = null): array
    {
        $sql = 'SELECT id, name, path, asset_type, created_at FROM user_assets WHERE user_id = :uid';
        $params = ['uid' => $userId];
        if ($assetType !== null && $assetType !== '') {
            $sql .= ' AND asset_type = :type';
            $params['type'] = $assetType;
        }
        $sql .= ' ORDER BY id DESC';

        $stmt = $this->prepare($sql);
        $stmt->execute($params);

        $assets = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $assets[] = [
                'id' => (int) $row['id'],
                'name' => $row['name'],
                'url' => '/wasm/'.$row['path'],
                'asset_type' => $row['asset_type'],
                'created_at' => $row['created_at'],
            ];
        }

        return $assets;
    }

    /** @return array<string, mixed>|null */
    public function findUserAsset(int $assetId, int $userId): ?array
    {
        $stmt = $this->prepare(
            'SELECT id, name, path, asset_type FROM user_assets WHERE id = :id AND user_id = :uid'
        );
        $stmt->execute(['id' => $assetId, 'uid' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function deleteUserAsset(int $assetId, int $userId): bool
    {
        $stmt = $this->prepare(
            'DELETE FROM user_assets WHERE id = :id AND user_id = :uid'
        );
        $stmt->execute(['id' => $assetId, 'uid' => $userId]);

        return $stmt->rowCount() > 0;
    }

    // ------------------------------------------------------------------
    // Request log (observability: server log viewer + traffic analytics)
    // ------------------------------------------------------------------

    public function logRequest(
        string $method,
        string $path,
        int $status,
        int $durationMs,
        ?string $ip = null,
        ?string $referrer = null,
    ): void {
        $level = $status >= 500 ? 'ERROR' : ($status >= 400 ? 'WARNING' : 'INFO');
        $this->prepare(
            'INSERT INTO request_log (method, path, status, level, duration_ms, ip, referrer)
             VALUES (:method, :path, :status, :level, :duration_ms, :ip, :referrer)'
        )->execute([
            'method' => $method,
            'path' => $path,
            'status' => $status,
            'level' => $level,
            'duration_ms' => $durationMs,
            'ip' => $ip,
            'referrer' => $referrer,
        ]);
    }

    /**
     * Most-recent-first log rows for the server log viewer.
     *
     * @return array{logs: array<int, array<string, mixed>>, total: int, page: int, limit: int, pages: int}
     */
    public function recentRequestLogs(int $limit = 200, ?string $level = null, int $page = 1): array
    {
        $limit = max(1, min($limit, 1000));
        $page = max(1, $page);
        $where = '';
        $params = [];
        if ($level !== null && $level !== '') {
            $where = 'WHERE level = :level';
            $params['level'] = strtoupper($level);
        }

        $countStmt = $this->prepare(
            'SELECT COUNT(*) FROM request_log '.($level !== null && $level !== '' ? 'WHERE level = :level' : '')
        );
        if ($level !== null && $level !== '') {
            $countStmt->bindValue('level', strtoupper($level));
        }
        $countStmt->execute();
        $total = (int) $countStmt->fetchColumn();

        $stmt = $this->prepare(
            "SELECT ts AS timestamp, level, method, path, status, duration_ms
             FROM request_log {$where}
             ORDER BY id DESC LIMIT :limit OFFSET :offset"
        );
        $stmt->bindValue('limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue('offset', ($page - 1) * $limit, PDO::PARAM_INT);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['line'] = "[{$row['timestamp']}] [{$row['level']}] {$row['method']} {$row['path']} → {$row['status']} ({$row['duration_ms']}ms)";
        }
        unset($row);

        return [
            'logs' => $rows,
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'pages' => $total > 0 ? (int) ceil($total / $limit) : 0,
        ];
    }

    /**
     * Traffic analytics over the request log. A "pageview" is a GET request
     * for a non-API, non-asset path; "unique sessions" approximates distinct
     * client IPs in the window.
     *
     * @return array{pageviews: int, unique_sessions: int, top_pages: array<int, array{page_slug: string, views: int}>}
     */
    public function analyticsSummary(int $days = 7): array
    {
        $days = max(1, min($days, 365));
        $stmt = $this->prepare(
            "SELECT COUNT(*) AS pageviews, COUNT(DISTINCT ip) AS unique_sessions
             FROM request_log
             WHERE method = 'GET' AND status < 400
               AND path NOT LIKE '/api/%' AND path NOT LIKE '/wasm/%'
               AND ts >= :since"
        );
        $stmt->execute(['since' => $this->dialect->phpCutoff("-{$days} days")]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        return [
            'pageviews' => (int) ($row['pageviews'] ?? 0),
            'unique_sessions' => (int) ($row['unique_sessions'] ?? 0),
            'top_pages' => $this->analyticsPages($days, 5),
        ];
    }

    /**
     * @return array<int, array{page_slug: string, views: int}>
     */
    public function analyticsPages(int $days = 30, int $limit = 0): array
    {
        $days = max(1, min($days, 365));
        $sql = "SELECT path AS page_slug, COUNT(*) AS views
                FROM request_log
                WHERE method = 'GET' AND status < 400
                  AND path NOT LIKE '/api/%' AND path NOT LIKE '/wasm/%'
                  AND path != '/dashboard' AND path NOT LIKE '/dashboard/%'
                  AND ts >= :since
                GROUP BY path ORDER BY views DESC";
        if ($limit > 0) {
            $sql .= ' LIMIT '.(int) $limit;
        }
        $stmt = $this->prepare($sql);
        $stmt->execute(['since' => $this->dialect->phpCutoff("-{$days} days")]);

        return array_map(
            fn (array $r): array => ['page_slug' => $r['page_slug'], 'views' => (int) $r['views']],
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    /**
     * @return array<int, array{referrer: string, count: int}>
     */
    public function analyticsReferrers(int $days = 30): array
    {
        $days = max(1, min($days, 365));
        $stmt = $this->prepare(
            "SELECT referrer, COUNT(*) AS count
             FROM request_log
             WHERE referrer IS NOT NULL AND referrer != ''
               AND ts >= :since
             GROUP BY referrer ORDER BY count DESC"
        );
        $stmt->execute(['since' => $this->dialect->phpCutoff("-{$days} days")]);

        // Admin surfaces aren't visitor traffic — drop referrers whose
        // path is the dashboard before applying the display limit.
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (self::isDashboardReferrer((string) $r['referrer'])) {
                continue;
            }
            $rows[] = ['referrer' => $r['referrer'], 'count' => (int) $r['count']];
            if (count($rows) >= 20) {
                break;
            }
        }

        return $rows;
    }

    /**
     * Is this referrer URL (or path) the site's own dashboard? Matches
     * `/dashboard` and anything under it; unparseable values are kept.
     */
    private static function isDashboardReferrer(string $referrer): bool
    {
        $path = parse_url($referrer, PHP_URL_PATH);
        if (! is_string($path)) {
            return false;
        }

        return $path === '/dashboard' || str_starts_with($path, '/dashboard/');
    }

    /** Unix timestamp of the oldest logged request, or null when empty. */
    public function oldestRequestAt(): ?int
    {
        $row = $this->query('SELECT ts FROM request_log ORDER BY id ASC LIMIT 1')->fetchColumn();
        $parsed = $row ? strtotime((string) $row) : false;

        return $parsed !== false ? $parsed : null;
    }

    public function requestCount(): int
    {
        return (int) $this->query('SELECT COUNT(*) FROM request_log')->fetchColumn();
    }

    public function requestCountSince(string $since, ?int $minStatus = 200): int
    {
        $sql = 'SELECT COUNT(*) FROM request_log WHERE ts >= :since';
        if ($minStatus !== null) {
            $sql .= ' AND status >= :min_status';
        }
        $stmt = $this->prepare($sql);
        $stmt->bindValue('since', $this->dialect->phpCutoff($since) ?? $since);
        if ($minStatus !== null) {
            $stmt->bindValue('min_status', $minStatus, PDO::PARAM_INT);
        }
        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    // ------------------------------------------------------------------
    // Section contents (per-section editable content rows, dashboard CMS)
    // ------------------------------------------------------------------

    /**
     * Content rows for a page (or all pages when null), newest first.
     * `data` is decoded to an array for API consumers.
     *
     * @return array<int, array<string, mixed>>
     */
    public function recordMeshTelemetryEvent(string $eventType): void
    {
        if (! in_array($eventType, ['received', 'passthrough'], true)) {
            throw new \InvalidArgumentException('Unsupported mesh telemetry event type.');
        }

        $this->prepare('INSERT INTO mesh_telemetry_events (event_type) VALUES (:event_type)')
            ->execute(['event_type' => $eventType]);
        $this->prepare('DELETE FROM mesh_telemetry_events WHERE occurred_at < :cutoff')
            ->execute(['cutoff' => $this->dialect->phpCutoff('-1 day')]);
    }

    /** @return array{received: int, passthrough: int} */
    public function meshTelemetryCountsLastHour(): array
    {
        $stmt = $this->prepare(
            'SELECT event_type, COUNT(*) AS count
             FROM mesh_telemetry_events
             WHERE occurred_at >= :cutoff
             GROUP BY event_type'
        );
        $stmt->execute(['cutoff' => $this->dialect->phpCutoff('-1 hour')]);
        $counts = ['received' => 0, 'passthrough' => 0];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (array_key_exists($row['event_type'], $counts)) {
                $counts[$row['event_type']] = (int) $row['count'];
            }
        }

        return $counts;
    }

    /** @return array<string, int|string> */
    public function statsSummary(bool $meshEnabled = true): array
    {
        $totalHits = (int) $this->query('SELECT COUNT(*) FROM request_log')->fetchColumn();
        $uniqueVisitors = (int) $this->query(
            "SELECT COUNT(DISTINCT ip) FROM request_log WHERE ip IS NOT NULL AND ip != ''"
        )->fetchColumn();
        $attachedNodes = count($this->peers());
        $meshEvents = $this->meshTelemetryCountsLastHour();

        return [
            'total_hits' => $totalHits,
            'unique_visitors' => $uniqueVisitors,
            'unique_nodes' => $uniqueVisitors,
            'attached_nodes' => $attachedNodes,
            'relay_status' => ! $meshEnabled ? 'OFF' : ($attachedNodes > 0 ? 'READY' : 'STANDBY'),
            'messages_received_last_hour' => $meshEvents['received'],
            'passthrough_last_hour' => $meshEvents['passthrough'],
            // Retained for older clients; it is recent HTTP traffic, not
            // a Reverb connection count.
            'active_connections' => $this->requestCountSince('-60 seconds', 200),
        ];
    }

    public function sectionContents(?string $pageSlug = null): array
    {
        $sql = 'SELECT * FROM section_contents';
        $params = [];
        if ($pageSlug !== null) {
            $sql .= ' WHERE page_slug = :page_slug';
            $params['page_slug'] = $pageSlug;
        }
        $sql .= ' ORDER BY id DESC';

        $stmt = $this->prepare($sql);
        $stmt->execute($params);

        return array_map(
            fn (array $row): array => $this->decodeSectionContentRow($row),
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    /** @return array<string, mixed>|null */
    public function findSectionContent(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM section_contents WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->decodeSectionContentRow($row);
    }

    /**
     * Published content row for a page section, or null. Matches page_slug
     * against either the page slug or route (callers pass whichever they have).
     *
     * @return array<string, mixed>|null
     */
    public function publishedSectionContent(string $pageSlug, string $sectionId): ?array
    {
        $stmt = $this->prepare(
            "SELECT * FROM section_contents
             WHERE page_slug = :page_slug AND section_id = :section_id AND status = 'published'
             ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute(['page_slug' => $pageSlug, 'section_id' => $sectionId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->decodeSectionContentRow($row);
    }

    /** @param array<string, mixed> $input @return int new row id */
    public function createSectionContent(array $input): int
    {
        $this->prepare(
            'INSERT INTO section_contents (page_slug, section_id, type, data, status, share_scope)
             VALUES (:page_slug, :section_id, :type, :data, :status, :share_scope)'
        )->execute([
            'page_slug' => (string) ($input['page_slug'] ?? ''),
            'section_id' => (string) ($input['section_id'] ?? ''),
            'type' => (string) ($input['type'] ?? 'text'),
            'data' => json_encode($input['data'] ?? new stdClass, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'status' => (string) ($input['status'] ?? 'published'),
            'share_scope' => (string) ($input['share_scope'] ?? 'public'),
        ]);

        return (int) $this->db->lastInsertId();
    }

    /** @param array<string, mixed> $updates */
    public function updateSectionContent(int $id, array $updates): bool
    {
        $fields = [];
        $params = ['id' => $id];
        foreach (['page_slug', 'section_id', 'type', 'status', 'share_scope'] as $col) {
            if (array_key_exists($col, $updates)) {
                $fields[] = "{$col} = :{$col}";
                $params[$col] = (string) $updates[$col];
            }
        }
        if (array_key_exists('data', $updates)) {
            $fields[] = 'data = :data';
            $params['data'] = json_encode($updates['data'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        if ($fields === []) {
            return $this->findSectionContent($id) !== null;
        }

        $stmt = $this->prepare(
            'UPDATE section_contents SET '.implode(', ', $fields).", updated_at = datetime('now') WHERE id = :id"
        );
        $stmt->execute($params);

        return $stmt->rowCount() > 0 || $this->findSectionContent($id) !== null;
    }

    public function deleteSectionContent(int $id): bool
    {
        $stmt = $this->prepare('DELETE FROM section_contents WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return $stmt->rowCount() > 0;
    }

    // ------------------------------------------------------------------
    // Website requests ("build a website" wizard + admin review queue)
    // ------------------------------------------------------------------

    /** @param array<string, mixed> $input @return array<string, mixed> created row */
    public function createWebsiteRequest(array $input): array
    {
        $token = bin2hex(random_bytes(24));
        $this->prepare(
            'INSERT INTO website_requests
                (token, contact_name, contact_email, business_name, website_type, requested_config)
             VALUES (:token, :contact_name, :contact_email, :business_name, :website_type, :requested_config)'
        )->execute([
            'token' => $token,
            'contact_name' => (string) ($input['contact_name'] ?? ''),
            'contact_email' => (string) ($input['contact_email'] ?? ''),
            'business_name' => (string) ($input['business_name'] ?? ''),
            'website_type' => (string) ($input['website_type'] ?? 'single'),
            'requested_config' => json_encode($input['requested_config'] ?? new stdClass, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]);
        $id = (int) $this->db->lastInsertId();

        return $this->findWebsiteRequest($id) ?? ['id' => $id, 'token' => $token];
    }

    /** @return array{data: array<int, array<string, mixed>>, total: int, per_page: int, current_page: int, last_page: int} */
    public function websiteRequestsPage(string $status = 'pending', int $perPage = 20, int $page = 1): array
    {
        $perPage = max(1, min($perPage, 100));
        $page = max(1, $page);
        $where = $status !== 'all' ? 'WHERE status = :status' : '';
        $params = $status !== 'all' ? ['status' => $status] : [];

        $countStmt = $this->prepare('SELECT COUNT(*) FROM website_requests '.$where);
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $stmt = $this->prepare(
            'SELECT * FROM website_requests '.$where.' ORDER BY id DESC LIMIT :limit OFFSET :offset'
        );
        $stmt->bindValue('limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue('offset', ($page - 1) * $perPage, PDO::PARAM_INT);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->execute();

        return [
            'data' => array_map(
                fn (array $row): array => $this->decodeWebsiteRequestRow($row),
                $stmt->fetchAll(PDO::FETCH_ASSOC)
            ),
            'total' => $total,
            'per_page' => $perPage,
            'current_page' => $page,
            'last_page' => $total > 0 ? (int) ceil($total / $perPage) : 0,
        ];
    }

    /** @return array<string, mixed>|null */
    public function findWebsiteRequest(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM website_requests WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->decodeWebsiteRequestRow($row);
    }

    /** @return array<string, mixed>|null */
    public function reviewWebsiteRequest(int $id, string $status, ?string $notes, ?int $reviewerId, ?string $domain = null): ?array
    {
        $this->prepare(
            "UPDATE website_requests SET status = :status, notes = :notes,
                reviewed_by = :reviewer, reviewed_at = datetime('now'),
                domain = COALESCE(:domain, domain), updated_at = datetime('now')
             WHERE id = :id"
        )->execute([
            'status' => $status,
            'notes' => $notes,
            'reviewer' => $reviewerId,
            'domain' => $domain,
            'id' => $id,
        ]);

        return $this->findWebsiteRequest($id);
    }

    /** Count requests matching method+path from an IP since a SQL interval. */
    public function countRequestsSince(string $method, string $path, ?string $ip, string $since): int
    {
        $sql = 'SELECT COUNT(*) FROM request_log
                WHERE method = :method AND path = :path AND ts >= :since';
        $params = ['method' => $method, 'path' => $path, 'since' => $this->dialect->phpCutoff($since) ?? $since];
        if ($ip !== null) {
            $sql .= ' AND ip = :ip';
            $params['ip'] = $ip;
        }
        $stmt = $this->prepare($sql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function decodeWebsiteRequestRow(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['reviewed_by'] = $row['reviewed_by'] !== null ? (int) $row['reviewed_by'] : null;
        $decoded = json_decode((string) $row['requested_config'], true);
        $row['requested_config'] = is_array($decoded) ? $decoded : [];

        return $row;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function decodeSectionContentRow(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['data'] = json_decode((string) $row['data'], true) ?: [];

        return $row;
    }

    // ------------------------------------------------------------------
    // Peers (gossip-discovered nodes, for the node monitor widget)
    // ------------------------------------------------------------------

    /**
     * Reputation score at or above which a peer is automatically trusted
     * (a trust relationship scoped to this node↔peer pair).
     */
    public const PEER_TRUST_THRESHOLD = 5.0;

    /**
     * @param  array<int, string>|null  $caps  capability ids advertised by
     *                                         the peer (W.3 discovery), stored as JSON
     */
    public function upsertPeer(string $peerId, ?string $address = null, float $reputationScore = 0.0, ?array $caps = null): void
    {
        $this->prepare(
            "INSERT INTO peers (peer_id, address, reputation_score, caps, last_seen)
             VALUES (:peer_id, :address, :reputation, :caps, datetime('now'))
             ON CONFLICT(peer_id) DO UPDATE SET
                address = COALESCE(excluded.address, peers.address),
                reputation_score = MAX(peers.reputation_score, excluded.reputation_score),
                caps = COALESCE(excluded.caps, peers.caps),
                stale = 0,
                last_seen = datetime('now')"
        )->execute([
            'peer_id' => $peerId,
            'address' => $address,
            'reputation' => $reputationScore,
            'caps' => $caps === null ? null : json_encode(array_values($caps)),
        ]);

        $this->evaluatePeerTrust($peerId);
    }

    /**
     * W.3.0 transitive peer learning: record a secondhand address hint
     * learned from a peer_discovery trusted_peers claim. A hint fills
     * in an unknown address only — it never overwrites direct evidence,
     * never touches last_seen/stale/reputation (a relay's claim is not
     * proof of life; direct contact re-scores on first hello).
     */
    public function hintPeer(string $peerId, string $address): void
    {
        $this->prepare(
            'INSERT INTO peers (peer_id, address, reputation_score)
             VALUES (:peer_id, :address, 0)
             ON CONFLICT(peer_id) DO UPDATE SET
                address = COALESCE(peers.address, excluded.address)'
        )->execute(['peer_id' => $peerId, 'address' => $address]);
    }

    /**
     * W.3 stale-peer detection: flag peers whose last_seen evidence is
     * older than $olderThanSeconds. Stale peers are skipped for gossip
     * fan-out but remain routable for mailbox store-and-forward —
     * silence is not death. Any subsequent upsertPeer() (gossip contact,
     * discovery) clears the flag via the ON CONFLICT clause.
     *
     * @return int number of peers newly marked stale
     */
    public function markStalePeers(int $olderThanSeconds): int
    {
        $cutoff = gmdate('Y-m-d H:i:s', time() - $olderThanSeconds);
        $stmt = $this->prepare(
            'UPDATE peers SET stale = 1
             WHERE stale = 0 AND last_seen < :cutoff'
        );
        $stmt->execute(['cutoff' => $cutoff]);

        return $stmt->rowCount();
    }

    /**
     * W.3: mark a single peer stale by its stored address — used when
     * delivery evidence (dead-lettered gossip) indicts a peer faster
     * than the silence-based sweep. Contact via upsertPeer() clears it.
     */
    public function markPeerStaleByAddress(string $address): bool
    {
        $stmt = $this->prepare(
            "UPDATE peers SET stale = 1
             WHERE stale = 0 AND rtrim(address, '/') = :address"
        );
        $stmt->execute(['address' => rtrim($address, '/')]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Bootstrap trust: used for the control plane, which every node
     * trusts by default. Not subject to the automatic threshold rule.
     */
    public function bootstrapTrustedPeer(string $peerId, string $address, float $trustLevel = 100.0): void
    {
        $this->upsertPeer($peerId, $address, $trustLevel);
        $this->prepare(
            "UPDATE peers SET trust_level = :level, trust_source = 'bootstrap',
                trusted_at = COALESCE(trusted_at, datetime('now'))
             WHERE peer_id = :peer_id"
        )->execute(['peer_id' => $peerId, 'level' => $trustLevel]);
    }

    /**
     * Apply a local trust delta to a peer's reputation (clamped 0–100).
     * Used for observed fetch outcomes — e.g. template serving — where a
     * peer's success/failure should move trust up or down. Re-runs the
     * automatic trust evaluation afterwards.
     */
    public function adjustPeerReputation(string $peerId, float $delta): void
    {
        $this->prepare(
            'UPDATE peers SET reputation_score = MIN(100.0, MAX(0.0, reputation_score + :delta))
             WHERE peer_id = :peer_id'
        )->execute(['peer_id' => $peerId, 'delta' => $delta]);

        $this->evaluatePeerTrust($peerId);
    }

    /**
     * Automatic trust: once this node's estimation of a peer (the
     * per-relationship reputation_score) exceeds PEER_TRUST_THRESHOLD,
     * record a trust relationship. Never downgrades a bootstrap trust.
     */
    private function evaluatePeerTrust(string $peerId): void
    {
        $this->prepare(
            "UPDATE peers SET
                trust_level = reputation_score,
                trust_source = 'auto',
                trusted_at = COALESCE(trusted_at, datetime('now'))
             WHERE peer_id = :peer_id
               AND reputation_score > :threshold
               AND (trust_source IS NULL OR trust_source = 'auto')"
        )->execute(['peer_id' => $peerId, 'threshold' => self::PEER_TRUST_THRESHOLD]);
    }

    /** @return array<int, array<string, mixed>> */
    public function peers(): array
    {
        return $this->query(
            'SELECT peer_id, address, reputation_score, trust_level, trust_source, trusted_at, first_seen, last_seen, caps, stale FROM peers ORDER BY last_seen DESC'
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * W.5 capability discovery: peers advertising a service capability
     * (attested caps evidence — routing hint, never authorization).
     * Stale peers excluded: dead endpoints can't take workloads.
     *
     * @return array<int, array<string, mixed>>
     */
    public function peersByCapability(string $capability): array
    {
        $out = [];
        foreach ($this->peers() as $peer) {
            if (! empty($peer['stale'])) {
                continue;
            }
            $caps = json_decode((string) ($peer['caps'] ?? ''), true);
            if (is_array($caps) && in_array($capability, $caps, true)) {
                $out[] = $peer;
            }
        }

        return $out;
    }

    /**
     * Tiny KV store for node-local state that must survive across
     * requests (php -S bootstraps the app per request, so in-memory
     * state does not persist). Used for the gossip heartbeat timestamp
     * and the cached reputation token.
     */
    public function kvGet(string $key): ?string
    {
        $stmt = $this->prepare('SELECT value FROM node_kv WHERE `key` = :key');
        $stmt->execute(['key' => $key]);
        $value = $stmt->fetchColumn();

        return $value === false ? null : (string) $value;
    }

    public function kvSet(string $key, string $value): void
    {
        $this->prepare(
            'INSERT INTO node_kv (`key`, value) VALUES (:key, :value)
             ON CONFLICT(`key`) DO UPDATE SET value = excluded.value'
        )->execute(['key' => $key, 'value' => $value]);
    }

    /**
     * Delete every node_kv row whose key starts with $prefix.
     * Returns the number of rows removed.
     */
    public function kvDeletePrefix(string $prefix): int
    {
        $stmt = $this->prepare('DELETE FROM node_kv WHERE `key` LIKE :p');
        $stmt->execute(['p' => $prefix.'%']);

        return $stmt->rowCount();
    }

    /**
     * Wipe all village world state — settlements, memberships, vouches,
     * petitions, posts, events, resources and guilds. The `villages`
     * table itself is cleared too: the default village re-provisions
     * on the next request and hosted villages must be re-hosted, which
     * is exactly what a from-scratch world reset should do. Node-level
     * commerce (guild_listings) and user accounts are untouched.
     *
     * @return array<string, int> table => rows deleted
     */
    public function resetVillageWorld(): array
    {
        $tables = [
            'village_inventory',
            'village_guild_members',
            'village_guilds',
            'village_resources',
            'village_events',
            'village_posts',
            'village_petitions',
            'vouches',
            'village_memberships',
            'villages',
        ];
        $deleted = [];
        foreach ($tables as $table) {
            $deleted[$table] = (int) $this->db
                ->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
            $this->exec("DELETE FROM {$table}");
        }

        return $deleted;
    }

    /**
     * Wipe village community content — posts (journals), events,
     * petitions, resource claims and guild discussion threads — while
     * keeping settlements, memberships, guild shells and user accounts.
     * Used by geomap reseed: a fresh world shouldn't inherit the old
     * map's notice boards, but the community itself survives.
     *
     * @return array<string, int> table => rows deleted
     */
    public function clearVillageCommunityContent(): array
    {
        $tables = [
            'village_guild_posts',
            'village_resources',
            'village_events',
            'village_posts',
            'village_petitions',
        ];
        $deleted = [];
        foreach ($tables as $table) {
            $deleted[$table] = (int) $this->db
                ->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
            $this->exec("DELETE FROM {$table}");
        }

        return $deleted;
    }

    // ------------------------------------------------------------------
    // Reputation & trust (P2P widgets)
    // ------------------------------------------------------------------

    /**
     * Apply a reputation delta to a user and record the history row.
     * Score is clamped to [0, 100]. Returns the new score.
     */
    public function applyReputationDelta(
        int $userId,
        float $delta,
        string $reason,
        ?int $changedBy = null,
        array $metadata = [],
    ): float {
        $user = $this->findUser($userId);
        if ($user === null) {
            throw new \RuntimeException("User {$userId} not found");
        }

        $previous = (float) ($user['reputation_score'] ?? 0.0);
        $newScore = max(0.0, min(100.0, $previous + $delta));

        $this->prepare(
            "UPDATE users SET reputation_score = :score, last_activity = datetime('now'), updated_at = datetime('now') WHERE id = :id"
        )->execute(['score' => $newScore, 'id' => $userId]);

        $this->prepare(
            'INSERT INTO reputation_history (user_id, score_change, previous_score, new_score, reason, changed_by, metadata)
             VALUES (:user_id, :change, :prev, :new, :reason, :changed_by, :metadata)'
        )->execute([
            'user_id' => $userId,
            'change' => round($delta, 2),
            'prev' => round($previous, 2),
            'new' => round($newScore, 2),
            'reason' => $reason,
            'changed_by' => $changedBy !== null ? (string) $changedBy : null,
            'metadata' => $metadata !== [] ? json_encode($metadata) : null,
        ]);

        return $newScore;
    }

    /**
     * Paginated reputation history for a user, newest first.
     *
     * @return array{data: array<int, array<string, mixed>>, total: int, per_page: int, current_page: int, last_page: int}
     */
    public function reputationHistoryPage(int $userId, int $perPage = 20, int $page = 1): array
    {
        $perPage = max(1, min(100, $perPage));
        $page = max(1, $page);

        $count = $this->prepare('SELECT COUNT(*) AS c FROM reputation_history WHERE user_id = :id');
        $count->execute(['id' => $userId]);
        $total = (int) $count->fetch(PDO::FETCH_ASSOC)['c'];

        $stmt = $this->prepare(
            'SELECT id, user_id, score_change, previous_score, new_score, reason, changed_by, metadata, created_at
             FROM reputation_history WHERE user_id = :id ORDER BY id DESC LIMIT :limit OFFSET :offset'
        );
        $stmt->bindValue('id', $userId, PDO::PARAM_INT);
        $stmt->bindValue('limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue('offset', ($page - 1) * $perPage, PDO::PARAM_INT);
        $stmt->execute();

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['score_change'] = (float) $row['score_change'];
            $row['previous_score'] = (float) $row['previous_score'];
            $row['new_score'] = (float) $row['new_score'];
            $row['metadata'] = $row['metadata'] !== null ? json_decode($row['metadata'], true) : null;
        }

        return [
            'data' => $rows,
            'total' => $total,
            'per_page' => $perPage,
            'current_page' => $page,
            'last_page' => max(1, (int) ceil($total / $perPage)),
        ];
    }

    /** @return array<string, mixed>|null Relationship between two users regardless of order/status. */
    public function findTrustRelationship(int $userA, int $userB): ?array
    {
        $stmt = $this->prepare(
            'SELECT * FROM trust_relationships
             WHERE (peer1_id = :a AND peer2_id = :b) OR (peer1_id = :b2 AND peer2_id = :a2)
             ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute(['a' => $userA, 'b' => $userB, 'b2' => $userB, 'a2' => $userA]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->decodeTrustRow($row);
    }

    /** @return array{data: array<int, array<string, mixed>>, total: int, per_page: int, current_page: int, last_page: int} */
    public function trustRelationshipsForUser(int $userId, string $status = 'active', int $perPage = 20, int $page = 1): array
    {
        $perPage = max(1, min(100, $perPage));
        $page = max(1, $page);

        $count = $this->prepare(
            'SELECT COUNT(*) AS c FROM trust_relationships
             WHERE (peer1_id = :id OR peer2_id = :id2) AND status = :status'
        );
        $count->execute(['id' => $userId, 'id2' => $userId, 'status' => $status]);
        $total = (int) $count->fetch(PDO::FETCH_ASSOC)['c'];

        $stmt = $this->prepare(
            'SELECT * FROM trust_relationships
             WHERE (peer1_id = :id OR peer2_id = :id2) AND status = :status
             ORDER BY established_at DESC LIMIT :limit OFFSET :offset'
        );
        $stmt->bindValue('id', $userId, PDO::PARAM_INT);
        $stmt->bindValue('id2', $userId, PDO::PARAM_INT);
        $stmt->bindValue('status', $status, PDO::PARAM_STR);
        $stmt->bindValue('limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue('offset', ($page - 1) * $perPage, PDO::PARAM_INT);
        $stmt->execute();

        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[] = $this->decodeTrustRow($row, $userId);
        }

        return [
            'data' => $rows,
            'total' => $total,
            'per_page' => $perPage,
            'current_page' => $page,
            'last_page' => max(1, (int) ceil($total / $perPage)),
        ];
    }

    /** @return array<string, mixed>|null */
    public function createTrustRelationship(int $peer1Id, int $peer2Id, float $trustLevel, string $signature): ?array
    {
        $this->prepare(
            "INSERT INTO trust_relationships (peer1_id, peer2_id, trust_level, signature, established_at, last_verified)
             VALUES (:p1, :p2, :level, :sig, datetime('now'), datetime('now'))"
        )->execute(['p1' => $peer1Id, 'p2' => $peer2Id, 'level' => $trustLevel, 'sig' => $signature]);

        return $this->findTrustRelationship($peer1Id, $peer2Id);
    }

    /** @return array<string, mixed>|null */
    public function findTrustRelationshipById(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM trust_relationships WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->decodeTrustRow($row);
    }

    public function touchTrustRelationship(int $id): void
    {
        $this->prepare("UPDATE trust_relationships SET last_verified = datetime('now'), updated_at = datetime('now') WHERE id = :id")
            ->execute(['id' => $id]);
    }

    public function setTrustRelationshipStatus(int $id, string $status): void
    {
        $this->prepare("UPDATE trust_relationships SET status = :status, updated_at = datetime('now') WHERE id = :id")
            ->execute(['status' => $status, 'id' => $id]);
    }

    // ------------------------------------------------------------------
    // Digital commons resources
    // ------------------------------------------------------------------

    /** @return array{data: array<int, array<string, mixed>>, total: int, per_page: int, current_page: int, last_page: int} */
    public function dcResourcesPage(?string $type = null, ?string $category = null, int $perPage = 20, int $page = 1, ?string $group = null): array
    {
        $perPage = max(1, min(100, $perPage));
        $page = max(1, $page);
        $filter = $this->dcResourceFilter($type, $category, $group);
        $where = $filter['where'];
        $params = $filter['params'];

        $count = $this->prepare("SELECT COUNT(*) AS c FROM dc_resources{$where}");
        $count->execute($params);
        $total = (int) $count->fetch(PDO::FETCH_ASSOC)['c'];

        $stmt = $this->prepare(
            "SELECT * FROM dc_resources{$where} ORDER BY id DESC LIMIT :limit OFFSET :offset"
        );
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue('limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue('offset', ($page - 1) * $perPage, PDO::PARAM_INT);
        $stmt->execute();

        return [
            'data' => array_map([$this, 'decodeDcResource'], $stmt->fetchAll(PDO::FETCH_ASSOC)),
            'total' => $total,
            'per_page' => $perPage,
            'current_page' => $page,
            'last_page' => max(1, (int) ceil($total / $perPage)),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public function dcSearch(array $filters): array
    {
        $where = ["status = 'published'"];
        $params = [];

        if (! empty($filters['q'])) {
            $where[] = '(name LIKE :q OR description LIKE :q2)';
            $params['q'] = '%'.$filters['q'].'%';
            $params['q2'] = '%'.$filters['q'].'%';
        }
        if (! empty($filters['type'])) {
            $where[] = 'type = :type';
            $params['type'] = $filters['type'];
        }
        if (! empty($filters['tags'])) {
            $where[] = 'tags LIKE :tags';
            $params['tags'] = '%"'.str_replace('"', '', (string) $filters['tags']).'"%';
        }
        if (! empty($filters['license'])) {
            $where[] = 'license = :license';
            $params['license'] = $filters['license'];
        }
        if (isset($filters['min_rating'])) {
            $where[] = 'rating_avg >= :min_rating';
            $params['min_rating'] = (float) $filters['min_rating'];
        }

        $sql = 'SELECT * FROM dc_resources WHERE '.implode(' AND ', $where).' ORDER BY rating_avg DESC, downloads DESC LIMIT 50';
        $stmt = $this->prepare($sql);
        $stmt->execute($params);

        return array_map([$this, 'decodeDcResource'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array<int, array<string, mixed>> */
    public function dcTrending(int $limit = 10): array
    {
        $stmt = $this->query(
            "SELECT * FROM dc_resources WHERE status = 'published'
             ORDER BY downloads DESC, rating_avg DESC LIMIT ".max(1, min(50, $limit))
        );

        return array_map([$this, 'decodeDcResource'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array<int, string> */
    public function dcTags(): array
    {
        $tags = [];
        foreach ($this->query("SELECT tags FROM dc_resources WHERE status = 'published'") as $row) {
            foreach ((array) json_decode((string) $row['tags'], true) as $tag) {
                $tags[$tag] = ($tags[$tag] ?? 0) + 1;
            }
        }
        arsort($tags);

        return array_map(static fn (string $tag, int $count): array => ['tag' => $tag, 'count' => $count],
            array_keys($tags), $tags);
    }

    /** @return array<int, string> */
    public function dcCategories(): array
    {
        $stmt = $this->query(
            "SELECT DISTINCT category FROM dc_resources WHERE status = 'published' AND category IS NOT NULL AND category != '' ORDER BY category"
        );

        return array_map(static fn (array $row): string => (string) $row['category'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    // ------------------------------------------------------------------
    // Commons groups
    // ------------------------------------------------------------------

    /** @return array<int, array<string, mixed>> */
    public function dcGroups(): array
    {
        $stmt = $this->query(
            'SELECT g.*, '.
            '(SELECT COUNT(*) FROM dc_group_members m WHERE m.group_id = g.id) AS member_count, '.
            "(SELECT COUNT(*) FROM dc_resources r WHERE r.group_slug = g.slug AND r.status = 'published') AS resource_count ".
            'FROM dc_groups g ORDER BY g.name'
        );

        return array_map([$this, 'decodeDcGroup'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array<string, mixed>|null */
    public function findDcGroup(string $slug): ?array
    {
        $stmt = $this->prepare(
            'SELECT g.*, '.
            '(SELECT COUNT(*) FROM dc_group_members m WHERE m.group_id = g.id) AS member_count, '.
            "(SELECT COUNT(*) FROM dc_resources r WHERE r.group_slug = g.slug AND r.status = 'published') AS resource_count ".
            'FROM dc_groups g WHERE g.slug = :slug'
        );
        $stmt->execute(['slug' => $slug]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->decodeDcGroup($row);
    }

    /**
     * Create a group; returns the new id or null when the slug is taken.
     *
     * @param  array<string, mixed>  $input
     */
    public function createDcGroup(array $input, ?int $userId): ?int
    {
        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '') {
            return null;
        }
        $slug = trim((string) ($input['slug'] ?? ''));
        if ($slug === '') {
            $slug = strtolower(trim((string) preg_replace('/[^a-zA-Z0-9]+/', '-', $name), '-'));
        }
        if ($slug === '' || $this->findDcGroup($slug) !== null) {
            return null;
        }
        $this->prepare(
            'INSERT INTO dc_groups (slug, name, description, created_by) VALUES (:slug, :name, :description, :by)'
        )->execute([
            'slug' => $slug,
            'name' => $name,
            'description' => ($input['description'] ?? '') !== '' ? (string) $input['description'] : null,
            'by' => $userId,
        ]);

        return (int) $this->db->lastInsertId();
    }

    /** Commons group linked to an organization (Workstream O). */
    public function dcGroupByOrgId(int $orgId): ?array
    {
        $stmt = $this->prepare('SELECT * FROM dc_groups WHERE org_id = :o LIMIT 1');
        $stmt->execute(['o' => $orgId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->decodeDcGroup($row);
    }

    /** Link (or relink) a commons group to an organization. */
    public function setDcGroupOrg(int $groupId, ?int $orgId): void
    {
        $this->prepare('UPDATE dc_groups SET org_id = :o WHERE id = :id')
            ->execute(['o' => $orgId, 'id' => $groupId]);
    }

    /** Idempotent group creation for site-definition-declared groups. */
    public function ensureDcGroup(array $input, ?int $userId = null): ?string
    {
        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '') {
            return null;
        }
        $slug = trim((string) ($input['slug'] ?? ''));
        if ($slug === '') {
            $slug = strtolower(trim((string) preg_replace('/[^a-zA-Z0-9]+/', '-', $name), '-'));
        }
        if ($this->findDcGroup($slug) !== null) {
            return $slug;
        }
        $this->createDcGroup(['slug' => $slug, 'name' => $name, 'description' => $input['description'] ?? null], $userId);

        return $slug;
    }

    public function dcGroupJoin(string $slug, int $userId): bool
    {
        $group = $this->findDcGroup($slug);
        if ($group === null) {
            return false;
        }
        $this->prepare(
            'INSERT OR IGNORE INTO dc_group_members (group_id, user_id) VALUES (:gid, :uid)'
        )->execute(['gid' => (int) $group['id'], 'uid' => $userId]);

        return true;
    }

    public function dcGroupLeave(string $slug, int $userId): bool
    {
        $group = $this->findDcGroup($slug);
        if ($group === null) {
            return false;
        }
        $this->prepare(
            'DELETE FROM dc_group_members WHERE group_id = :gid AND user_id = :uid'
        )->execute(['gid' => (int) $group['id'], 'uid' => $userId]);

        return true;
    }

    /** @return array<int, int> user ids belonging to the group */
    public function dcGroupMemberIds(string $slug): array
    {
        $group = $this->findDcGroup($slug);
        if ($group === null) {
            return [];
        }
        $stmt = $this->prepare('SELECT user_id FROM dc_group_members WHERE group_id = :gid');
        $stmt->execute(['gid' => (int) $group['id']]);

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function decodeDcGroup(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['member_count'] = (int) ($row['member_count'] ?? 0);
        $row['resource_count'] = (int) ($row['resource_count'] ?? 0);

        return $row;
    }

    /** @return array<string, mixed>|null */
    public function findDcResource(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM dc_resources WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->decodeDcResource($row);
    }

    /**
     * Canonical content hash for a dc_resource row — sha256 over the
     * attested fields with recursively key-sorted JSON. Any downstream
     * copy can be verified bit-for-bit via /resources/{id}/verify.
     */
    public function dcContentHash(array $row): string
    {
        $payload = $row['payload'] ?? null;
        if (is_string($payload)) {
            $payload = json_decode($payload, true);
        }
        $canonical = [
            'name' => $row['name'] ?? null,
            'type' => $row['type'] ?? null,
            'category' => $row['category'] ?? null,
            'description' => $row['description'] ?? null,
            'license' => $row['license'] ?? null,
            'permission_level' => $row['permission_level'] ?? null,
            'tags' => $row['tags'] ?? null,
            'payload' => $payload,
            'file_path' => $row['file_path'] ?? null,
            'original_name' => $row['original_name'] ?? null,
            'file_size' => $row['file_size'] ?? null,
            'mime' => $row['mime'] ?? null,
        ];
        $this->canonicalize($canonical);

        return hash('sha256', json_encode($canonical, JSON_UNESCAPED_SLASHES));
    }

    private function canonicalize(array &$data): void
    {
        foreach ($data as &$v) {
            if (is_array($v)) {
                $this->canonicalize($v);
            }
        }
        if (! array_is_list($data)) {
            ksort($data);
        }
    }

    /** Persist the content hash for a resource row (post-write). */
    public function stampDcContentHash(int $id): void
    {
        $row = $this->prepare('SELECT * FROM dc_resources WHERE id = :id');
        $row->execute(['id' => $id]);
        $r = $row->fetch(PDO::FETCH_ASSOC);
        if ($r === false) {
            return;
        }
        $this->prepare('UPDATE dc_resources SET content_hash = :h WHERE id = :id')
            ->execute(['h' => $this->dcContentHash($r), 'id' => $id]);
    }

    /** @param array<string, mixed> $input */
    public function createDcResource(array $input, ?int $ownerId): int
    {
        $this->prepare(
            'INSERT INTO dc_resources (owner_id, name, type, category, description, license, permission_level, tags, payload, group_slug)
             VALUES (:owner, :name, :type, :category, :description, :license, :perm, :tags, :payload, :group_slug)'
        )->execute([
            'owner' => $ownerId,
            'name' => (string) ($input['name'] ?? 'Untitled'),
            'type' => (string) ($input['type'] ?? 'file'),
            'category' => $input['category'] ?? null,
            'group_slug' => ($input['group_slug'] ?? '') !== '' ? (string) $input['group_slug'] : null,
            'description' => $input['description'] ?? null,
            'license' => $input['license'] ?? null,
            'perm' => (string) ($input['permission_level'] ?? 'public'),
            'tags' => json_encode($this->dcTagsArray($input['tags'] ?? [])),
            'payload' => isset($input['payload']) && is_array($input['payload'])
                ? json_encode($input['payload']) : null,
        ]);
        $id = (int) $this->db->lastInsertId();
        $this->stampDcContentHash($id);

        return $id;
    }

    /** @param array<string, mixed> $updates */
    public function updateDcResource(int $id, array $updates): bool
    {
        $allowed = ['name', 'type', 'category', 'description', 'license', 'permission_level', 'status', 'group_slug'];
        $sets = [];
        $params = ['id' => $id];
        foreach ($allowed as $col) {
            if (array_key_exists($col, $updates)) {
                $sets[] = "{$col} = :{$col}";
                $params[$col] = $updates[$col];
            }
        }
        if (isset($updates['tags'])) {
            $sets[] = 'tags = :tags';
            $params['tags'] = json_encode($this->dcTagsArray($updates['tags']));
        }
        if (array_key_exists('payload', $updates)) {
            $sets[] = 'payload = :payload';
            $params['payload'] = is_array($updates['payload']) || $updates['payload'] === null
                ? ($updates['payload'] === null ? null : json_encode($updates['payload']))
                : (string) $updates['payload'];
        }
        if ($sets === []) {
            return true;
        }

        $stmt = $this->prepare('UPDATE dc_resources SET '.implode(', ', $sets).", updated_at = datetime('now') WHERE id = :id");
        $stmt->execute($params);
        $this->stampDcContentHash($id);

        return $stmt->rowCount() > 0;
    }

    public function deleteDcResource(int $id): bool
    {
        $stmt = $this->prepare('DELETE FROM dc_resources WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return $stmt->rowCount() > 0;
    }

    public function attachDcFile(int $id, string $path, string $originalName, int $size, string $mime): void
    {
        $this->prepare(
            "UPDATE dc_resources SET file_path = :path, original_name = :name, file_size = :size, mime = :mime, updated_at = datetime('now') WHERE id = :id"
        )->execute(['path' => $path, 'name' => $originalName, 'size' => $size, 'mime' => $mime, 'id' => $id]);
        $this->stampDcContentHash($id);
    }

    public function rateDcResource(int $id, int $userId, int $rating): void
    {
        $this->prepare(
            'INSERT INTO dc_ratings (resource_id, user_id, rating) VALUES (:rid, :uid, :rating)
             ON CONFLICT(resource_id, user_id) DO UPDATE SET rating = excluded.rating'
        )->execute(['rid' => $id, 'uid' => $userId, 'rating' => $rating]);

        $stmt = $this->prepare(
            'SELECT AVG(rating) AS avg, COUNT(*) AS count FROM dc_ratings WHERE resource_id = :id'
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->prepare('UPDATE dc_resources SET rating_avg = :avg, rating_count = :count WHERE id = :id')
            ->execute(['avg' => round((float) $row['avg'], 2), 'count' => (int) $row['count'], 'id' => $id]);
    }

    public function incrementDcDownloads(int $id): void
    {
        $this->prepare('UPDATE dc_resources SET downloads = downloads + 1 WHERE id = :id')
            ->execute(['id' => $id]);
    }

    /** @return array{where: string, params: array<string, mixed>} */
    private function dcResourceFilter(?string $type, ?string $category, ?string $group = null): array
    {
        $where = " WHERE status = 'published'";
        $params = [];
        if ($type !== null && $type !== '') {
            $where .= ' AND type = :type';
            $params['type'] = $type;
        }
        if ($category !== null && $category !== '') {
            $where .= ' AND category = :category';
            $params['category'] = $category;
        }
        if ($group !== null && $group !== '') {
            $where .= ' AND group_slug = :group';
            $params['group'] = $group;
        }

        return ['where' => $where, 'params' => $params];
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function decodeDcResource(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['owner_id'] = $row['owner_id'] !== null ? (int) $row['owner_id'] : null;
        $row['tags'] = json_decode((string) $row['tags'], true) ?: [];
        $row['payload'] = isset($row['payload']) && $row['payload'] !== null && $row['payload'] !== ''
            ? (json_decode((string) $row['payload'], true) ?: null)
            : null;
        $row['rating_avg'] = (float) $row['rating_avg'];
        $row['rating_count'] = (int) $row['rating_count'];
        $row['downloads'] = (int) $row['downloads'];
        $row['file_size'] = $row['file_size'] !== null ? (int) $row['file_size'] : null;
        $row['rating'] = $row['rating_avg'];
        $row['download_count'] = $row['downloads'];
        $row['size_label'] = $row['file_size'] !== null ? $this->dcSizeLabel($row['file_size']) : '';
        $row['tags_label'] = implode(', ', array_map('strval', (array) $row['tags']));
        $row['created_label'] = substr((string) ($row['created_at'] ?? ''), 0, 10);
        $row['has_file'] = ($row['file_name'] ?? '') !== '' && $row['file_name'] !== null;

        return $row;
    }

    private function dcSizeLabel(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 1).' MB';
        }
        if ($bytes >= 1024) {
            return round($bytes / 1024, 1).' KB';
        }

        return $bytes.' B';
    }

    /** @return array<int, string> */
    private function dcTagsArray(mixed $tags): array
    {
        if (is_string($tags)) {
            $tags = preg_split('/\s*,\s*/', $tags) ?: [];
        }

        return array_values(array_filter(array_map(
            static fn ($t): string => trim((string) $t), (array) $tags)));
    }

    // ------------------------------------------------------------------
    // Contact messages & newsletter subscribers
    // ------------------------------------------------------------------

    /** @param array<string, mixed> $input */
    public function createMessage(array $input): int
    {
        $this->prepare(
            'INSERT INTO messages (name, email, subject, body) VALUES (:name, :email, :subject, :body)'
        )->execute([
            'name' => (string) ($input['name'] ?? ''),
            'email' => (string) ($input['email'] ?? ''),
            'subject' => $input['subject'] ?? null,
            'body' => (string) ($input['body'] ?? $input['message'] ?? ''),
        ]);

        return (int) $this->db->lastInsertId();
    }

    /** @return array{data: array<int, array<string, mixed>>, total: int} */
    public function messagesPage(string $status = 'new', int $perPage = 50): array
    {
        $count = $this->prepare('SELECT COUNT(*) AS c FROM messages WHERE status = :status');
        $count->execute(['status' => $status]);
        $total = (int) $count->fetch(PDO::FETCH_ASSOC)['c'];

        $stmt = $this->prepare(
            'SELECT * FROM messages WHERE status = :status ORDER BY id DESC LIMIT :limit'
        );
        $stmt->bindValue('status', $status, PDO::PARAM_STR);
        $stmt->bindValue('limit', max(1, min(200, $perPage)), PDO::PARAM_INT);
        $stmt->execute();

        return ['data' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => $total];
    }

    public function setMessageStatus(int $id, string $status): bool
    {
        $stmt = $this->prepare("UPDATE messages SET status = :status, updated_at = datetime('now') WHERE id = :id");
        $stmt->execute(['status' => $status, 'id' => $id]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Subscribe an email; returns false when already subscribed.
     *
     * @param  array<string, mixed>  $input
     */
    public function subscribeNewsletter(array $input): bool
    {
        $stmt = $this->prepare(
            'INSERT OR IGNORE INTO newsletter_subscribers (email, name, source) VALUES (:email, :name, :source)'
        );
        $stmt->execute([
            'email' => strtolower(trim((string) ($input['email'] ?? ''))),
            'name' => $input['name'] ?? null,
            'source' => (string) ($input['source'] ?? 'site'),
        ]);

        return $stmt->rowCount() > 0;
    }

    /** @return array<int, array<string, mixed>> */
    public function newsletterSubscribers(int $limit = 500): array
    {
        $stmt = $this->query('SELECT * FROM newsletter_subscribers ORDER BY id DESC LIMIT '.max(1, min(1000, $limit)));

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Record a client analytics event (pageview/click/session). High-volume
     * ingest — prunes rows older than 90 days on each write.
     *
     * @param  array<string, mixed>  $event
     */
    public function recordAnalyticsEvent(array $event, ?string $ip = null): void
    {
        $stmt = $this->prepare(
            'INSERT INTO analytics_events (event_type, session_id, page_slug, referrer, metadata, ip)
             VALUES (:event_type, :session_id, :page_slug, :referrer, :metadata, :ip)'
        );
        $stmt->execute([
            'event_type' => (string) ($event['event_type'] ?? ''),
            'session_id' => $event['session_id'] ?? null,
            'page_slug' => $event['page_slug'] ?? null,
            'referrer' => $event['referrer'] ?? null,
            'metadata' => isset($event['metadata']) ? json_encode($event['metadata']) : null,
            'ip' => $ip,
        ]);

        // Prune ~1% of writes — avoids a full scan on every high-volume insert.
        if (random_int(1, 100) === 1) {
            $this->exec("DELETE FROM analytics_events WHERE created_at < datetime('now', '-90 days')");
        }
    }

    /**
     * Event counts by type over the window — complements the request-log
     * pageview summary with client-side session/click signals.
     *
     * @return array<string, int>
     */
    public function analyticsEventCounts(int $days = 7): array
    {
        $days = max(1, min($days, 365));
        $stmt = $this->prepare(
            'SELECT event_type, COUNT(*) AS n FROM analytics_events
             WHERE created_at >= :since GROUP BY event_type'
        );
        $stmt->execute(['since' => $this->dialect->phpCutoff("-{$days} days")]);

        $counts = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $counts[(string) $row['event_type']] = (int) $row['n'];
        }

        return $counts;
    }

    // ------------------------------------------------------------------
    // Fans & comments (community / fan tools)
    // ------------------------------------------------------------------

    /**
     * Create or update a fan by email. Returns the fan row.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function upsertFan(array $input): array
    {
        $email = strtolower(trim((string) ($input['email'] ?? '')));
        $name = trim((string) ($input['name'] ?? ''));

        $existing = $this->prepare('SELECT * FROM fans WHERE email = :email');
        $existing->execute(['email' => $email]);
        $row = $existing->fetch(PDO::FETCH_ASSOC);

        if ($row !== false) {
            $this->prepare(
                "UPDATE fans SET name = :name, city = :city, phone = :phone,
                 is_subscribed = :sub, updated_at = datetime('now') WHERE id = :id"
            )->execute([
                'name' => $name !== '' ? $name : $row['name'],
                'city' => $input['city'] ?? $row['city'],
                'phone' => $input['phone'] ?? $row['phone'],
                'sub' => array_key_exists('is_subscribed', $input)
                    ? (! empty($input['is_subscribed']) ? 1 : 0)
                    : (int) $row['is_subscribed'],
                'id' => $row['id'],
            ]);
            $existing->execute(['email' => $email]);

            return $existing->fetch(PDO::FETCH_ASSOC);
        }

        $this->prepare(
            'INSERT INTO fans (name, email, city, phone, is_subscribed) VALUES (:name, :email, :city, :phone, :sub)'
        )->execute([
            'name' => $name,
            'email' => $email,
            'city' => $input['city'] ?? null,
            'phone' => $input['phone'] ?? null,
            'sub' => ! empty($input['is_subscribed']) ? 1 : 0,
        ]);
        $id = (int) $this->db->lastInsertId();
        $stmt = $this->prepare('SELECT * FROM fans WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    /** @return array{data: array<int, array<string, mixed>>, total: int} */
    public function fansPage(array $query): array
    {
        $where = [];
        $params = [];
        if (! empty($query['search'])) {
            $where[] = '(name LIKE :search OR email LIKE :search)';
            $params['search'] = '%'.$query['search'].'%';
        }
        if (! empty($query['city'])) {
            $where[] = 'city = :city';
            $params['city'] = $query['city'];
        }
        if (! empty($query['subscribed_only'])) {
            $where[] = 'is_subscribed = 1';
        }
        $clause = $where === [] ? '' : 'WHERE '.implode(' AND ', $where);

        $count = $this->prepare("SELECT COUNT(*) AS c FROM fans {$clause}");
        $count->execute($params);
        $total = (int) $count->fetch(PDO::FETCH_ASSOC)['c'];

        $perPage = max(1, min(200, (int) ($query['per_page'] ?? 50)));
        $stmt = $this->prepare("SELECT * FROM fans {$clause} ORDER BY name LIMIT :limit");
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, PDO::PARAM_STR);
        }
        $stmt->bindValue('limit', $perPage, PDO::PARAM_INT);
        $stmt->execute();

        return ['data' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => $total];
    }

    public function findFan(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM fans WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function updateFan(int $id, array $input): bool
    {
        $fields = [];
        $params = ['id' => $id];
        foreach (['name', 'city', 'phone'] as $col) {
            if (array_key_exists($col, $input)) {
                $fields[] = "{$col} = :{$col}";
                $params[$col] = $input[$col];
            }
        }
        if (array_key_exists('email', $input)) {
            $fields[] = 'email = :email';
            $params['email'] = strtolower(trim((string) $input['email']));
        }
        if (array_key_exists('is_subscribed', $input)) {
            $fields[] = 'is_subscribed = :sub';
            $params['sub'] = ! empty($input['is_subscribed']) ? 1 : 0;
        }
        if ($fields === []) {
            return $this->findFan($id) !== null;
        }
        $fields[] = "updated_at = datetime('now')";
        $stmt = $this->prepare('UPDATE fans SET '.implode(', ', $fields).' WHERE id = :id');
        $stmt->execute($params);

        return $stmt->rowCount() > 0 || $this->findFan($id) !== null;
    }

    public function deleteFan(int $id): bool
    {
        $this->prepare('DELETE FROM fan_group_members WHERE fan_id = :id')->execute(['id' => $id]);
        $stmt = $this->prepare('DELETE FROM fans WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return $stmt->rowCount() > 0;
    }

    // ------------------------------------------------------------------
    // Fan groups
    // ------------------------------------------------------------------

    /** @return array{data: array<int, array<string, mixed>>, total: int} */
    public function fanGroupsPage(array $query): array
    {
        $where = [];
        $params = [];
        if (! empty($query['search'])) {
            $where[] = '(g.name LIKE :search OR g.description LIKE :search)';
            $params['search'] = '%'.$query['search'].'%';
        }
        if (! empty($query['status'])) {
            $where[] = 'g.status = :status';
            $params['status'] = $query['status'];
        }
        $clause = $where === [] ? '' : 'WHERE '.implode(' AND ', $where);

        $count = $this->prepare("SELECT COUNT(*) AS c FROM fan_groups g {$clause}");
        $count->execute($params);
        $total = (int) $count->fetch(PDO::FETCH_ASSOC)['c'];

        $perPage = max(1, min(200, (int) ($query['per_page'] ?? 50)));
        $stmt = $this->prepare(
            "SELECT g.*, (SELECT COUNT(*) FROM fan_group_members m WHERE m.fan_group_id = g.id) AS member_count
             FROM fan_groups g {$clause} ORDER BY g.name LIMIT :limit"
        );
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, PDO::PARAM_STR);
        }
        $stmt->bindValue('limit', $perPage, PDO::PARAM_INT);
        $stmt->execute();

        return ['data' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => $total];
    }

    public function findFanGroup(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM fan_groups WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function findFanGroupBySlug(string $slug): ?array
    {
        $stmt = $this->prepare('SELECT * FROM fan_groups WHERE slug = :slug');
        $stmt->execute(['slug' => $slug]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @param array<string, mixed> $input */
    public function createFanGroup(array $input): array
    {
        $name = trim((string) ($input['name'] ?? ''));
        $slug = trim((string) ($input['slug'] ?? ''));
        if ($slug === '') {
            $slug = $this->uniqueFanGroupSlug($this->slugFor(['title' => $name]));
        }

        $this->prepare(
            'INSERT INTO fan_groups (name, slug, description, criteria, status)
             VALUES (:name, :slug, :description, :criteria, :status)'
        )->execute([
            'name' => $name,
            'slug' => $slug,
            'description' => $input['description'] ?? null,
            'criteria' => isset($input['criteria']) ? json_encode($input['criteria']) : null,
            'status' => (string) ($input['status'] ?? 'active'),
        ]);

        return $this->findFanGroup((int) $this->db->lastInsertId());
    }

    /** @param array<string, mixed> $input */
    public function updateFanGroup(int $id, array $input): bool
    {
        $fields = [];
        $params = ['id' => $id];
        foreach (['name', 'slug', 'description', 'status'] as $col) {
            if (array_key_exists($col, $input)) {
                $fields[] = "{$col} = :{$col}";
                $params[$col] = $input[$col];
            }
        }
        if (array_key_exists('criteria', $input)) {
            $fields[] = 'criteria = :criteria';
            $params['criteria'] = $input['criteria'] === null ? null : json_encode($input['criteria']);
        }
        if ($fields === []) {
            return $this->findFanGroup($id) !== null;
        }
        $fields[] = "updated_at = datetime('now')";
        $stmt = $this->prepare('UPDATE fan_groups SET '.implode(', ', $fields).' WHERE id = :id');
        $stmt->execute($params);

        return $stmt->rowCount() > 0 || $this->findFanGroup($id) !== null;
    }

    public function deleteFanGroup(int $id): bool
    {
        $this->prepare('DELETE FROM fan_group_members WHERE fan_group_id = :id')->execute(['id' => $id]);
        $stmt = $this->prepare('DELETE FROM fan_groups WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return $stmt->rowCount() > 0;
    }

    public function addFanGroupMember(int $groupId, int $fanId): bool
    {
        $this->prepare(
            "INSERT INTO fan_group_members (fan_group_id, fan_id) VALUES (:group_id, :fan_id)
             ON CONFLICT(fan_group_id, fan_id) DO UPDATE SET joined_at = datetime('now')"
        )->execute(['group_id' => $groupId, 'fan_id' => $fanId]);

        return true;
    }

    public function removeFanGroupMember(int $groupId, int $fanId): bool
    {
        $stmt = $this->prepare(
            'DELETE FROM fan_group_members WHERE fan_group_id = :group_id AND fan_id = :fan_id'
        );
        $stmt->execute(['group_id' => $groupId, 'fan_id' => $fanId]);

        return $stmt->rowCount() > 0;
    }

    /** @return array<int, array<string, mixed>> */
    public function fanGroupMembers(int $groupId): array
    {
        $stmt = $this->prepare(
            'SELECT f.id, f.name, f.email, f.city, m.joined_at
             FROM fan_group_members m JOIN fans f ON f.id = m.fan_id
             WHERE m.fan_group_id = :id ORDER BY m.joined_at ASC'
        );
        $stmt->execute(['id' => $groupId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function uniqueFanGroupSlug(string $slug): string
    {
        $base = $slug;
        $i = 2;
        while ($this->findFanGroupBySlug($slug) !== null) {
            $slug = "{$base}-{$i}";
            $i++;
        }

        return $slug;
    }

    // ------------------------------------------------------------------
    // Music: song tracks, milestones, song↔project links
    // ------------------------------------------------------------------

    /** @param array<string, mixed> $input */
    public function createSongTrack(array $input): array
    {
        $this->prepare(
            'INSERT INTO song_tracks (song_slug, track_type, title, file_path, duration, bpm,
                musical_key, time_signature, sample_rate, bit_depth, waveform_data, position, status)
             VALUES (:song_slug, :track_type, :title, :file_path, :duration, :bpm,
                :key, :time_sig, :sample_rate, :bit_depth, :waveform, :position, :status)'
        )->execute([
            'song_slug' => (string) ($input['song_slug'] ?? ''),
            'track_type' => (string) ($input['track_type'] ?? 'master'),
            'title' => $input['title'] ?? null,
            'file_path' => (string) ($input['file_path'] ?? $input['url'] ?? ''),
            'duration' => $input['duration'] ?? null,
            'bpm' => $input['bpm'] ?? null,
            'key' => $input['musical_key'] ?? $input['key'] ?? null,
            'time_sig' => $input['time_signature'] ?? null,
            'sample_rate' => $input['sample_rate'] ?? null,
            'bit_depth' => $input['bit_depth'] ?? null,
            'waveform' => isset($input['waveform_data']) ? json_encode($input['waveform_data']) : null,
            'position' => (int) ($input['position'] ?? 0),
            'status' => (string) ($input['status'] ?? 'active'),
        ]);
        $id = (int) $this->db->lastInsertId();

        return $this->findSongTrack($id);
    }

    public function findSongTrack(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM song_tracks WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @param array<string, mixed> $input */
    public function updateSongTrack(int $id, array $input): bool
    {
        $map = [
            'song_slug' => 'song_slug', 'track_type' => 'track_type', 'title' => 'title',
            'file_path' => 'file_path', 'duration' => 'duration', 'bpm' => 'bpm',
            'musical_key' => 'musical_key', 'key' => 'musical_key',
            'time_signature' => 'time_signature', 'sample_rate' => 'sample_rate',
            'bit_depth' => 'bit_depth', 'position' => 'position', 'status' => 'status',
        ];
        $fields = [];
        $params = ['id' => $id];
        foreach ($map as $inputKey => $col) {
            if (array_key_exists($inputKey, $input)) {
                $fields[$col] = $input[$inputKey];
            }
        }
        if (array_key_exists('url', $input) && ! array_key_exists('file_path', $input)) {
            $fields['file_path'] = $input['url'];
        }
        if (array_key_exists('waveform_data', $input)) {
            $fields['waveform_data'] = $input['waveform_data'] === null ? null : json_encode($input['waveform_data']);
        }
        if ($fields === []) {
            return $this->findSongTrack($id) !== null;
        }
        $sets = [];
        foreach ($fields as $col => $value) {
            $sets[] = "{$col} = :{$col}";
            $params[$col] = $value;
        }
        $sets[] = "updated_at = datetime('now')";
        $stmt = $this->prepare('UPDATE song_tracks SET '.implode(', ', $sets).' WHERE id = :id');
        $stmt->execute($params);

        return $stmt->rowCount() > 0 || $this->findSongTrack($id) !== null;
    }

    public function deleteSongTrack(int $id): bool
    {
        $stmt = $this->prepare('DELETE FROM song_tracks WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return $stmt->rowCount() > 0;
    }

    /** @return array<int, array<string, mixed>> */
    public function songTracksForSong(string $songSlug, bool $activeOnly = true): array
    {
        $where = $activeOnly ? "WHERE song_slug = :slug AND status != 'archived'" : 'WHERE song_slug = :slug';
        $stmt = $this->prepare(
            "SELECT * FROM song_tracks {$where} ORDER BY position ASC, track_type ASC, id ASC"
        );
        $stmt->execute(['slug' => $songSlug]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array{data: array<int, array<string, mixed>>, total: int}
     */
    public function songTracksPage(array $query): array
    {
        $where = [];
        $params = [];
        if (! empty($query['song_slug'])) {
            $where[] = 'song_slug = :song_slug';
            $params['song_slug'] = $query['song_slug'];
        }
        if (! empty($query['track_type'])) {
            $where[] = 'track_type = :track_type';
            $params['track_type'] = $query['track_type'];
        }
        if (! empty($query['status'])) {
            $where[] = 'status = :status';
            $params['status'] = $query['status'];
        }
        $clause = $where === [] ? '' : 'WHERE '.implode(' AND ', $where);

        $count = $this->prepare("SELECT COUNT(*) AS c FROM song_tracks {$clause}");
        $count->execute($params);
        $total = (int) $count->fetch(PDO::FETCH_ASSOC)['c'];

        $perPage = max(1, min(200, (int) ($query['per_page'] ?? 50)));
        $stmt = $this->prepare("SELECT * FROM song_tracks {$clause} ORDER BY song_slug, position LIMIT :limit");
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, PDO::PARAM_STR);
        }
        $stmt->bindValue('limit', $perPage, PDO::PARAM_INT);
        $stmt->execute();

        return ['data' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => $total];
    }

    /** @param array<string, mixed> $input */
    public function createMilestone(array $input): array
    {
        $this->prepare(
            'INSERT INTO milestones (project_slug, title, description, due_date, status, position)
             VALUES (:project_slug, :title, :description, :due_date, :status, :position)'
        )->execute([
            'project_slug' => (string) ($input['project_slug'] ?? ''),
            'title' => trim((string) ($input['title'] ?? '')),
            'description' => $input['description'] ?? null,
            'due_date' => $input['due_date'] ?? null,
            'status' => (string) ($input['status'] ?? 'pending'),
            'position' => (int) ($input['position'] ?? 0),
        ]);
        $id = (int) $this->db->lastInsertId();

        return $this->findMilestone($id);
    }

    public function findMilestone(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM milestones WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @param array<string, mixed> $input */
    public function updateMilestone(int $id, array $input): bool
    {
        $fields = [];
        $params = ['id' => $id];
        foreach (['project_slug', 'title', 'description', 'due_date', 'status', 'position'] as $col) {
            if (array_key_exists($col, $input)) {
                $fields[] = "{$col} = :{$col}";
                $params[$col] = $input[$col];
            }
        }
        if ($fields === []) {
            return $this->findMilestone($id) !== null;
        }
        $fields[] = "updated_at = datetime('now')";
        $stmt = $this->prepare('UPDATE milestones SET '.implode(', ', $fields).' WHERE id = :id');
        $stmt->execute($params);

        return $stmt->rowCount() > 0 || $this->findMilestone($id) !== null;
    }

    public function deleteMilestone(int $id): bool
    {
        $stmt = $this->prepare('DELETE FROM milestones WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return $stmt->rowCount() > 0;
    }

    /** @return array<int, array<string, mixed>> */
    public function milestonesForProject(string $projectSlug): array
    {
        $stmt = $this->prepare(
            'SELECT * FROM milestones WHERE project_slug = :slug ORDER BY position ASC, due_date ASC, id ASC'
        );
        $stmt->execute(['slug' => $projectSlug]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array{data: array<int, array<string, mixed>>, total: int}
     */
    public function milestonesPage(array $query): array
    {
        $where = [];
        $params = [];
        if (! empty($query['project_slug'])) {
            $where[] = 'project_slug = :project_slug';
            $params['project_slug'] = $query['project_slug'];
        }
        if (! empty($query['status'])) {
            $where[] = 'status = :status';
            $params['status'] = $query['status'];
        }
        $clause = $where === [] ? '' : 'WHERE '.implode(' AND ', $where);

        $count = $this->prepare("SELECT COUNT(*) AS c FROM milestones {$clause}");
        $count->execute($params);
        $total = (int) $count->fetch(PDO::FETCH_ASSOC)['c'];

        $perPage = max(1, min(200, (int) ($query['per_page'] ?? 50)));
        $stmt = $this->prepare("SELECT * FROM milestones {$clause} ORDER BY project_slug, position LIMIT :limit");
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, PDO::PARAM_STR);
        }
        $stmt->bindValue('limit', $perPage, PDO::PARAM_INT);
        $stmt->execute();

        return ['data' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => $total];
    }

    /** @param array<string, mixed> $input */
    public function linkSongProject(string $songSlug, string $projectSlug, ?string $role = null, int $sortOrder = 0): bool
    {
        $this->prepare(
            'INSERT INTO song_projects (song_slug, project_slug, role, sort_order) VALUES (:song, :project, :role, :order)
             ON CONFLICT(song_slug, project_slug) DO UPDATE SET role = :role, sort_order = :order'
        )->execute(['song' => $songSlug, 'project' => $projectSlug, 'role' => $role, 'order' => $sortOrder]);

        return true;
    }

    public function unlinkSongProject(string $songSlug, string $projectSlug): bool
    {
        $stmt = $this->prepare(
            'DELETE FROM song_projects WHERE song_slug = :song AND project_slug = :project'
        );
        $stmt->execute(['song' => $songSlug, 'project' => $projectSlug]);

        return $stmt->rowCount() > 0;
    }

    /** @return array<int, array<string, mixed>> */
    public function songProjectsForSong(string $songSlug): array
    {
        $stmt = $this->prepare(
            'SELECT * FROM song_projects WHERE song_slug = :slug ORDER BY sort_order ASC, id ASC'
        );
        $stmt->execute(['slug' => $songSlug]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<int, array<string, mixed>> */
    public function allSongProjects(): array
    {
        $stmt = $this->query(
            'SELECT * FROM song_projects ORDER BY song_slug ASC, sort_order ASC, id ASC'
        );

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<int, array<string, mixed>> */
    public function songProjectsForProject(string $projectSlug): array
    {
        $stmt = $this->prepare(
            'SELECT * FROM song_projects WHERE project_slug = :slug ORDER BY sort_order ASC, id ASC'
        );
        $stmt->execute(['slug' => $projectSlug]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // ------------------------------------------------------------------
    // Project workspace: outcome links + project-scoped content items
    // ------------------------------------------------------------------

    /** @return array<int, array<string, mixed>> */
    public function projectLinks(string $projectSlug, ?string $outcome = null): array
    {
        if ($outcome !== null && $outcome !== '') {
            $stmt = $this->prepare(
                'SELECT * FROM project_links WHERE project_slug = :slug AND outcome = :outcome ORDER BY position ASC, id ASC'
            );
            $stmt->execute(['slug' => $projectSlug, 'outcome' => $outcome]);
        } else {
            $stmt = $this->prepare(
                'SELECT * FROM project_links WHERE project_slug = :slug ORDER BY outcome ASC, position ASC, id ASC'
            );
            $stmt->execute(['slug' => $projectSlug]);
        }

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, mixed>|null */
    public function projectLink(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM project_links WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /**
     * Link a content item to a project outcome. Re-linking the same
     * (project, outcome, collection, slug) updates its position.
     *
     * @return int link id
     */
    public function linkProjectItem(string $projectSlug, string $outcome, string $collection, string $slug, int $position = 0): int
    {
        $this->prepare(
            'INSERT INTO project_links (project_slug, outcome, collection, slug, position)
             VALUES (:project, :outcome, :collection, :slug, :position)
             ON CONFLICT(project_slug, outcome, collection, slug)
             DO UPDATE SET position = excluded.position'
        )->execute([
            'project' => $projectSlug,
            'outcome' => $outcome,
            'collection' => $collection,
            'slug' => $slug,
            'position' => $position,
        ]);

        $stmt = $this->prepare(
            'SELECT id FROM project_links WHERE project_slug = :p AND outcome = :o AND collection = :c AND slug = :s'
        );
        $stmt->execute(['p' => $projectSlug, 'o' => $outcome, 'c' => $collection, 's' => $slug]);

        return (int) $stmt->fetchColumn();
    }

    public function unlinkProjectLink(int $id): bool
    {
        $stmt = $this->prepare('DELETE FROM project_links WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return $stmt->rowCount() > 0;
    }

    /** @param array<string, mixed> $input */
    public function updateProjectLink(int $id, array $input): bool
    {
        $fields = [];
        $params = ['id' => $id];
        foreach (['outcome', 'position'] as $col) {
            if (array_key_exists($col, $input)) {
                $fields[] = "{$col} = :{$col}";
                $params[$col] = $input[$col];
            }
        }
        if ($fields === []) {
            return true;
        }
        $stmt = $this->prepare('UPDATE project_links SET '.implode(', ', $fields).' WHERE id = :id');
        $stmt->execute($params);

        return $stmt->rowCount() > 0;
    }

    /**
     * Content items tagged with `project_slug` in their payload —
     * the project blog/gallery association mechanism.
     *
     * @return array<int, stdClass>
     */
    public function itemsForProject(string $collection, string $projectSlug, bool $publishedOnly = false): array
    {
        $rows = $publishedOnly ? $this->published($collection) : $this->all($collection);

        return array_values(array_filter(
            $rows,
            fn (stdClass $item) => (string) ($item->project_slug ?? '') === $projectSlug
        ));
    }

    // ------------------------------------------------------------------
    // Messaging: conversations, messages, notifications
    // ------------------------------------------------------------------

    /** @param array<string, mixed> $input */
    public function createConversation(array $input): array
    {
        $this->prepare(
            'INSERT INTO conversations (subject, type, created_by, status, e2ee, org_slug)
             VALUES (:subject, :type, :created_by, :status, :e2ee, :org_slug)'
        )->execute([
            'subject' => $input['subject'] ?? null,
            'type' => (string) ($input['type'] ?? 'direct'),
            'created_by' => (int) ($input['created_by'] ?? 0),
            'status' => (string) ($input['status'] ?? 'active'),
            'e2ee' => ! empty($input['e2ee']) ? 1 : 0,
            'org_slug' => $input['org_slug'] ?? null,
        ]);
        $id = (int) $this->db->lastInsertId();

        return $this->findConversation($id);
    }

    public function findConversation(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM conversations WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @param array<string, mixed> $input */
    public function updateConversation(int $id, array $input): bool
    {
        $fields = [];
        $params = ['id' => $id];
        foreach (['subject', 'type', 'status', 'tags', 'archived_at', 'last_message_at'] as $col) {
            if (array_key_exists($col, $input)) {
                $fields[] = "{$col} = :{$col}";
                $params[$col] = $input[$col];
            }
        }
        if ($fields === []) {
            return $this->findConversation($id) !== null;
        }
        $fields[] = "updated_at = datetime('now')";
        $stmt = $this->prepare('UPDATE conversations SET '.implode(', ', $fields).' WHERE id = :id');
        $stmt->execute($params);

        return $stmt->rowCount() > 0 || $this->findConversation($id) !== null;
    }

    // ------------------------------------------------------------------
    // E2EE keys — public identity keys + wrapped conversation keys.
    // The node is a dumb store here: public_key is public by design and
    // wrapped_key is ciphertext only participants can open.
    // ------------------------------------------------------------------

    /** Register/rotate this device's X25519 public key (base64url). */
    public function upsertE2eeKey(int $userId, string $deviceId, string $publicKey): void
    {
        $this->prepare(
            'INSERT INTO user_e2ee_keys (user_id, device_id, public_key, last_seen_at)
             VALUES (:uid, :did, :pub, datetime(\'now\'))
             ON CONFLICT(user_id, device_id) DO UPDATE SET
                public_key = excluded.public_key,
                last_seen_at = datetime(\'now\')'
        )->execute(['uid' => $userId, 'did' => $deviceId, 'pub' => $publicKey]);
    }

    /**
     * All registered device keys for the given users — used by clients
     * to wrap conversation keys for every device of every participant.
     *
     * @param  array<int, int>  $userIds
     * @return array<int, array<string, mixed>>
     */
    public function e2eeKeysForUsers(array $userIds): array
    {
        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        if ($userIds === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($userIds), '?'));
        $stmt = $this->prepare(
            "SELECT user_id, device_id, public_key, created_at FROM user_e2ee_keys
             WHERE user_id IN ({$in}) ORDER BY user_id, device_id"
        );
        $stmt->execute($userIds);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Store (or replace) a wrapped conversation key for one device.
     * The blob is opaque to the node — AES-GCM ciphertext produced by
     * the wrapping participant's client.
     */
    public function putConversationKeyEnvelope(
        int $conversationId,
        int $targetUserId,
        string $targetDeviceId,
        int $wrappedByUserId,
        ?string $wrappedByDeviceId,
        string $wrappedKey,
        int $epoch = 0,
    ): void {
        $this->prepare(
            'INSERT INTO conversation_key_envelopes
                (conversation_id, target_user_id, target_device_id,
                 wrapped_by_user_id, wrapped_by_device_id, wrapped_key, epoch)
             VALUES (:cid, :tuid, :tdid, :wuid, :wdid, :wk, :epoch)
             ON CONFLICT(conversation_id, target_user_id, target_device_id, epoch)
             DO UPDATE SET wrapped_key = excluded.wrapped_key,
                wrapped_by_user_id = excluded.wrapped_by_user_id,
                wrapped_by_device_id = excluded.wrapped_by_device_id,
                created_at = datetime(\'now\')'
        )->execute([
            'cid' => $conversationId,
            'tuid' => $targetUserId,
            'tdid' => $targetDeviceId,
            'wuid' => $wrappedByUserId,
            'wdid' => $wrappedByDeviceId,
            'wk' => $wrappedKey,
            'epoch' => $epoch,
        ]);
    }

    /** Highest key epoch stored for a conversation (-1 when none). */
    public function maxConversationKeyEnvelopeEpoch(int $conversationId): int
    {
        $stmt = $this->prepare(
            'SELECT COALESCE(MAX(epoch), -1) FROM conversation_key_envelopes
             WHERE conversation_id = :cid'
        );
        $stmt->execute(['cid' => $conversationId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Envelopes addressed to this user in a conversation — clients pick
     * the row matching their own device_id.
     *
     * @return array<int, array<string, mixed>>
     */
    public function keyEnvelopesForUser(int $conversationId, int $userId): array
    {
        $stmt = $this->prepare(
            'SELECT target_device_id, wrapped_by_user_id, wrapped_by_device_id,
                    wrapped_key, created_at, epoch
             FROM conversation_key_envelopes
             WHERE conversation_id = :cid AND target_user_id = :uid
             ORDER BY epoch ASC, id ASC'
        );
        $stmt->execute(['cid' => $conversationId, 'uid' => $userId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Conversations a user participates in, with last-message preview
     * and unread count (messages after the participant's last_read_at
     * that they didn't send).
     *
     * @return array<int, array<string, mixed>>
     */
    public function conversationsForUser(int $userId, ?string $status = null): array
    {
        $where = 'p.user_id = :user_id';
        $params = ['user_id' => $userId];
        if ($status !== null) {
            $where .= ' AND c.status = :status';
            $params['status'] = $status;
        }
        $stmt = $this->prepare(
            "SELECT c.*,
                (SELECT m.body FROM conversation_messages m WHERE m.conversation_id = c.id ORDER BY m.id DESC LIMIT 1) AS last_message,
                (SELECT m.created_at FROM conversation_messages m WHERE m.conversation_id = c.id ORDER BY m.id DESC LIMIT 1) AS last_message_at,
                (SELECT COUNT(*) FROM conversation_messages m
                  WHERE m.conversation_id = c.id AND m.sender_id != :user_id
                    AND (p.last_read_at IS NULL OR m.created_at > p.last_read_at)) AS unread_count
             FROM conversations c
             JOIN conversation_participants p ON p.conversation_id = c.id
             WHERE {$where}
             ORDER BY COALESCE(c.last_message_at, c.updated_at) DESC, c.id DESC"
        );
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * All conversations (admin view).
     *
     * @param  array<string, mixed>  $query
     * @return array{data: array<int, array<string, mixed>>, total: int}
     */
    public function conversationsPage(array $query): array
    {
        $where = [];
        $params = [];
        if (! empty($query['status'])) {
            $where[] = 'c.status = :status';
            $params['status'] = $query['status'];
        }
        if (! empty($query['type'])) {
            $where[] = 'c.type = :type';
            $params['type'] = $query['type'];
        }
        $clause = $where === [] ? '' : 'WHERE '.implode(' AND ', $where);

        $count = $this->prepare("SELECT COUNT(*) AS c FROM conversations c {$clause}");
        $count->execute($params);
        $total = (int) $count->fetch(PDO::FETCH_ASSOC)['c'];

        $perPage = max(1, min(200, (int) ($query['per_page'] ?? 50)));
        $stmt = $this->prepare(
            "SELECT c.*, COUNT(DISTINCT p.user_id) AS participant_count
             FROM conversations c LEFT JOIN conversation_participants p ON p.conversation_id = c.id
             {$clause} GROUP BY c.id ORDER BY c.updated_at DESC LIMIT :limit"
        );
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, PDO::PARAM_STR);
        }
        $stmt->bindValue('limit', $perPage, PDO::PARAM_INT);
        $stmt->execute();

        return ['data' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => $total];
    }

    /** @return array<int, array<string, mixed>> */
    public function conversationParticipants(int $conversationId): array
    {
        $stmt = $this->prepare(
            'SELECT p.user_id, p.joined_at, p.last_read_at, u.name, u.email,
                    u.avatar_path, u.last_activity, u.preferences
             FROM conversation_participants p LEFT JOIN users u ON u.id = p.user_id
             WHERE p.conversation_id = :id ORDER BY p.joined_at ASC'
        );
        $stmt->execute(['id' => $conversationId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function isParticipant(int $conversationId, int $userId): bool
    {
        $stmt = $this->prepare(
            'SELECT 1 FROM conversation_participants WHERE conversation_id = :cid AND user_id = :uid'
        );
        $stmt->execute(['cid' => $conversationId, 'uid' => $userId]);

        return $stmt->fetchColumn() !== false;
    }

    public function addParticipant(int $conversationId, int $userId): void
    {
        $this->prepare(
            'INSERT INTO conversation_participants (conversation_id, user_id) VALUES (:cid, :uid)
             ON CONFLICT (conversation_id, user_id) DO NOTHING'
        )->execute(['cid' => $conversationId, 'uid' => $userId]);
    }

    public function removeParticipant(int $conversationId, int $userId): void
    {
        $this->prepare(
            'DELETE FROM conversation_participants WHERE conversation_id = :cid AND user_id = :uid'
        )->execute(['cid' => $conversationId, 'uid' => $userId]);
    }

    /** The org-bound channel conversation, if one exists (O.1). */
    public function orgChannelConversation(string $slug): ?array
    {
        $stmt = $this->prepare(
            "SELECT * FROM conversations WHERE org_slug = :s AND type = 'org' ORDER BY id LIMIT 1"
        );
        $stmt->execute(['s' => $slug]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @param array<string, mixed> $input */
    public function createConversationMessage(array $input): array
    {
        $this->prepare(
            'INSERT INTO conversation_messages
                (conversation_id, sender_id, body, message_type, media_id, reply_to_id, attachment_url, attachment_type)
             VALUES (:cid, :sender, :body, :type, :media, :reply, :att_url, :att_type)'
        )->execute([
            'cid' => (int) ($input['conversation_id'] ?? 0),
            'sender' => (int) ($input['sender_id'] ?? 0),
            'body' => $input['body'] ?? null,
            'type' => (string) ($input['message_type'] ?? 'text'),
            'media' => $input['media_id'] ?? null,
            'reply' => $input['reply_to_id'] ?? null,
            'att_url' => $input['attachment_url'] ?? null,
            'att_type' => $input['attachment_type'] ?? null,
        ]);
        $id = (int) $this->db->lastInsertId();

        foreach ((array) ($input['poll_options'] ?? []) as $i => $label) {
            $label = trim((string) $label);
            if ($label === '') {
                continue;
            }
            $this->prepare(
                'INSERT INTO message_poll_options (message_id, label, position) VALUES (:mid, :label, :pos)'
            )->execute(['mid' => $id, 'label' => $label, 'pos' => $i]);
        }

        $this->updateConversation((int) $input['conversation_id'], [
            'last_message_at' => date('Y-m-d H:i:s'),
        ]);
        $stmt = $this->prepare('SELECT * FROM conversation_messages WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    /** Message row enriched with sender/reply context (same shape as
     *  messagesForConversation rows). */
    public function findConversationMessage(int $id): ?array
    {
        $stmt = $this->prepare(
            'SELECT m.*, u.name AS sender_name, u.avatar_path AS sender_avatar,
                    u.preferences AS sender_preferences,
                    r.body AS reply_body, r.sender_id AS reply_sender_id, ru.name AS reply_sender_name,
                    ru.preferences AS reply_sender_preferences
             FROM conversation_messages m
             LEFT JOIN users u ON u.id = m.sender_id
             LEFT JOIN conversation_messages r ON r.id = m.reply_to_id
             LEFT JOIN users ru ON ru.id = r.sender_id
             WHERE m.id = :id'
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @return array<int, array<string, mixed>> */
    public function messagesForConversation(int $conversationId): array
    {
        $stmt = $this->prepare(
            'SELECT m.*, u.name AS sender_name, u.avatar_path AS sender_avatar,
                    u.preferences AS sender_preferences,
                    r.body AS reply_body, r.sender_id AS reply_sender_id, ru.name AS reply_sender_name,
                    ru.preferences AS reply_sender_preferences
             FROM conversation_messages m
             LEFT JOIN users u ON u.id = m.sender_id
             LEFT JOIN conversation_messages r ON r.id = m.reply_to_id
             LEFT JOIN users ru ON ru.id = r.sender_id
             WHERE m.conversation_id = :id ORDER BY m.id ASC'
        );
        $stmt->execute(['id' => $conversationId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Poll options + votes for a set of poll messages.
     *
     * @param  array<int, int>  $messageIds
     * @return array<int, array{options: array<int, array<string, mixed>>, votes: array<int, int>}>
     *                                                                                              message_id => options + user_id => option_id
     */
    public function pollDataForMessages(array $messageIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $messageIds)));
        if ($ids === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));

        $optStmt = $this->prepare(
            "SELECT id, message_id, label, position FROM message_poll_options
             WHERE message_id IN ({$in}) ORDER BY position ASC, id ASC"
        );
        $optStmt->execute($ids);
        $options = [];
        foreach ($optStmt->fetchAll(PDO::FETCH_ASSOC) as $o) {
            $options[(int) $o['message_id']][] = $o;
        }

        $voteStmt = $this->prepare(
            "SELECT message_id, user_id, option_id FROM message_poll_votes
             WHERE message_id IN ({$in})"
        );
        $voteStmt->execute($ids);
        $votes = [];
        foreach ($voteStmt->fetchAll(PDO::FETCH_ASSOC) as $v) {
            $votes[(int) $v['message_id']][(int) $v['user_id']] = (int) $v['option_id'];
        }

        $out = [];
        foreach ($ids as $mid) {
            $out[$mid] = [
                'options' => $options[$mid] ?? [],
                'votes' => $votes[$mid] ?? [],
            ];
        }

        return $out;
    }

    /**
     * Cast or change a poll vote. option_id null retracts the vote.
     * Returns false when the option doesn't belong to the message.
     */
    public function castPollVote(int $messageId, int $userId, ?int $optionId): bool
    {
        if ($optionId !== null) {
            $check = $this->prepare(
                'SELECT 1 FROM message_poll_options WHERE id = :oid AND message_id = :mid'
            );
            $check->execute(['oid' => $optionId, 'mid' => $messageId]);
            if ($check->fetchColumn() === false) {
                return false;
            }
            $this->prepare(
                'INSERT INTO message_poll_votes (message_id, user_id, option_id) VALUES (:mid, :uid, :oid)
                 ON CONFLICT (message_id, user_id) DO UPDATE SET option_id = excluded.option_id, created_at = datetime(\'now\')'
            )->execute(['mid' => $messageId, 'uid' => $userId, 'oid' => $optionId]);
        } else {
            $this->prepare(
                'DELETE FROM message_poll_votes WHERE message_id = :mid AND user_id = :uid'
            )->execute(['mid' => $messageId, 'uid' => $userId]);
        }

        return true;
    }

    /**
     * Reactions for a set of messages.
     *
     * @param  array<int, int>  $messageIds
     * @return array<int, array<int, array{user_id: int, emoji: string}>>
     *                                                                    message_id => rows
     */
    public function reactionsForMessages(array $messageIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $messageIds)));
        if ($ids === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->prepare(
            "SELECT message_id, user_id, emoji FROM message_reactions
             WHERE message_id IN ({$in}) ORDER BY created_at"
        );
        $stmt->execute($ids);

        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int) $r['message_id']][] = [
                'user_id' => (int) $r['user_id'],
                'emoji' => (string) $r['emoji'],
            ];
        }

        return $out;
    }

    /**
     * Toggle one emoji reaction — one reaction per user per message
     * (tapback semantics): picking a different emoji replaces the
     * previous one, picking the same emoji removes it. Returns true
     * when a reaction is present afterwards, false when removed.
     */
    public function toggleReaction(int $messageId, int $userId, string $emoji): bool
    {
        $this->db->beginTransaction();
        try {
            $check = $this->prepare(
                'SELECT 1 FROM message_reactions WHERE message_id = :mid AND user_id = :uid AND emoji = :emoji'
            );
            $check->execute(['mid' => $messageId, 'uid' => $userId, 'emoji' => $emoji]);
            if ($check->fetchColumn() !== false) {
                $this->prepare(
                    'DELETE FROM message_reactions WHERE message_id = :mid AND user_id = :uid AND emoji = :emoji'
                )->execute(['mid' => $messageId, 'uid' => $userId, 'emoji' => $emoji]);
                $this->db->commit();

                return false;
            }
            // Replace any other emoji this user holds on the message.
            $this->prepare(
                'DELETE FROM message_reactions WHERE message_id = :mid AND user_id = :uid'
            )->execute(['mid' => $messageId, 'uid' => $userId]);
            $this->prepare(
                'INSERT INTO message_reactions (message_id, user_id, emoji) VALUES (:mid, :uid, :emoji)'
            )->execute(['mid' => $messageId, 'uid' => $userId, 'emoji' => $emoji]);
            $this->db->commit();

            return true;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** Presence heartbeat — bumps users.last_activity. */
    public function touchUserActivity(int $userId): void
    {
        $this->prepare(
            "UPDATE users SET last_activity = datetime('now'), updated_at = datetime('now') WHERE id = :id"
        )->execute(['id' => $userId]);
    }

    /** Presence fields for a set of users (member directory). */
    public function memberPresence(array $userIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $userIds)));
        if ($ids === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->prepare(
            "SELECT id, avatar_path, last_activity, preferences FROM users WHERE id IN ({$in})"
        );
        $stmt->execute($ids);

        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $u) {
            $out[(int) $u['id']] = $u;
        }

        return $out;
    }

    public function markConversationRead(int $conversationId, int $userId): void
    {
        // Only stamp when unread messages actually exist — an
        // unconditional UPDATE makes last_read_at drift every poll,
        // which shows up as phantom "changes" to diff-based clients.
        $this->prepare(
            "UPDATE conversation_participants SET last_read_at = datetime('now')
             WHERE conversation_id = :cid AND user_id = :uid
               AND (last_read_at IS NULL OR last_read_at < COALESCE(
                 (SELECT MAX(created_at) FROM conversation_messages
                  WHERE conversation_id = :cid2), ''))"
        )->execute(['cid' => $conversationId, 'uid' => $userId, 'cid2' => $conversationId]);
    }

    /** Ids of admin/superAdmin users — moderation notification fan-out. */
    public function adminUserIds(): array
    {
        return array_map('intval', $this->query(
            "SELECT id FROM users WHERE role IN ('admin', 'superAdmin')"
        )->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    public function createNotification(int $userId, string $type, ?array $data = null): int
    {
        $this->prepare(
            'INSERT INTO notifications (user_id, type, data) VALUES (:uid, :type, :data)'
        )->execute([
            'uid' => $userId,
            'type' => $type,
            'data' => $data === null ? null : json_encode($data),
        ]);

        return (int) $this->db->lastInsertId();
    }

    /** @return array<int, array<string, mixed>> */
    public function notificationsForUser(int $userId, bool $unreadOnly = false): array
    {
        $where = $unreadOnly ? 'AND read_at IS NULL' : '';
        $stmt = $this->prepare(
            "SELECT * FROM notifications WHERE user_id = :uid {$where} ORDER BY id DESC LIMIT 100"
        );
        $stmt->execute(['uid' => $userId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function unreadNotificationCount(int $userId): int
    {
        $stmt = $this->prepare(
            'SELECT COUNT(*) FROM notifications WHERE user_id = :uid AND read_at IS NULL'
        );
        $stmt->execute(['uid' => $userId]);

        return (int) $stmt->fetchColumn();
    }

    public function markNotificationRead(int $id, int $userId): bool
    {
        $stmt = $this->prepare(
            "UPDATE notifications SET read_at = datetime('now') WHERE id = :id AND user_id = :uid AND read_at IS NULL"
        );
        $stmt->execute(['id' => $id, 'uid' => $userId]);

        return $stmt->rowCount() > 0;
    }

    public function markAllNotificationsRead(int $userId): int
    {
        $stmt = $this->prepare(
            "UPDATE notifications SET read_at = datetime('now') WHERE user_id = :uid AND read_at IS NULL"
        );
        $stmt->execute(['uid' => $userId]);

        return $stmt->rowCount();
    }

    /**
     * Notification preferences for a user; returns defaults when unset.
     *
     * @return array<string, mixed>
     */
    public function notificationPreferences(int $userId): array
    {
        $stmt = $this->prepare('SELECT * FROM notification_preferences WHERE user_id = :uid');
        $stmt->execute(['uid' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return [
                'user_id' => $userId,
                'in_app_enabled' => 1,
                'email_enabled' => 1,
                'push_enabled' => 0,
                'comments_enabled' => 1,
                'contacts_enabled' => 1,
                'messages_enabled' => 1,
                'booking_enabled' => 1,
                'booking_reminders_enabled' => 1,
            ];
        }

        return $row;
    }

    /** @param array<string, mixed> $input */
    public function upsertNotificationPreferences(int $userId, array $input): array
    {
        $cols = ['in_app_enabled', 'email_enabled', 'push_enabled', 'comments_enabled', 'contacts_enabled', 'messages_enabled', 'booking_enabled', 'booking_reminders_enabled'];
        $values = [];
        foreach ($cols as $col) {
            if (array_key_exists($col, $input)) {
                $values[$col] = ! empty($input[$col]) ? 1 : 0;
            }
        }
        if ($values === []) {
            return $this->notificationPreferences($userId);
        }

        $existing = $this->prepare('SELECT id FROM notification_preferences WHERE user_id = :uid');
        $existing->execute(['uid' => $userId]);
        $id = $existing->fetchColumn();

        if ($id === false) {
            $values['user_id'] = $userId;
            $colsSql = implode(', ', array_keys($values));
            $placeholders = implode(', ', array_map(fn ($k) => ":{$k}", array_keys($values)));
            $this->prepare(
                "INSERT INTO notification_preferences ({$colsSql}) VALUES ({$placeholders})"
            )->execute($values);
        } else {
            $sets = implode(', ', array_map(fn ($k) => "{$k} = :{$k}", array_keys($values)));
            $this->prepare(
                "UPDATE notification_preferences SET {$sets}, updated_at = datetime('now') WHERE id = :id"
            )->execute($values + ['id' => (int) $id]);
        }

        return $this->notificationPreferences($userId);
    }

    // ------------------------------------------------------------------
    // Commerce: merch sales, donations, payment settings (light model —
    // external checkout links, no payment processing)
    // ------------------------------------------------------------------

    /** @param array<string, mixed> $input */
    public function createMerchSale(array $input): array
    {
        $this->prepare(
            'INSERT INTO merch_sales (merch_slug, quantity, total, tax_amount, platform,
                external_order_id, customer_info, status, fulfillment_status, shipping_tracking, sale_date)
             VALUES (:slug, :qty, :total, :tax, :platform, :ext_order, :customer, :status, :fulfillment, :tracking, :sale_date)'
        )->execute([
            'slug' => (string) ($input['merch_slug'] ?? ''),
            'qty' => max(1, (int) ($input['quantity'] ?? 1)),
            'total' => (float) ($input['total'] ?? 0),
            'tax' => $input['tax_amount'] ?? null,
            'platform' => $input['platform'] ?? null,
            'ext_order' => $input['external_order_id'] ?? null,
            'customer' => isset($input['customer_info']) ? json_encode($input['customer_info']) : null,
            'status' => (string) ($input['status'] ?? 'pending'),
            'fulfillment' => (string) ($input['fulfillment_status'] ?? 'unfulfilled'),
            'tracking' => $input['shipping_tracking'] ?? null,
            'sale_date' => $input['sale_date'] ?? date('Y-m-d H:i:s'),
        ]);
        $id = (int) $this->db->lastInsertId();

        return $this->findMerchSale($id);
    }

    public function findMerchSale(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM merch_sales WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @param array<string, mixed> $input */
    public function updateMerchSale(int $id, array $input): bool
    {
        $fields = [];
        $params = ['id' => $id];
        foreach (['quantity', 'total', 'tax_amount', 'platform', 'external_order_id',
            'status', 'fulfillment_status', 'shipping_tracking', 'sale_date'] as $col) {
            if (array_key_exists($col, $input)) {
                $fields[] = "{$col} = :{$col}";
                $params[$col] = $input[$col];
            }
        }
        if (array_key_exists('customer_info', $input)) {
            $fields[] = 'customer_info = :customer_info';
            $params['customer_info'] = $input['customer_info'] === null ? null : json_encode($input['customer_info']);
        }
        if ($fields === []) {
            return $this->findMerchSale($id) !== null;
        }
        $fields[] = "updated_at = datetime('now')";
        $stmt = $this->prepare('UPDATE merch_sales SET '.implode(', ', $fields).' WHERE id = :id');
        $stmt->execute($params);

        return $stmt->rowCount() > 0 || $this->findMerchSale($id) !== null;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array{data: array<int, array<string, mixed>>, total: int}
     */
    public function merchSalesPage(array $query): array
    {
        $where = [];
        $params = [];
        if (! empty($query['status'])) {
            $where[] = 'status = :status';
            $params['status'] = $query['status'];
        }
        if (! empty($query['fulfillment_status'])) {
            $where[] = 'fulfillment_status = :fulfillment';
            $params['fulfillment'] = $query['fulfillment_status'];
        }
        if (! empty($query['merch_slug'])) {
            $where[] = 'merch_slug = :slug';
            $params['slug'] = $query['merch_slug'];
        }
        $clause = $where === [] ? '' : 'WHERE '.implode(' AND ', $where);

        $count = $this->prepare("SELECT COUNT(*) AS c FROM merch_sales {$clause}");
        $count->execute($params);
        $total = (int) $count->fetch(PDO::FETCH_ASSOC)['c'];

        $perPage = max(1, min(200, (int) ($query['per_page'] ?? 50)));
        $stmt = $this->prepare("SELECT * FROM merch_sales {$clause} ORDER BY id DESC LIMIT :limit");
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, PDO::PARAM_STR);
        }
        $stmt->bindValue('limit', $perPage, PDO::PARAM_INT);
        $stmt->execute();

        return ['data' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => $total];
    }

    /** @param array<string, mixed> $input */
    public function createDonation(array $input): array
    {
        $this->prepare(
            'INSERT INTO donations (amount, donor_info, message, payment_method, transaction_id, status, donation_date)
             VALUES (:amount, :donor, :message, :method, :txn, :status, :date)'
        )->execute([
            'amount' => (float) ($input['amount'] ?? 0),
            'donor' => isset($input['donor_info']) ? json_encode($input['donor_info']) : null,
            'message' => $input['message'] ?? null,
            'method' => $input['payment_method'] ?? null,
            'txn' => $input['transaction_id'] ?? null,
            'status' => (string) ($input['status'] ?? 'pending'),
            'date' => $input['donation_date'] ?? date('Y-m-d H:i:s'),
        ]);
        $id = (int) $this->db->lastInsertId();

        return $this->findDonation($id);
    }

    public function findDonation(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM donations WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @param array<string, mixed> $input */
    public function updateDonation(int $id, array $input): bool
    {
        $fields = [];
        $params = ['id' => $id];
        foreach (['amount', 'message', 'payment_method', 'transaction_id', 'status', 'acknowledged', 'acknowledged_at', 'donation_date'] as $col) {
            if (array_key_exists($col, $input)) {
                $fields[] = "{$col} = :{$col}";
                $params[$col] = $input[$col];
            }
        }
        if (array_key_exists('donor_info', $input)) {
            $fields[] = 'donor_info = :donor_info';
            $params['donor_info'] = $input['donor_info'] === null ? null : json_encode($input['donor_info']);
        }
        if ($fields === []) {
            return $this->findDonation($id) !== null;
        }
        $fields[] = "updated_at = datetime('now')";
        $stmt = $this->prepare('UPDATE donations SET '.implode(', ', $fields).' WHERE id = :id');
        $stmt->execute($params);

        return $stmt->rowCount() > 0 || $this->findDonation($id) !== null;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array{data: array<int, array<string, mixed>>, total: int}
     */
    public function donationsPage(array $query): array
    {
        $where = [];
        $params = [];
        if (! empty($query['status'])) {
            $where[] = 'status = :status';
            $params['status'] = $query['status'];
        }
        if (! empty($query['acknowledged'])) {
            $where[] = 'acknowledged = :ack';
            $params['ack'] = ! empty($query['acknowledged']) ? 1 : 0;
        }
        $clause = $where === [] ? '' : 'WHERE '.implode(' AND ', $where);

        $count = $this->prepare("SELECT COUNT(*) AS c FROM donations {$clause}");
        $count->execute($params);
        $total = (int) $count->fetch(PDO::FETCH_ASSOC)['c'];

        $perPage = max(1, min(200, (int) ($query['per_page'] ?? 50)));
        $stmt = $this->prepare("SELECT * FROM donations {$clause} ORDER BY id DESC LIMIT :limit");
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, PDO::PARAM_STR);
        }
        $stmt->bindValue('limit', $perPage, PDO::PARAM_INT);
        $stmt->execute();

        return ['data' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => $total];
    }

    /** @return array<int, array<string, mixed>> */
    public function paymentSettings(bool $activeOnly = false): array
    {
        $where = $activeOnly ? 'WHERE is_active = 1' : '';
        $stmt = $this->prepare("SELECT * FROM payment_settings {$where} ORDER BY platform");
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findPaymentSetting(string $platform): ?array
    {
        $stmt = $this->prepare('SELECT * FROM payment_settings WHERE platform = :platform');
        $stmt->execute(['platform' => $platform]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @param array<string, mixed> $input */
    public function upsertPaymentSetting(array $input): array
    {
        $platform = (string) ($input['platform'] ?? '');
        $config = isset($input['config']) ? json_encode($input['config']) : null;
        $active = ! empty($input['is_active']) ? 1 : 0;

        $this->prepare(
            'INSERT INTO payment_settings (platform, config, is_active) VALUES (:platform, :config, :active)
             ON CONFLICT (platform) DO UPDATE SET config = excluded.config, is_active = excluded.is_active,
                updated_at = datetime(\'now\')'
        )->execute(['platform' => $platform, 'config' => $config, 'active' => $active]);

        return $this->findPaymentSetting($platform);
    }

    public function findComment(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM comments WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @param array<string, mixed> $input */
    public function createComment(array $input): int
    {
        $this->prepare(
            'INSERT INTO comments (collection, slug, author_name, author_email, user_id, body, status)
             VALUES (:collection, :slug, :name, :email, :user_id, :body, :status)'
        )->execute([
            'collection' => (string) ($input['collection'] ?? ''),
            'slug' => (string) ($input['slug'] ?? ''),
            'name' => (string) ($input['author_name'] ?? $input['name'] ?? ''),
            'email' => $input['author_email'] ?? $input['email'] ?? null,
            'user_id' => $input['user_id'] ?? null,
            'body' => (string) ($input['body'] ?? $input['message'] ?? ''),
            'status' => (string) ($input['status'] ?? 'pending'),
        ]);

        return (int) $this->db->lastInsertId();
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array{data: array<int, array<string, mixed>>, total: int}
     */
    public function commentsPage(array $query, bool $approvedOnly = false): array
    {
        $where = [];
        $params = [];
        if ($approvedOnly) {
            $where[] = "status = 'approved'";
        } elseif (! empty($query['status'])) {
            $where[] = 'status = :status';
            $params['status'] = $query['status'];
        }
        if (! empty($query['collection'])) {
            $where[] = 'collection = :collection';
            $params['collection'] = $query['collection'];
        }
        if (! empty($query['slug'])) {
            $where[] = 'slug = :slug';
            $params['slug'] = $query['slug'];
        }
        $clause = $where === [] ? '' : 'WHERE '.implode(' AND ', $where);

        $count = $this->prepare("SELECT COUNT(*) AS c FROM comments {$clause}");
        $count->execute($params);
        $total = (int) $count->fetch(PDO::FETCH_ASSOC)['c'];

        $perPage = max(1, min(200, (int) ($query['per_page'] ?? 50)));
        $order = $approvedOnly ? 'ASC' : 'DESC';
        $stmt = $this->prepare("SELECT * FROM comments {$clause} ORDER BY id {$order} LIMIT :limit");
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, PDO::PARAM_STR);
        }
        $stmt->bindValue('limit', $perPage, PDO::PARAM_INT);
        $stmt->execute();

        return ['data' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => $total];
    }

    public function setCommentStatus(int $id, string $status): bool
    {
        $stmt = $this->prepare("UPDATE comments SET status = :status, updated_at = datetime('now') WHERE id = :id");
        $stmt->execute(['status' => $status, 'id' => $id]);

        return $stmt->rowCount() > 0;
    }

    /** Per-status comment totals for moderation-tab badges. */
    public function commentStatusCounts(): array
    {
        $rows = $this->db
            ->query('SELECT status, COUNT(*) AS c FROM comments GROUP BY status')
            ->fetchAll(PDO::FETCH_KEY_PAIR);

        $counts = [];
        foreach (['pending', 'approved', 'rejected', 'spam'] as $st) {
            $counts[$st] = (int) ($rows[$st] ?? 0);
        }

        return $counts;
    }

    public function deleteComment(int $id): bool
    {
        $stmt = $this->prepare('DELETE FROM comments WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return $stmt->rowCount() > 0;
    }

    // ------------------------------------------------------------------
    // Series: ordered, sectioned collections of content items
    // ------------------------------------------------------------------

    /** @return array{data: array<int, array<string, mixed>>, total: int} */
    public function seriesPage(array $query, bool $publishedOnly = false): array
    {
        $where = [];
        $params = [];
        if ($publishedOnly) {
            $where[] = "status = 'published'";
            // Staged release — publish_at NULL rides immediately;
            // future stamps stay hidden until their moment.
            $where[] = "(publish_at IS NULL OR publish_at <= datetime('now'))";
        } elseif (! empty($query['status'])) {
            $where[] = 'status = :status';
            $params['status'] = $query['status'];
        }
        if (! empty($query['kind'])) {
            $where[] = 'kind = :kind';
            $params['kind'] = $query['kind'];
        }
        if (! empty($query['search'])) {
            $where[] = '(title LIKE :search OR description LIKE :search)';
            $params['search'] = '%'.$query['search'].'%';
        }
        $clause = $where === [] ? '' : 'WHERE '.implode(' AND ', $where);

        $count = $this->prepare("SELECT COUNT(*) AS c FROM series {$clause}");
        $count->execute($params);
        $total = (int) $count->fetch(PDO::FETCH_ASSOC)['c'];

        $perPage = max(1, min(200, (int) ($query['per_page'] ?? 50)));
        $stmt = $this->prepare("SELECT * FROM series {$clause} ORDER BY position ASC, id ASC LIMIT :limit");
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, PDO::PARAM_STR);
        }
        $stmt->bindValue('limit', $perPage, PDO::PARAM_INT);
        $stmt->execute();

        return ['data' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => $total];
    }

    public function findSeries(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM series WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function findSeriesBySlug(string $slug): ?array
    {
        $stmt = $this->prepare('SELECT * FROM series WHERE slug = :slug');
        $stmt->execute(['slug' => $slug]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @param array<string, mixed> $input */
    public function createSeries(array $input): array
    {
        $title = trim((string) ($input['title'] ?? ''));
        $slug = trim((string) ($input['slug'] ?? ''));
        if ($slug === '') {
            $slug = $this->slugFor(['title' => $title]);
        }

        $this->prepare(
            'INSERT INTO series (slug, title, kind, description, owner_id, featured_image, status, publish_at, presentation, theme, position)
             VALUES (:slug, :title, :kind, :description, :owner_id, :featured_image, :status, :publish_at, :presentation, :theme, :position)'
        )->execute([
            'slug' => $slug,
            'title' => $title,
            'kind' => (string) ($input['kind'] ?? 'general'),
            'description' => $input['description'] ?? null,
            'owner_id' => $input['owner_id'] ?? null,
            'featured_image' => $input['featured_image'] ?? null,
            'status' => (string) ($input['status'] ?? 'published'),
            'publish_at' => $input['publish_at'] ?? null,
            'presentation' => (string) ($input['presentation'] ?? 'page'),
            'theme' => $input['theme'] ?? null,
            'position' => (int) ($input['position'] ?? 0),
        ]);

        return $this->findSeries((int) $this->db->lastInsertId());
    }

    /** @param array<string, mixed> $input */
    public function updateSeries(int $id, array $input): bool
    {
        $fields = [];
        $params = ['id' => $id];
        foreach (['title', 'kind', 'description', 'owner_id', 'featured_image', 'status', 'publish_at', 'presentation', 'theme', 'position', 'slug'] as $col) {
            if (array_key_exists($col, $input)) {
                $fields[] = "{$col} = :{$col}";
                $params[$col] = $input[$col];
            }
        }
        if ($fields === []) {
            return $this->findSeries($id) !== null;
        }
        $fields[] = "updated_at = datetime('now')";
        $stmt = $this->prepare('UPDATE series SET '.implode(', ', $fields).' WHERE id = :id');
        $stmt->execute($params);

        return $stmt->rowCount() > 0 || $this->findSeries($id) !== null;
    }

    public function deleteSeries(int $id): bool
    {
        $this->prepare('DELETE FROM series_items WHERE series_id = :id')->execute(['id' => $id]);
        $this->prepare('DELETE FROM series_sections WHERE series_id = :id')->execute(['id' => $id]);
        $stmt = $this->prepare('DELETE FROM series WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return $stmt->rowCount() > 0;
    }

    /** @return array<int, array<string, mixed>> */
    public function seriesSections(int $seriesId): array
    {
        $stmt = $this->prepare('SELECT * FROM series_sections WHERE series_id = :id ORDER BY position ASC, id ASC');
        $stmt->execute(['id' => $seriesId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param array<string, mixed> $input */
    public function createSeriesSection(int $seriesId, array $input): array
    {
        $title = trim((string) ($input['title'] ?? ''));
        $this->prepare(
            'INSERT INTO series_sections (series_id, title, description, publish_at, theme, layout, position)
             VALUES (:series_id, :title, :description, :publish_at, :theme, :layout, :position)'
        )->execute([
            'series_id' => $seriesId,
            'title' => $title,
            'description' => $input['description'] ?? null,
            'publish_at' => $input['publish_at'] ?? null,
            'theme' => $input['theme'] ?? null,
            'layout' => $input['layout'] ?? null,
            'position' => (int) ($input['position'] ?? 0),
        ]);
        $id = (int) $this->db->lastInsertId();
        $stmt = $this->prepare('SELECT * FROM series_sections WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    /** @param array<string, mixed> $input */
    public function updateSeriesSection(int $id, array $input): bool
    {
        $fields = [];
        $params = ['id' => $id];
        foreach (['title', 'description', 'publish_at', 'theme', 'layout', 'position'] as $col) {
            if (array_key_exists($col, $input)) {
                $fields[] = "{$col} = :{$col}";
                $params[$col] = $input[$col];
            }
        }
        if ($fields === []) {
            return true;
        }
        $fields[] = "updated_at = datetime('now')";
        $stmt = $this->prepare('UPDATE series_sections SET '.implode(', ', $fields).' WHERE id = :id');
        $stmt->execute($params);

        return $stmt->rowCount() > 0;
    }

    public function deleteSeriesSection(int $id): bool
    {
        $this->prepare('UPDATE series_items SET section_id = NULL WHERE section_id = :id')->execute(['id' => $id]);
        $stmt = $this->prepare('DELETE FROM series_sections WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Published series that contain a given content item.
     *
     * @return array<int, array<string, mixed>>
     */
    public function seriesForContentItem(string $collection, string $slug): array
    {
        $stmt = $this->prepare(
            "SELECT s.id, s.slug, s.title, s.kind, si.position AS item_position
             FROM series_items si JOIN series s ON s.id = si.series_id
             WHERE si.collection = :collection AND si.slug = :slug AND s.status = 'published'
               AND (s.publish_at IS NULL OR s.publish_at <= datetime('now'))
             ORDER BY s.position ASC, s.title ASC"
        );
        $stmt->execute(['collection' => $collection, 'slug' => $slug]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<int, array<string, mixed>> */
    public function seriesItems(int $seriesId): array
    {
        $stmt = $this->prepare('SELECT * FROM series_items WHERE series_id = :id ORDER BY position ASC, id ASC');
        $stmt->execute(['id' => $seriesId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function seriesItem(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM series_items WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /**
     * Add (or reposition) an item in a series. Items reference content
     * store entries by collection + slug.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function addSeriesItem(int $seriesId, array $input): array
    {
        $collection = trim((string) ($input['collection'] ?? ''));
        $slug = trim((string) ($input['slug'] ?? ''));

        $this->prepare(
            'INSERT INTO series_items (series_id, section_id, collection, slug, position)
             VALUES (:series_id, :section_id, :collection, :slug, :position)
             ON CONFLICT (series_id, collection, slug)
             DO UPDATE SET section_id = excluded.section_id, position = excluded.position'
        )->execute([
            'series_id' => $seriesId,
            'section_id' => $input['section_id'] ?? null,
            'collection' => $collection,
            'slug' => $slug,
            'position' => (int) ($input['position'] ?? 0),
        ]);

        $stmt = $this->prepare(
            'SELECT * FROM series_items WHERE series_id = :series_id AND collection = :collection AND slug = :slug'
        );
        $stmt->execute(['series_id' => $seriesId, 'collection' => $collection, 'slug' => $slug]);

        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    /** @param array<string, mixed> $input */
    public function updateSeriesItem(int $id, array $input): bool
    {
        $fields = [];
        $params = ['id' => $id];
        foreach (['section_id', 'position'] as $col) {
            if (array_key_exists($col, $input)) {
                $fields[] = "{$col} = :{$col}";
                $params[$col] = $input[$col];
            }
        }
        if ($fields === []) {
            return true;
        }
        $stmt = $this->prepare('UPDATE series_items SET '.implode(', ', $fields).' WHERE id = :id');
        $stmt->execute($params);

        return $stmt->rowCount() > 0;
    }

    public function deleteSeriesItem(int $id): bool
    {
        $stmt = $this->prepare('DELETE FROM series_items WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return $stmt->rowCount() > 0;
    }

    // ------------------------------------------------------------------
    // Venues
    // ------------------------------------------------------------------

    /** @return array{data: array<int, array<string, mixed>>, total: int} */
    public function venuesPage(array $query): array
    {
        $where = [];
        $params = [];
        if (! empty($query['status'])) {
            $where[] = 'status = :status';
            $params['status'] = $query['status'];
        } else {
            $where[] = "status != 'archived'";
        }
        if (! empty($query['search'])) {
            $where[] = '(name LIKE :search OR location LIKE :search OR address LIKE :search)';
            $params['search'] = '%'.$query['search'].'%';
        }
        $clause = 'WHERE '.implode(' AND ', $where);

        $count = $this->prepare("SELECT COUNT(*) AS c FROM venues {$clause}");
        $count->execute($params);
        $total = (int) $count->fetch(PDO::FETCH_ASSOC)['c'];

        $perPage = max(1, min(200, (int) ($query['per_page'] ?? 50)));
        $stmt = $this->prepare("SELECT * FROM venues {$clause} ORDER BY name LIMIT :limit");
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, PDO::PARAM_STR);
        }
        $stmt->bindValue('limit', $perPage, PDO::PARAM_INT);
        $stmt->execute();

        return ['data' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => $total];
    }

    public function findVenue(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM venues WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function findVenueBySlug(string $slug): ?array
    {
        $stmt = $this->prepare('SELECT * FROM venues WHERE slug = :slug');
        $stmt->execute(['slug' => $slug]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @param array<string, mixed> $input */
    public function createVenue(array $input): array
    {
        $name = trim((string) ($input['name'] ?? ''));
        $slug = trim((string) ($input['slug'] ?? ''));
        if ($slug === '') {
            $slug = $this->slugFor(['name' => $name]);
        }

        $this->prepare(
            'INSERT INTO venues (slug, name, location, address, contact,
                contact_name, contact_email, contact_phone, capacity,
                has_bar, has_kitchen, has_stage, has_pa, website, social_media,
                floor_plan, cover_image, interior_images,
                notes, rating, setup_notes, accessibility_notes, status)
             VALUES (:slug, :name, :location, :address, :contact,
                :contact_name, :contact_email, :contact_phone, :capacity,
                :has_bar, :has_kitchen, :has_stage, :has_pa, :website, :social_media,
                :floor_plan, :cover_image, :interior_images,
                :notes, :rating, :setup_notes, :accessibility_notes, :status)'
        )->execute([
            'slug' => $slug,
            'name' => $name,
            'location' => $input['location'] ?? null,
            'address' => $input['address'] ?? null,
            'contact' => $input['contact'] ?? null,
            'contact_name' => $input['contact_name'] ?? null,
            'contact_email' => $input['contact_email'] ?? null,
            'contact_phone' => $input['contact_phone'] ?? null,
            'capacity' => $input['capacity'] ?? null,
            'has_bar' => ! empty($input['has_bar']) ? 1 : 0,
            'has_kitchen' => ! empty($input['has_kitchen']) ? 1 : 0,
            'has_stage' => ! empty($input['has_stage']) ? 1 : 0,
            'has_pa' => ! empty($input['has_pa']) ? 1 : 0,
            'website' => $input['website'] ?? null,
            'social_media' => isset($input['social_media']) && is_array($input['social_media'])
                ? json_encode(array_values($input['social_media']))
                : ($input['social_media'] ?? null),
            'floor_plan' => $input['floor_plan'] ?? null,
            'cover_image' => $input['cover_image'] ?? null,
            'interior_images' => isset($input['interior_images']) && is_array($input['interior_images'])
                ? json_encode(array_values($input['interior_images']))
                : ($input['interior_images'] ?? null),
            'notes' => $input['notes'] ?? null,
            'rating' => $input['rating'] ?? null,
            'setup_notes' => $input['setup_notes'] ?? null,
            'accessibility_notes' => $input['accessibility_notes'] ?? null,
            'status' => (string) ($input['status'] ?? 'active'),
        ]);

        return $this->findVenue((int) $this->db->lastInsertId());
    }

    /** @param array<string, mixed> $input */
    public function updateVenue(int $id, array $input): bool
    {
        $fields = [];
        $params = ['id' => $id];
        foreach (['name', 'slug', 'location', 'address', 'contact',
            'contact_name', 'contact_email', 'contact_phone', 'capacity',
            'has_bar', 'has_kitchen', 'has_stage', 'has_pa', 'website',
            'social_media', 'floor_plan', 'cover_image', 'interior_images',
            'notes', 'rating', 'setup_notes', 'accessibility_notes', 'status'] as $col) {
            if (array_key_exists($col, $input)) {
                $fields[] = "{$col} = :{$col}";
                $params[$col] = match ($col) {
                    'has_bar', 'has_kitchen', 'has_stage', 'has_pa' => ! empty($input[$col]) ? 1 : 0,
                    'social_media', 'interior_images' => is_array($input[$col])
                            ? json_encode(array_values($input[$col]))
                            : $input[$col],
                    default => $input[$col],
                };
            }
        }
        if ($fields === []) {
            return $this->findVenue($id) !== null;
        }
        $fields[] = "updated_at = datetime('now')";
        $stmt = $this->prepare('UPDATE venues SET '.implode(', ', $fields).' WHERE id = :id');
        $stmt->execute($params);

        return $stmt->rowCount() > 0 || $this->findVenue($id) !== null;
    }

    public function deleteVenue(int $id): bool
    {
        $stmt = $this->prepare('DELETE FROM venues WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Upsert a member's rating for a venue (one per user per venue).
     *
     * @return array<string, mixed> the stored rating row
     */
    public function rateVenue(int $venueId, int $userId, string $userName, int $rating, ?string $note): array
    {
        $this->prepare(
            'INSERT INTO venue_ratings (venue_id, user_id, user_name, rating, note)
             VALUES (:venue_id, :user_id, :user_name, :rating, :note)
             ON CONFLICT(venue_id, user_id) DO UPDATE SET
                user_name = excluded.user_name,
                rating = excluded.rating,
                note = excluded.note,
                updated_at = datetime(\'now\')'
        )->execute([
            'venue_id' => $venueId,
            'user_id' => $userId,
            'user_name' => $userName,
            'rating' => $rating,
            'note' => $note,
        ]);

        $stmt = $this->prepare(
            'SELECT * FROM venue_ratings WHERE venue_id = :venue_id AND user_id = :user_id'
        );
        $stmt->execute(['venue_id' => $venueId, 'user_id' => $userId]);

        return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return array<int, array<string, mixed>> newest first */
    public function venueRatings(int $venueId): array
    {
        $stmt = $this->prepare(
            'SELECT * FROM venue_ratings WHERE venue_id = :venue_id ORDER BY updated_at DESC'
        );
        $stmt->execute(['venue_id' => $venueId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @return array{avg: float|null, count: int, my_rating: int|null}
     */
    public function venueRatingStats(int $venueId, ?int $userId = null): array
    {
        $stmt = $this->prepare(
            'SELECT AVG(rating) AS avg, COUNT(*) AS c FROM venue_ratings WHERE venue_id = :venue_id'
        );
        $stmt->execute(['venue_id' => $venueId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $count = (int) ($row['c'] ?? 0);

        $my = null;
        if ($userId !== null) {
            $m = $this->prepare(
                'SELECT rating FROM venue_ratings WHERE venue_id = :venue_id AND user_id = :user_id'
            );
            $m->execute(['venue_id' => $venueId, 'user_id' => $userId]);
            $r = $m->fetch(PDO::FETCH_ASSOC);
            $my = $r === false ? null : (int) $r['rating'];
        }

        return [
            'avg' => $count > 0 ? round((float) $row['avg'], 2) : null,
            'count' => $count,
            'my_rating' => $my,
        ];
    }

    /** @param array<string, mixed> $query */
    public function timelineEntries(array $query = []): array
    {
        $where = [];
        $params = [];
        if (! empty($query['status'])) {
            $where[] = 'status = :status';
            $params['status'] = $query['status'];
        } elseif (($query['include_unpublished'] ?? false) !== true) {
            $where[] = "status != 'archived'";
        }
        if (! empty($query['era'])) {
            $where[] = 'era = :era';
            $params['era'] = $query['era'];
        }
        if (! empty($query['featured'])) {
            $where[] = 'featured = 1';
        }
        if (! empty($query['search'])) {
            $where[] = '(title LIKE :search OR company_or_project LIKE :search OR tagline LIKE :search)';
            $params['search'] = '%'.$query['search'].'%';
        }
        $clause = $where === [] ? '' : 'WHERE '.implode(' AND ', $where);

        $stmt = $this->prepare(
            "SELECT * FROM timeline_entries {$clause} ORDER BY sort_order ASC, start_date DESC, id DESC"
        );
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, PDO::PARAM_STR);
        }
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(fn (array $r) => $this->decodeTimelineRow($r), $rows);
    }

    public function findTimelineEntry(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM timeline_entries WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->decodeTimelineRow($row);
    }

    public function findTimelineEntryBySlug(string $slug): ?array
    {
        $stmt = $this->prepare('SELECT * FROM timeline_entries WHERE slug = :slug');
        $stmt->execute(['slug' => $slug]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->decodeTimelineRow($row);
    }

    /** @param array<string, mixed> $input */
    public function createTimelineEntry(array $input): array
    {
        $title = trim((string) ($input['title'] ?? ''));
        $slug = trim((string) ($input['slug'] ?? ''));
        if ($slug === '') {
            $slug = $this->slugFor(['title' => $title]);
        }

        $this->prepare(
            'INSERT INTO timeline_entries
             (slug, title, company_or_project, role, era, tagline, description, tech_stack, tags,
              featured_image, featured, start_date, end_date, sort_order, status)
             VALUES
             (:slug, :title, :company_or_project, :role, :era, :tagline, :description, :tech_stack, :tags,
              :featured_image, :featured, :start_date, :end_date, :sort_order, :status)'
        )->execute([
            'slug' => $slug,
            'title' => $title,
            'company_or_project' => $input['company_or_project'] ?? $input['client_or_company'] ?? null,
            'role' => $input['role'] ?? null,
            'era' => $input['era'] ?? null,
            'tagline' => $input['tagline'] ?? null,
            'description' => $input['description'] ?? null,
            'tech_stack' => isset($input['tech_stack']) ? json_encode($input['tech_stack']) : null,
            'tags' => isset($input['tags']) ? json_encode($input['tags']) : null,
            'featured_image' => $input['featured_image'] ?? ($input['metadata']['image'] ?? null),
            'featured' => ! empty($input['featured']) ? 1 : 0,
            'start_date' => $input['start_date'] ?? null,
            'end_date' => $input['end_date'] ?? null,
            'sort_order' => (int) ($input['sort_order'] ?? 0),
            'status' => (string) ($input['status'] ?? 'published'),
        ]);

        return $this->findTimelineEntry((int) $this->db->lastInsertId());
    }

    /** @param array<string, mixed> $input */
    public function updateTimelineEntry(int $id, array $input): bool
    {
        $fields = [];
        $params = ['id' => $id];
        foreach (['slug', 'title', 'company_or_project', 'role', 'era', 'tagline', 'description',
            'featured_image', 'featured', 'start_date', 'end_date', 'sort_order', 'status'] as $col) {
            if (array_key_exists($col, $input)) {
                $fields[] = "{$col} = :{$col}";
                $params[$col] = $col === 'featured' ? (! empty($input[$col]) ? 1 : 0) : $input[$col];
            }
        }
        if (array_key_exists('tech_stack', $input)) {
            $fields[] = 'tech_stack = :tech_stack';
            $params['tech_stack'] = $input['tech_stack'] === null ? null : json_encode($input['tech_stack']);
        }
        if (array_key_exists('tags', $input)) {
            $fields[] = 'tags = :tags';
            $params['tags'] = $input['tags'] === null ? null : json_encode($input['tags']);
        }
        if (isset($input['client_or_company']) && ! array_key_exists('company_or_project', $input)) {
            $fields[] = 'company_or_project = :company_or_project';
            $params['company_or_project'] = $input['client_or_company'];
        }
        if ($fields === []) {
            return $this->findTimelineEntry($id) !== null;
        }
        $fields[] = "updated_at = datetime('now')";
        $stmt = $this->prepare('UPDATE timeline_entries SET '.implode(', ', $fields).' WHERE id = :id');
        $stmt->execute($params);

        return $stmt->rowCount() > 0 || $this->findTimelineEntry($id) !== null;
    }

    public function deleteTimelineEntry(int $id): bool
    {
        $stmt = $this->prepare('DELETE FROM timeline_entries WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return $stmt->rowCount() > 0;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function decodeTimelineRow(array $row): array
    {
        foreach (['tech_stack', 'tags'] as $col) {
            if (isset($row[$col]) && is_string($row[$col])) {
                $decoded = json_decode($row[$col], true);
                $row[$col] = is_array($decoded) ? $decoded : [];
            } else {
                $row[$col] = [];
            }
        }
        $row['featured'] = (bool) ($row['featured'] ?? false);

        return $row;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function decodeTrustRow(array $row, ?int $viewerId = null): array
    {
        $row['id'] = (int) $row['id'];
        $row['peer1_id'] = (int) $row['peer1_id'];
        $row['peer2_id'] = (int) $row['peer2_id'];
        $row['trust_level'] = (float) $row['trust_level'];

        $peerId = $viewerId !== null && $row['peer1_id'] === $viewerId ? $row['peer2_id'] : $row['peer1_id'];
        $peer = $this->findUser($peerId);
        $row['peer'] = $peer === null ? null : [
            'id' => (int) $peer['id'],
            'name' => $peer['name'],
            'reputation_score' => (float) ($peer['reputation_score'] ?? 0.0),
        ];

        return $row;
    }

    // ------------------------------------------------------------------
    // Support tickets
    // ------------------------------------------------------------------

    public const SUPPORT_STATUSES = ['open', 'in_progress', 'resolved', 'closed'];

    public const SUPPORT_PRIORITIES = ['low', 'normal', 'high', 'urgent'];

    public const SUPPORT_CATEGORIES = ['general', 'bug', 'feature', 'performance', 'security', 'other'];

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function createSupportTicket(array $input): array
    {
        $stmt = $this->prepare(
            'INSERT INTO support_tickets
                (subject, body, category, priority, status, submitter_user_id,
                 submitter_name, submitter_email, node_domain)
             VALUES (:subject, :body, :category, :priority, :status,
                     :submitter_user_id, :submitter_name, :submitter_email, :node_domain)'
        );
        $stmt->execute([
            'subject' => (string) ($input['subject'] ?? ''),
            'body' => (string) ($input['body'] ?? ''),
            'category' => in_array($input['category'] ?? '', self::SUPPORT_CATEGORIES, true) ? $input['category'] : 'general',
            'priority' => in_array($input['priority'] ?? '', self::SUPPORT_PRIORITIES, true) ? $input['priority'] : 'normal',
            'status' => 'open',
            'submitter_user_id' => $input['submitter_user_id'] ?? null,
            'submitter_name' => $input['submitter_name'] ?? null,
            'submitter_email' => $input['submitter_email'] ?? null,
            'node_domain' => $input['node_domain'] ?? null,
        ]);

        return $this->supportTicket((int) $this->db->lastInsertId()) ?? [];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function supportTickets(array $query, ?int $submitterUserId = null): array
    {
        $sql = 'SELECT * FROM support_tickets';
        $params = [];
        $where = [];

        if ($submitterUserId !== null) {
            $where[] = 'submitter_user_id = :uid';
            $params['uid'] = $submitterUserId;
        }
        $status = $query['status'] ?? '';
        if ($status !== '' && $status !== 'all') {
            $where[] = 'status = :status';
            $params['status'] = $status;
        }
        $node = $query['node_domain'] ?? '';
        if ($node !== '') {
            $where[] = 'node_domain = :node';
            $params['node'] = $node;
        }
        if ($where !== []) {
            $sql .= ' WHERE '.implode(' AND ', $where);
        }
        $sql .= ' ORDER BY id DESC LIMIT '.min(200, max(1, (int) ($query['per_page'] ?? 50)));

        $stmt = $this->prepare($sql);
        $stmt->execute($params);

        return array_map(fn (array $row) => $this->formatSupportTicket($row), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * @return array{open:int,in_progress:int,resolved:int,closed:int,total:int}
     */
    public function supportTicketSummary(): array
    {
        $rows = $this->db
            ->query('SELECT status, COUNT(*) AS c FROM support_tickets GROUP BY status')
            ->fetchAll(PDO::FETCH_KEY_PAIR);

        $out = ['open' => 0, 'in_progress' => 0, 'resolved' => 0, 'closed' => 0];
        foreach ($rows as $status => $count) {
            if (isset($out[$status])) {
                $out[$status] = (int) $count;
            }
        }
        $out['total'] = array_sum($out);

        return $out;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function supportTicket(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM support_tickets WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->formatSupportTicket($row) : null;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function updateSupportTicket(int $id, array $input): bool
    {
        $sets = [];
        $params = ['id' => $id];
        foreach (['status', 'priority', 'admin_notes', 'assignee'] as $field) {
            if (array_key_exists($field, $input)) {
                $sets[] = "$field = :$field";
                $params[$field] = $input[$field];
            }
        }
        if ($sets === []) {
            return false;
        }
        if (isset($input['status']) && in_array($input['status'], ['resolved', 'closed'], true)) {
            $sets[] = "resolved_at = COALESCE(resolved_at, datetime('now'))";
        } elseif (isset($input['status']) && ! in_array($input['status'], ['resolved', 'closed'], true)) {
            $sets[] = 'resolved_at = NULL';
        }
        $sets[] = "updated_at = datetime('now')";

        $stmt = $this->prepare('UPDATE support_tickets SET '.implode(', ', $sets).' WHERE id = :id');

        return $stmt->execute($params) && $stmt->rowCount() > 0;
    }

    /**
     * Manual trust toggle (admin action): set or clear a peer's trust
     * relationship. Manual trust uses source 'manual' so the automatic
     * threshold rule won't silently overwrite the operator's choice —
     * except bootstrap rows which are still protected.
     */
    public function setPeerTrust(string $peerId, bool $trusted, ?float $level = null): bool
    {
        if (! $trusted) {
            $this->prepare(
                "UPDATE peers SET trust_level = 0, trust_source = NULL, trusted_at = NULL
                 WHERE peer_id = :peer_id AND COALESCE(trust_source, '') != 'bootstrap'"
            )->execute(['peer_id' => $peerId]);

            return true;
        }

        $level = $level !== null ? max(0.0, min(100.0, $level)) : 50.0;
        $this->prepare(
            "UPDATE peers SET trust_level = :level, trust_source = 'manual',
                trusted_at = COALESCE(trusted_at, datetime('now'))
             WHERE peer_id = :peer_id"
        )->execute(['peer_id' => $peerId, 'level' => $level]);

        return true;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function formatSupportTicket(array $row): array
    {
        foreach (['id', 'submitter_user_id'] as $int) {
            if (isset($row[$int])) {
                $row[$int] = (int) $row[$int];
            }
        }

        return $row;
    }

    // ------------------------------------------------------------------
    // The Village domain
    // ------------------------------------------------------------------

    /** @return array<string, mixed>|null */
    public function villageBySlug(string $slug): ?array
    {
        $stmt = $this->prepare('SELECT * FROM villages WHERE slug = :slug');
        $stmt->execute(['slug' => $slug]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->formatVillage($row);
    }

    public function villageById(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM villages WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->formatVillage($row);
    }

    /** @return array<int, array<string, mixed>> */
    public function villages(): array
    {
        return array_map(
            fn (array $row) => $this->formatVillage($row),
            $this->query("SELECT * FROM villages WHERE status != 'archived' ORDER BY name")
                ->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    public function renameVillage(int $id, string $name): void
    {
        $this->prepare("UPDATE villages SET name = :name, updated_at = datetime('now') WHERE id = :id")
            ->execute(['name' => $name, 'id' => $id]);
    }

    public function createVillage(string $slug, string $name, ?string $description = null, ?string $guidelines = null, string $kind = 'geo'): int
    {
        $this->prepare(
            'INSERT INTO villages (slug, name, description, guidelines, kind) VALUES (:slug, :name, :description, :guidelines, :kind)'
        )->execute([
            'slug' => $slug,
            'name' => $name,
            'description' => $description,
            'guidelines' => $guidelines,
            'kind' => $kind,
        ]);

        return (int) $this->db->lastInsertId();
    }

    /** @return array<string, mixed>|null */
    public function membershipById(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM village_memberships WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->formatMembership($row);
    }

    /** @return array<string, mixed>|null */
    public function villageMembership(int $villageId, int $userId): ?array
    {
        $stmt = $this->prepare(
            'SELECT * FROM village_memberships WHERE village_id = :v AND user_id = :u'
        );
        $stmt->execute(['v' => $villageId, 'u' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->formatMembership($row);
    }

    /**
     * Join (or fetch) a user's membership in a village. New members start
     * as strangers with zero contextual reputation.
     *
     * @return array<string, mixed>
     */
    public function joinVillage(int $villageId, int $userId): array
    {
        $existing = $this->villageMembership($villageId, $userId);
        if ($existing !== null) {
            return $existing;
        }

        $this->prepare(
            "INSERT INTO village_memberships (village_id, user_id, role) VALUES (:v, :u, 'stranger')"
        )->execute(['v' => $villageId, 'u' => $userId]);

        return $this->villageMembership($villageId, $userId);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function villageMembers(int $villageId): array
    {
        $stmt = $this->prepare(
            'SELECT m.*, u.name, u.email FROM village_memberships m
             JOIN users u ON u.id = m.user_id
             WHERE m.village_id = :v ORDER BY m.role DESC, m.reputation DESC, u.name'
        );
        $stmt->execute(['v' => $villageId]);

        return array_map(
            fn (array $row) => $this->formatMembership($row),
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    public function countVillageMembers(int $villageId): int
    {
        $stmt = $this->prepare('SELECT COUNT(*) FROM village_memberships WHERE village_id = :v');
        $stmt->execute(['v' => $villageId]);

        return (int) $stmt->fetchColumn();
    }

    public function setMembershipRole(int $membershipId, string $role): void
    {
        $this->prepare('UPDATE village_memberships SET role = :role WHERE id = :id')
            ->execute(['role' => $role, 'id' => $membershipId]);
    }

    /** Remove a membership entirely — e.g. a villager fleeing starvation. */
    public function removeVillageMembership(int $membershipId): void
    {
        $this->prepare('DELETE FROM village_memberships WHERE id = :id')
            ->execute(['id' => $membershipId]);
    }

    // ------------------------------------------------------------------
    // Circle cases (Workstream J.2) — private restorative records.
    // ------------------------------------------------------------------

    private const CIRCLE_CASE_COLUMNS = [
        'community_id', 'post_id', 'status', 'outcome', 'facilitator_id',
        'requester_id', 'respondent_id', 'requester_consented',
        'respondent_consented', 'summary', 'agreements', 'session_log',
        'created_at', 'updated_at', 'closed_at',
    ];

    /** @param  array<string, mixed>  $fields */
    public function createVillageCircleCase(array $fields): int
    {
        $cols = [];
        $vals = [];
        foreach (self::CIRCLE_CASE_COLUMNS as $col) {
            if (array_key_exists($col, $fields)) {
                $cols[] = $col;
                $vals[$col] = $fields[$col];
            }
        }
        $sql = 'INSERT INTO village_circle_cases ('.implode(',', $cols).') VALUES (:'.implode(',:', $cols).')';
        $this->prepare($sql)->execute($vals);

        return (int) $this->db->lastInsertId();
    }

    public function villageCircleCase(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM village_circle_cases WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** Cases where the user is requester or respondent (party view). */
    public function villageCircleCasesForUser(int $userId, int $limit = 50): array
    {
        $stmt = $this->prepare(
            'SELECT * FROM village_circle_cases
             WHERE requester_id = :u OR respondent_id = :u2
             ORDER BY id DESC LIMIT :lim'
        );
        $stmt->bindValue('u', $userId, PDO::PARAM_INT);
        $stmt->bindValue('u2', $userId, PDO::PARAM_INT);
        $stmt->bindValue('lim', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Facilitator queue: cases in a community, optionally status-filtered. */
    public function villageCircleCasesForCommunity(int $communityId, ?string $status = null, int $limit = 100): array
    {
        $sql = 'SELECT * FROM village_circle_cases WHERE community_id = :c';
        if ($status !== null) {
            $sql .= ' AND status = :s';
        }
        $sql .= ' ORDER BY id DESC LIMIT :lim';
        $stmt = $this->prepare($sql);
        $stmt->bindValue('c', $communityId, PDO::PARAM_INT);
        if ($status !== null) {
            $stmt->bindValue('s', $status, PDO::PARAM_STR);
        }
        $stmt->bindValue('lim', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Whitelisted column update; JSON fields are passed pre-encoded. */
    public function updateVillageCircleCase(int $id, array $fields): void
    {
        $sets = [];
        $params = ['id' => $id];
        foreach ($fields as $col => $val) {
            if (! in_array($col, self::CIRCLE_CASE_COLUMNS, true) || $col === 'id') {
                continue;
            }
            $sets[] = "{$col} = :{$col}";
            $params[$col] = $val;
        }
        if ($sets === []) {
            return;
        }
        $sets[] = "updated_at = datetime('now')";
        $this->prepare('UPDATE village_circle_cases SET '.implode(', ', $sets).' WHERE id = :id')
            ->execute($params);
    }

    // ------------------------------------------------------------------
    // Organizations (Workstream O.1) — generic guild/community primitive.
    // ------------------------------------------------------------------

    private const ORG_COLUMNS = [
        'slug', 'name', 'kind', 'visibility', 'join_policy',
        'roster_visibility', 'description', 'bylaws',
        'status', 'founded_by', 'created_at', 'updated_at',
    ];

    /** @param  array<string, mixed>  $fields */
    public function createOrg(array $fields): int
    {
        $cols = [];
        $vals = [];
        foreach (self::ORG_COLUMNS as $col) {
            if (array_key_exists($col, $fields)) {
                $cols[] = $col;
                $vals[$col] = $fields[$col];
            }
        }
        $sql = 'INSERT INTO orgs ('.implode(',', $cols).') VALUES (:'.implode(',:', $cols).')';
        $this->prepare($sql)->execute($vals);

        return (int) $this->db->lastInsertId();
    }

    public function orgBySlug(string $slug): ?array
    {
        $stmt = $this->prepare('SELECT * FROM orgs WHERE slug = :s');
        $stmt->execute(['s' => $slug]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function orgById(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM orgs WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /**
     * Org directory — public orgs for anonymous callers, all statuses
     * for admins. Optional kind filter.
     *
     * @return array<int, array<string, mixed>>
     */
    public function orgsPage(?string $kind = null, bool $includePrivate = false, int $limit = 100): array
    {
        $sql = 'SELECT * FROM orgs WHERE status = \'active\'';
        $params = [];
        if (! $includePrivate) {
            $sql .= " AND visibility = 'public'";
        }
        if ($kind !== null && $kind !== '') {
            $sql .= ' AND kind = :k';
            $params['k'] = $kind;
        }
        $sql .= ' ORDER BY name LIMIT :lim';
        $stmt = $this->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue('lim', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param  array<string, mixed>  $fields */
    public function updateOrg(int $id, array $fields): void
    {
        $sets = [];
        $params = ['id' => $id];
        foreach ($fields as $col => $val) {
            if (! in_array($col, self::ORG_COLUMNS, true)) {
                continue;
            }
            $sets[] = "{$col} = :{$col}";
            $params[$col] = $val;
        }
        if ($sets === []) {
            return;
        }
        $sets[] = "updated_at = datetime('now')";
        $this->prepare('UPDATE orgs SET '.implode(', ', $sets).' WHERE id = :id')
            ->execute($params);
    }

    public function orgMember(int $orgId, int $userId): ?array
    {
        $stmt = $this->prepare(
            'SELECT * FROM org_members WHERE org_id = :o AND user_id = :u AND status = \'active\''
        );
        $stmt->execute(['o' => $orgId, 'u' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** Membership row regardless of status (pending/removed included). */
    public function orgMemberAnyStatus(int $orgId, int $userId): ?array
    {
        $stmt = $this->prepare(
            'SELECT * FROM org_members WHERE org_id = :o AND user_id = :u'
        );
        $stmt->execute(['o' => $orgId, 'u' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** All membership rows including pending/removed — officer view. */
    public function orgMemberRows(int $orgId, int $limit = 500): array
    {
        $stmt = $this->prepare(
            'SELECT * FROM org_members WHERE org_id = :o ORDER BY joined_at LIMIT :lim'
        );
        $stmt->bindValue('o', $orgId, PDO::PARAM_INT);
        $stmt->bindValue('lim', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<int, array<string, mixed>> */
    public function orgMembers(int $orgId, int $limit = 500): array
    {
        $stmt = $this->prepare(
            'SELECT * FROM org_members WHERE org_id = :o AND status = \'active\' ORDER BY joined_at LIMIT :lim'
        );
        $stmt->bindValue('o', $orgId, PDO::PARAM_INT);
        $stmt->bindValue('lim', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Active member count for an org. */
    public function orgMemberCount(int $orgId): int
    {
        $stmt = $this->prepare(
            'SELECT COUNT(*) FROM org_members WHERE org_id = :o AND status = \'active\''
        );
        $stmt->execute(['o' => $orgId]);

        return (int) $stmt->fetchColumn();
    }

    /** Add or reactivate a membership; returns the row. */
    public function addOrgMember(int $orgId, int $userId, string $role = 'member', ?string $roleLabel = null, ?string $title = null): array
    {
        $this->prepare(
            'INSERT INTO org_members (org_id, user_id, role, role_label, title)
             VALUES (:o, :u, :r, :rl, :t)
             ON CONFLICT(org_id, user_id)
             DO UPDATE SET status = \'active\', role = excluded.role,
                 role_label = COALESCE(excluded.role_label, org_members.role_label),
                 title = COALESCE(excluded.title, org_members.title)'
        )->execute(['o' => $orgId, 'u' => $userId, 'r' => $role, 'rl' => $roleLabel, 't' => $title]);

        return $this->orgMember($orgId, $userId);
    }

    public function setOrgMemberStatus(int $orgId, int $userId, string $status): void
    {
        $this->prepare(
            'UPDATE org_members SET status = :s WHERE org_id = :o AND user_id = :u'
        )->execute(['s' => $status, 'o' => $orgId, 'u' => $userId]);
    }

    public function setOrgMemberRole(int $orgId, int $userId, string $role, ?string $roleLabel = null, ?string $title = null): void
    {
        $this->prepare(
            'UPDATE org_members SET role = :r, role_label = COALESCE(:rl, role_label), title = COALESCE(:t, title)
             WHERE org_id = :o AND user_id = :u'
        )->execute(['r' => $role, 'rl' => $roleLabel, 't' => $title, 'o' => $orgId, 'u' => $userId]);
    }

    /** Orgs the user belongs to — `{orgs: [{org, role}]}`-shaped rows joined. */
    public function orgsForUser(int $userId): array
    {
        $stmt = $this->prepare(
            'SELECT o.*, m.role AS member_role, m.role_label AS member_role_label, m.title AS member_title
             FROM org_members m JOIN orgs o ON o.id = m.org_id
             WHERE m.user_id = :u AND m.status = \'active\' AND o.status = \'active\'
             ORDER BY o.name'
        );
        $stmt->execute(['u' => $userId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Add [qty] of an item to an owner's satchel, stacking onto an
     * existing row with the same kind+name.
     */
    public function grantInventoryItem(int $villageId, string $ownerKey, ?int $userId,
        string $kind, string $name, float $qty = 1.0, ?string $meta = null): void
    {
        $this->prepare(
            'INSERT INTO village_inventory (village_id, owner_key, user_id, kind, name, qty, meta)
             VALUES (:v, :owner, :uid, :kind, :name, :qty, :meta)
             ON CONFLICT(village_id, owner_key, kind, name)
             DO UPDATE SET qty = qty + excluded.qty,
                 user_id = COALESCE(excluded.user_id, village_inventory.user_id),
                 updated_at = datetime(\'now\')'
        )->execute([
            'v' => $villageId,
            'owner' => $ownerKey,
            'uid' => $userId,
            'kind' => $kind,
            'name' => $name,
            'qty' => $qty,
            'meta' => $meta,
        ]);
    }

    /** @return array<int, array<string, mixed>> */
    public function inventoryForOwner(int $villageId, string $ownerKey): array
    {
        $stmt = $this->prepare(
            'SELECT * FROM village_inventory WHERE village_id = :v AND owner_key = :o
             ORDER BY kind, name'
        );
        $stmt->execute(['v' => $villageId, 'o' => $ownerKey]);

        return array_map(function (array $row): array {
            $row['id'] = (int) $row['id'];
            $row['qty'] = (float) $row['qty'];
            $row['meta'] = $row['meta'] !== null ? json_decode((string) $row['meta'], true) : null;

            return $row;
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Drop one stack — only the owning key may remove it. */
    public function dropInventoryItem(int $id, int $villageId, string $ownerKey): bool
    {
        $stmt = $this->prepare(
            'DELETE FROM village_inventory WHERE id = :id AND village_id = :v AND owner_key = :o'
        );
        $stmt->execute(['id' => $id, 'v' => $villageId, 'o' => $ownerKey]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Merge a guest's satchel into an account's on sign-in — items
     * follow the player, not the browser. Returns rows merged.
     */
    public function mergeInventoryOwner(int $villageId, string $fromKey, string $toKey, ?int $userId): int
    {
        if ($fromKey === $toKey) {
            return 0;
        }
        $rows = $this->prepare(
            'SELECT * FROM village_inventory WHERE village_id = :v AND owner_key = :o'
        );
        $rows->execute(['v' => $villageId, 'o' => $fromKey]);
        $found = $rows->fetchAll(PDO::FETCH_ASSOC);
        if ($found === []) {
            return 0;
        }
        foreach ($found as $row) {
            $this->grantInventoryItem($villageId, $toKey, $userId,
                (string) $row['kind'], (string) $row['name'],
                (float) $row['qty'], $row['meta'] !== null ? (string) $row['meta'] : null);
        }
        $this->prepare(
            'DELETE FROM village_inventory WHERE village_id = :v AND owner_key = :o'
        )->execute(['v' => $villageId, 'o' => $fromKey]);

        return count($found);
    }

    /**
     * Adjust a member's contextual village reputation. Returns the new score.
     */
    public function adjustMembershipReputation(int $membershipId, float $delta): float
    {
        $stmt = $this->prepare('SELECT reputation FROM village_memberships WHERE id = :id');
        $stmt->execute(['id' => $membershipId]);
        $score = (float) $stmt->fetchColumn() + $delta;
        $score = max(0.0, $score);

        $this->prepare(
            "UPDATE village_memberships SET reputation = :score, decayed_amount = 0, last_activity = datetime('now') WHERE id = :id"
        )->execute(['score' => $score, 'id' => $membershipId]);

        return $score;
    }

    public function touchMembershipActivity(int $membershipId): void
    {
        $this->prepare("UPDATE village_memberships SET decayed_amount = 0, last_activity = datetime('now') WHERE id = :id")
            ->execute(['id' => $membershipId]);
    }

    /**
     * Erode village reputation for inactivity. Reputation decays toward
     * zero at $perDay points per day after $graceDays without activity.
     * `decayed_amount` tracks how much erosion has already been applied so
     * repeated runs are idempotent; it resets whenever the member is active
     * (see adjustMembershipReputation/touchMembershipActivity).
     *
     * @return int number of memberships adjusted
     */
    public function decayVillageReputations(int $graceDays = 7, float $perDay = 0.5): int
    {
        $rows = $this->query(
            'SELECT id, reputation, decayed_amount,
                    COALESCE(last_activity, joined_at) AS anchor
             FROM village_memberships
             WHERE reputation > 0'
        )->fetchAll(PDO::FETCH_ASSOC);

        $changed = 0;
        $update = $this->prepare(
            'UPDATE village_memberships SET reputation = :score, decayed_amount = :decayed WHERE id = :id'
        );

        foreach ($rows as $row) {
            $anchor = strtotime((string) $row['anchor']);
            if ($anchor === false) {
                continue;
            }
            $idleDays = (time() - $anchor) / 86400;
            $owed = $perDay * max(0.0, $idleDays - $graceDays);
            $remaining = $owed - (float) $row['decayed_amount'];
            if ($remaining <= 0.0) {
                continue;
            }

            $score = max(0.0, (float) $row['reputation'] - $remaining);
            $update->execute([
                'score' => $score,
                'decayed' => $owed,
                'id' => (int) $row['id'],
            ]);
            $changed++;
        }

        return $changed;
    }

    /** @return array<string, mixed>|null */
    public function createVouch(int $villageId, int $voucherUserId, int $vouchedUserId, float $amount): ?array
    {
        $this->prepare(
            'INSERT INTO vouches (village_id, voucher_user_id, vouched_user_id, amount)
             VALUES (:v, :voucher, :vouched, :amount)'
        )->execute([
            'v' => $villageId,
            'voucher' => $voucherUserId,
            'vouched' => $vouchedUserId,
            'amount' => $amount,
        ]);

        return $this->findVouch((int) $this->db->lastInsertId());
    }

    /** @return array<string, mixed>|null */
    public function findVouch(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM vouches WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->formatVouch($row);
    }

    /** @return array<int, array<string, mixed>> */
    public function vouchesForVillage(int $villageId, ?string $status = null): array
    {
        $sql = 'SELECT v.*, vu.name AS voucher_name, vv.name AS vouched_name
                FROM vouches v
                LEFT JOIN users vu ON vu.id = v.voucher_user_id
                LEFT JOIN users vv ON vv.id = v.vouched_user_id
                WHERE v.village_id = :v';
        $params = ['v' => $villageId];
        if ($status !== null) {
            $sql .= ' AND v.status = :status';
            $params['status'] = $status;
        }
        $sql .= ' ORDER BY v.id DESC';

        $stmt = $this->prepare($sql);
        $stmt->execute($params);

        return array_map(
            fn (array $row) => $this->formatVouch($row),
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    /** @return array<int, array<string, mixed>> */
    public function pendingVouchesForUser(int $villageId, int $userId): array
    {
        $stmt = $this->prepare(
            "SELECT * FROM vouches WHERE village_id = :v AND vouched_user_id = :u AND status = 'pending'"
        );
        $stmt->execute(['v' => $villageId, 'u' => $userId]);

        return array_map(
            fn (array $row) => $this->formatVouch($row),
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    public function resolveVouch(int $id, string $status): void
    {
        $this->prepare(
            "UPDATE vouches SET status = :status, resolved_at = datetime('now') WHERE id = :id"
        )->execute(['status' => $status, 'id' => $id]);
    }

    public function countFulfilledVouchesAsVoucher(int $villageId, int $userId): int
    {
        $stmt = $this->prepare(
            "SELECT COUNT(*) FROM vouches
             WHERE village_id = :v AND voucher_user_id = :u AND status = 'fulfilled'"
        );
        $stmt->execute(['v' => $villageId, 'u' => $userId]);

        return (int) $stmt->fetchColumn();
    }

    // ------------------------------------------------------------------
    // Village petitions (join requests awaiting elder approval)
    // ------------------------------------------------------------------

    /** @return array<string, mixed>|null */
    public function createPetition(int $villageId, int $userId, ?string $message = null): array
    {
        $this->prepare(
            'INSERT INTO village_petitions (village_id, user_id, message)
             VALUES (:v, :u, :m)'
        )->execute([
            'v' => $villageId,
            'u' => $userId,
            'm' => $message,
        ]);

        return $this->findPetition((int) $this->db->lastInsertId());
    }

    /** @return array<string, mixed>|null */
    public function findPetition(int $id): ?array
    {
        $stmt = $this->prepare(
            'SELECT p.*, u.name AS user_name FROM village_petitions p
             LEFT JOIN users u ON u.id = p.user_id WHERE p.id = :id'
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->formatPetition($row);
    }

    /** Latest petition for a user in a village, optionally filtered by status. */
    public function petitionForUser(int $villageId, int $userId, ?string $status = null): ?array
    {
        $sql = 'SELECT p.*, u.name AS user_name FROM village_petitions p
                LEFT JOIN users u ON u.id = p.user_id
                WHERE p.village_id = :v AND p.user_id = :u';
        $params = ['v' => $villageId, 'u' => $userId];
        if ($status !== null) {
            $sql .= ' AND p.status = :status';
            $params['status'] = $status;
        }
        $sql .= ' ORDER BY p.id DESC LIMIT 1';

        $stmt = $this->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->formatPetition($row);
    }

    /** @return array<int, array<string, mixed>> */
    public function pendingPetitions(int $villageId): array
    {
        $stmt = $this->prepare(
            "SELECT p.*, u.name AS user_name FROM village_petitions p
             LEFT JOIN users u ON u.id = p.user_id
             WHERE p.village_id = :v AND p.status = 'pending'
             ORDER BY p.id ASC"
        );
        $stmt->execute(['v' => $villageId]);

        return array_map(
            fn (array $row) => $this->formatPetition($row),
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    public function resolvePetition(int $id, string $status, ?int $resolvedBy = null): void
    {
        $this->prepare(
            "UPDATE village_petitions SET status = :status, resolved_at = datetime('now'), resolved_by = :by WHERE id = :id"
        )->execute(['status' => $status, 'by' => $resolvedBy, 'id' => $id]);
    }

    /** @return array<string, mixed> */
    private function formatPetition(array $row): array
    {
        foreach (['id', 'village_id', 'user_id', 'resolved_by'] as $int) {
            if (isset($row[$int]) && $row[$int] !== null) {
                $row[$int] = (int) $row[$int];
            }
        }

        return $row;
    }

    /** @return array<int, array<string, mixed>> */
    public function villagePosts(int $villageId, ?string $status = 'published'): array
    {
        $sql = 'SELECT p.*, u.name AS author_name FROM village_posts p
                JOIN users u ON u.id = p.author_user_id
                WHERE p.village_id = :v';
        $params = ['v' => $villageId];
        if ($status !== null) {
            $sql .= ' AND p.status = :status';
            $params['status'] = $status;
        }
        $sql .= ' ORDER BY p.id DESC';

        $stmt = $this->prepare($sql);
        $stmt->execute($params);

        return array_map(
            fn (array $row) => $this->formatPost($row),
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    /** @return array<string, mixed> */
    public function createVillagePost(int $villageId, int $authorUserId, string $title, string $body, string $status = 'published'): array
    {
        $this->prepare(
            'INSERT INTO village_posts (village_id, author_user_id, title, body, status)
             VALUES (:v, :u, :title, :body, :status)'
        )->execute([
            'v' => $villageId,
            'u' => $authorUserId,
            'title' => $title,
            'body' => $body,
            'status' => $status,
        ]);
        $id = (int) $this->db->lastInsertId();

        $stmt = $this->prepare('SELECT * FROM village_posts WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return $this->formatPost($stmt->fetch(PDO::FETCH_ASSOC));
    }

    // ------------------------------------------------------------------
    // Village referral board
    // ------------------------------------------------------------------

    /** @return array<int, array<string, mixed>> */
    public function villageReferrals(int $villageId, ?string $status = null): array
    {
        $sql = 'SELECT r.*, u.name AS author_name FROM village_referrals r
                JOIN users u ON u.id = r.author_user_id
                WHERE r.village_id = :v';
        $params = ['v' => $villageId];
        if ($status !== null) {
            $sql .= ' AND r.status = :status';
            $params['status'] = $status;
        }
        $sql .= ' ORDER BY r.id DESC';

        $stmt = $this->prepare($sql);
        $stmt->execute($params);

        return array_map(
            fn (array $row) => $this->formatPost($row),
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    /** @return array<string, mixed>|null */
    public function findVillageReferral(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM village_referrals WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->formatPost($row);
    }

    /** @return array<string, mixed> */
    public function createVillageReferral(int $villageId, int $authorUserId, string $kind, string $title, string $body = '', ?string $contact = null): array
    {
        $this->prepare(
            'INSERT INTO village_referrals (village_id, author_user_id, kind, title, body, contact)
             VALUES (:v, :u, :kind, :title, :body, :contact)'
        )->execute([
            'v' => $villageId,
            'u' => $authorUserId,
            'kind' => $kind,
            'title' => $title,
            'body' => $body,
            'contact' => $contact,
        ]);

        return $this->findVillageReferral((int) $this->db->lastInsertId());
    }

    /** @param array<string, mixed> $patch */
    public function updateVillageReferral(int $id, array $patch): void
    {
        $allowed = ['kind', 'title', 'body', 'contact', 'status'];
        $sets = [];
        $params = ['id' => $id];
        foreach ($allowed as $col) {
            if (array_key_exists($col, $patch)) {
                $sets[] = "{$col} = :{$col}";
                $params[$col] = $patch[$col];
            }
        }
        if ($sets === []) {
            return;
        }
        $sets[] = "updated_at = datetime('now')";
        $this->prepare(
            'UPDATE village_referrals SET '.implode(', ', $sets).' WHERE id = :id'
        )->execute($params);
    }

    public function deleteVillageReferral(int $id): void
    {
        $this->prepare('DELETE FROM village_referrals WHERE id = :id')->execute(['id' => $id]);
    }

    /** @return array<int, array<string, mixed>> */
    public function villageEvents(int $villageId, ?string $status = 'published'): array
    {
        $sql = 'SELECT e.*, u.name AS author_name FROM village_events e
                LEFT JOIN users u ON u.id = e.author_user_id
                WHERE e.village_id = :v';
        $params = ['v' => $villageId];
        if ($status !== null) {
            $sql .= ' AND e.status = :status';
            $params['status'] = $status;
        }
        $sql .= ' ORDER BY e.starts_at IS NULL, e.starts_at ASC, e.id DESC';

        $stmt = $this->prepare($sql);
        $stmt->execute($params);

        return array_map(
            fn (array $row) => $this->formatVillageRow($row),
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    /** @return array<string, mixed> */
    public function createVillageEvent(int $villageId, ?int $authorUserId, string $title, ?string $body, ?string $location, ?string $startsAt, string $status = 'published'): array
    {
        $this->prepare(
            'INSERT INTO village_events (village_id, author_user_id, title, body, location, starts_at, status)
             VALUES (:v, :u, :title, :body, :location, :starts, :status)'
        )->execute([
            'v' => $villageId,
            'u' => $authorUserId,
            'title' => $title,
            'body' => $body,
            'location' => $location,
            'starts' => $startsAt,
            'status' => $status,
        ]);
        $id = (int) $this->db->lastInsertId();

        $stmt = $this->prepare('SELECT * FROM village_events WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return $this->formatVillageRow($stmt->fetch(PDO::FETCH_ASSOC));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function villageResources(?int $villageId, ?string $status = 'published'): array
    {
        $sql = 'SELECT r.*, u.name AS author_name FROM village_resources r
                LEFT JOIN users u ON u.id = r.author_user_id
                WHERE 1=1';
        $params = [];
        if ($status !== null) {
            $sql .= ' AND r.status = :status';
            $params['status'] = $status;
        }
        if ($villageId !== null) {
            // null village_id = global commons; a village id matches village + global rows
            $sql .= ' AND (r.village_id = :v OR r.village_id IS NULL)';
            $params['v'] = $villageId;
        }
        $sql .= ' ORDER BY r.id DESC';

        $stmt = $this->prepare($sql);
        $stmt->execute($params);

        return array_map(
            fn (array $row) => $this->formatVillageRow($row),
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    /** @return array<string, mixed> */
    public function createVillageResource(?int $villageId, ?int $authorUserId, string $title, ?string $description, string $kind, ?string $url): array
    {
        $this->prepare(
            'INSERT INTO village_resources (village_id, author_user_id, title, description, kind, url)
             VALUES (:v, :u, :title, :description, :kind, :url)'
        )->execute([
            'v' => $villageId,
            'u' => $authorUserId,
            'title' => $title,
            'description' => $description,
            'kind' => $kind,
            'url' => $url,
        ]);
        $id = (int) $this->db->lastInsertId();

        $stmt = $this->prepare('SELECT * FROM village_resources WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return $this->formatVillageRow($stmt->fetch(PDO::FETCH_ASSOC));
    }

    /** @return array<string, mixed>|null */
    public function villageResource(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM village_resources WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->formatVillageRow($row);
    }

    /** Mark a commons listing claimed by a villager. */
    public function claimVillageResource(int $id, int $userId, string $name): ?array
    {
        $this->prepare(
            "UPDATE village_resources SET status = 'claimed',
                claimed_by_user_id = :u, claimed_by_name = :n,
                claimed_at = datetime('now'), updated_at = datetime('now')
             WHERE id = :id AND status = 'published'"
        )->execute(['u' => $userId, 'n' => $name, 'id' => $id]);

        return $this->villageResource($id);
    }

    /** Return a claimed listing to the commons. */
    public function releaseVillageResource(int $id): ?array
    {
        $this->prepare(
            "UPDATE village_resources SET status = 'published',
                claimed_by_user_id = NULL, claimed_by_name = NULL,
                claimed_at = NULL, updated_at = datetime('now')
             WHERE id = :id AND status = 'claimed'"
        )->execute(['id' => $id]);

        return $this->villageResource($id);
    }

    /** Remove a listing — author or elder+. Soft delete via status. */
    public function removeVillageResource(int $id): ?array
    {
        $this->prepare(
            "UPDATE village_resources SET status = 'removed',
                updated_at = datetime('now') WHERE id = :id"
        )->execute(['id' => $id]);

        return $this->villageResource($id);
    }

    /** @return array<int, array<string, mixed>> */
    public function guildListings(int $villageId, ?string $status = 'published',
        ?int $guildId = null): array
    {
        $sql = 'SELECT g.*, u.name AS author_name FROM guild_listings g
                JOIN users u ON u.id = g.author_user_id
                WHERE g.village_id = :v';
        $params = ['v' => $villageId];
        if ($status !== null) {
            $sql .= ' AND g.status = :status';
            $params['status'] = $status;
        }
        if ($guildId !== null) {
            $sql .= ' AND g.guild_id = :guild';
            $params['guild'] = $guildId;
        }
        $sql .= ' ORDER BY g.id DESC';

        $stmt = $this->prepare($sql);
        $stmt->execute($params);

        return array_map(
            fn (array $row) => $this->formatVillageRow($row),
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    /** @return array<string, mixed> */
    public function createGuildListing(int $villageId, int $authorUserId, string $title, ?string $description, string $kind = 'showcase', ?int $guildId = null): array
    {
        $this->prepare(
            'INSERT INTO guild_listings (village_id, author_user_id, title, description, kind, guild_id)
             VALUES (:v, :u, :title, :description, :kind, :guild)'
        )->execute([
            'v' => $villageId,
            'u' => $authorUserId,
            'title' => $title,
            'description' => $description,
            'kind' => $kind,
            'guild' => $guildId,
        ]);
        $id = (int) $this->db->lastInsertId();

        $stmt = $this->prepare('SELECT * FROM guild_listings WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return $this->formatVillageRow($stmt->fetch(PDO::FETCH_ASSOC));
    }

    // ------------------------------------------------------------------
    // Guilds — real guild entities formed by consenting villagers.
    // A guild starts 'forming' with an invited second member; it becomes
    // 'active' when the invite is accepted, and disbands below two
    // joined members.
    // ------------------------------------------------------------------

    /** @return array<string, mixed> */
    public function createGuild(int $villageId, string $name, int $founderUserId): array
    {
        $this->prepare(
            'INSERT INTO village_guilds (village_id, name, founder_user_id, status)
             VALUES (:v, :name, :u, \'forming\')'
        )->execute(['v' => $villageId, 'name' => $name, 'u' => $founderUserId]);
        $guildId = (int) $this->db->lastInsertId();
        $this->prepare(
            'INSERT INTO village_guild_members (guild_id, user_id, role, status)
             VALUES (:g, :u, \'founder\', \'joined\')'
        )->execute(['g' => $guildId, 'u' => $founderUserId]);

        return $this->guildById($guildId);
    }

    /** @return array<string, mixed>|null */
    public function guildById(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM village_guilds WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->formatVillageRow($row) : null;
    }

    /**
     * Active guilds in a village with their members.
     *
     * @return array<int, array<string, mixed>>
     */
    public function villageGuilds(int $villageId): array
    {
        $stmt = $this->prepare(
            'SELECT * FROM village_guilds WHERE village_id = :v AND status = \'active\' ORDER BY id'
        );
        $stmt->execute(['v' => $villageId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $guild = $this->formatVillageRow($row);
            $guild['members'] = $this->guildMembers((int) $guild['id']);
            $out[] = $guild;
        }

        return $out;
    }

    public function countActiveGuilds(int $villageId): int
    {
        $stmt = $this->prepare(
            'SELECT COUNT(*) FROM village_guilds WHERE village_id = :v AND status = \'active\''
        );
        $stmt->execute(['v' => $villageId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Guild members (joined and invited) with display names.
     *
     * @return array<int, array<string, mixed>>
     */
    public function guildMembers(int $guildId): array
    {
        $stmt = $this->prepare(
            'SELECT m.*, u.name AS user_name FROM village_guild_members m
             JOIN users u ON u.id = m.user_id
             WHERE m.guild_id = :g ORDER BY m.status = \'invited\', m.id'
        );
        $stmt->execute(['g' => $guildId]);

        return array_map(
            fn (array $row) => $this->formatVillageRow($row),
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    /** @return array<string, mixed>|null */
    public function guildMemberRow(int $guildId, int $userId): ?array
    {
        $stmt = $this->prepare(
            'SELECT * FROM village_guild_members WHERE guild_id = :g AND user_id = :u'
        );
        $stmt->execute(['g' => $guildId, 'u' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->formatVillageRow($row) : null;
    }

    /** @return string|null joined role, or null when not a member */
    public function guildRole(int $guildId, int $userId): ?string
    {
        $row = $this->guildMemberRow($guildId, $userId);

        return ($row !== null && $row['status'] === 'joined')
            ? (string) $row['role'] : null;
    }

    /** Invite (or re-invite) a user to a guild. */
    public function inviteGuildMember(int $guildId, int $userId, string $role = 'member'): void
    {
        $this->prepare(
            'INSERT INTO village_guild_members (guild_id, user_id, role, status)
             VALUES (:g, :u, :r, \'invited\')
             ON CONFLICT(guild_id, user_id) DO UPDATE SET status = \'invited\''
        )->execute(['g' => $guildId, 'u' => $userId, 'r' => $role]);
    }

    /**
     * Pending guild invitations for a user within one village.
     *
     * @return array<int, array<string, mixed>>
     */
    public function guildsInvitingUser(int $villageId, int $userId): array
    {
        $stmt = $this->prepare(
            'SELECT g.id AS guild_id, g.name AS guild_name, g.status AS guild_status,
                    g.village_id, v.slug AS village_slug, m.role AS invite_role
             FROM village_guild_members m
             JOIN village_guilds g ON g.id = m.guild_id
             JOIN villages v ON v.id = g.village_id
             WHERE m.user_id = :u AND m.status = \'invited\' AND g.village_id = :v'
        );
        $stmt->execute(['u' => $userId, 'v' => $villageId]);

        return array_map(
            fn (array $row) => $this->formatVillageRow($row),
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    /**
     * Accept or decline a guild invitation.
     *
     * @return string 'joined'|'declined'|'missing'
     */
    public function respondGuildInvite(int $guildId, int $userId, bool $accept): string
    {
        $row = $this->guildMemberRow($guildId, $userId);
        if ($row === null || $row['status'] !== 'invited') {
            return 'missing';
        }
        if (! $accept) {
            $this->prepare(
                'DELETE FROM village_guild_members WHERE guild_id = :g AND user_id = :u'
            )->execute(['g' => $guildId, 'u' => $userId]);
            $this->maybeDisbandGuild($guildId);

            return 'declined';
        }
        $this->prepare(
            'UPDATE village_guild_members SET status = \'joined\' WHERE guild_id = :g AND user_id = :u'
        )->execute(['g' => $guildId, 'u' => $userId]);
        // A forming guild activates once it has two joined members.
        $guild = $this->guildById($guildId);
        if ($guild !== null && $guild['status'] === 'forming') {
            $joined = 0;
            foreach ($this->guildMembers($guildId) as $m) {
                if ($m['status'] === 'joined') {
                    $joined++;
                }
            }
            if ($joined >= 2) {
                $this->prepare(
                    'UPDATE village_guilds SET status = \'active\' WHERE id = :id'
                )->execute(['id' => $guildId]);
            }
        }

        return 'joined';
    }

    /** Remove a member; founder departure promotes the eldest member. */
    public function leaveGuild(int $guildId, int $userId): void
    {
        $row = $this->guildMemberRow($guildId, $userId);
        if ($row === null) {
            return;
        }
        $this->prepare(
            'DELETE FROM village_guild_members WHERE guild_id = :g AND user_id = :u'
        )->execute(['g' => $guildId, 'u' => $userId]);
        $members = array_values(array_filter(
            $this->guildMembers($guildId),
            static fn (array $m) => $m['status'] === 'joined'
        ));
        if (count($members) < 2) {
            $this->disbandGuild($guildId);

            return;
        }
        $founder = null;
        foreach ($members as $m) {
            if ($m['role'] === 'founder') {
                $founder = $m;
                break;
            }
        }
        if ($founder === null) {
            $this->prepare(
                'UPDATE village_guild_members SET role = \'founder\' WHERE id = :id'
            )->execute(['id' => $members[0]['id']]);
        }
    }

    public function disbandGuild(int $guildId): void
    {
        $this->prepare('DELETE FROM village_guild_posts WHERE guild_id = :g')
            ->execute(['g' => $guildId]);
        $this->prepare('DELETE FROM village_guild_members WHERE guild_id = :g')
            ->execute(['g' => $guildId]);
        $this->prepare('DELETE FROM village_guilds WHERE id = :id')
            ->execute(['id' => $guildId]);
    }

    // ------------------------------------------------------------------
    // Guild rules & discussions — regulations live on the guild row;
    // the thread is members-only and newest-first.
    // ------------------------------------------------------------------

    /** Regulations/charter text, edited by founders and officers. */
    public function setGuildRules(int $guildId, string $rules): void
    {
        $this->prepare('UPDATE village_guilds SET rules = :r WHERE id = :id')
            ->execute(['r' => $rules === '' ? null : $rules, 'id' => $guildId]);
    }

    /**
     * Discussion thread for a guild, newest first.
     *
     * @return array<int, array<string, mixed>>
     */
    public function guildPosts(int $guildId, int $limit = 50): array
    {
        $stmt = $this->prepare(
            'SELECT p.*, u.name AS user_name FROM village_guild_posts p
             JOIN users u ON u.id = p.user_id
             WHERE p.guild_id = :g ORDER BY p.id DESC LIMIT :lim'
        );
        $stmt->bindValue('g', $guildId, PDO::PARAM_INT);
        $stmt->bindValue('lim', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return array_map(
            fn (array $row) => $this->formatVillageRow($row),
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    /** @return array<string, mixed> */
    public function createGuildPost(int $guildId, int $userId, string $body): array
    {
        $this->prepare(
            'INSERT INTO village_guild_posts (guild_id, user_id, body)
             VALUES (:g, :u, :body)'
        )->execute(['g' => $guildId, 'u' => $userId, 'body' => $body]);
        $id = (int) $this->db->lastInsertId();
        $stmt = $this->prepare('SELECT * FROM village_guild_posts WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return $this->formatVillageRow($stmt->fetch(PDO::FETCH_ASSOC));
    }

    /** @return array<string, mixed>|null */
    public function guildPostById(int $postId): ?array
    {
        $stmt = $this->prepare('SELECT * FROM village_guild_posts WHERE id = :id');
        $stmt->execute(['id' => $postId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->formatVillageRow($row) : null;
    }

    public function deleteGuildPost(int $postId): void
    {
        $this->prepare('DELETE FROM village_guild_posts WHERE id = :id')
            ->execute(['id' => $postId]);
    }

    /** Disband a forming guild that can no longer reach two members. */
    private function maybeDisbandGuild(int $guildId): void
    {
        $guild = $this->guildById($guildId);
        if ($guild === null || $guild['status'] !== 'forming') {
            return;
        }
        $joined = 0;
        $invited = 0;
        foreach ($this->guildMembers($guildId) as $m) {
            if ($m['status'] === 'joined') {
                $joined++;
            } elseif ($m['status'] === 'invited') {
                $invited++;
            }
        }
        if ($joined < 2 && $invited === 0) {
            $this->disbandGuild($guildId);
        }
    }

    /** @return array<string, mixed> */
    private function formatVillage(array $row): array
    {
        $row['id'] = (int) $row['id'];

        return $row;
    }

    /** @return array<string, mixed> */
    private function formatMembership(array $row): array
    {
        foreach (['id', 'village_id', 'user_id'] as $int) {
            if (isset($row[$int])) {
                $row[$int] = (int) $row[$int];
            }
        }
        $row['reputation'] = (float) ($row['reputation'] ?? 0.0);

        return $row;
    }

    /** @return array<string, mixed> */
    private function formatVouch(array $row): array
    {
        foreach (['id', 'village_id', 'voucher_user_id', 'vouched_user_id'] as $int) {
            if (isset($row[$int])) {
                $row[$int] = (int) $row[$int];
            }
        }
        $row['amount'] = (float) $row['amount'];

        return $row;
    }

    /** @return array<string, mixed> */
    private function formatPost(array $row): array
    {
        foreach (['id', 'village_id', 'author_user_id'] as $int) {
            if (isset($row[$int])) {
                $row[$int] = (int) $row[$int];
            }
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function formatVillageRow(array $row): array
    {
        foreach (['id', 'village_id', 'author_user_id'] as $int) {
            if (isset($row[$int])) {
                $row[$int] = (int) $row[$int];
            }
        }

        return $row;
    }

    // ------------------------------------------------------------------
    // Social graph, profiles & topic communities (/api/social/*)
    // ------------------------------------------------------------------

    /**
     * Public-safe user shape — never exposes email or credentials.
     *
     * @param  array<string, mixed>  $user
     * @return array<string, mixed>
     */
    public function publicUser(array $user): array
    {
        return [
            'id' => (int) ($user['id'] ?? 0),
            'name' => (string) ($user['name'] ?? ''),
            'avatar_path' => $user['avatar_path'] ?? null,
            'bio' => $user['bio'] ?? null,
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public function userVillages(int $userId): array
    {
        $stmt = $this->prepare(
            'SELECT v.id, v.slug, v.name, v.kind, m.role
             FROM village_memberships m JOIN villages v ON v.id = m.village_id
             WHERE m.user_id = :u AND v.status != \'archived\'
             ORDER BY v.kind, v.name'
        );
        $stmt->execute(['u' => $userId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $row['id'] = (int) $row['id'];
            $out[] = $row;
        }

        return $out;
    }

    /**
     * Directory search — matches on display name, excludes the caller.
     *
     * @return array<int, array<string, mixed>>
     */
    public function searchUsers(string $query, int $excludeUserId, int $limit = 20): array
    {
        $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $query).'%';
        $stmt = $this->prepare(
            "SELECT id, name, avatar_path, bio FROM users
             WHERE name LIKE :q ESCAPE '\\' AND id != :me
             ORDER BY name LIMIT :lim"
        );
        $stmt->bindValue('q', $like);
        $stmt->bindValue('me', $excludeUserId, PDO::PARAM_INT);
        $stmt->bindValue('lim', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return array_map(fn (array $row) => $this->publicUser($row),
            $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** All users sharing at least one village with [$userId]. */
    public function villageCoMembers(int $userId): array
    {
        $stmt = $this->prepare(
            'SELECT DISTINCT u.id, u.name, u.avatar_path, u.bio,
                    (SELECT COUNT(*) FROM village_memberships m2
                     JOIN village_memberships m3 ON m3.village_id = m2.village_id
                     WHERE m2.user_id = :me AND m3.user_id = u.id) AS shared
             FROM village_memberships m
             JOIN village_memberships m2 ON m2.village_id = m.village_id AND m2.user_id != m.user_id
             JOIN users u ON u.id = m2.user_id
             WHERE m.user_id = :me2 AND u.id != :me3
             ORDER BY shared DESC, u.name LIMIT 50'
        );
        $stmt->execute(['me' => $userId, 'me2' => $userId, 'me3' => $userId]);

        return array_map(fn (array $row) => $this->publicUser($row) + [
            'shared_villages' => (int) $row['shared'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array<string, mixed>|null */
    public function socialFollowBetween(int $followerId, int $followeeId): ?array
    {
        $stmt = $this->prepare(
            'SELECT * FROM social_follows WHERE follower_user_id = :f AND followee_user_id = :t'
        );
        $stmt->execute(['f' => $followerId, 't' => $followeeId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->formatSocialFollow($row);
    }

    /** @return array<int, array<string, mixed>> */
    public function socialFollows(int $userId, string $direction = 'following', ?string $status = null): array
    {
        // direction: 'following' = edges I initiated; 'followers' = edges to me.
        $col = $direction === 'followers' ? 'followee_user_id' : 'follower_user_id';
        $other = $direction === 'followers' ? 'follower_user_id' : 'followee_user_id';
        $sql = "SELECT f.*, u.name, u.avatar_path, u.bio
                FROM social_follows f JOIN users u ON u.id = f.{$other}
                WHERE f.{$col} = :u";
        $params = ['u' => $userId];
        if ($status !== null) {
            $sql .= ' AND f.status = :s';
            $params['s'] = $status;
        }
        $sql .= ' ORDER BY f.id DESC LIMIT 200';
        $stmt = $this->prepare($sql);
        $stmt->execute($params);

        return array_map(function (array $row) {
            $row['other'] = $this->publicUser($row);
            unset($row['name'], $row['avatar_path'], $row['bio']);

            return $this->formatSocialFollow($row);
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Ids of accepted friends — users connected to [$userId] by an
     * accepted edge in either direction.
     *
     * @return array<int, int>
     */
    public function friendIds(int $userId): array
    {
        $stmt = $this->prepare(
            "SELECT followee_user_id AS id FROM social_follows
             WHERE follower_user_id = :a AND status = 'accepted'
             UNION
             SELECT follower_user_id AS id FROM social_follows
             WHERE followee_user_id = :b AND status = 'accepted'"
        );
        $stmt->execute(['a' => $userId, 'b' => $userId]);

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Friend-of-friend ids (degree 2, excluding self and degree 1). */
    public function friendOfFriendIds(int $userId): array
    {
        $friends = $this->friendIds($userId);
        if ($friends === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($friends), '?'));
        $stmt = $this->prepare(
            "SELECT DISTINCT fid FROM (
                SELECT followee_user_id AS fid FROM social_follows
                WHERE follower_user_id IN ($in) AND status = 'accepted'
                UNION
                SELECT follower_user_id AS fid FROM social_follows
                WHERE followee_user_id IN ($in) AND status = 'accepted'
            ) WHERE fid != ?"
        );
        $stmt->execute([...$friends, ...$friends, $userId]);
        $deg2 = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

        return array_values(array_diff($deg2, $friends, [$userId]));
    }

    /** @return array<string, mixed> */
    public function createSocialFollow(int $followerId, int $followeeId): array
    {
        $this->prepare(
            "INSERT INTO social_follows (follower_user_id, followee_user_id, status)
             VALUES (:f, :t, 'pending')
             ON CONFLICT(follower_user_id, followee_user_id)
             DO UPDATE SET status = 'pending'"
        )->execute(['f' => $followerId, 't' => $followeeId]);

        return $this->socialFollowBetween($followerId, $followeeId);
    }

    public function acceptSocialFollow(int $followerId, int $followeeId): void
    {
        $this->prepare(
            "UPDATE social_follows SET status = 'accepted'
             WHERE follower_user_id = :f AND followee_user_id = :t AND status = 'pending'"
        )->execute(['f' => $followerId, 't' => $followeeId]);
    }

    public function removeSocialFollow(int $followerId, int $followeeId): void
    {
        $this->prepare(
            'DELETE FROM social_follows
             WHERE (follower_user_id = :f AND followee_user_id = :t)
                OR (follower_user_id = :t2 AND followee_user_id = :f2)'
        )->execute(['f' => $followerId, 't' => $followeeId,
            't2' => $followeeId, 'f2' => $followerId]);
    }

    /** @return array<string, mixed>|null */
    public function socialFollowStatus(int $userId, int $otherId): ?string
    {
        $mine = $this->socialFollowBetween($userId, $otherId);
        $theirs = $this->socialFollowBetween($otherId, $userId);
        if (($mine['status'] ?? null) === 'accepted' || ($theirs['status'] ?? null) === 'accepted') {
            return 'friends';
        }
        if (($mine['status'] ?? null) === 'pending') {
            return 'requested';
        }
        if (($theirs['status'] ?? null) === 'pending') {
            return 'incoming';
        }

        return null;
    }

    /** Bulletin-writable columns on social_posts (O.2). */
    private const BULLETIN_COLUMNS = [
        'category', 'org_id', 'location_text', 'geo',
        'starts_at', 'expires_at', 'contact_pref',
        'status', 'audience', 'claimed_by', 'claimed_at',
    ];

    /** @param  array<string, mixed>  $fields  optional bulletin columns */
    public function createSocialPost(int $authorId, string $body,
        ?int $communityId = null, string $kind = 'post',
        array $fields = []): array
    {
        $cols = ['author_user_id', 'community_id', 'kind', 'body'];
        $vals = ['u' => $authorId, 'c' => $communityId, 'k' => $kind, 'b' => $body];
        foreach (self::BULLETIN_COLUMNS as $col) {
            if (array_key_exists($col, $fields)) {
                $cols[] = $col;
                $vals[$col] = $fields[$col];
            }
        }
        $this->prepare(
            'INSERT INTO social_posts ('.implode(',', $cols).')
             VALUES (:'.implode(',:', array_keys($vals)).')'
        )->execute($vals);
        $id = (int) $this->db->lastInsertId();

        return $this->socialPostById($id) ?? [];
    }

    /** @return array<string, mixed>|null */
    public function socialPostById(int $id): ?array
    {
        $stmt = $this->prepare(
            'SELECT p.*, u.name, u.avatar_path, u.bio FROM social_posts p
             JOIN users u ON u.id = p.author_user_id WHERE p.id = :id'
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->formatSocialPost($row);
    }

    /** Facilitator resolve/unresolve for circle posts. */
    public function setSocialPostResolved(int $id, ?string $resolvedAt): void
    {
        $this->prepare('UPDATE social_posts SET resolved_at = :r WHERE id = :id')
            ->execute(['r' => $resolvedAt, 'id' => $id]);
    }

    public function deleteSocialPost(int $id): void
    {
        $this->prepare('DELETE FROM social_posts WHERE id = :id')
            ->execute(['id' => $id]);
    }

    public function updateSocialPost(int $id, string $body): void
    {
        $this->prepare('UPDATE social_posts SET body = :b WHERE id = :id')
            ->execute(['b' => $body, 'id' => $id]);
    }

    /** Update bulletin columns on a post (author edits). */
    public function updateSocialPostFields(int $id, array $fields): void
    {
        $sets = [];
        $params = ['id' => $id];
        foreach ($fields as $col => $val) {
            if (! in_array($col, self::BULLETIN_COLUMNS, true)) {
                continue;
            }
            $sets[] = "{$col} = :{$col}";
            $params[$col] = $val;
        }
        if ($sets === []) {
            return;
        }
        $this->prepare('UPDATE social_posts SET '.implode(', ', $sets).' WHERE id = :id')
            ->execute($params);
    }

    public function setSocialPostStatus(int $id, string $status): void
    {
        $this->prepare('UPDATE social_posts SET status = :s WHERE id = :id')
            ->execute(['s' => $status, 'id' => $id]);
    }

    /** Claim a published bulletin post; returns false when already claimed/closed. */
    public function claimSocialPost(int $id, int $userId): bool
    {
        $stmt = $this->prepare(
            "UPDATE social_posts SET status = 'claimed', claimed_by = :u, claimed_at = datetime('now')
             WHERE id = :id AND status = 'published'"
        );
        $stmt->execute(['u' => $userId, 'id' => $id]);

        return $stmt->rowCount() > 0;
    }

    /** Persist expiry: published posts past expires_at become expired. */
    public function expireBulletinPosts(): int
    {
        $stmt = $this->exec(
            "UPDATE social_posts SET status = 'expired'
             WHERE kind = 'bulletin' AND status = 'published'
               AND expires_at IS NOT NULL AND expires_at < datetime('now')"
        );

        return $stmt === false ? 0 : $stmt;
    }

    /**
     * Bulletin board listing (O.2). kind='bulletin' rows only.
     *
     * Scope modes:
     *  - orgId set: that org's posts; audience='members' rows only when
     *    $includeMembersAudience, otherwise public-audience only.
     *  - orgId null + communityId null: node board — global posts plus
     *    org posts whose audience is 'public'.
     *
     * @param  array{category?: string|null, q?: string|null, statuses?: array<int,string>|null, before?: int|null, limit?: int, expiring?: bool, author_id?: int|null, exclude?: array<int, int>}  $opts
     * @return array<int, array<string, mixed>>
     */
    public function bulletinPosts(?int $orgId = null, ?int $communityId = null,
        bool $includeMembersAudience = true, array $opts = []): array
    {
        $limit = max(1, min(100, (int) ($opts['limit'] ?? 50)));
        $sql = 'SELECT p.*, u.name, u.avatar_path, u.bio,
                    o.name AS org_name, o.slug AS org_slug
                FROM social_posts p
                JOIN users u ON u.id = p.author_user_id
                LEFT JOIN orgs o ON o.id = p.org_id
                WHERE p.kind = \'bulletin\'';
        $params = [];
        if ($orgId !== null) {
            $sql .= ' AND p.org_id = ?';
            $params[] = $orgId;
            if (! $includeMembersAudience) {
                $sql .= " AND p.audience = 'public'";
            }
        } elseif ($communityId !== null) {
            $sql .= ' AND p.community_id = ?';
            $params[] = $communityId;
        } else {
            $sql .= ' AND p.community_id IS NULL';
            $sql .= " AND (p.org_id IS NULL OR p.audience = 'public')";
        }
        if (! empty($opts['federation'])) {
            // Federation feed (O.5): strictly node-wide public posts —
            // org-scoped and members-audience content never leaves
            // the node it was posted to.
            $sql .= " AND p.org_id IS NULL AND p.community_id IS NULL
                      AND p.audience = 'public'";
        }
        // Effective status: a published post past expires_at reads as
        // expired even before the sweep persists it. Skipped when the
        // caller explicitly asks for expired rows (e.g. ?mine=1).
        if (! in_array('expired', $opts['statuses'] ?? [], true)) {
            $sql .= " AND NOT (p.status = 'published' AND p.expires_at IS NOT NULL
                      AND p.expires_at < datetime('now'))";
        }
        if (isset($opts['statuses']) && $opts['statuses'] !== []) {
            $in = implode(',', array_fill(0, count($opts['statuses']), '?'));
            $sql .= " AND p.status IN ($in)";
            $params = array_merge($params, $opts['statuses']);
        } else {
            // Default board: live posts only — paused is a temporary
            // hide, drafts/removed/expired/resolved stay off.
            $sql .= " AND p.status IN ('published','claimed')";
        }
        if (! empty($opts['category'])) {
            $sql .= ' AND p.category = ?';
            $params[] = $opts['category'];
        }
        if (! empty($opts['q'])) {
            $sql .= ' AND p.body LIKE ?';
            $params[] = '%'.str_replace(['%', '_'], ['\\%', '\\_'], (string) $opts['q']).'%';
        }
        if (! empty($opts['expiring'])) {
            $sql .= " AND p.expires_at IS NOT NULL
                      AND p.expires_at > datetime('now')
                      AND p.expires_at < datetime('now', '+7 days')";
        }
        if (! empty($opts['author_id'])) {
            $sql .= ' AND p.author_user_id = ?';
            $params[] = (int) $opts['author_id'];
        }
        if (! empty($opts['exclude'])) {
            // Viewer-relative hides: blocked + muted authors (O.3).
            $ex = implode(',', array_fill(0, count($opts['exclude']), '?'));
            $sql .= " AND p.author_user_id NOT IN ($ex)";
            $params = array_merge($params, array_map('intval', $opts['exclude']));
        }
        if (! empty($opts['before'])) {
            $sql .= ' AND p.id < ?';
            $params[] = (int) $opts['before'];
        }
        $sql .= ' ORDER BY p.id DESC LIMIT '.(int) $limit;
        $stmt = $this->prepare($sql);
        $stmt->execute($params);

        return array_map(fn (array $row) => $this->formatSocialPost($row),
            $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Effective display status — expiry wins over stored 'published'. */
    public static function bulletinEffectiveStatus(array $post): string
    {
        $status = (string) ($post['status'] ?? 'published');
        $expires = $post['expires_at'] ?? null;
        if ($status === 'published' && is_string($expires) && $expires !== ''
            && strtotime($expires) !== false && strtotime($expires) < time()) {
            return 'expired';
        }

        return $status;
    }

    // ------------------------------------------------------------------
    // Social moderation — blocks + reports
    // ------------------------------------------------------------------

    public function blockUser(int $blockerId, int $blockedId): void
    {
        $this->prepare(
            'INSERT OR IGNORE INTO social_blocks (blocker_user_id, blocked_user_id)
             VALUES (:b, :u)'
        )->execute(['b' => $blockerId, 'u' => $blockedId]);
    }

    public function unblockUser(int $blockerId, int $blockedId): void
    {
        $this->prepare(
            'DELETE FROM social_blocks WHERE blocker_user_id = :b AND blocked_user_id = :u'
        )->execute(['b' => $blockerId, 'u' => $blockedId]);
    }

    /** @return array<int, int> user ids I have blocked */
    public function blockedUserIds(int $userId): array
    {
        $stmt = $this->prepare(
            'SELECT blocked_user_id FROM social_blocks WHERE blocker_user_id = :u'
        );
        $stmt->execute(['u' => $userId]);

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    public function isUserBlocked(int $blockerId, int $blockedId): bool
    {
        $stmt = $this->prepare(
            'SELECT 1 FROM social_blocks WHERE blocker_user_id = :b AND blocked_user_id = :u LIMIT 1'
        );
        $stmt->execute(['b' => $blockerId, 'u' => $blockedId]);

        return $stmt->fetchColumn() !== false;
    }

    /** Posts authored since a SQL interval — per-user rate limiting. */
    public function countSocialPostsSince(int $authorId, string $since): int
    {
        $stmt = $this->prepare(
            'SELECT COUNT(*) FROM social_posts
             WHERE author_user_id = :u AND created_at >= :s'
        );
        $stmt->execute(['u' => $authorId, 's' => $this->dialect->phpCutoff($since) ?? $since]);

        return (int) $stmt->fetchColumn();
    }

    public function reportSocialPost(int $reporterId, int $postId, ?string $reason): void
    {
        $this->prepare(
            'INSERT INTO social_reports (reporter_user_id, post_id, reason) VALUES (:u, :p, :r)'
        )->execute(['u' => $reporterId, 'p' => $postId, 'r' => $reason]);
    }

    /**
     * Admin review queue: open reports joined to the reported post and
     * both parties' display names. Deleted posts still surface via LEFT
     * JOIN so moderators see orphaned reports.
     *
     * @return array<int, array<string, mixed>>
     */
    public function socialReportsForAdmin(bool $openOnly = true, int $limit = 100): array
    {
        $sql = 'SELECT r.id, r.reason, r.created_at, r.reviewed_at,
                    r.reporter_user_id, ru.name AS reporter_name,
                    p.id AS post_id, p.kind AS post_kind, p.body AS post_body,
                    p.created_at AS post_created_at, p.status AS post_status,
                    p.author_user_id, au.name AS author_name, au.avatar_path AS author_avatar
                FROM social_reports r
                LEFT JOIN social_posts p ON p.id = r.post_id
                LEFT JOIN users ru ON ru.id = r.reporter_user_id
                LEFT JOIN users au ON au.id = p.author_user_id';
        if ($openOnly) {
            $sql .= ' WHERE r.reviewed_at IS NULL';
        }
        $sql .= ' ORDER BY r.id DESC LIMIT '.(int) $limit;

        return $this->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, mixed>|null */
    public function findSocialReport(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM social_reports WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function resolveSocialReport(int $id): void
    {
        $this->prepare('UPDATE social_reports SET reviewed_at = :t WHERE id = :id')
            ->execute(['t' => date('c'), 'id' => $id]);
    }

    /** Unreview a report (reopen the queue item). */
    public function reopenSocialReport(int $id): void
    {
        $this->prepare('UPDATE social_reports SET reviewed_at = NULL WHERE id = :id')
            ->execute(['id' => $id]);
    }

    // ------------------------------------------------------------------
    // Mutes + moderation audit (O.3)
    // ------------------------------------------------------------------

    public function muteUser(int $muterId, int $mutedId): void
    {
        $this->prepare(
            'INSERT OR IGNORE INTO social_mutes (muter_user_id, muted_user_id)
             VALUES (:m, :u)'
        )->execute(['m' => $muterId, 'u' => $mutedId]);
    }

    public function unmuteUser(int $muterId, int $mutedId): void
    {
        $this->prepare(
            'DELETE FROM social_mutes WHERE muter_user_id = :m AND muted_user_id = :u'
        )->execute(['m' => $muterId, 'u' => $mutedId]);
    }

    /** @return array<int, int> user ids I have muted */
    public function mutedUserIds(int $userId): array
    {
        $stmt = $this->prepare(
            'SELECT muted_user_id FROM social_mutes WHERE muter_user_id = :u'
        );
        $stmt->execute(['u' => $userId]);

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @param array<string, mixed> $row */
    public function logModeration(int $postId, ?int $actorId, string $action,
        ?string $fromStatus = null, ?string $toStatus = null, ?string $reason = null): void
    {
        $this->prepare(
            'INSERT INTO social_moderation_log
                (post_id, actor_user_id, action, from_status, to_status, reason)
             VALUES (:p, :a, :act, :f, :t, :r)'
        )->execute([
            'p' => $postId, 'a' => $actorId, 'act' => $action,
            'f' => $fromStatus, 't' => $toStatus, 'r' => $reason,
        ]);
    }

    /** Recent moderation events for one post (newest first). */
    public function moderationLogForPost(int $postId, int $limit = 50): array
    {
        $stmt = $this->prepare(
            'SELECT l.*, u.name AS actor_name FROM social_moderation_log l
             LEFT JOIN users u ON u.id = l.actor_user_id
             WHERE l.post_id = :p ORDER BY l.id DESC LIMIT :lim'
        );
        $stmt->bindValue('p', $postId, PDO::PARAM_INT);
        $stmt->bindValue('lim', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Appeals awaiting review: latest 'appeal' per post with no later mod action. */
    public function moderationAppeals(int $limit = 100): array
    {
        return $this->query(
            "SELECT l.post_id, l.actor_user_id, l.reason, l.created_at,
                    p.body AS post_body, p.status AS post_status,
                    au.name AS author_name
             FROM social_moderation_log l
             JOIN social_posts p ON p.id = l.post_id
             LEFT JOIN users au ON au.id = p.author_user_id
             WHERE l.action = 'appeal'
               AND l.id = (SELECT MAX(id) FROM social_moderation_log
                           WHERE post_id = l.post_id)
             ORDER BY l.id DESC LIMIT ".(int) $limit
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Claims a user made since a SQL interval — rate limiting. */
    public function countBulletinClaimsSince(int $userId, string $since): int
    {
        $stmt = $this->prepare(
            'SELECT COUNT(*) FROM social_posts
             WHERE claimed_by = :u AND claimed_at >= :s'
        );
        $stmt->execute(['u' => $userId, 's' => $this->dialect->phpCutoff($since) ?? $since]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Retention sweep (O.3): hard-delete terminal posts past their
     * retention window. Removed posts purge after 30 days, expired
     * after 90. Resolved posts are kept (they're the record).
     */
    public function purgeBulletinPosts(): int
    {
        $removed = $this->exec(
            "DELETE FROM social_posts
             WHERE kind = 'bulletin' AND status = 'removed'
               AND created_at < datetime('now', '-30 days')"
        );
        $expired = $this->exec(
            "DELETE FROM social_posts
             WHERE kind = 'bulletin' AND status = 'expired'
               AND created_at < datetime('now', '-90 days')"
        );

        return ($removed === false ? 0 : $removed) + ($expired === false ? 0 : $expired);
    }

    /**
     * Feed posts authored by any id in [$authorIds], newest first.
     * Optionally restricted to a community and/or post kinds
     * (post/help/give/circle — null means every kind).
     *
     * @param  array<int, int>  $authorIds
     * @param  array<int, string>|null  $kinds
     * @return array<int, array<string, mixed>>
     */
    public function socialPosts(array $authorIds, int $limit = 50,
        ?int $communityId = null, ?array $kinds = null,
        ?int $beforeId = null, array $excludeAuthorIds = []): array
    {
        if ($authorIds === [] && $communityId === null) {
            return [];
        }
        $sql = 'SELECT p.*, u.name, u.avatar_path, u.bio FROM social_posts p
                JOIN users u ON u.id = p.author_user_id WHERE 1=1';
        // Bulletin lifecycle: drafts, removed, and lapsed posts stay
        // off feeds/boards (they remain reachable via the author's own
        // status-filtered views).
        $sql .= " AND p.status NOT IN ('draft','removed','expired')
                  AND NOT (p.status = 'published' AND p.expires_at IS NOT NULL
                           AND p.expires_at < datetime('now'))";
        $params = [];
        if ($communityId !== null) {
            $sql .= ' AND p.community_id = ?';
            $params[] = $communityId;
        } elseif ($authorIds !== []) {
            $in = implode(',', array_fill(0, count($authorIds), '?'));
            $sql .= " AND p.author_user_id IN ($in) AND p.community_id IS NULL";
            $params = $authorIds;
        }
        if ($kinds !== null && $kinds !== []) {
            $kin = implode(',', array_fill(0, count($kinds), '?'));
            $sql .= " AND p.kind IN ($kin)";
            $params = array_merge($params, $kinds);
        }
        if ($beforeId !== null) {
            $sql .= ' AND p.id < ?';
            $params[] = $beforeId;
        }
        if ($excludeAuthorIds !== []) {
            $ex = implode(',', array_fill(0, count($excludeAuthorIds), '?'));
            $sql .= " AND p.author_user_id NOT IN ($ex)";
            $params = array_merge($params, $excludeAuthorIds);
        }
        $sql .= ' ORDER BY p.id DESC LIMIT '.(int) $limit;
        $stmt = $this->prepare($sql);
        $stmt->execute($params);

        return array_map(fn (array $row) => $this->formatSocialPost($row),
            $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Recent posts by one author (profile page). */
    public function socialPostsByAuthor(int $authorId, int $limit = 20): array
    {
        $stmt = $this->prepare(
            'SELECT p.*, u.name, u.avatar_path, u.bio FROM social_posts p
             JOIN users u ON u.id = p.author_user_id
             WHERE p.author_user_id = :u ORDER BY p.id DESC LIMIT :lim'
        );
        $stmt->bindValue('u', $authorId, PDO::PARAM_INT);
        $stmt->bindValue('lim', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return array_map(fn (array $row) => $this->formatSocialPost($row),
            $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Topic communities — villages with kind='topic'. */
    public function topicCommunities(): array
    {
        $rows = $this->query(
            "SELECT v.*, (SELECT COUNT(*) FROM village_memberships m WHERE m.village_id = v.id) AS member_count
             FROM villages v WHERE v.kind = 'topic' AND v.status != 'archived' ORDER BY v.name"
        )->fetchAll(PDO::FETCH_ASSOC);

        return array_map(function (array $row) {
            $row['id'] = (int) $row['id'];
            $row['member_count'] = (int) $row['member_count'];

            return $row;
        }, $rows);
    }

    /** @return array<string, mixed>|null */
    private function formatSocialFollow(array $row): array
    {
        foreach (['id', 'follower_user_id', 'followee_user_id'] as $int) {
            if (isset($row[$int])) {
                $row[$int] = (int) $row[$int];
            }
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function formatSocialPost(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['author_user_id'] = (int) $row['author_user_id'];
        $row['community_id'] = isset($row['community_id']) ? (int) $row['community_id'] : null;
        $row['org_id'] = isset($row['org_id']) && $row['org_id'] !== null ? (int) $row['org_id'] : null;
        $row['claimed_by'] = isset($row['claimed_by']) && $row['claimed_by'] !== null ? (int) $row['claimed_by'] : null;
        $author = $this->publicUser($row);
        unset($row['name'], $row['avatar_path'], $row['bio']);
        $row['author'] = $author;

        return $row;
    }

    // ------------------------------------------------------------------
    // Booking & scheduling
    // ------------------------------------------------------------------

    /** @return array<int, array<string, mixed>> */
    public function bookingProviders(bool $activeOnly = false): array
    {
        $sql = 'SELECT * FROM booking_providers'.($activeOnly ? ' WHERE active = 1' : '').' ORDER BY name ASC';

        return $this->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, mixed>|null */
    public function findBookingProvider(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM booking_providers WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @param array<string, mixed> $input */
    public function createBookingProvider(array $input): array
    {
        $this->prepare(
            'INSERT INTO booking_providers (user_id, name, timezone, active) VALUES (:user_id, :name, :timezone, :active)'
        )->execute([
            'user_id' => $input['user_id'] ?? null,
            'name' => trim((string) ($input['name'] ?? '')),
            'timezone' => (string) ($input['timezone'] ?? 'America/Vancouver'),
            'active' => ! empty($input['active']) ? 1 : 0,
        ]);

        return $this->findBookingProvider((int) $this->db->lastInsertId());
    }

    /** @param array<string, mixed> $input */
    public function updateBookingProvider(int $id, array $input): bool
    {
        $fields = [];
        $params = ['id' => $id];
        foreach (['user_id', 'name', 'timezone', 'active'] as $col) {
            if (array_key_exists($col, $input)) {
                $fields[] = "{$col} = :{$col}";
                $params[$col] = $col === 'active' ? (! empty($input[$col]) ? 1 : 0) : $input[$col];
            }
        }
        if ($fields === []) {
            return $this->findBookingProvider($id) !== null;
        }
        $fields[] = "updated_at = datetime('now')";
        $stmt = $this->prepare('UPDATE booking_providers SET '.implode(', ', $fields).' WHERE id = :id');
        $stmt->execute($params);

        return $stmt->rowCount() > 0 || $this->findBookingProvider($id) !== null;
    }

    /** @return array<int, array<string, mixed>> */
    public function bookingServices(?int $providerId = null, bool $activeOnly = false): array
    {
        $sql = 'SELECT * FROM booking_services WHERE 1=1';
        $params = [];
        if ($providerId !== null) {
            $sql .= ' AND provider_id = :provider_id';
            $params['provider_id'] = $providerId;
        }
        if ($activeOnly) {
            $sql .= ' AND active = 1';
        }
        $sql .= ' ORDER BY name ASC';
        $stmt = $this->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, mixed>|null */
    public function findBookingService(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM booking_services WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @param array<string, mixed> $input */
    public function createBookingService(array $input): array
    {
        $this->prepare(
            'INSERT INTO booking_services (provider_id, name, description, duration_min, reset_min, notes_min, price_cents, color, active)
             VALUES (:provider_id, :name, :description, :duration_min, :reset_min, :notes_min, :price_cents, :color, :active)'
        )->execute([
            'provider_id' => (int) $input['provider_id'],
            'name' => trim((string) ($input['name'] ?? '')),
            'description' => $input['description'] ?? null,
            'duration_min' => max(5, (int) ($input['duration_min'] ?? 60)),
            'reset_min' => max(0, (int) ($input['reset_min'] ?? 0)),
            'notes_min' => max(0, (int) ($input['notes_min'] ?? 0)),
            'price_cents' => isset($input['price_cents']) ? (int) $input['price_cents'] : null,
            'color' => $input['color'] ?? null,
            'active' => ! isset($input['active']) || ! empty($input['active']) ? 1 : 0,
        ]);

        return $this->findBookingService((int) $this->db->lastInsertId());
    }

    /**
     * Total appointment slot length for a service: treatment time plus
     * room reset and notes time. This is what a booking actually occupies.
     *
     * @param  array<string, mixed>  $service
     */
    public static function serviceSlotMinutes(array $service): int
    {
        return max(5, (int) ($service['duration_min'] ?? 60))
            + max(0, (int) ($service['reset_min'] ?? 0))
            + max(0, (int) ($service['notes_min'] ?? 0));
    }

    /** @param array<string, mixed> $input */
    public function updateBookingService(int $id, array $input): bool
    {
        $fields = [];
        $params = ['id' => $id];
        foreach (['provider_id', 'name', 'description', 'duration_min', 'reset_min', 'notes_min', 'price_cents', 'color', 'active'] as $col) {
            if (array_key_exists($col, $input)) {
                $fields[] = "{$col} = :{$col}";
                $params[$col] = $col === 'active' ? (! empty($input[$col]) ? 1 : 0) : $input[$col];
            }
        }
        if ($fields === []) {
            return $this->findBookingService($id) !== null;
        }
        $fields[] = "updated_at = datetime('now')";
        $stmt = $this->prepare('UPDATE booking_services SET '.implode(', ', $fields).' WHERE id = :id');
        $stmt->execute($params);

        return $stmt->rowCount() > 0 || $this->findBookingService($id) !== null;
    }

    /** @return array<int, array<string, mixed>> */
    public function bookingBlocks(int $providerId, ?string $kind = null): array
    {
        $sql = 'SELECT * FROM booking_blocks WHERE provider_id = :provider_id';
        $params = ['provider_id' => $providerId];
        if ($kind !== null) {
            $sql .= ' AND kind = :kind';
            $params['kind'] = $kind;
        }
        $sql .= ' ORDER BY weekday IS NULL, weekday, date, start_min';
        $stmt = $this->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, mixed>|null */
    public function findBookingBlock(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM booking_blocks WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @param array<string, mixed> $input */
    public function createBookingBlock(array $input): array
    {
        $this->prepare(
            'INSERT INTO booking_blocks (provider_id, kind, service_id, service_ids, weekday, date, start_min, end_min, active)
             VALUES (:provider_id, :kind, :service_id, :service_ids, :weekday, :date, :start_min, :end_min, :active)'
        )->execute([
            'provider_id' => (int) $input['provider_id'],
            'kind' => (string) ($input['kind'] ?? 'open'),
            'service_id' => $input['service_id'] ?? null,
            'service_ids' => $input['service_ids'] ?? null,
            'weekday' => $input['weekday'] ?? null,
            'date' => $input['date'] ?? null,
            'start_min' => (int) $input['start_min'],
            'end_min' => (int) $input['end_min'],
            'active' => ! isset($input['active']) || ! empty($input['active']) ? 1 : 0,
        ]);
        $id = (int) $this->db->lastInsertId();
        $stmt = $this->prepare('SELECT * FROM booking_blocks WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    /** @param array<string, mixed> $input */
    public function updateBookingBlock(int $id, array $input): bool
    {
        $fields = [];
        $params = ['id' => $id];
        foreach (['provider_id', 'kind', 'service_id', 'service_ids', 'weekday', 'date', 'start_min', 'end_min', 'active'] as $col) {
            if (array_key_exists($col, $input)) {
                $fields[] = "{$col} = :{$col}";
                $params[$col] = $col === 'active' ? (! empty($input[$col]) ? 1 : 0) : $input[$col];
            }
        }
        if ($fields === []) {
            $stmt = $this->prepare('SELECT id FROM booking_blocks WHERE id = :id');
            $stmt->execute(['id' => $id]);

            return $stmt->fetch() !== false;
        }
        $fields[] = "updated_at = datetime('now')";
        $stmt = $this->prepare('UPDATE booking_blocks SET '.implode(', ', $fields).' WHERE id = :id');
        $stmt->execute($params);

        return $stmt->rowCount() > 0;
    }

    public function deleteBookingBlock(int $id): bool
    {
        $stmt = $this->prepare('DELETE FROM booking_blocks WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Compute bookable windows for a provider over a date range.
     *
     * Works in provider-local minutes per day: open rules minus off rules
     * minus booked appointments, then converts surviving windows back to
     * UTC 'Y-m-d H:i:s'. A block with service_id set only opens for that
     * service; NULL opens for any.
     *
     * @return array{provider: array<string, mixed>, timezone: string, dates: array<int, array{date: string, windows: array<int, array{start: string, end: string}>}>}
     */
    public function bookingAvailability(int $providerId, ?int $serviceId, string $fromDate, string $toDate, ?int $excludeAppointmentId = null): array
    {
        $provider = $this->findBookingProvider($providerId);
        if ($provider === null) {
            return ['provider' => null, 'timezone' => 'UTC', 'dates' => []];
        }
        $tzName = (string) ($provider['timezone'] ?: 'America/Vancouver');
        try {
            $tz = new \DateTimeZone($tzName);
        } catch (\Exception) {
            $tz = new \DateTimeZone('UTC');
            $tzName = 'UTC';
        }

        $from = new \DateTimeImmutable($fromDate.' 00:00:00', $tz);
        $to = new \DateTimeImmutable($toDate.' 00:00:00', $tz);
        if ($to < $from || $from->diff($to)->days > 62) {
            return ['provider' => $provider, 'timezone' => $tzName, 'dates' => []];
        }

        $blocks = $this->bookingBlocks($providerId);
        $opens = array_values(array_filter($blocks, static fn ($b) => $b['kind'] === 'open' && (int) $b['active'] === 1));
        $offs = array_values(array_filter($blocks, static fn ($b) => $b['kind'] === 'off' && (int) $b['active'] === 1));

        // Busy intervals per local day, in provider-local minutes.
        $dayStartUtc = $from->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $dayEndUtc = $to->modify('+1 day')->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $busyStmt = $this->prepare(
            "SELECT id, starts_at, ends_at FROM booking_appointments
             WHERE provider_id = :pid AND status NOT IN ('cancelled','no_show')
               AND starts_at < :end AND ends_at > :start"
            .($excludeAppointmentId !== null ? ' AND id != :exid' : '')
        );
        $busyParams = ['pid' => $providerId, 'start' => $dayStartUtc, 'end' => $dayEndUtc];
        if ($excludeAppointmentId !== null) {
            $busyParams['exid'] = $excludeAppointmentId;
        }
        $busyStmt->execute($busyParams);
        $busyRows = $busyStmt->fetchAll(PDO::FETCH_ASSOC);

        $dates = [];
        for ($day = $from; $day <= $to; $day = $day->modify('+1 day')) {
            $dateStr = $day->format('Y-m-d');
            $dow = (int) $day->format('w');

            $openIntervals = [];
            foreach ($opens as $rule) {
                // Multi-skill restriction (service_ids JSON) wins over the
                // legacy single service_id. Empty/absent = all services.
                $svcIds = $this->blockServiceIds($rule);
                if ($svcIds !== null) {
                    if ($serviceId === null || ! in_array($serviceId, $svcIds, true)) {
                        continue;
                    }
                } else {
                    if ($rule['service_id'] !== null && $serviceId !== null && (int) $rule['service_id'] !== $serviceId) {
                        continue;
                    }
                    if ($rule['service_id'] !== null && $serviceId === null) {
                        continue;
                    }
                }
                $matches = ($rule['weekday'] !== null && (int) $rule['weekday'] === $dow)
                    || ($rule['date'] !== null && (string) $rule['date'] === $dateStr);
                if ($matches) {
                    $openIntervals[] = [(int) $rule['start_min'], (int) $rule['end_min']];
                }
            }
            if ($openIntervals === []) {
                $dates[] = ['date' => $dateStr, 'windows' => []];

                continue;
            }

            $closed = [];
            foreach ($offs as $rule) {
                $matches = ($rule['weekday'] !== null && (int) $rule['weekday'] === $dow)
                    || ($rule['date'] !== null && (string) $rule['date'] === $dateStr);
                if ($matches) {
                    $closed[] = [(int) $rule['start_min'], (int) $rule['end_min']];
                }
            }
            foreach ($busyRows as $appt) {
                $s = new \DateTimeImmutable((string) $appt['starts_at'], new \DateTimeZone('UTC'));
                $e = new \DateTimeImmutable((string) $appt['ends_at'], new \DateTimeZone('UTC'));
                if ($s->setTimezone($tz)->format('Y-m-d') !== $dateStr) {
                    continue;
                }
                $closed[] = [
                    (int) ($s->setTimezone($tz)->format('H') * 60 + (int) $s->setTimezone($tz)->format('i')),
                    (int) ($e->setTimezone($tz)->format('H') * 60 + (int) $e->setTimezone($tz)->format('i')),
                ];
            }

            $windows = $this->subtractMinuteIntervals($openIntervals, $closed);

            // Never offer slots in the past — clip today's intervals to
            // the next quarter-hour in the provider's timezone.
            $nowLocal = new \DateTimeImmutable('now', $tz);
            if ($dateStr === $nowLocal->format('Y-m-d')) {
                $nowMin = (int) $nowLocal->format('H') * 60 + (int) $nowLocal->format('i');
                $nowMin = (int) (ceil($nowMin / 15) * 15);
                $windows = array_values(array_filter(array_map(
                    static fn (array $w) => [max($w[0], $nowMin), $w[1]],
                    $windows
                ), static fn (array $w) => $w[1] > $w[0]));
            }

            $dates[] = [
                'date' => $dateStr,
                'windows' => array_map(
                    fn (array $w) => [
                        'start' => $this->localMinutesToUtc($day, $w[0], $tz),
                        'end' => $this->localMinutesToUtc($day, $w[1], $tz),
                    ],
                    $windows
                ),
            ];
        }

        return ['provider' => $provider, 'timezone' => $tzName, 'dates' => $dates];
    }

    /**
     * Decode a block's service_ids JSON into a list of ints, or null when
     * the block isn't skill-restricted (NULL/empty = all services).
     *
     * @param  array<string, mixed>  $rule
     * @return array<int, int>|null
     */
    private function blockServiceIds(array $rule): ?array
    {
        $raw = $rule['service_ids'] ?? null;
        if ($raw === null || $raw === '') {
            return null;
        }
        $decoded = is_array($raw) ? $raw : json_decode((string) $raw, true);
        if (! is_array($decoded) || $decoded === []) {
            return null;
        }

        return array_values(array_map('intval', $decoded));
    }

    /**
     * Subtract [start,end) minute intervals (busy/off) from open intervals.
     *
     * @param  array<int, array{0: int, 1: int}>  $opens
     * @param  array<int, array{0: int, 1: int}>  $closed
     * @return array<int, array{0: int, 1: int}>
     */
    private function subtractMinuteIntervals(array $opens, array $closed): array
    {
        $result = [];
        foreach ($opens as [$os, $oe]) {
            $pieces = [[$os, $oe]];
            foreach ($closed as [$cs, $ce]) {
                $next = [];
                foreach ($pieces as [$ps, $pe]) {
                    if ($ce <= $ps || $cs >= $pe) {
                        $next[] = [$ps, $pe];

                        continue;
                    }
                    if ($cs > $ps) {
                        $next[] = [$ps, min($cs, $pe)];
                    }
                    if ($ce < $pe) {
                        $next[] = [max($ce, $ps), $pe];
                    }
                }
                $pieces = $next;
            }
            foreach ($pieces as [$ps, $pe]) {
                if ($pe > $ps) {
                    $result[] = [$ps, $pe];
                }
            }
        }
        usort($result, static fn ($a, $b) => $a[0] <=> $b[0]);

        return $result;
    }

    private function localMinutesToUtc(\DateTimeImmutable $day, int $minutes, \DateTimeZone $tz): string
    {
        $local = $day->setTime(0, 0)->modify('+'.intdiv($minutes, 60).' hours +'.($minutes % 60).' minutes');

        return $local->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /**
     * Whether [startsAt, endsAt) (UTC 'Y-m-d H:i:s') fits entirely inside
     * the provider's bookable windows — open blocks minus off-blocks and
     * existing appointments, in the provider's timezone.
     */
    public function bookingSlotWithinAvailability(int $providerId, ?int $serviceId, string $startsAt, string $endsAt, ?int $excludeAppointmentId = null): bool
    {
        $provider = $this->findBookingProvider($providerId);
        if ($provider === null) {
            return false;
        }
        $utc = new \DateTimeZone('UTC');
        try {
            $startTs = (new \DateTimeImmutable($startsAt, $utc))->getTimestamp();
            $endTs = (new \DateTimeImmutable($endsAt, $utc))->getTimestamp();
        } catch (\Exception) {
            return false;
        }
        if ($endTs <= $startTs) {
            return false;
        }

        try {
            $tz = new \DateTimeZone((string) ($provider['timezone'] ?: 'America/Vancouver'));
        } catch (\Exception) {
            $tz = new \DateTimeZone('UTC');
        }
        $from = (new \DateTimeImmutable('@'.$startTs))->setTimezone($tz)->format('Y-m-d');
        $to = (new \DateTimeImmutable('@'.$endTs))->setTimezone($tz)->format('Y-m-d');

        $result = $this->bookingAvailability($providerId, $serviceId, $from, $to, $excludeAppointmentId);

        // Merge window boundaries, then require the slot inside one window.
        $bounds = [];
        foreach ($result['dates'] as $date) {
            foreach ($date['windows'] as $w) {
                try {
                    $ws = (new \DateTimeImmutable((string) $w['start'], $utc))->getTimestamp();
                    $we = (new \DateTimeImmutable((string) $w['end'], $utc))->getTimestamp();
                } catch (\Exception) {
                    continue;
                }
                if ($we > $ws) {
                    $bounds[] = [$ws, $we];
                }
            }
        }
        usort($bounds, static fn (array $a, array $b) => $a[0] <=> $b[0]);
        $merged = [];
        foreach ($bounds as [$ws, $we]) {
            $last = count($merged) - 1;
            if ($last >= 0 && $ws <= $merged[$last][1]) {
                $merged[$last][1] = max($merged[$last][1], $we);
            } else {
                $merged[] = [$ws, $we];
            }
        }
        foreach ($merged as [$ws, $we]) {
            if ($startTs >= $ws && $endTs <= $we) {
                return true;
            }
        }

        return false;
    }

    /**
     * Create an appointment after an atomic overlap check.
     *
     * @param  array<string, mixed>  $input  provider_id, client_user_id, service_id?,
     *                                       starts_at, ends_at (UTC), status?, price_cents?, notes?
     *
     * @throws \RuntimeException on scheduling conflict
     */
    public function createBookingAppointment(array $input): array
    {
        $starts = $this->normalizeUtc((string) $input['starts_at']);
        $ends = $this->normalizeUtc((string) $input['ends_at']);
        if ($starts === null || $ends === null || $ends <= $starts) {
            throw new \InvalidArgumentException('Invalid appointment time range.');
        }

        $this->db->beginTransaction();
        try {
            $conflict = $this->prepare(
                "SELECT id FROM booking_appointments
                 WHERE provider_id = :pid AND status NOT IN ('cancelled','no_show')
                   AND starts_at < :new_end AND ends_at > :new_start"
            );
            $conflict->execute([
                'pid' => (int) $input['provider_id'],
                'new_start' => $starts,
                'new_end' => $ends,
            ]);
            if ($conflict->fetch() !== false) {
                $this->db->rollBack();
                throw new \RuntimeException('Time slot is no longer available.');
            }

            $intakeStatus = 'none';
            if (! empty($input['intake_required'])) {
                $intakeStatus = 'required';
            }

            $this->prepare(
                'INSERT INTO booking_appointments
                 (provider_id, client_user_id, service_id, starts_at, ends_at, status, price_cents, manage_token, intake_status, notes, guest_name, guest_email, policy_version, policy_acknowledged_at, idempotency_key)
                 VALUES (:provider_id, :client_user_id, :service_id, :starts_at, :ends_at, :status, :price_cents, :manage_token, :intake_status, :notes, :guest_name, :guest_email, :policy_version, :policy_acknowledged_at, :idempotency_key)'
            )->execute([
                'provider_id' => (int) $input['provider_id'],
                'client_user_id' => isset($input['client_user_id']) ? (int) $input['client_user_id'] : null,
                'service_id' => $input['service_id'] ?? null,
                'starts_at' => $starts,
                'ends_at' => $ends,
                'status' => (string) ($input['status'] ?? 'booked'),
                'price_cents' => $input['price_cents'] ?? null,
                'manage_token' => bin2hex(random_bytes(24)),
                'intake_status' => $intakeStatus,
                'notes' => $input['notes'] ?? null,
                'guest_name' => $input['guest_name'] ?? null,
                'guest_email' => $input['guest_email'] ?? null,
                'policy_version' => $input['policy_version'] ?? null,
                'policy_acknowledged_at' => $input['policy_acknowledged_at'] ?? null,
                'idempotency_key' => ($input['idempotency_key'] ?? '') !== ''
                    ? substr((string) $input['idempotency_key'], 0, 80) : null,
            ]);
            $id = (int) $this->db->lastInsertId();
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        return $this->findBookingAppointment($id);
    }

    /**
     * Appointments starting before $horizon (UTC 'Y-m-d H:i:s') that
     * haven't had a reminder sent yet and aren't cancelled/completed.
     *
     * @return list<array<string, mixed>>
     */
    public function bookingAppointmentsDueForReminder(string $horizonUtc): array
    {
        $stmt = $this->prepare(
            "SELECT * FROM booking_appointments
             WHERE starts_at <= :horizon
               AND starts_at > :now
               AND status IN ('booked','confirmed')
               AND reminder_sent_at IS NULL
             ORDER BY starts_at ASC"
        );
        $stmt->execute(['horizon' => $horizonUtc, 'now' => gmdate('Y-m-d H:i:s')]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function markBookingReminderSent(int $id): void
    {
        $this->prepare('UPDATE booking_appointments SET reminder_sent_at = :ts WHERE id = :id')
            ->execute(['ts' => gmdate('Y-m-d H:i:s'), 'id' => $id]);
    }

    /** @return array<string, mixed>|null */
    public function findBookingAppointment(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM booking_appointments WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /**
     * Find an appointment created with the same client-supplied
     * idempotency key — scoped to the booking principal (user id for
     * members, guest email for guests) so keys can't collide across
     * clients.
     *
     * @return array<string, mixed>|null
     */
    public function findBookingAppointmentByIdempotency(?int $clientUserId, ?string $guestEmail, string $key): ?array
    {
        $stmt = $this->prepare(
            'SELECT * FROM booking_appointments
             WHERE idempotency_key = :key
               AND ((:uid IS NOT NULL AND client_user_id = :uid2)
                 OR (:email IS NOT NULL AND guest_email = :email2))
             ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute([
            'key' => $key,
            'uid' => $clientUserId,
            'uid2' => $clientUserId,
            'email' => $guestEmail,
            'email2' => $guestEmail,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @return array<string, mixed>|null */
    public function findBookingAppointmentByToken(string $token): ?array
    {
        $stmt = $this->prepare('SELECT * FROM booking_appointments WHERE manage_token = :token');
        $stmt->execute(['token' => $token]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /**
     * @param  array{provider_id?: int, client_user_id?: int, status?: string, from?: string, to?: string, limit?: int}  $filters
     * @return array<int, array<string, mixed>>
     */
    public function bookingAppointments(array $filters = []): array
    {
        $sql = 'SELECT * FROM booking_appointments WHERE 1=1';
        $params = [];
        if (! empty($filters['provider_id'])) {
            $sql .= ' AND provider_id = :provider_id';
            $params['provider_id'] = (int) $filters['provider_id'];
        }
        if (! empty($filters['client_user_id'])) {
            $sql .= ' AND client_user_id = :client_user_id';
            $params['client_user_id'] = (int) $filters['client_user_id'];
        }
        if (! empty($filters['status'])) {
            $sql .= ' AND status = :status';
            $params['status'] = (string) $filters['status'];
        }
        if (! empty($filters['from'])) {
            $sql .= ' AND starts_at >= :from';
            $params['from'] = $this->normalizeUtc((string) $filters['from']) ?? (string) $filters['from'];
        }
        if (! empty($filters['to'])) {
            $sql .= ' AND starts_at <= :to';
            $params['to'] = $this->normalizeUtc((string) $filters['to']) ?? (string) $filters['to'];
        }
        $sql .= ' ORDER BY starts_at ASC LIMIT :limit';
        $params['limit'] = max(1, min(500, (int) ($filters['limit'] ?? 200)));
        $stmt = $this->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, $k === 'limit' ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param array<string, mixed> $input */
    public function updateBookingAppointment(int $id, array $input): bool
    {
        $fields = [];
        $params = ['id' => $id];
        foreach (['provider_id', 'client_user_id', 'service_id', 'status', 'price_cents', 'manage_token', 'intake_status', 'notes'] as $col) {
            if (array_key_exists($col, $input)) {
                $fields[] = "{$col} = :{$col}";
                $params[$col] = $input[$col];
            }
        }
        foreach (['starts_at', 'ends_at'] as $col) {
            if (array_key_exists($col, $input)) {
                $normalized = $this->normalizeUtc((string) $input[$col]);
                if ($normalized === null) {
                    return false;
                }
                $fields[] = "{$col} = :{$col}";
                $params[$col] = $normalized;
            }
        }
        if ($fields === []) {
            return $this->findBookingAppointment($id) !== null;
        }
        $fields[] = "updated_at = datetime('now')";
        $stmt = $this->prepare('UPDATE booking_appointments SET '.implode(', ', $fields).' WHERE id = :id');
        $stmt->execute($params);

        return $stmt->rowCount() > 0 || $this->findBookingAppointment($id) !== null;
    }

    /** @return array<string, mixed>|null */
    public function bookingIntakeForClient(int $clientUserId): ?array
    {
        $stmt = $this->prepare('SELECT * FROM booking_intake_forms WHERE client_user_id = :uid');
        $stmt->execute(['uid' => $clientUserId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row['payload'] = $this->decField($row['payload']);

        return $row;
    }

    /** @param array<string, mixed> $input */
    /** UTC timestamp when health records created now may be purged. */
    private function retentionUntil(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->modify('+'.$this->recordRetentionYears.' years')
            ->format('Y-m-d H:i:s');
    }

    public function upsertBookingIntake(int $clientUserId, array $input): array
    {
        $existing = $this->bookingIntakeForClient($clientUserId);
        $payload = isset($input['payload'])
            ? $this->encField((string) json_encode($input['payload']))
            : null;
        if ($existing === null) {
            $this->prepare(
                'INSERT INTO booking_intake_forms (client_user_id, appointment_id, status, payload, retention_until, policy_version)
                 VALUES (:uid, :appt, :status, :payload, :ret, :pol)'
            )->execute([
                'uid' => $clientUserId,
                'appt' => $input['appointment_id'] ?? null,
                'status' => (string) ($input['status'] ?? 'draft'),
                'payload' => $payload,
                'ret' => $this->retentionUntil(),
                'pol' => $input['policy_version'] ?? null,
            ]);
        } else {
            $this->prepare(
                "UPDATE booking_intake_forms SET appointment_id = COALESCE(:appt, appointment_id),
                 status = :status, payload = COALESCE(:payload, payload),
                 policy_version = COALESCE(:pol, policy_version),
                 submitted_at = CASE WHEN :status2 = 'submitted' AND submitted_at IS NULL THEN datetime('now') ELSE submitted_at END,
                 updated_at = datetime('now')
                 WHERE client_user_id = :uid"
            )->execute([
                'appt' => $input['appointment_id'] ?? $existing['appointment_id'],
                'status' => (string) ($input['status'] ?? $existing['status']),
                'status2' => (string) ($input['status'] ?? $existing['status']),
                'payload' => $payload,
                'pol' => $input['policy_version'] ?? null,
                'uid' => $clientUserId,
            ]);
        }

        return $this->bookingIntakeForClient($clientUserId);
    }

    // ------------------------------------------------------------------
    // Booking documents (metadata; files live under documentsDir())
    // ------------------------------------------------------------------

    /** Directory for private document files — beside the content DB. */
    public function documentsDir(): string
    {
        $dir = dirname($this->dbPath).'/documents';
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        return $dir;
    }

    /** @param array<string, mixed> $input */
    public function createBookingDocument(array $input): array
    {
        $this->prepare(
            'INSERT INTO booking_documents
             (provider_id, client_user_id, title, filename, mime, size_bytes, storage_path, shared_with_client, uploaded_by, retention_until)
             VALUES (:pid, :cid, :title, :filename, :mime, :size, :path, :shared, :uid, :ret)'
        )->execute([
            'pid' => (int) $input['provider_id'],
            'cid' => $input['client_user_id'] ?? null,
            'title' => $this->encField((string) $input['title']),
            'filename' => (string) $input['filename'],
            'mime' => (string) $input['mime'],
            'size' => (int) ($input['size_bytes'] ?? 0),
            'path' => (string) $input['storage_path'],
            'shared' => ! empty($input['shared_with_client']) ? 1 : 0,
            'uid' => $input['uploaded_by'] ?? null,
            'ret' => $this->retentionUntil(),
        ]);

        return $this->findBookingDocument((int) $this->db->lastInsertId());
    }

    /** @param array<string, mixed> $filters */
    public function bookingDocuments(array $filters = []): array
    {
        $sql = 'SELECT * FROM booking_documents WHERE 1=1';
        $params = [];
        if (! empty($filters['provider_id'])) {
            $sql .= ' AND provider_id = :pid';
            $params['pid'] = (int) $filters['provider_id'];
        }
        if (array_key_exists('client_user_id', $filters)) {
            if ($filters['client_user_id'] === null) {
                $sql .= ' AND client_user_id IS NULL';
            } else {
                $sql .= ' AND client_user_id = :cid';
                $params['cid'] = (int) $filters['client_user_id'];
            }
        }
        if (! empty($filters['shared_with_client'])) {
            $sql .= ' AND shared_with_client = 1';
        }
        $sql .= ' ORDER BY id DESC LIMIT :limit';
        $params['limit'] = max(1, min(500, (int) ($filters['limit'] ?? 200)));
        $stmt = $this->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, $k === 'limit' ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['title'] = $this->decField($row['title']);
        }
        unset($row);

        return $rows;
    }

    public function findBookingDocument(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM booking_documents WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row['title'] = $this->decField($row['title']);

        return $row;
    }

    /** @param array<string, mixed> $input */
    public function updateBookingDocument(int $id, array $input): bool
    {
        $allowed = ['title', 'client_user_id', 'shared_with_client'];
        $fields = [];
        $params = ['id' => $id];
        foreach ($allowed as $col) {
            if (array_key_exists($col, $input)) {
                $fields[] = "{$col} = :{$col}";
                $params[$col] = match ($col) {
                    'shared_with_client' => ! empty($input[$col]) ? 1 : 0,
                    'title' => $this->encField((string) $input[$col]),
                    default => $input[$col],
                };
            }
        }
        if ($fields === []) {
            return true;
        }
        $fields[] = "updated_at = datetime('now')";

        return $this->prepare(
            'UPDATE booking_documents SET '.implode(', ', $fields).' WHERE id = :id'
        )->execute($params);
    }

    public function deleteBookingDocument(int $id): bool
    {
        return $this->prepare('DELETE FROM booking_documents WHERE id = :id')
            ->execute(['id' => $id]);
    }

    // ------------------------------------------------------------------
    // Treatment notes
    // ------------------------------------------------------------------

    /** @param array<string, mixed> $input */
    public function createTreatmentNote(array $input): array
    {
        $this->prepare(
            'INSERT INTO treatment_notes
             (provider_id, client_user_id, appointment_id, author_user_id, body, visibility, retention_until)
             VALUES (:pid, :cid, :aid, :uid, :body, :vis, :ret)'
        )->execute([
            'pid' => (int) $input['provider_id'],
            'cid' => (int) $input['client_user_id'],
            'aid' => $input['appointment_id'] ?? null,
            'uid' => $input['author_user_id'] ?? null,
            'body' => $this->encField((string) $input['body']),
            'vis' => ($input['visibility'] ?? 'practitioner') === 'client_summary' ? 'client_summary' : 'practitioner',
            'ret' => $this->retentionUntil(),
        ]);

        return $this->findTreatmentNote((int) $this->db->lastInsertId());
    }

    /** @param array<string, mixed> $filters */
    public function treatmentNotes(array $filters = []): array
    {
        $sql = 'SELECT * FROM treatment_notes WHERE 1=1';
        $params = [];
        if (! empty($filters['provider_id'])) {
            $sql .= ' AND provider_id = :pid';
            $params['pid'] = (int) $filters['provider_id'];
        }
        if (! empty($filters['client_user_id'])) {
            $sql .= ' AND client_user_id = :cid';
            $params['cid'] = (int) $filters['client_user_id'];
        }
        if (! empty($filters['appointment_id'])) {
            $sql .= ' AND appointment_id = :aid';
            $params['aid'] = (int) $filters['appointment_id'];
        }
        if (! empty($filters['visibility'])) {
            $sql .= ' AND visibility = :vis';
            $params['vis'] = (string) $filters['visibility'];
        }
        $sql .= ' ORDER BY id DESC LIMIT :limit';
        $params['limit'] = max(1, min(500, (int) ($filters['limit'] ?? 200)));
        $stmt = $this->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, $k === 'limit' ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['body'] = $this->decField($row['body']);
        }
        unset($row);

        return $rows;
    }

    public function findTreatmentNote(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM treatment_notes WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row['body'] = $this->decField($row['body']);

        return $row;
    }

    /** @param array<string, mixed> $input */
    public function updateTreatmentNote(int $id, array $input): bool
    {
        $allowed = ['body', 'visibility', 'appointment_id'];
        $fields = [];
        $params = ['id' => $id];
        foreach ($allowed as $col) {
            if (array_key_exists($col, $input)) {
                $fields[] = "{$col} = :{$col}";
                $params[$col] = match ($col) {
                    'visibility' => ($input[$col] ?? '') === 'client_summary' ? 'client_summary' : 'practitioner',
                    'body' => $this->encField((string) $input[$col]),
                    default => $input[$col],
                };
            }
        }
        if ($fields === []) {
            return true;
        }
        $fields[] = "updated_at = datetime('now')";

        return $this->prepare(
            'UPDATE treatment_notes SET '.implode(', ', $fields).' WHERE id = :id'
        )->execute($params);
    }

    public function deleteTreatmentNote(int $id): bool
    {
        return $this->prepare('DELETE FROM treatment_notes WHERE id = :id')
            ->execute(['id' => $id]);
    }

    /**
     * Snapshot a note version into the append-only revision log.
     *
     * @param  array<string, mixed>  $note  decrypted note row
     */
    public function recordNoteRevision(array $note): void
    {
        $next = (int) $this->query(
            'SELECT COALESCE(MAX(revision_no), 0) + 1 FROM treatment_note_revisions WHERE note_id = '.(int) $note['id']
        )->fetchColumn();
        $this->prepare(
            'INSERT INTO treatment_note_revisions
             (note_id, revision_no, body, visibility, appointment_id, author_user_id, retention_until)
             VALUES (:nid, :rev, :body, :vis, :aid, :uid, :ret)'
        )->execute([
            'nid' => (int) $note['id'],
            'rev' => $next,
            'body' => $this->encField((string) $note['body']),
            'vis' => (string) $note['visibility'],
            'aid' => $note['appointment_id'] ?? null,
            'uid' => $note['author_user_id'] ?? null,
            'ret' => $note['retention_until'] ?? null,
        ]);
    }

    /** @return array<int, array<string, mixed>> */
    public function noteRevisions(int $noteId): array
    {
        $stmt = $this->prepare('SELECT * FROM treatment_note_revisions WHERE note_id = :nid ORDER BY revision_no ASC');
        $stmt->execute(['nid' => $noteId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['body'] = $this->decField($row['body']);
        }
        unset($row);

        return $rows;
    }

    // ------------------------------------------------------------------
    // Health-record audit log (append-only)
    // ------------------------------------------------------------------

    /** @param array<string, mixed> $event */
    public function recordAuditEvent(array $event): void
    {
        $this->prepare(
            'INSERT INTO health_audit_log
             (actor_user_id, actor_role, action, record_type, record_id, client_user_id, provider_id, detail)
             VALUES (:uid, :role, :action, :rtype, :rid, :cid, :pid, :detail)'
        )->execute([
            'uid' => $event['actor_user_id'] ?? null,
            'role' => $event['actor_role'] ?? null,
            'action' => (string) $event['action'],
            'rtype' => (string) $event['record_type'],
            'rid' => $event['record_id'] ?? null,
            'cid' => $event['client_user_id'] ?? null,
            'pid' => $event['provider_id'] ?? null,
            'detail' => isset($event['detail']) ? json_encode($event['detail']) : null,
        ]);
    }

    /**
     * Delete health records past their retention_until. Document files on
     * disk are removed with their rows; note revisions go with their note.
     * The audit log is retained (it holds metadata only, no content).
     *
     * @return array{notes: int, revisions: int, intake: int, documents: int, files: int}
     */
    public function purgeExpiredHealthRecords(bool $dryRun = false): array
    {
        $now = gmdate('Y-m-d H:i:s');
        $counts = ['notes' => 0, 'revisions' => 0, 'intake' => 0, 'documents' => 0, 'files' => 0];

        // Expired revisions (including those of notes that expired).
        $revIds = $this->query(
            "SELECT id FROM treatment_note_revisions WHERE retention_until IS NOT NULL AND retention_until <= '{$now}'"
        )->fetchAll(PDO::FETCH_COLUMN);
        $counts['revisions'] = count($revIds);
        if (! $dryRun && $revIds !== []) {
            $in = implode(',', array_map('intval', $revIds));
            $this->exec("DELETE FROM treatment_note_revisions WHERE id IN ({$in})");
        }

        $noteIds = $this->query(
            "SELECT id FROM treatment_notes WHERE retention_until IS NOT NULL AND retention_until <= '{$now}'"
        )->fetchAll(PDO::FETCH_COLUMN);
        $counts['notes'] = count($noteIds);
        if (! $dryRun && $noteIds !== []) {
            $in = implode(',', array_map('intval', $noteIds));
            $this->exec("DELETE FROM treatment_note_revisions WHERE note_id IN ({$in})");
            $this->exec("DELETE FROM treatment_notes WHERE id IN ({$in})");
        }

        $intakeIds = $this->query(
            "SELECT id FROM booking_intake_forms WHERE retention_until IS NOT NULL AND retention_until <= '{$now}'"
        )->fetchAll(PDO::FETCH_COLUMN);
        $counts['intake'] = count($intakeIds);
        if (! $dryRun && $intakeIds !== []) {
            $in = implode(',', array_map('intval', $intakeIds));
            $this->exec("DELETE FROM booking_intake_forms WHERE id IN ({$in})");
        }

        $docs = $this->query(
            "SELECT id, storage_path FROM booking_documents WHERE retention_until IS NOT NULL AND retention_until <= '{$now}'"
        )->fetchAll(PDO::FETCH_ASSOC);
        $counts['documents'] = count($docs);
        if (! $dryRun) {
            foreach ($docs as $doc) {
                $path = $this->documentsDir().'/'.$doc['storage_path'];
                if (is_file($path)) {
                    unlink($path);
                    $counts['files']++;
                }
            }
            if ($docs !== []) {
                $in = implode(',', array_map('intval', array_column($docs, 'id')));
                $this->exec("DELETE FROM booking_documents WHERE id IN ({$in})");
            }
        }

        return $counts;
    }

    /** @param array<string, mixed> $filters */
    public function auditEvents(array $filters = []): array
    {
        $sql = 'SELECT * FROM health_audit_log WHERE 1=1';
        $params = [];
        $intCols = ['client_user_id', 'provider_id', 'actor_user_id'];
        foreach (['client_user_id', 'provider_id', 'record_type', 'actor_user_id'] as $col) {
            if (! empty($filters[$col])) {
                $sql .= " AND {$col} = :{$col}";
                $params[$col] = in_array($col, $intCols, true)
                    ? (int) $filters[$col]
                    : (string) $filters[$col];
            }
        }
        $sql .= ' ORDER BY id DESC LIMIT :limit';
        $params['limit'] = max(1, min(500, (int) ($filters['limit'] ?? 200)));
        $stmt = $this->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, $k === 'limit' ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // ------------------------------------------------------------------
    // Field-level encryption (health-record data at rest)
    // ------------------------------------------------------------------

    private function encField(?string $value): ?string
    {
        return $this->encryptor?->encrypt($value) ?? $value;
    }

    private function decField(?string $value): ?string
    {
        return $this->encryptor?->decrypt($value) ?? $value;
    }

    private function normalizeUtc(string $value): ?string
    {
        $ts = strtotime($value);
        if ($ts === false) {
            return null;
        }

        return gmdate('Y-m-d H:i:s', $ts);
    }

    // ------------------------------------------------------------------
    // Serialized asset scheduling (P5)
    // ------------------------------------------------------------------

    /** @return array<string, mixed>|null */
    public function findScheduleAsset(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM schedule_assets WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->decodeScheduleAsset($row);
    }

    /** @return array<string, mixed>|null */
    public function findScheduleAssetByKey(string $key): ?array
    {
        $stmt = $this->prepare('SELECT * FROM schedule_assets WHERE key = :key');
        $stmt->execute(['key' => $key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->decodeScheduleAsset($row);
    }

    /** @return list<array<string, mixed>> */
    public function scheduleAssets(bool $activeOnly = true): array
    {
        $sql = 'SELECT * FROM schedule_assets'.($activeOnly ? ' WHERE active = 1' : '').' ORDER BY name';

        return array_map($this->decodeScheduleAsset(...), $this->query($sql)->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @param array<string, mixed> $input @return array{id: int} */
    public function upsertScheduleAsset(array $input): array
    {
        $key = (string) ($input['key'] ?? '');
        $name = (string) ($input['name'] ?? '');
        $buffer = max(0, (int) ($input['buffer_min'] ?? 0));
        $capacity = max(1, (int) ($input['capacity'] ?? 1));
        $meta = isset($input['meta']) && is_array($input['meta']) ? json_encode($input['meta']) : null;
        $active = ! isset($input['active']) || (bool) $input['active'] ? 1 : 0;

        $existing = $this->findScheduleAssetByKey($key);
        if ($existing !== null) {
            $this->prepare(
                'UPDATE schedule_assets SET name=:name, kind=:kind, buffer_min=:buffer, capacity=:cap,
                 meta=:meta, active=:active, updated_at=datetime(\'now\') WHERE id=:id'
            )->execute([
                'name' => $name, 'kind' => (string) ($input['kind'] ?? 'equipment'),
                'buffer' => $buffer, 'cap' => $capacity, 'meta' => $meta,
                'active' => $active, 'id' => (int) $existing['id'],
            ]);

            return ['id' => (int) $existing['id']];
        }
        $this->prepare(
            'INSERT INTO schedule_assets (key, name, kind, buffer_min, capacity, meta, active)
             VALUES (:key, :name, :kind, :buffer, :cap, :meta, :active)'
        )->execute([
            'key' => $key, 'name' => $name, 'kind' => (string) ($input['kind'] ?? 'equipment'),
            'buffer' => $buffer, 'cap' => $capacity, 'meta' => $meta, 'active' => $active,
        ]);

        return ['id' => (int) $this->db->lastInsertId()];
    }

    /**
     * Active bookings overlapping [start, end] on an asset, padded by
     * the asset's buffer. Pass $excludeId to ignore one booking.
     *
     * @return list<array<string, mixed>>
     */
    public function scheduleConflicts(int $assetId, string $startUtc, string $endUtc, ?int $excludeId = null): array
    {
        $asset = $this->findScheduleAsset($assetId);
        $bufferSec = ($asset['buffer_min'] ?? 0) * 60;
        $start = strtotime($startUtc);
        $end = strtotime($endUtc);
        if ($start === false || $end === false || $end <= $start) {
            return [];
        }
        // Padded query window: a booking conflicts when its padded window
        // [starts-buffer, ends+buffer] overlaps the requested window.
        $from = gmdate('Y-m-d H:i:s', $start - $bufferSec);
        $to = gmdate('Y-m-d H:i:s', $end + $bufferSec);
        $sql = 'SELECT * FROM schedule_bookings
                WHERE asset_id = :aid AND status IN (\'held\',\'confirmed\')
                  AND starts_at < :to AND ends_at > :from';
        $params = ['aid' => $assetId, 'to' => $to, 'from' => $from];
        if ($excludeId !== null) {
            $sql .= ' AND id != :exid';
            $params['exid'] = $excludeId;
        }
        $sql .= ' ORDER BY starts_at';
        $stmt = $this->prepare($sql);
        $stmt->execute($params);

        return array_map($this->decodeScheduleBooking(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Insert a booking row. Caller must check scheduleConflicts first. */
    public function createScheduleBooking(array $input): int
    {
        $this->prepare(
            'INSERT INTO schedule_bookings
             (asset_id, starts_at, ends_at, holder_user_id, holder_label,
              ref_type, ref_id, status, note, created_by, group_id)
             VALUES (:aid,:start,:end,:huid,:hlabel,:rtype,:rid,:status,:note,:by,:gid)'
        )->execute([
            'gid' => $input['group_id'] ?? null,
            'aid' => (int) $input['asset_id'],
            'start' => (string) $input['starts_at'],
            'end' => (string) $input['ends_at'],
            'huid' => $input['holder_user_id'] ?? null,
            'hlabel' => $input['holder_label'] ?? null,
            'rtype' => $input['ref_type'] ?? null,
            'rid' => $input['ref_id'] ?? null,
            'status' => (string) ($input['status'] ?? 'confirmed'),
            'note' => $input['note'] ?? null,
            'by' => $input['created_by'] ?? null,
        ]);

        return (int) $this->db->lastInsertId();
    }

    public function createBookingGroup(?string $note = null, ?int $createdBy = null): int
    {
        $this->prepare('INSERT INTO booking_groups (note, created_by) VALUES (:n, :cb)')
            ->execute(['n' => $note, 'cb' => $createdBy]);

        return (int) $this->db->lastInsertId();
    }

    /** @return array<int, array<string, mixed>> */
    public function bookingGroupBookings(int $groupId): array
    {
        $stmt = $this->prepare(
            'SELECT b.*, a.key AS asset_key, a.name AS asset_name
             FROM schedule_bookings b JOIN schedule_assets a ON a.id = b.asset_id
             WHERE b.group_id = :g ORDER BY b.id'
        );
        $stmt->execute(['g' => $groupId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, mixed>|null */
    public function findScheduleBooking(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM schedule_bookings WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->decodeScheduleBooking($row);
    }

    /** @return list<array<string, mixed>> */
    public function scheduleBookings(array $filters = []): array
    {
        $sql = 'SELECT * FROM schedule_bookings WHERE 1=1';
        $params = [];
        if (isset($filters['asset_id'])) {
            $sql .= ' AND asset_id = :aid';
            $params['aid'] = (int) $filters['asset_id'];
        }
        if (isset($filters['holder_user_id'])) {
            $sql .= ' AND holder_user_id = :huid';
            $params['huid'] = (int) $filters['holder_user_id'];
        }
        if (isset($filters['status'])) {
            $sql .= ' AND status = :status';
            $params['status'] = (string) $filters['status'];
        }
        if (isset($filters['from'])) {
            $sql .= ' AND ends_at > :from';
            $params['from'] = (string) $filters['from'];
        }
        if (isset($filters['to'])) {
            $sql .= ' AND starts_at < :to';
            $params['to'] = (string) $filters['to'];
        }
        $sql .= ' ORDER BY starts_at LIMIT 500';
        $stmt = $this->prepare($sql);
        $stmt->execute($params);

        return array_map($this->decodeScheduleBooking(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @param array<string, mixed> $patch */
    public function updateScheduleBooking(int $id, array $patch): void
    {
        $allowed = ['starts_at', 'ends_at', 'holder_user_id', 'holder_label', 'status', 'note'];
        $sets = [];
        $params = ['id' => $id];
        foreach ($allowed as $col) {
            if (array_key_exists($col, $patch)) {
                $sets[] = "$col = :$col";
                $params[$col] = $patch[$col];
            }
        }
        if ($sets === []) {
            return;
        }
        $sets[] = "updated_at = datetime('now')";
        $this->prepare('UPDATE schedule_bookings SET '.implode(', ', $sets).' WHERE id = :id')->execute($params);
    }

    /** Raw PDO handle — for tests and bulk maintenance only. */
    public function db(): PDO
    {
        return $this->db;
    }

    /** Run $fn inside BEGIN IMMEDIATE … COMMIT; rolls back on throw. */
    public function transaction(callable $fn): mixed
    {
        $this->exec('BEGIN IMMEDIATE');
        try {
            $result = $fn();
            $this->exec('COMMIT');

            return $result;
        } catch (\Throwable $e) {
            $this->exec('ROLLBACK');
            throw $e;
        }
    }

    /** @return array<string, mixed>|null */
    public function findScheduleShift(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM schedule_shifts WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function deleteScheduleShift(int $id): void
    {
        $this->prepare('DELETE FROM schedule_shifts WHERE id = :id')->execute(['id' => $id]);
    }

    // --- Roster shifts -------------------------------------------------

    /** @return list<array<string, mixed>> */
    public function scheduleShifts(array $filters = []): array
    {
        $sql = 'SELECT * FROM schedule_shifts WHERE 1=1';
        $params = [];
        if (isset($filters['user_id'])) {
            $sql .= ' AND user_id = :uid';
            $params['uid'] = (int) $filters['user_id'];
        }
        if (isset($filters['from'])) {
            $sql .= ' AND ends_at > :from';
            $params['from'] = (string) $filters['from'];
        }
        if (isset($filters['to'])) {
            $sql .= ' AND starts_at < :to';
            $params['to'] = (string) $filters['to'];
        }
        $sql .= ' ORDER BY starts_at LIMIT 1000';
        $stmt = $this->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function createScheduleShift(array $input): int
    {
        $this->prepare(
            'INSERT INTO schedule_shifts (user_id, label, role, starts_at, ends_at, note)
             VALUES (:uid,:label,:role,:start,:end,:note)'
        )->execute([
            'uid' => $input['user_id'] ?? null,
            'label' => $input['label'] ?? null,
            'role' => $input['role'] ?? null,
            'start' => (string) $input['starts_at'],
            'end' => (string) $input['ends_at'],
            'note' => $input['note'] ?? null,
        ]);

        return (int) $this->db->lastInsertId();
    }

    /** @param array<string, mixed> $row */
    private function decodeScheduleAsset(array $row): array
    {
        $row['meta'] = isset($row['meta']) ? (json_decode((string) $row['meta'], true) ?: []) : [];
        $row['buffer_min'] = (int) $row['buffer_min'];
        $row['capacity'] = (int) $row['capacity'];
        $row['active'] = (bool) $row['active'];

        return $row;
    }

    /** @param array<string, mixed> $row */
    private function decodeScheduleBooking(array $row): array
    {
        $row['asset_id'] = (int) $row['asset_id'];
        $row['holder_user_id'] = isset($row['holder_user_id']) ? (int) $row['holder_user_id'] : null;

        return $row;
    }

    // ------------------------------------------------------------------
    // Atomic claims (P7)
    // ------------------------------------------------------------------

    /** Mark claims past expires_at as expired so the unique slot frees. */
    public function expireStaleClaims(): void
    {
        $this->exec(
            "UPDATE claims SET status = 'expired', released_at = datetime('now')
             WHERE status = 'active' AND expires_at IS NOT NULL AND expires_at < datetime('now')"
        );
    }

    /** @return array<string, mixed>|null */
    public function activeClaim(string $resourceType, string $resourceId): ?array
    {
        $stmt = $this->prepare(
            "SELECT * FROM claims WHERE resource_type = :rt AND resource_id = :rid AND status = 'active'"
        );
        $stmt->execute(['rt' => $resourceType, 'rid' => $resourceId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /**
     * Atomic first-come claim. Returns the new claim id, or null when
     * the resource is already actively claimed.
     */
    public function tryClaim(string $resourceType, string $resourceId, int $userId, ?string $label = null, ?int $ttlMinutes = null): ?int
    {
        return $this->transaction(function () use ($resourceType, $resourceId, $userId, $label, $ttlMinutes) {
            $this->expireStaleClaims();
            $existing = $this->activeClaim($resourceType, $resourceId);
            if ($existing !== null) {
                // Same claimant re-claiming is idempotent.
                if ((int) $existing['claimant_user_id'] === $userId) {
                    return (int) $existing['id'];
                }

                return null;
            }
            $expires = $ttlMinutes !== null && $ttlMinutes > 0
                ? gmdate('Y-m-d H:i:s', time() + $ttlMinutes * 60)
                : null;
            $this->prepare(
                'INSERT INTO claims (resource_type, resource_id, claimant_user_id, claimant_label, expires_at)
                 VALUES (:rt, :rid, :uid, :label, :exp)'
            )->execute([
                'rt' => $resourceType, 'rid' => $resourceId, 'uid' => $userId,
                'label' => $label, 'exp' => $expires,
            ]);

            return (int) $this->db->lastInsertId();
        });
    }

    /** Release by claim id or by (resource_type, resource_id). */
    public function releaseClaim(?int $id = null, ?string $resourceType = null, ?string $resourceId = null): bool
    {
        if ($id !== null) {
            $stmt = $this->prepare(
                "UPDATE claims SET status = 'released', released_at = datetime('now')
                 WHERE id = :id AND status = 'active'"
            );
            $stmt->execute(['id' => $id]);

            return $stmt->rowCount() > 0;
        }
        $stmt = $this->prepare(
            "UPDATE claims SET status = 'released', released_at = datetime('now')
             WHERE resource_type = :rt AND resource_id = :rid AND status = 'active'"
        );
        $stmt->execute(['rt' => $resourceType, 'rid' => $resourceId]);

        return $stmt->rowCount() > 0;
    }

    /** @return list<array<string, mixed>> */
    public function claims(array $filters = []): array
    {
        $this->expireStaleClaims();
        $sql = 'SELECT * FROM claims WHERE 1=1';
        $params = [];
        if (isset($filters['resource_type'])) {
            $sql .= ' AND resource_type = :rt';
            $params['rt'] = (string) $filters['resource_type'];
        }
        if (isset($filters['resource_id'])) {
            $sql .= ' AND resource_id = :rid';
            $params['rid'] = (string) $filters['resource_id'];
        }
        if (isset($filters['claimant_user_id'])) {
            $sql .= ' AND claimant_user_id = :uid';
            $params['uid'] = (int) $filters['claimant_user_id'];
        }
        if (isset($filters['status'])) {
            $sql .= ' AND status = :status';
            $params['status'] = (string) $filters['status'];
        }
        $sql .= ' ORDER BY id DESC LIMIT 500';
        $stmt = $this->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, mixed>|null */
    public function findClaim(int $id): ?array
    {
        $this->expireStaleClaims();
        $stmt = $this->prepare('SELECT * FROM claims WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    // ------------------------------------------------------------------
    // Digital-commons edit proposals (P3)
    // ------------------------------------------------------------------

    /** @return list<array<string, mixed>> */
    public function dcProposals(int $resourceId, ?string $status = null): array
    {
        $sql = 'SELECT * FROM dc_proposals WHERE resource_id = :rid';
        $params = ['rid' => $resourceId];
        if ($status !== null) {
            $sql .= ' AND status = :status';
            $params['status'] = $status;
        }
        $sql .= ' ORDER BY id DESC LIMIT 200';
        $stmt = $this->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['payload'] = json_decode((string) $row['payload'], true) ?: [];
            $row['id'] = (int) $row['id'];
            $row['resource_id'] = (int) $row['resource_id'];
        }

        return $rows;
    }

    public function createDcProposal(int $resourceId, ?int $proposerId, string $kind, array $payload): int
    {
        $this->prepare(
            'INSERT INTO dc_proposals (resource_id, proposer_id, kind, payload) VALUES (:rid, :pid, :kind, :payload)'
        )->execute([
            'rid' => $resourceId, 'pid' => $proposerId, 'kind' => $kind,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
        ]);

        return (int) $this->db->lastInsertId();
    }

    /** @return array<string, mixed>|null */
    public function findDcProposal(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM dc_proposals WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row['payload'] = json_decode((string) $row['payload'], true) ?: [];
        $row['id'] = (int) $row['id'];
        $row['resource_id'] = (int) $row['resource_id'];

        return $row;
    }

    public function resolveDcProposal(int $id, string $status, ?int $reviewerId): void
    {
        $this->prepare(
            "UPDATE dc_proposals SET status = :status, reviewer_id = :rev, resolved_at = datetime('now') WHERE id = :id"
        )->execute(['status' => $status, 'rev' => $reviewerId, 'id' => $id]);
    }

    /**
     * Apply an open proposal to its resource inside a transaction.
     * kind 'metadata': payload fields merged via updateDcResource.
     * kind 'dataset': payload.ops applied to the resource payload rows.
     *
     * @param  array<string, mixed>  $proposal
     * @return array{ok: bool, error?: string}
     */
    public function applyDcProposal(array $proposal, ?int $reviewerId): array
    {
        return $this->transaction(function () use ($proposal, $reviewerId) {
            $resource = $this->findDcResource((int) $proposal['resource_id']);
            if ($resource === null) {
                return ['ok' => false, 'error' => 'Resource missing'];
            }
            $payload = $proposal['payload'] ?? [];
            if (($proposal['kind'] ?? '') === 'dataset') {
                $ds = $resource['payload'] ?? ['columns' => [], 'rows' => []];
                if (! isset($ds['rows']) || ! is_array($ds['rows'])) {
                    $ds = ['columns' => $ds['columns'] ?? [], 'rows' => []];
                }
                foreach (($payload['ops'] ?? []) as $op) {
                    $name = (string) ($op['op'] ?? '');
                    if ($name === 'append') {
                        $ds['rows'][] = $op['row'] ?? [];
                    } elseif ($name === 'replace' && isset($op['index'])) {
                        $i = (int) $op['index'];
                        if (isset($ds['rows'][$i])) {
                            $ds['rows'][$i] = $op['row'] ?? [];
                        }
                    } elseif ($name === 'delete' && isset($op['index'])) {
                        $i = (int) $op['index'];
                        if (isset($ds['rows'][$i])) {
                            array_splice($ds['rows'], $i, 1);
                        }
                    }
                }
                if (isset($payload['columns']) && is_array($payload['columns'])) {
                    $ds['columns'] = $payload['columns'];
                }
                $this->updateDcResource((int) $resource['id'], ['payload' => $ds]);
            } else {
                $fields = [];
                foreach (['name', 'category', 'description', 'license', 'permission_level', 'tags'] as $f) {
                    if (array_key_exists($f, $payload)) {
                        $fields[$f] = $payload[$f];
                    }
                }
                if ($fields !== []) {
                    $this->updateDcResource((int) $resource['id'], $fields);
                }
            }
            $this->resolveDcProposal((int) $proposal['id'], 'merged', $reviewerId);

            return ['ok' => true];
        });
    }

    // ------------------------------------------------------------------
    // Commerce ledger (P6)
    // ------------------------------------------------------------------

    // --- Catalog & price books -----------------------------------------

    /** @return list<array<string, mixed>> */
    public function catalogItems(array $filters = []): array
    {
        $sql = 'SELECT * FROM catalog_items WHERE 1=1';
        $params = [];
        if (isset($filters['kind'])) {
            $sql .= ' AND kind = :kind';
            $params['kind'] = (string) $filters['kind'];
        }
        if (isset($filters['vendor_id'])) {
            $sql .= ' AND vendor_id = :vid';
            $params['vid'] = (int) $filters['vendor_id'];
        }
        $sql .= ' AND active = 1 ORDER BY name LIMIT 500';
        $stmt = $this->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['price_cents'] = (int) $r['price_cents'];
            $r['compare_at_cents'] = $r['compare_at_cents'] !== null ? (int) $r['compare_at_cents'] : null;
            $r['stock'] = $r['stock'] !== null ? (int) $r['stock'] : null;
            $r['kind_meta'] = $r['kind_meta'] !== null ? (json_decode((string) $r['kind_meta'], true) ?: []) : [];
        }

        return $rows;
    }

    /** @return array<string, mixed>|null */
    public function findCatalogItem(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM catalog_items WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->decodeCatalogItem($row);
    }

    /** @return array<string, mixed>|null */
    public function findCatalogItemBySku(string $sku): ?array
    {
        $stmt = $this->prepare('SELECT * FROM catalog_items WHERE sku = :sku');
        $stmt->execute(['sku' => $sku]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $this->decodeCatalogItem($row);
    }

    public function upsertCatalogItem(array $input): int
    {
        $sku = (string) ($input['sku'] ?? '');
        $existing = $this->findCatalogItemBySku($sku);
        $fields = [
            'name' => (string) ($input['name'] ?? 'Item'),
            'description' => $input['description'] ?? null,
            'kind' => (string) ($input['kind'] ?? 'good'),
            'price_cents' => (int) ($input['price_cents'] ?? 0),
            'compare_at_cents' => isset($input['compare_at_cents']) ? (int) $input['compare_at_cents'] : null,
            'currency' => (string) ($input['currency'] ?? 'CAD'),
            'price_book_id' => isset($input['price_book_id']) ? (int) $input['price_book_id'] : null,
            'vendor_id' => isset($input['vendor_id']) ? (int) $input['vendor_id'] : null,
            'stock' => isset($input['stock']) ? (int) $input['stock'] : null,
            'kind_meta' => isset($input['kind_meta']) && is_array($input['kind_meta']) ? json_encode($input['kind_meta']) : null,
            'active' => ! isset($input['active']) || (bool) $input['active'] ? 1 : 0,
        ];
        if ($existing !== null) {
            $sets = implode(', ', array_map(fn ($k) => "$k = :$k", array_keys($fields)));
            $this->prepare("UPDATE catalog_items SET {$sets}, updated_at = datetime('now') WHERE id = :id")
                ->execute($fields + ['id' => (int) $existing['id']]);

            return (int) $existing['id'];
        }
        $cols = implode(',', array_keys($fields));
        $ph = implode(',', array_map(fn ($k) => ":$k", array_keys($fields)));
        $this->prepare("INSERT INTO catalog_items (sku, {$cols}) VALUES (:sku, {$ph})")
            ->execute(['sku' => $sku] + $fields);

        return (int) $this->db->lastInsertId();
    }

    /** @return list<array<string, mixed>> */
    public function priceBooks(): array
    {
        return $this->query('SELECT * FROM price_books ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
    }

    public function upsertPriceBook(string $name, ?array $rules = null): int
    {
        $stmt = $this->prepare('SELECT id FROM price_books WHERE name = :n');
        $stmt->execute(['n' => $name]);
        $id = $stmt->fetchColumn();
        if ($id !== false) {
            $this->prepare('UPDATE price_books SET rules = :r WHERE id = :id')
                ->execute(['r' => $rules !== null ? json_encode($rules) : null, 'id' => (int) $id]);

            return (int) $id;
        }
        $this->prepare('INSERT INTO price_books (name, rules) VALUES (:n, :r)')
            ->execute(['n' => $name, 'r' => $rules !== null ? json_encode($rules) : null]);

        return (int) $this->db->lastInsertId();
    }

    /** @param array<string, mixed> $row */
    private function decodeCatalogItem(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['price_cents'] = (int) $row['price_cents'];
        $row['compare_at_cents'] = $row['compare_at_cents'] !== null ? (int) $row['compare_at_cents'] : null;
        $row['stock'] = $row['stock'] !== null ? (int) $row['stock'] : null;
        $row['price_book_id'] = $row['price_book_id'] !== null ? (int) $row['price_book_id'] : null;
        $row['vendor_id'] = $row['vendor_id'] !== null ? (int) $row['vendor_id'] : null;
        $row['kind_meta'] = $row['kind_meta'] !== null ? (json_decode((string) $row['kind_meta'], true) ?: []) : [];
        $row['active'] = (bool) $row['active'];

        return $row;
    }

    // --- Carts -----------------------------------------------------------

    /** @return array<string, mixed> */
    public function cartFor(string $sessionKey, ?int $userId = null): array
    {
        $stmt = $this->prepare("SELECT * FROM carts WHERE session_key = :k AND status = 'open'");
        $stmt->execute(['k' => $sessionKey]);
        $cart = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($cart === false) {
            // A prior checkout leaves a closed cart row behind for this
            // session; session_key is UNIQUE so a plain INSERT would 500.
            // Clear its items (already converted to an order) and reopen.
            $this->prepare(
                'DELETE FROM cart_items WHERE cart_id IN (SELECT id FROM carts WHERE session_key = :k)'
            )->execute(['k' => $sessionKey]);
            $this->prepare(
                "UPDATE carts SET status = 'open', user_id = :u, updated_at = datetime('now') WHERE session_key = :k2"
            )->execute(['u' => $userId, 'k2' => $sessionKey]);
            $stmt->execute(['k' => $sessionKey]);
            $cart = $stmt->fetch(PDO::FETCH_ASSOC);
        }
        if ($cart === false) {
            $this->prepare('INSERT INTO carts (session_key, user_id) VALUES (:k, :u)')
                ->execute(['k' => $sessionKey, 'u' => $userId]);
            $cart = ['id' => (int) $this->db->lastInsertId(), 'session_key' => $sessionKey, 'user_id' => $userId, 'status' => 'open'];
        } elseif ($userId !== null && $cart['user_id'] === null) {
            $this->prepare('UPDATE carts SET user_id = :u WHERE id = :id')->execute(['u' => $userId, 'id' => $cart['id']]);
        }

        return $cart;
    }

    /** @return list<array<string, mixed>> */
    public function cartItems(int $cartId): array
    {
        $stmt = $this->prepare(
            'SELECT ci.*, ci.catalog_item_id AS item_id
             FROM cart_items ci WHERE ci.cart_id = :cid'
        );
        $stmt->execute(['cid' => $cartId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $item = $this->findCatalogItem((int) $r['catalog_item_id']);
            $r['item'] = $item;
            $r['line_total_cents'] = (int) $r['qty'] * (int) $r['unit_price_cents'];
        }

        return $rows;
    }

    public function addCartItem(int $cartId, int $itemId, int $qty, int $unitPriceCents): void
    {
        $this->prepare(
            'INSERT INTO cart_items (cart_id, catalog_item_id, qty, unit_price_cents) VALUES (:c, :i, :q, :p)
             ON CONFLICT (cart_id, catalog_item_id) DO UPDATE SET qty = qty + :q2, unit_price_cents = :p2'
        )->execute(['c' => $cartId, 'i' => $itemId, 'q' => $qty, 'p' => $unitPriceCents, 'q2' => $qty, 'p2' => $unitPriceCents]);
        $this->prepare("UPDATE carts SET updated_at = datetime('now') WHERE id = :id")->execute(['id' => $cartId]);
    }

    public function setCartStatus(int $cartId, string $status): void
    {
        $this->prepare("UPDATE carts SET status = :s, updated_at = datetime('now') WHERE id = :id")
            ->execute(['s' => $status, 'id' => $cartId]);
    }

    public function setCartItemQty(int $cartItemRowId, int $qty): void
    {
        if ($qty <= 0) {
            $this->prepare('DELETE FROM cart_items WHERE id = :id')->execute(['id' => $cartItemRowId]);
        } else {
            $this->prepare('UPDATE cart_items SET qty = :q WHERE id = :id')->execute(['q' => $qty, 'id' => $cartItemRowId]);
        }
    }

    // --- Orders ----------------------------------------------------------

    /**
     * Create an order from cart line items. $lines: [{item_id, qty}].
     * Returns the new order id.
     */
    public function createOrder(?int $userId, ?string $guestEmail, array $lines, string $paymentTerms = 'prepaid', ?string $poNumber = null, int $taxCents = 0, int $shippingCents = 0, ?array $meta = null): int
    {
        return $this->transaction(function () use ($userId, $guestEmail, $lines, $paymentTerms, $poNumber, $taxCents, $shippingCents, $meta) {
            $subtotal = 0;
            $items = [];
            foreach ($lines as $line) {
                $item = $this->findCatalogItem((int) ($line['item_id'] ?? $line['catalog_item_id'] ?? 0));
                if ($item === null || empty($item['active'])) {
                    continue;
                }
                $qty = max(1, (int) ($line['qty'] ?? 1));
                $price = isset($line['unit_price_cents']) ? (int) $line['unit_price_cents'] : (int) $item['price_cents'];
                $subtotal += $price * $qty;
                $items[] = [
                    'cid' => (int) $item['id'],
                    'desc' => (string) $item['name'],
                    'qty' => $qty,
                    'price' => $price,
                    'vid' => $item['vendor_id'],
                ];
                // Decrement stock when tracked.
                if ($item['stock'] !== null) {
                    $this->prepare('UPDATE catalog_items SET stock = MAX(0, stock - :q) WHERE id = :id')
                        ->execute(['q' => $qty, 'id' => (int) $item['id']]);
                }
            }
            if ($items === []) {
                return 0;
            }
            $total = $subtotal + $taxCents + $shippingCents;
            $number = 'ORD-'.strtoupper(bin2hex(random_bytes(4)));
            $this->prepare(
                'INSERT INTO orders (order_number, user_id, guest_email, status, payment_terms, po_number,
                 subtotal_cents, tax_cents, shipping_cents, total_cents, meta)
                 VALUES (:num, :uid, :ge, \'pending\', :terms, :po, :sub, :tax, :ship, :total, :meta)'
            )->execute([
                'num' => $number, 'uid' => $userId, 'ge' => $guestEmail,
                'terms' => $paymentTerms, 'po' => $poNumber,
                'sub' => $subtotal, 'tax' => $taxCents, 'ship' => $shippingCents,
                'total' => $total, 'meta' => $meta !== null ? json_encode($meta) : null,
            ]);
            $orderId = (int) $this->db->lastInsertId();
            $stmt = $this->prepare(
                'INSERT INTO order_items (order_id, catalog_item_id, description, qty, unit_price_cents, vendor_id)
                 VALUES (:oid, :cid, :desc, :qty, :price, :vid)'
            );
            foreach ($items as $it) {
                $stmt->execute(['oid' => $orderId] + $it);
            }

            return $orderId;
        });
    }

    /** @return array<string, mixed>|null */
    public function findOrder(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM orders WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row['items'] = $this->orderItems($id);
        $row['payments'] = $this->paymentsForOrder($id);
        foreach (['id', 'user_id', 'subtotal_cents', 'tax_cents', 'shipping_cents', 'total_cents'] as $k) {
            $row[$k] = $row[$k] !== null ? (int) $row[$k] : null;
        }
        $row['meta'] = $row['meta'] !== null ? (json_decode((string) $row['meta'], true) ?: []) : [];

        return $row;
    }

    /** @return list<array<string, mixed>> */
    public function orders(array $filters = []): array
    {
        $sql = 'SELECT * FROM orders WHERE 1=1';
        $params = [];
        if (isset($filters['user_id'])) {
            $sql .= ' AND user_id = :uid';
            $params['uid'] = (int) $filters['user_id'];
        }
        if (isset($filters['status'])) {
            $sql .= ' AND status = :status';
            $params['status'] = (string) $filters['status'];
        }
        $sql .= ' ORDER BY id DESC LIMIT 500';
        $stmt = $this->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>> */
    public function orderItems(int $orderId): array
    {
        $stmt = $this->prepare('SELECT * FROM order_items WHERE order_id = :oid');
        $stmt->execute(['oid' => $orderId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['order_id'] = (int) $r['order_id'];
            $r['catalog_item_id'] = $r['catalog_item_id'] !== null ? (int) $r['catalog_item_id'] : null;
            $r['vendor_id'] = $r['vendor_id'] !== null ? (int) $r['vendor_id'] : null;
            $r['qty'] = (int) $r['qty'];
            $r['unit_price_cents'] = (int) $r['unit_price_cents'];
        }

        return $rows;
    }

    public function updateOrderStatus(int $id, string $status): void
    {
        $this->prepare("UPDATE orders SET status = :s, updated_at = datetime('now') WHERE id = :id")
            ->execute(['s' => $status, 'id' => $id]);
    }

    // --- Payments & payouts ----------------------------------------------

    public function createPayment(int $orderId, int $amountCents, array $opts = []): int
    {
        $this->prepare(
            'INSERT INTO payments (order_id, milestone, amount_cents, currency, method, status, payee, escrow_until, reference)
             VALUES (:oid, :ms, :amt, :cur, :method, :status, :payee, :escrow, :ref)'
        )->execute([
            'oid' => $orderId,
            'ms' => $opts['milestone'] ?? null,
            'amt' => $amountCents,
            'cur' => (string) ($opts['currency'] ?? 'CAD'),
            'method' => $opts['method'] ?? null,
            'status' => (string) ($opts['status'] ?? 'pending'),
            'payee' => $opts['payee'] ?? null,
            'escrow' => $opts['escrow_until'] ?? null,
            'ref' => $opts['reference'] ?? null,
        ]);

        return (int) $this->db->lastInsertId();
    }

    /** @return array<string, mixed>|null */
    public function findPayment(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM payments WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row['id'] = (int) $row['id'];
        $row['order_id'] = (int) $row['order_id'];
        $row['amount_cents'] = (int) $row['amount_cents'];

        return $row;
    }

    /** @return list<array<string, mixed>> */
    public function paymentsForOrder(int $orderId): array
    {
        $stmt = $this->prepare('SELECT * FROM payments WHERE order_id = :oid ORDER BY id');
        $stmt->execute(['oid' => $orderId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>> */
    public function payments(array $filters = []): array
    {
        $sql = 'SELECT * FROM payments WHERE 1=1';
        $params = [];
        if (isset($filters['status'])) {
            $sql .= ' AND status = :status';
            $params['status'] = (string) $filters['status'];
        }
        if (isset($filters['order_id'])) {
            $sql .= ' AND order_id = :oid';
            $params['oid'] = (int) $filters['order_id'];
        }
        $sql .= ' ORDER BY id DESC LIMIT 500';
        $stmt = $this->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Transition a payment's status. Releasing escrow creates a payout
     * for the payee inside the same transaction.
     */
    public function setPaymentStatus(int $id, string $status): bool
    {
        return (bool) $this->transaction(function () use ($id, $status) {
            $payment = $this->findPayment($id);
            if ($payment === null) {
                return false;
            }
            $this->prepare("UPDATE payments SET status = :s, updated_at = datetime('now') WHERE id = :id")
                ->execute(['s' => $status, 'id' => $id]);
            if ($status === 'released' && ($payment['payee'] ?? null) !== null && ($payment['payee'] ?? '') !== '') {
                $this->prepare(
                    'INSERT INTO payouts (payee, amount_cents, currency, status, source_payment_id)
                     VALUES (:payee, :amt, :cur, \'pending\', :pid)'
                )->execute([
                    'payee' => $payment['payee'], 'amt' => (int) $payment['amount_cents'],
                    'cur' => $payment['currency'] ?? 'CAD', 'pid' => $id,
                ]);
            }

            return true;
        });
    }

    /** @return list<array<string, mixed>> */
    public function payouts(?string $payee = null): array
    {
        if ($payee !== null) {
            $stmt = $this->prepare('SELECT * FROM payouts WHERE payee = :p ORDER BY id DESC LIMIT 500');
            $stmt->execute(['p' => $payee]);
        } else {
            $stmt = $this->query('SELECT * FROM payouts ORDER BY id DESC LIMIT 500');
        }

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function markPayoutPaid(int $id): void
    {
        $this->prepare("UPDATE payouts SET status = 'paid', paid_at = datetime('now') WHERE id = :id")
            ->execute(['id' => $id]);
    }

    // --- Subscriptions ----------------------------------------------------

    public function upsertSubscription(int $userId, int $catalogItemId, ?string $periodEnd = null): int
    {
        $stmt = $this->prepare('SELECT id FROM subscriptions WHERE user_id = :u AND catalog_item_id = :c');
        $stmt->execute(['u' => $userId, 'c' => $catalogItemId]);
        $id = $stmt->fetchColumn();
        if ($id !== false) {
            $this->prepare("UPDATE subscriptions SET status = 'active', current_period_end = :pe, updated_at = datetime('now') WHERE id = :id")
                ->execute(['pe' => $periodEnd, 'id' => (int) $id]);

            return (int) $id;
        }
        $this->prepare(
            "INSERT INTO subscriptions (user_id, catalog_item_id, status, current_period_start, current_period_end)
             VALUES (:u, :c, 'active', date('now'), :pe)"
        )->execute(['u' => $userId, 'c' => $catalogItemId, 'pe' => $periodEnd]);

        return (int) $this->db->lastInsertId();
    }

    /** @return list<array<string, mixed>> */
    public function subscriptionsFor(int $userId): array
    {
        $stmt = $this->prepare('SELECT * FROM subscriptions WHERE user_id = :u ORDER BY id DESC');
        $stmt->execute(['u' => $userId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, mixed>|null */
    public function findSubscription(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM subscriptions WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function cancelSubscription(int $id): void
    {
        $this->prepare("UPDATE subscriptions SET status = 'cancelled', updated_at = datetime('now') WHERE id = :id")
            ->execute(['id' => $id]);
    }

    // --- Auctions -----------------------------------------------------------

    public function upsertAuction(array $input): int
    {
        $id = isset($input['id']) ? (int) $input['id'] : 0;
        if ($id > 0) {
            $this->prepare(
                'UPDATE auctions SET title=:t, starts_at=:s, ends_at=:e, min_increment_cents=:inc,
                 start_price_cents=:sp, extend_window_sec=:xw, status=:st, updated_at=datetime(\'now\') WHERE id=:id'
            )->execute([
                't' => (string) ($input['title'] ?? ''), 's' => (string) $input['starts_at'],
                'e' => (string) $input['ends_at'], 'inc' => (int) ($input['min_increment_cents'] ?? 100),
                'sp' => (int) ($input['start_price_cents'] ?? 0), 'xw' => (int) ($input['extend_window_sec'] ?? 300),
                'st' => (string) ($input['status'] ?? 'scheduled'), 'id' => $id,
            ]);

            return $id;
        }
        $this->prepare(
            'INSERT INTO auctions (catalog_item_id, title, starts_at, ends_at, min_increment_cents, start_price_cents, extend_window_sec, status)
             VALUES (:cid, :t, :s, :e, :inc, :sp, :xw, :st)'
        )->execute([
            'cid' => (int) ($input['catalog_item_id'] ?? 0), 't' => (string) ($input['title'] ?? ''),
            's' => (string) $input['starts_at'], 'e' => (string) $input['ends_at'],
            'inc' => (int) ($input['min_increment_cents'] ?? 100), 'sp' => (int) ($input['start_price_cents'] ?? 0),
            'xw' => (int) ($input['extend_window_sec'] ?? 300), 'st' => (string) ($input['status'] ?? 'scheduled'),
        ]);

        return (int) $this->db->lastInsertId();
    }

    /** @return array<string, mixed>|null */
    public function findAuction(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM auctions WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row['bids'] = $this->auctionBids($id);
        $row['high_bid'] = $row['bids'][0]['amount_cents'] ?? null;

        return $row;
    }

    /** @return list<array<string, mixed>> */
    public function auctions(array $filters = []): array
    {
        $sql = 'SELECT * FROM auctions WHERE 1=1';
        $params = [];
        if (isset($filters['status'])) {
            $sql .= ' AND status = :status';
            $params['status'] = (string) $filters['status'];
        }
        $sql .= ' ORDER BY ends_at LIMIT 200';
        $stmt = $this->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>> highest first */
    public function auctionBids(int $auctionId): array
    {
        $stmt = $this->prepare('SELECT * FROM auction_bids WHERE auction_id = :aid ORDER BY amount_cents DESC, id DESC LIMIT 200');
        $stmt->execute(['aid' => $auctionId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Place a bid atomically: validates minimum, inserts, applies
     * anti-sniping extension. Returns ['ok'=>bool,'error'=>?string,'bid_id'=>?int,'ends_at'=>?string].
     */
    public function placeAuctionBid(int $auctionId, int $amountCents, ?int $bidderId, ?string $bidderLabel): array
    {
        return $this->transaction(function () use ($auctionId, $amountCents, $bidderId, $bidderLabel) {
            $stmt = $this->prepare('SELECT * FROM auctions WHERE id = :id');
            $stmt->execute(['id' => $auctionId]);
            $auction = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($auction === false) {
                return ['ok' => false, 'error' => 'Auction not found'];
            }
            $now = time();
            $starts = strtotime((string) $auction['starts_at']);
            $ends = strtotime((string) $auction['ends_at']);
            if ($auction['status'] !== 'open' || $now < $starts || $now >= $ends) {
                return ['ok' => false, 'error' => 'Auction is not open for bidding'];
            }
            $high = $this->prepare('SELECT MAX(amount_cents) FROM auction_bids WHERE auction_id = :aid');
            $high->execute(['aid' => $auctionId]);
            $highAmount = (int) ($high->fetchColumn() ?: 0);
            $minNext = max((int) $auction['start_price_cents'], $highAmount > 0 ? $highAmount + (int) $auction['min_increment_cents'] : (int) $auction['start_price_cents']);
            if ($amountCents < $minNext) {
                return ['ok' => false, 'error' => "Bid must be at least {$minNext} cents"];
            }
            $this->prepare(
                'INSERT INTO auction_bids (auction_id, bidder_user_id, bidder_label, amount_cents) VALUES (:aid, :uid, :label, :amt)'
            )->execute(['aid' => $auctionId, 'uid' => $bidderId, 'label' => $bidderLabel, 'amt' => $amountCents]);
            $bidId = (int) $this->db->lastInsertId();
            // Anti-sniping: a bid inside the extension window pushes ends_at.
            $window = (int) $auction['extend_window_sec'];
            $newEnd = $ends;
            if ($window > 0 && ($ends - $now) <= $window) {
                $newEnd = $now + $window;
                $this->prepare("UPDATE auctions SET ends_at = :e, updated_at = datetime('now') WHERE id = :id")
                    ->execute(['e' => gmdate('Y-m-d H:i:s', $newEnd), 'id' => $auctionId]);
            }

            return ['ok' => true, 'bid_id' => $bidId, 'ends_at' => gmdate('Y-m-d H:i:s', $newEnd)];
        });
    }

    /** Close an auction: status → closed, records winner. */
    public function closeAuction(int $auctionId): array
    {
        return $this->transaction(function () use ($auctionId) {
            $auction = $this->findAuction($auctionId);
            if ($auction === null) {
                return ['ok' => false, 'error' => 'Auction not found'];
            }
            if ($auction['status'] !== 'open') {
                return ['ok' => false, 'error' => 'Auction is not open'];
            }
            $bids = $auction['bids'];
            $winner = $bids[0] ?? null;
            $this->prepare(
                "UPDATE auctions SET status = 'closed', winner_user_id = :w, winning_bid_id = :bid, updated_at = datetime('now') WHERE id = :id"
            )->execute([
                'w' => $winner['bidder_user_id'] ?? null,
                'bid' => $winner['id'] ?? null,
                'id' => $auctionId,
            ]);

            return ['ok' => true, 'winner' => $winner];
        });
    }

    // ------------------------------------------------------------------
    // Governance ballots (P9)
    // ------------------------------------------------------------------

    /** @return list<array<string, mixed>> */
    public function ballots(?string $status = null): array
    {
        $sql = 'SELECT * FROM ballots'.($status !== null ? ' WHERE status = :status' : '').' ORDER BY id DESC LIMIT 200';
        $stmt = $this->prepare($sql);
        if ($status !== null) {
            $stmt->execute(['status' => $status]);
        } else {
            $stmt->execute();
        }
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['options'] = json_decode((string) $r['options'], true) ?: [];
            $r['results'] = $r['results'] !== null ? (json_decode((string) $r['results'], true) ?: []) : null;
            $r['id'] = (int) $r['id'];
            $r['quorum'] = (int) $r['quorum'];
            $r['tally'] = $this->ballotTally((int) $r['id']);
            $r['vote_count'] = array_sum($r['tally']);
        }

        return $rows;
    }

    /** @return array<string, mixed>|null */
    public function findBallot(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM ballots WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row['options'] = json_decode((string) $row['options'], true) ?: [];
        $row['results'] = $row['results'] !== null ? (json_decode((string) $row['results'], true) ?: []) : null;
        $row['id'] = (int) $row['id'];
        $row['quorum'] = (int) $row['quorum'];
        $row['tally'] = $this->ballotTally($id);
        $row['vote_count'] = array_sum($row['tally']);

        return $row;
    }

    /** option_key → weighted total */
    public function ballotTally(int $ballotId): array
    {
        $stmt = $this->prepare('SELECT option_key, SUM(weight) AS w FROM ballot_votes WHERE ballot_id = :b GROUP BY option_key');
        $stmt->execute(['b' => $ballotId]);
        $tally = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $tally[(string) $r['option_key']] = (int) $r['w'];
        }

        return $tally;
    }

    /** Has this user voted? Returns their option_key or null. */
    public function ballotVoteOf(int $ballotId, int $userId): ?string
    {
        $stmt = $this->prepare('SELECT option_key FROM ballot_votes WHERE ballot_id = :b AND user_id = :u');
        $stmt->execute(['b' => $ballotId, 'u' => $userId]);
        $v = $stmt->fetchColumn();

        return $v === false ? null : (string) $v;
    }

    public function castBallotVote(int $ballotId, int $userId, string $optionKey, int $weight = 1): void
    {
        $this->prepare(
            'INSERT INTO ballot_votes (ballot_id, user_id, option_key, weight) VALUES (:b, :u, :o, :w)
             ON CONFLICT (ballot_id, user_id) DO UPDATE SET option_key = :o2, weight = :w2'
        )->execute(['b' => $ballotId, 'u' => $userId, 'o' => $optionKey, 'w' => $weight, 'o2' => $optionKey, 'w2' => $weight]);
    }

    public function retractBallotVote(int $ballotId, int $userId): void
    {
        $this->prepare('DELETE FROM ballot_votes WHERE ballot_id = :b AND user_id = :u')
            ->execute(['b' => $ballotId, 'u' => $userId]);
    }

    public function createBallot(string $title, ?string $description, array $options, ?string $closesAt, int $quorum, ?string $requiredPermission, ?int $createdBy): int
    {
        $this->prepare(
            'INSERT INTO ballots (title, description, options, closes_at, quorum, required_permission, created_by)
             VALUES (:t, :d, :o, :c, :q, :rp, :cb)'
        )->execute([
            't' => $title, 'd' => $description, 'o' => json_encode($options),
            'c' => $closesAt, 'q' => $quorum, 'rp' => $requiredPermission, 'cb' => $createdBy,
        ]);

        return (int) $this->db->lastInsertId();
    }

    /**
     * Close a ballot: status → closed with results, or failed_quorum.
     * Winner = option with highest weighted tally (ties → no winner).
     *
     * @return array{status: string, results: array<string, mixed>}
     */
    public function closeBallot(int $ballotId): array
    {
        return $this->transaction(function () use ($ballotId) {
            $ballot = $this->findBallot($ballotId);
            if ($ballot === null) {
                return ['status' => 'missing', 'results' => []];
            }
            if ($ballot['status'] !== 'open') {
                return ['status' => $ballot['status'], 'results' => $ballot['results'] ?? []];
            }
            $tally = $this->ballotTally($ballotId);
            $voteCount = array_sum($tally);
            $quorumMet = $voteCount >= (int) $ballot['quorum'];
            $winner = null;
            $max = -1;
            $tie = false;
            foreach ($tally as $key => $w) {
                if ($w > $max) {
                    $max = $w;
                    $winner = $key;
                    $tie = false;
                } elseif ($w === $max && $w > 0) {
                    $tie = true;
                }
            }
            if ($tie || $max <= 0) {
                $winner = null;
            }
            $status = ! $quorumMet ? 'failed_quorum' : ($winner !== null ? 'carried' : 'no_majority');
            $results = [
                'tally' => $tally,
                'vote_count' => $voteCount,
                'quorum' => (int) $ballot['quorum'],
                'quorum_met' => $quorumMet,
                'winner' => $winner,
            ];
            $this->prepare(
                "UPDATE ballots SET status = :s, results = :r, closed_at = datetime('now') WHERE id = :id"
            )->execute(['s' => $status, 'r' => json_encode($results), 'id' => $ballotId]);

            return ['status' => $status, 'results' => $results];
        });
    }

    /** Active proxy delegations count for a voter on a ballot. */
    public function proxyWeightFor(int $ballotId, int $proxyUserId): int
    {
        $stmt = $this->prepare(
            'SELECT COUNT(*) FROM proxy_delegations WHERE ballot_id = :b AND proxy_id = :p AND active = 1 AND delegator_id != :p'
        );
        $stmt->execute(['b' => $ballotId, 'p' => $proxyUserId]);

        return (int) $stmt->fetchColumn();
    }

    public function delegateProxy(int $ballotId, int $delegatorId, int $proxyId): void
    {
        $this->prepare(
            'INSERT INTO proxy_delegations (ballot_id, delegator_id, proxy_id) VALUES (:b, :d, :p)
             ON CONFLICT(ballot_id, delegator_id) DO UPDATE SET proxy_id = :p2, active = 1'
        )->execute(['b' => $ballotId, 'd' => $delegatorId, 'p' => $proxyId, 'p2' => $proxyId]);
    }

    public function revokeProxy(int $ballotId, int $delegatorId): void
    {
        $this->prepare(
            'UPDATE proxy_delegations SET active = 0 WHERE ballot_id = :b AND delegator_id = :d'
        )->execute(['b' => $ballotId, 'd' => $delegatorId]);
    }

    // ------------------------------------------------------------------
    // Blind scorecards (P9 depth)
    // ------------------------------------------------------------------

    /** @return list<array<string, mixed>> */
    public function scorecards(?string $status = null): array
    {
        $sql = 'SELECT * FROM scorecards'.($status !== null ? ' WHERE status = :s' : '').' ORDER BY id DESC';
        $stmt = $this->prepare($sql);
        $stmt->execute($status !== null ? ['s' => $status] : []);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['criteria'] = json_decode((string) $r['criteria'], true) ?: [];
            $r['results'] = $r['results'] !== null ? json_decode((string) $r['results'], true) : null;
        }

        return $rows;
    }

    /** @return array<string, mixed>|null */
    public function findScorecard(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM scorecards WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row['criteria'] = json_decode((string) $row['criteria'], true) ?: [];
        $row['results'] = $row['results'] !== null ? json_decode((string) $row['results'], true) : null;

        return $row;
    }

    public function createScorecard(string $title, ?string $description, array $criteria, ?string $closesAt, ?int $createdBy): int
    {
        $this->prepare(
            'INSERT INTO scorecards (title, description, criteria, closes_at, created_by)
             VALUES (:t, :d, :c, :e, :cb)'
        )->execute([
            't' => $title, 'd' => $description, 'c' => json_encode($criteria),
            'e' => $closesAt, 'cb' => $createdBy,
        ]);

        return (int) $this->db->lastInsertId();
    }

    /** Upsert a reviewer's scores for a submission (one per reviewer per submission). */
    public function submitScore(int $scorecardId, string $submissionRef, int $reviewerId, array $scores): void
    {
        $this->prepare(
            'INSERT INTO scorecard_entries (scorecard_id, submission_ref, reviewer_id, scores)
             VALUES (:c, :r, :u, :s)
             ON CONFLICT(scorecard_id, submission_ref, reviewer_id)
             DO UPDATE SET scores = :s2'
        )->execute([
            'c' => $scorecardId, 'r' => $submissionRef, 'u' => $reviewerId,
            's' => json_encode($scores), 's2' => json_encode($scores),
        ]);
    }

    /**
     * Entries grouped by submission. Reviewer identities are only
     * included when $deanonymize is true (post-close/admin view).
     *
     * @return list<array{submission_ref: string, scores: list<array<string, mixed>>, aggregate: array<string, float>}>
     */
    public function scorecardResults(int $scorecardId, bool $deanonymize = false): array
    {
        $card = $this->findScorecard($scorecardId);
        $criteria = $card['criteria'] ?? [];
        $weights = [];
        foreach ($criteria as $c) {
            $weights[$c['key'] ?? $c['label']] = (float) ($c['weight'] ?? 1);
        }
        $stmt = $this->prepare(
            'SELECT submission_ref, reviewer_id, scores FROM scorecard_entries WHERE scorecard_id = :c ORDER BY submission_ref, id'
        );
        $stmt->execute(['c' => $scorecardId]);
        $byRef = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $ref = $row['submission_ref'];
            $scores = json_decode((string) $row['scores'], true) ?: [];
            $entry = ['scores' => $scores];
            if ($deanonymize) {
                $entry['reviewer_id'] = (int) $row['reviewer_id'];
            }
            $byRef[$ref][] = $entry;
        }
        $out = [];
        foreach ($byRef as $ref => $entries) {
            // Weighted aggregate per criterion across reviewers.
            $sums = [];
            $wsums = [];
            foreach ($entries as $e) {
                foreach ($e['scores'] as $key => $val) {
                    $w = $weights[$key] ?? 1.0;
                    $sums[$key] = ($sums[$key] ?? 0) + ((float) $val) * $w;
                    $wsums[$key] = ($wsums[$key] ?? 0) + $w;
                }
            }
            $agg = [];
            foreach ($sums as $k => $sum) {
                $agg[$k] = round($sum / ($wsums[$k] ?? 1), 2);
            }
            $out[] = ['submission_ref' => $ref, 'scores' => $entries, 'aggregate' => $agg];
        }

        return $out;
    }

    public function closeScorecard(int $id): void
    {
        $results = ['submissions' => $this->scorecardResults($id, deanonymize: true)];
        $this->prepare(
            "UPDATE scorecards SET status = 'closed', results = :r, closed_at = datetime('now') WHERE id = :id"
        )->execute(['r' => json_encode($results), 'id' => $id]);
    }

    // ------------------------------------------------------------------
    // Group buys (P6 depth)
    // ------------------------------------------------------------------

    /** @return list<array<string, mixed>> */
    public function groupBuys(?string $status = null): array
    {
        $sql = 'SELECT g.*, c.name AS item_name, c.sku
                FROM group_buys g LEFT JOIN catalog_items c ON c.id = g.catalog_item_id'
            .($status !== null ? ' WHERE g.status = :s' : '')
            .' ORDER BY g.id DESC';
        $stmt = $this->prepare($sql);
        $stmt->execute($status !== null ? ['s' => $status] : []);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['committed_qty'] = $this->groupBuyCommittedQty((int) $r['id']);
        }

        return $rows;
    }

    /** @return array<string, mixed>|null */
    public function findGroupBuy(int $id): ?array
    {
        $stmt = $this->prepare(
            'SELECT g.*, c.name AS item_name, c.sku FROM group_buys g
             LEFT JOIN catalog_items c ON c.id = g.catalog_item_id WHERE g.id = :id'
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row['committed_qty'] = $this->groupBuyCommittedQty($id);
        $row['participants'] = $this->groupBuyParticipants($id);

        return $row;
    }

    public function groupBuyCommittedQty(int $id): int
    {
        $stmt = $this->prepare('SELECT COALESCE(SUM(qty),0) FROM group_buy_participants WHERE group_buy_id = :id');
        $stmt->execute(['id' => $id]);

        return (int) $stmt->fetchColumn();
    }

    /** @return list<array<string, mixed>> */
    public function groupBuyParticipants(int $id): array
    {
        $stmt = $this->prepare(
            'SELECT p.*, u.name AS user_name, u.email FROM group_buy_participants p
             LEFT JOIN users u ON u.id = p.user_id WHERE p.group_buy_id = :id ORDER BY p.qty DESC'
        );
        $stmt->execute(['id' => $id]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Join a group buy; fills automatically when committed qty reaches
     * the target. Returns [status, group_buy_row].
     */
    public function joinGroupBuy(int $id, int $userId, int $qty): array
    {
        return $this->transaction(function () use ($id, $userId, $qty) {
            $gb = $this->findGroupBuy($id);
            if ($gb === null || $gb['status'] !== 'open') {
                return ['error' => 'Group buy not open.', 'status' => 404];
            }
            if (! empty($gb['deadline']) && strtotime((string) $gb['deadline']) <= time()) {
                $this->prepare("UPDATE group_buys SET status='expired' WHERE id=:id")->execute(['id' => $id]);

                return ['error' => 'Group buy deadline passed.', 'status' => 410];
            }
            $this->prepare(
                'INSERT INTO group_buy_participants (group_buy_id, user_id, qty) VALUES (:g, :u, :q)
                 ON CONFLICT(group_buy_id, user_id) DO UPDATE SET qty = qty + :q2'
            )->execute(['g' => $id, 'u' => $userId, 'q' => $qty, 'q2' => $qty]);

            $committed = $this->groupBuyCommittedQty($id);
            if ($committed >= (int) $gb['target_qty']) {
                $this->prepare(
                    "UPDATE group_buys SET status='filled', filled_at=datetime('now') WHERE id=:id"
                )->execute(['id' => $id]);
            }

            return ['group_buy' => $this->findGroupBuy($id)];
        });
    }

    public function createGroupBuy(int $catalogItemId, string $title, int $targetQty, int $priceCents, ?string $deadline, ?int $createdBy): int
    {
        $this->prepare(
            'INSERT INTO group_buys (catalog_item_id, title, target_qty, price_cents, deadline, created_by)
             VALUES (:c, :t, :q, :p, :d, :cb)'
        )->execute([
            'c' => $catalogItemId, 't' => $title, 'q' => $targetQty, 'p' => $priceCents,
            'd' => $deadline, 'cb' => $createdBy,
        ]);

        return (int) $this->db->lastInsertId();
    }

    public function setGroupBuyStatus(int $id, string $status): void
    {
        $this->prepare('UPDATE group_buys SET status = :s WHERE id = :id')
            ->execute(['s' => $status, 'id' => $id]);
    }

    // ------------------------------------------------------------------
    // Federated search sources (P12)
    // ------------------------------------------------------------------

    /**
     * Published content items matching q across collection/slug/data.
     * Data is JSON — matched as text.
     *
     * @return list<array<string, mixed>>
     */
    public function searchContentItems(string $q, int $limit = 20): array
    {
        $like = '%'.strtolower($q).'%';
        $stmt = $this->prepare(
            "SELECT id, collection, slug, data FROM content_items
             WHERE status = 'published'
               AND (lower(collection) LIKE :q1 OR lower(slug) LIKE :q2 OR lower(data) LIKE :q3)
             ORDER BY updated_at DESC LIMIT :lim"
        );
        $stmt->bindValue(':q1', $like);
        $stmt->bindValue(':q2', $like);
        $stmt->bindValue(':q3', $like);
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $data = json_decode((string) $r['data'], true) ?: [];
            $r['title'] = $data['title'] ?? $data['name'] ?? $r['slug'];
            unset($r['data']);
        }

        return $rows;
    }

    /** Catalog items matching q on sku/name/description. */
    public function searchCatalogItems(string $q, int $limit = 20): array
    {
        $like = '%'.strtolower($q).'%';
        $stmt = $this->prepare(
            "SELECT id, sku, name, kind, price_cents, currency FROM catalog_items
             WHERE active = 1 AND (lower(sku) LIKE :q1 OR lower(name) LIKE :q2 OR lower(COALESCE(description,'')) LIKE :q3)
             LIMIT :lim"
        );
        $stmt->bindValue(':q1', $like);
        $stmt->bindValue(':q2', $like);
        $stmt->bindValue(':q3', $like);
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Geo features whose properties mention q. */
    public function searchGeoFeatures(string $q, int $limit = 20): array
    {
        $like = '%'.strtolower($q).'%';
        $stmt = $this->prepare(
            'SELECT id, collection, kind, properties FROM geo_features
             WHERE lower(properties) LIKE :q1 OR lower(collection) LIKE :q2 LIMIT :lim'
        );
        $stmt->bindValue(':q1', $like);
        $stmt->bindValue(':q2', $like);
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['properties'] = json_decode((string) $r['properties'], true) ?: [];
        }

        return $rows;
    }

    /** Published media assets matching q on title. */
    public function searchMediaAssets(string $q, int $limit = 20): array
    {
        $like = '%'.strtolower($q).'%';
        $stmt = $this->prepare(
            "SELECT id, title, kind, path, duration_sec FROM media_assets
             WHERE lower(COALESCE(title,'')) LIKE :q LIMIT :lim"
        );
        $stmt->bindValue(':q', $like);
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // ------------------------------------------------------------------
    // B2B customer terms (P6 depth)
    // ------------------------------------------------------------------

    /** @return array<string, mixed>|null */
    public function customerTerms(int $userId): ?array
    {
        $stmt = $this->prepare('SELECT * FROM customer_terms WHERE user_id = :u AND active = 1');
        $stmt->execute(['u' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function upsertCustomerTerms(int $userId, string $terms, ?int $creditLimitCents, bool $poRequired): void
    {
        $this->prepare(
            'INSERT INTO customer_terms (user_id, terms, credit_limit_cents, po_required)
             VALUES (:u, :t, :c, :p)
             ON CONFLICT(user_id) DO UPDATE SET terms = :t2, credit_limit_cents = :c2, po_required = :p2, updated_at = datetime(\'now\')'
        )->execute([
            'u' => $userId, 't' => $terms, 'c' => $creditLimitCents, 'p' => $poRequired ? 1 : 0,
            't2' => $terms, 'c2' => $creditLimitCents, 'p2' => $poRequired ? 1 : 0,
        ]);
    }

    /** All customer terms rows joined with user email (admin view). */
    public function customerTermsAll(): array
    {
        $stmt = $this->query(
            'SELECT t.*, u.name AS user_name, u.email FROM customer_terms t
             JOIN users u ON u.id = t.user_id ORDER BY t.id DESC LIMIT 500'
        );

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Outstanding net-terms exposure for a customer: totals of orders
     * on deferred terms not yet paid/cancelled/refunded.
     */
    public function customerOpenExposureCents(int $userId): int
    {
        $stmt = $this->prepare(
            "SELECT COALESCE(SUM(total_cents),0) FROM orders
             WHERE user_id = :u AND payment_terms != 'prepaid'
               AND status NOT IN ('paid','cancelled','refunded')"
        );
        $stmt->execute(['u' => $userId]);

        return (int) $stmt->fetchColumn();
    }

    // ------------------------------------------------------------------
    // Tax + shipping rate engine (P6 depth)
    // ------------------------------------------------------------------

    /** @return array<int, array<string, mixed>> */
    public function taxRates(): array
    {
        return $this->query('SELECT * FROM tax_rates ORDER BY id DESC LIMIT 500')
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<int, array<string, mixed>> */
    public function shippingRates(): array
    {
        return $this->query('SELECT * FROM shipping_rates ORDER BY id DESC LIMIT 500')
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    public function upsertTaxRate(string $name, ?string $region, float $ratePercent): int
    {
        $this->prepare(
            'INSERT INTO tax_rates (name, region, rate_percent) VALUES (:n, :r, :p)'
        )->execute(['n' => $name, 'r' => $region, 'p' => $ratePercent]);

        return (int) $this->db->lastInsertId();
    }

    public function upsertShippingRate(
        string $name, ?string $region, ?string $method,
        int $baseCents, int $perKgCents, ?int $freeOverCents,
    ): int {
        $this->prepare(
            'INSERT INTO shipping_rates (name, region, method, base_cents, per_kg_cents, free_over_cents)
             VALUES (:n, :r, :m, :b, :k, :f)'
        )->execute([
            'n' => $name, 'r' => $region, 'm' => $method,
            'b' => $baseCents, 'k' => $perKgCents, 'f' => $freeOverCents,
        ]);

        return (int) $this->db->lastInsertId();
    }

    /**
     * All applicable active tax rates for a region: exact region matches
     * stack with the region-NULL defaults (e.g. GST + PST). Empty when no
     * rates configured.
     *
     * @return array<int, array<string, mixed>>
     */
    public function taxRatesFor(?string $region): array
    {
        $stmt = $this->prepare(
            'SELECT * FROM tax_rates WHERE active = 1 AND (region = :r OR region IS NULL)
             ORDER BY (region IS NOT NULL) DESC, id'
        );
        $stmt->execute(['r' => $region]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Best-match active shipping rate: region+method, then region-only,
     * then method-only, then default (all NULLs). Null = no shipping
     * configured (manual/free shipping).
     *
     * @return array<string, mixed>|null
     */
    public function shippingRateFor(?string $region, ?string $method): ?array
    {
        $stmt = $this->prepare(
            'SELECT * FROM shipping_rates WHERE active = 1
               AND (region = :r OR region IS NULL)
               AND (method = :m OR method IS NULL)
             ORDER BY (region IS NOT NULL) DESC, (method IS NOT NULL) DESC, id LIMIT 1'
        );
        $stmt->execute(['r' => $region, 'm' => $method]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    // ------------------------------------------------------------------
    // Double-entry ledger
    // ------------------------------------------------------------------

    /** @return array<int, array<string, mixed>> */
    public function ledgerAccounts(): array
    {
        return $this->query('SELECT * FROM ledger_accounts ORDER BY code')->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, mixed>|null */
    public function ledgerAccountByCode(string $code): ?array
    {
        $stmt = $this->prepare('SELECT * FROM ledger_accounts WHERE code = :c');
        $stmt->execute(['c' => $code]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function createLedgerAccount(string $code, string $name, string $type = 'asset', string $currency = 'CAD'): int
    {
        $this->prepare(
            'INSERT INTO ledger_accounts (code, name, type, currency) VALUES (:c, :n, :t, :cur)'
        )->execute(['c' => $code, 'n' => $name, 't' => $type, 'cur' => $currency]);

        return (int) $this->db->lastInsertId();
    }

    /**
     * Post a balanced journal entry atomically. Every line must have
     * exactly one of debit_cents/credit_cents > 0, and total debits must
     * equal total credits. Returns the entry id, or throws on imbalance.
     *
     * @param  array<int, array{account_id?: int, account_code?: string, debit_cents?: int, credit_cents?: int, memo?: string}>  $lines
     */
    public function postLedgerEntry(string $memo, array $lines, ?string $refType = null, ?string $refId = null, ?int $postedBy = null, ?int $reversingEntryId = null): int
    {
        if (count($lines) < 2) {
            throw new \InvalidArgumentException('A journal entry needs at least two lines.');
        }
        $debit = 0;
        $credit = 0;
        $normalized = [];
        foreach ($lines as $line) {
            $d = max(0, (int) ($line['debit_cents'] ?? 0));
            $c = max(0, (int) ($line['credit_cents'] ?? 0));
            if (($d > 0) === ($c > 0)) {
                throw new \InvalidArgumentException('Each line must have exactly one of debit or credit.');
            }
            $accountId = (int) ($line['account_id'] ?? 0);
            if ($accountId === 0 && isset($line['account_code'])) {
                $acct = $this->ledgerAccountByCode((string) $line['account_code']);
                if ($acct === null) {
                    throw new \InvalidArgumentException('Unknown account code: '.$line['account_code']);
                }
                $accountId = (int) $acct['id'];
            }
            if ($accountId === 0) {
                throw new \InvalidArgumentException('Each line needs account_id or account_code.');
            }
            $debit += $d;
            $credit += $c;
            $normalized[] = [$accountId, $d, $c, $line['memo'] ?? null];
        }
        if ($debit !== $credit || $debit === 0) {
            throw new \InvalidArgumentException("Entry does not balance: debits {$debit} != credits {$credit}.");
        }

        return $this->transaction(function () use ($memo, $normalized, $refType, $refId, $postedBy, $reversingEntryId): int {
            $this->prepare(
                'INSERT INTO ledger_entries (memo, ref_type, ref_id, posted_by, reversing_entry_id)
                 VALUES (:m, :rt, :ri, :pb, :rev)'
            )->execute(['m' => $memo, 'rt' => $refType, 'ri' => $refId, 'pb' => $postedBy, 'rev' => $reversingEntryId]);
            $entryId = (int) $this->db->lastInsertId();
            $stmt = $this->prepare(
                'INSERT INTO ledger_lines (entry_id, account_id, debit_cents, credit_cents, memo)
                 VALUES (:e, :a, :d, :c, :m)'
            );
            foreach ($normalized as [$accountId, $d, $c, $lineMemo]) {
                $stmt->execute(['e' => $entryId, 'a' => $accountId, 'd' => $d, 'c' => $c, 'm' => $lineMemo]);
            }

            return $entryId;
        });
    }

    /**
     * Reverse a posted entry: creates a new entry with debits/credits
     * swapped, linked via reversing_entry_id. The original is untouched.
     */
    public function reverseLedgerEntry(int $entryId, ?int $postedBy = null): int
    {
        $lines = $this->ledgerEntryLines($entryId);
        if ($lines === []) {
            throw new \InvalidArgumentException('Entry not found.');
        }
        $reversal = array_map(fn ($l) => [
            'account_id' => (int) $l['account_id'],
            'debit_cents' => (int) $l['credit_cents'],
            'credit_cents' => (int) $l['debit_cents'],
        ], $lines);

        return $this->postLedgerEntry('Reversal of entry #'.$entryId, $reversal, null, null, $postedBy, $entryId);
    }

    /** @return array<int, array<string, mixed>> */
    public function ledgerEntries(?string $refType = null, ?string $refId = null, int $limit = 200): array
    {
        if ($refType !== null) {
            $stmt = $this->prepare(
                'SELECT * FROM ledger_entries WHERE ref_type = :rt AND ref_id = :ri ORDER BY id DESC LIMIT '.(int) $limit
            );
            $stmt->execute(['rt' => $refType, 'ri' => $refId]);
        } else {
            $stmt = $this->query('SELECT * FROM ledger_entries ORDER BY id DESC LIMIT '.(int) $limit);
        }

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<int, array<string, mixed>> */
    public function ledgerEntryLines(int $entryId): array
    {
        $stmt = $this->prepare(
            'SELECT l.*, a.code AS account_code, a.name AS account_name
             FROM ledger_lines l JOIN ledger_accounts a ON a.id = l.account_id
             WHERE l.entry_id = :e ORDER BY l.id'
        );
        $stmt->execute(['e' => $entryId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<int, array<string, mixed>> */
    public function ledgerEntryWithLines(int $entryId): ?array
    {
        $stmt = $this->prepare('SELECT * FROM ledger_entries WHERE id = :e');
        $stmt->execute(['e' => $entryId]);
        $entry = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($entry === false) {
            return null;
        }
        $entry['lines'] = $this->ledgerEntryLines($entryId);

        return $entry;
    }

    /**
     * Account balance in cents: debits minus credits for normal
     * (asset/expense) accounts; credits minus debits for
     * liability/equity/income accounts. `natural` = the sign that
     * represents a "positive" balance for the account type.
     *
     * @return array<string, mixed>
     */
    public function ledgerAccountBalance(int $accountId): array
    {
        $stmt = $this->prepare(
            'SELECT COALESCE(SUM(debit_cents),0) AS debits, COALESCE(SUM(credit_cents),0) AS credits
             FROM ledger_lines WHERE account_id = :a'
        );
        $stmt->execute(['a' => $accountId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $acct = $this->prepare('SELECT * FROM ledger_accounts WHERE id = :a');
        $acct->execute(['a' => $accountId]);
        $account = $acct->fetch(PDO::FETCH_ASSOC);

        $debits = (int) $row['debits'];
        $credits = (int) $row['credits'];
        $debitNormal = in_array($account['type'] ?? 'asset', ['asset', 'expense'], true);
        $balance = $debitNormal ? $debits - $credits : $credits - $debits;

        return [
            'account_id' => $accountId,
            'debits_cents' => $debits,
            'credits_cents' => $credits,
            'balance_cents' => $balance,
        ];
    }

    /**
     * Trial balance: every account with its debit/credit totals and
     * balance. In a correctly posted ledger, total debits == total credits.
     *
     * @return array<string, mixed>
     */
    public function ledgerTrialBalance(): array
    {
        $accounts = $this->ledgerAccounts();
        $rows = [];
        $totalDebits = 0;
        $totalCredits = 0;
        foreach ($accounts as $acct) {
            $bal = $this->ledgerAccountBalance((int) $acct['id']);
            $rows[] = $acct + $bal;
            $totalDebits += $bal['debits_cents'];
            $totalCredits += $bal['credits_cents'];
        }

        return [
            'accounts' => $rows,
            'total_debits_cents' => $totalDebits,
            'total_credits_cents' => $totalCredits,
            'balanced' => $totalDebits === $totalCredits,
        ];
    }

    // ------------------------------------------------------------------
    // Outbound webhooks / IoT bridge
    // ------------------------------------------------------------------

    /** @return array<int, array<string, mixed>> */
    public function outgoingWebhooks(): array
    {
        $rows = $this->query('SELECT * FROM outgoing_webhooks ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['events'] = json_decode((string) $r['events'], true) ?: [];
            unset($r['secret']); // never expose signing secrets
        }

        return $rows;
    }

    public function createOutgoingWebhook(string $url, array $events, ?string $description = null): array
    {
        $secret = bin2hex(random_bytes(24));
        $this->prepare(
            'INSERT INTO outgoing_webhooks (url, events, secret, description) VALUES (:u, :e, :s, :d)'
        )->execute([
            'u' => $url,
            'e' => json_encode(array_values($events)),
            's' => $secret,
            'd' => $description,
        ]);
        $id = (int) $this->db->lastInsertId();

        return ['id' => $id, 'secret' => $secret];
    }

    /** Webhooks (with secrets) subscribed to an event — internal use. */
    public function webhooksForEvent(string $event): array
    {
        $rows = $this->query('SELECT * FROM outgoing_webhooks WHERE active = 1')->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $r) {
            $events = json_decode((string) $r['events'], true) ?: [];
            if (in_array('*', $events, true) || in_array($event, $events, true)) {
                $out[] = $r;
            }
        }

        return $out;
    }

    public function setWebhookActive(int $id, bool $active): void
    {
        $this->prepare('UPDATE outgoing_webhooks SET active = :a WHERE id = :i')
            ->execute(['a' => $active ? 1 : 0, 'i' => $id]);
    }

    public function deleteOutgoingWebhook(int $id): void
    {
        $this->prepare('DELETE FROM webhook_deliveries WHERE webhook_id = :i')->execute(['i' => $id]);
        $this->prepare('DELETE FROM outgoing_webhooks WHERE id = :i')->execute(['i' => $id]);
    }

    public function queueWebhookDelivery(int $webhookId, string $event, array $payload): int
    {
        $this->prepare(
            'INSERT INTO webhook_deliveries (webhook_id, event, payload) VALUES (:w, :e, :p)'
        )->execute(['w' => $webhookId, 'e' => $event, 'p' => json_encode($payload)]);

        return (int) $this->db->lastInsertId();
    }

    /** @return array<string, mixed>|null */
    public function webhookDelivery(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM webhook_deliveries WHERE id = :i');
        $stmt->execute(['i' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @return array<int, array<string, mixed>> */
    public function pendingWebhookDeliveries(int $limit = 50): array
    {
        $stmt = $this->prepare(
            "SELECT * FROM webhook_deliveries WHERE status = 'pending' ORDER BY id LIMIT {$limit}"
        );
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<int, array<string, mixed>> */
    public function webhookDeliveries(?string $status = null, int $limit = 200): array
    {
        if ($status !== null) {
            $stmt = $this->prepare(
                "SELECT * FROM webhook_deliveries WHERE status = :s ORDER BY id DESC LIMIT {$limit}"
            );
            $stmt->execute(['s' => $status]);
        } else {
            $stmt = $this->query("SELECT * FROM webhook_deliveries ORDER BY id DESC LIMIT {$limit}");
        }

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function markWebhookDelivery(int $id, string $status, ?int $responseCode, ?string $error): void
    {
        $this->prepare(
            "UPDATE webhook_deliveries SET status = :s, attempts = attempts + 1,
                response_code = :rc, last_error = :e,
                delivered_at = CASE WHEN :s2 = 'delivered' THEN datetime('now') ELSE delivered_at END
             WHERE id = :i"
        )->execute(['s' => $status, 's2' => $status, 'rc' => $responseCode, 'e' => $error, 'i' => $id]);
    }

    /** Signing secret for a delivery's webhook (internal). */
    public function webhookSecret(int $webhookId): ?string
    {
        $stmt = $this->prepare('SELECT secret FROM outgoing_webhooks WHERE id = :i');
        $stmt->execute(['i' => $webhookId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : (string) $row['secret'];
    }

    // ------------------------------------------------------------------
    // Load manifests (weight & balance)
    // ------------------------------------------------------------------

    /** @return array<string, mixed>|null */
    public function findManifest(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM manifests WHERE id = :i');
        $stmt->execute(['i' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @return array<int, array<string, mixed>> */
    public function manifests(?string $status = null): array
    {
        if ($status !== null) {
            $stmt = $this->prepare('SELECT * FROM manifests WHERE status = :s ORDER BY id DESC');
            $stmt->execute(['s' => $status]);
        } else {
            $stmt = $this->query('SELECT * FROM manifests ORDER BY id DESC');
        }

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function createManifest(array $data): int
    {
        $this->prepare(
            'INSERT INTO manifests (name, kind, max_payload_kg, max_entries, status, metadata, created_by)
             VALUES (:n, :k, :m, :me, :s, :md, :cb)'
        )->execute([
            'n' => $data['name'],
            'k' => $data['kind'] ?? 'aircraft',
            'm' => $data['max_payload_kg'],
            'me' => $data['max_entries'] ?? 0,
            's' => $data['status'] ?? 'open',
            'md' => isset($data['metadata']) ? json_encode($data['metadata']) : null,
            'cb' => $data['created_by'] ?? null,
        ]);

        return (int) $this->db->lastInsertId();
    }

    public function setManifestStatus(int $id, string $status): void
    {
        $this->prepare('UPDATE manifests SET status = :s WHERE id = :i')
            ->execute(['s' => $status, 'i' => $id]);
    }

    /** @return array<int, array<string, mixed>> */
    public function manifestEntries(int $manifestId): array
    {
        $stmt = $this->prepare('SELECT * FROM manifest_entries WHERE manifest_id = :m ORDER BY id');
        $stmt->execute(['m' => $manifestId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function addManifestEntry(int $manifestId, array $data): int
    {
        $this->prepare(
            'INSERT INTO manifest_entries (manifest_id, label, kind, weight_kg, moment_arm, position)
             VALUES (:m, :l, :k, :w, :ma, :p)'
        )->execute([
            'm' => $manifestId,
            'l' => $data['label'],
            'k' => $data['kind'] ?? 'cargo',
            'w' => $data['weight_kg'],
            'ma' => $data['moment_arm'] ?? null,
            'p' => $data['position'] ?? null,
        ]);

        return (int) $this->db->lastInsertId();
    }

    public function removeManifestEntry(int $entryId): void
    {
        $this->prepare('DELETE FROM manifest_entries WHERE id = :i')->execute(['i' => $entryId]);
    }

    /**
     * Advisory weight-and-balance summary: totals, remaining payload,
     * headroom %, and centroid when every entry supplies a moment arm
     * (distance from datum, same units as weight×arm products).
     *
     * @return array{total_weight_kg: float, entry_count: int, remaining_kg: float, headroom_pct: float, centroid: ?float, balanced: bool}
     */
    public function manifestSummary(array $manifest, array $entries): array
    {
        $total = 0.0;
        $moments = 0.0;
        $armed = true;
        foreach ($entries as $e) {
            $w = (float) $e['weight_kg'];
            $total += $w;
            $arm = $e['moment_arm'] ?? null;
            if ($arm === null) {
                $armed = false;
            } else {
                $moments += $w * (float) $arm;
            }
        }
        $max = (float) $manifest['max_payload_kg'];
        $maxEntries = (int) ($manifest['max_entries'] ?? 0);
        $centroid = ($armed && $total > 0.0) ? $moments / $total : null;
        $withinPayload = $total <= $max;
        $withinSeats = $maxEntries === 0 || count($entries) <= $maxEntries;

        return [
            'total_weight_kg' => round($total, 3),
            'entry_count' => count($entries),
            'remaining_kg' => round(max(0.0, $max - $total), 3),
            'headroom_pct' => $max > 0 ? round(max(0.0, ($max - $total) / $max) * 100, 1) : 0.0,
            'centroid' => $centroid === null ? null : round($centroid, 3),
            'balanced' => $withinPayload && $withinSeats,
            'within_payload' => $withinPayload,
            'within_seats' => $withinSeats,
        ];
    }

    // ------------------------------------------------------------------
    // Rate cards + telemetry (wildcard quote/IoT pillars)
    // ------------------------------------------------------------------

    /** @return array<string, mixed>|null */
    public function findRateCardByKey(string $key): ?array
    {
        $stmt = $this->prepare('SELECT * FROM rate_cards WHERE key = :k');
        $stmt->execute(['k' => $key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** @return array<int, array<string, mixed>> */
    public function rateCards(bool $activeOnly = false): array
    {
        $sql = 'SELECT * FROM rate_cards'.($activeOnly ? ' WHERE active = 1' : '').' ORDER BY key';

        return $this->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }

    public function upsertRateCard(array $data): int
    {
        $this->prepare(
            'INSERT INTO rate_cards (key, name, kind, config, active) VALUES (:k, :n, :kind, :c, :a)
             ON CONFLICT(key) DO UPDATE SET name=excluded.name, kind=excluded.kind,
               config=excluded.config, active=excluded.active'
        )->execute([
            'k' => $data['key'],
            'n' => $data['name'],
            'kind' => $data['kind'] ?? 'fare',
            'c' => json_encode($data['config'] ?? []),
            'a' => $data['active'] ?? 1,
        ]);
        $row = $this->findRateCardByKey((string) $data['key']);

        return (int) $row['id'];
    }

    // -- telemetry ----------------------------------------------------

    public function createTelemetryRule(array $data): int
    {
        $this->prepare(
            'INSERT INTO telemetry_rules (source, metric, op, threshold, event, active)
             VALUES (:s, :m, :o, :t, :e, :a)'
        )->execute([
            's' => $data['source'],
            'm' => $data['metric'],
            'o' => $data['op'] ?? 'gt',
            't' => $data['threshold'],
            'e' => $data['event'] ?? 'telemetry.alert',
            'a' => $data['active'] ?? 1,
        ]);

        return (int) $this->db->lastInsertId();
    }

    public function setTelemetryRuleActive(int $id, bool $active): void
    {
        $this->prepare('UPDATE telemetry_rules SET active = :a WHERE id = :i')
            ->execute(['a' => $active ? 1 : 0, 'i' => $id]);
    }

    /** @return array<int, array<string, mixed>> */
    public function telemetryRules(bool $activeOnly = true): array
    {
        $sql = 'SELECT * FROM telemetry_rules'.($activeOnly ? ' WHERE active = 1' : '').' ORDER BY id';

        return $this->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }

    public function recordTelemetryReading(string $source, string $metric, float $value, ?string $unit, ?array $payload): int
    {
        $this->prepare(
            'INSERT INTO telemetry_readings (source, metric, value, unit, payload) VALUES (:s, :m, :v, :u, :p)'
        )->execute([
            's' => $source, 'm' => $metric, 'v' => $value, 'u' => $unit,
            'p' => $payload === null ? null : json_encode($payload),
        ]);

        return (int) $this->db->lastInsertId();
    }

    /** @return array<int, array<string, mixed>> */
    public function telemetryReadings(?string $source, ?string $metric, int $limit = 100): array
    {
        $sql = 'SELECT * FROM telemetry_readings WHERE 1=1';
        $params = [];
        if ($source !== null) {
            $sql .= ' AND source = :s';
            $params['s'] = $source;
        }
        if ($metric !== null) {
            $sql .= ' AND metric = :m';
            $params['m'] = $metric;
        }
        $sql .= ' ORDER BY id DESC LIMIT '.max(1, min($limit, 1000));
        $stmt = $this->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Rules whose source/metric match and whose threshold the value breaches. */
    public function telemetryBreaches(string $source, string $metric, float $value): array
    {
        $breached = [];
        foreach ($this->telemetryRules(true) as $rule) {
            if ($rule['source'] !== $source && $rule['source'] !== '*') {
                continue;
            }
            if ($rule['metric'] !== $metric && $rule['metric'] !== '*') {
                continue;
            }
            $t = (float) $rule['threshold'];
            $hit = match ($rule['op']) {
                'gt' => $value > $t,
                'gte' => $value >= $t,
                'lt' => $value < $t,
                'lte' => $value <= $t,
                'eq' => abs($value - $t) < 0.000001,
                default => false,
            };
            if ($hit) {
                $breached[] = $rule;
            }
        }

        return $breached;
    }

    // ------------------------------------------------------------------
    // Privacy vault + share links (P10)
    // ------------------------------------------------------------------

    public function createVaultItem(int $ownerId, string $kind, ?string $label, string $encryptedFields, ?int $retentionDays): int
    {
        $expires = $retentionDays !== null && $retentionDays > 0
            ? gmdate('Y-m-d H:i:s', time() + $retentionDays * 86400)
            : null;
        $this->prepare(
            'INSERT INTO vault_items (owner_id, kind, label, fields, retention_days, expires_at)
             VALUES (:o, :k, :l, :f, :r, :e)'
        )->execute(['o' => $ownerId, 'k' => $kind, 'l' => $label, 'f' => $encryptedFields, 'r' => $retentionDays, 'e' => $expires]);

        return (int) $this->db->lastInsertId();
    }

    public function setVaultRestrictedFields(int $id, array $fields): void
    {
        $this->prepare('UPDATE vault_items SET restricted_fields = :f, updated_at = datetime(\'now\') WHERE id = :id')
            ->execute(['f' => json_encode(array_values($fields)), 'id' => $id]);
    }

    /** @return list<string> */
    public static function vaultRestrictedFields(array $item): array
    {
        $raw = $item['restricted_fields'] ?? null;
        $decoded = is_string($raw) ? json_decode($raw, true) : $raw;

        return is_array($decoded) ? array_map('strval', $decoded) : [];
    }

    /** Attach searchable party names to a vault item (COI index). */
    public function addVaultParties(int $itemId, array $parties): void
    {
        $stmt = $this->prepare(
            'INSERT INTO vault_parties (vault_item_id, party_name, party_kind) VALUES (:i, :n, :k)'
        );
        foreach ($parties as $p) {
            $name = is_array($p) ? trim((string) ($p['name'] ?? '')) : trim((string) $p);
            if ($name === '') {
                continue;
            }
            $stmt->execute([
                'i' => $itemId, 'n' => $name,
                'k' => is_array($p) ? ($p['kind'] ?? null) : null,
            ]);
        }
    }

    /**
     * COI lookup: vault items whose party names match the query.
     * Metadata only — never returns decrypted fields.
     *
     * @return list<array<string, mixed>>
     */
    public function vaultPartyConflicts(string $query, int $limit = 50): array
    {
        $like = '%'.strtolower($query).'%';
        $stmt = $this->prepare(
            "SELECT DISTINCT vp.vault_item_id, vp.party_name, vp.party_kind, vi.kind AS item_kind, vi.label, vi.owner_id
             FROM vault_parties vp JOIN vault_items vi ON vi.id = vp.vault_item_id
             WHERE vi.status = 'active' AND (lower(vp.party_name) LIKE :q OR lower(vp.party_kind) LIKE :q2)
             LIMIT :lim"
        );
        $stmt->bindValue(':q', $like);
        $stmt->bindValue(':q2', $like);
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Metadata only — fields stay encrypted. */
    /** @return list<array<string, mixed>> */
    public function vaultItems(int $ownerId, ?string $kind = null): array
    {
        $sql = "SELECT id, owner_id, kind, label, retention_days, expires_at, status, created_at, updated_at FROM vault_items
                WHERE owner_id = :o AND status = 'active'";
        $params = ['o' => $ownerId];
        if ($kind !== null) {
            $sql .= ' AND kind = :k';
            $params['k'] = $kind;
        }
        $sql .= ' ORDER BY id DESC LIMIT 500';
        $stmt = $this->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, mixed>|null raw row incl. encrypted fields */
    public function findVaultItem(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM vault_items WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function updateVaultItemFields(int $id, string $encryptedFields): void
    {
        $this->prepare("UPDATE vault_items SET fields = :f, updated_at = datetime('now') WHERE id = :id")
            ->execute(['f' => $encryptedFields, 'id' => $id]);
    }

    public function setVaultItemStatus(int $id, string $status): void
    {
        $this->prepare('UPDATE vault_items SET status = :s, updated_at = datetime(\'now\') WHERE id = :id')
            ->execute(['s' => $status, 'id' => $id]);
    }

    public function logVaultAccess(int $itemId, ?int $actorId, ?string $actorLabel, string $action): void
    {
        $this->prepare(
            'INSERT INTO vault_access_log (item_id, actor_user_id, actor_label, action) VALUES (:i, :u, :l, :a)'
        )->execute(['i' => $itemId, 'u' => $actorId, 'l' => $actorLabel, 'a' => $action]);
    }

    /** @return list<array<string, mixed>> */
    public function vaultAccessLog(int $itemId): array
    {
        $stmt = $this->prepare('SELECT * FROM vault_access_log WHERE item_id = :i ORDER BY id DESC LIMIT 500');
        $stmt->execute(['i' => $itemId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Hard-delete expired vault items. Returns count purged. */
    public function purgeExpiredVaultItems(): int
    {
        $stmt = $this->prepare(
            "DELETE FROM vault_items WHERE status = 'active' AND expires_at IS NOT NULL AND expires_at < datetime('now')"
        );
        $stmt->execute();

        return $stmt->rowCount();
    }

    // --- Share links ------------------------------------------------------

    public function createShareLink(string $resourceType, string $resourceId, ?int $createdBy, ?string $expiresAt, ?int $maxUses): string
    {
        $token = bin2hex(random_bytes(24));
        $this->prepare(
            'INSERT INTO share_links (token, resource_type, resource_id, created_by, expires_at, max_uses)
             VALUES (:t, :rt, :rid, :cb, :e, :m)'
        )->execute(['t' => $token, 'rt' => $resourceType, 'rid' => $resourceId, 'cb' => $createdBy, 'e' => $expiresAt, 'm' => $maxUses]);

        return $token;
    }

    /** @return array<string, mixed>|null */
    public function findShareLink(string $token): ?array
    {
        $stmt = $this->prepare('SELECT * FROM share_links WHERE token = :t');
        $stmt->execute(['t' => $token]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function redeemShareLink(string $token): ?array
    {
        return $this->transaction(function () use ($token) {
            $link = $this->findShareLink($token);
            if ($link === null || (int) $link['revoked'] === 1) {
                return null;
            }
            if ($link['expires_at'] !== null && strtotime((string) $link['expires_at']) <= time()) {
                return null;
            }
            if ($link['max_uses'] !== null && (int) $link['uses'] >= (int) $link['max_uses']) {
                return null;
            }
            $this->prepare('UPDATE share_links SET uses = uses + 1 WHERE id = :id')
                ->execute(['id' => (int) $link['id']]);
            $link['uses'] = (int) $link['uses'] + 1;

            return $link;
        });
    }

    public function revokeShareLink(int $id): void
    {
        $this->prepare('UPDATE share_links SET revoked = 1 WHERE id = :id')->execute(['id' => $id]);
    }

    /** @return list<array<string, mixed>> */
    public function shareLinksFor(string $resourceType, string $resourceId): array
    {
        $stmt = $this->prepare('SELECT * FROM share_links WHERE resource_type = :rt AND resource_id = :rid ORDER BY id DESC');
        $stmt->execute(['rt' => $resourceType, 'rid' => $resourceId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // ------------------------------------------------------------------
    // Rich media + markers (P11)
    // ------------------------------------------------------------------

    /** @return list<array<string, mixed>> */
    public function mediaAssets(?string $kind = null, bool $publishedOnly = true): array
    {
        $sql = 'SELECT * FROM media_assets WHERE 1=1';
        $params = [];
        if ($kind !== null) {
            $sql .= ' AND kind = :kind';
            $params['kind'] = $kind;
        }
        if ($publishedOnly) {
            $sql .= " AND status = 'published'";
        }
        $sql .= ' ORDER BY id DESC LIMIT 500';
        $stmt = $this->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['owner_id'] = $r['owner_id'] !== null ? (int) $r['owner_id'] : null;
            $r['meta'] = $r['meta'] !== null ? (json_decode((string) $r['meta'], true) ?: []) : [];
        }

        return $rows;
    }

    /** @return array<string, mixed>|null */
    public function findMediaAsset(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM media_assets WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row['id'] = (int) $row['id'];
        $row['meta'] = $row['meta'] !== null ? (json_decode((string) $row['meta'], true) ?: []) : [];

        return $row;
    }

    public function createMediaAsset(array $input, ?int $ownerId): int
    {
        $this->prepare(
            'INSERT INTO media_assets (owner_id, title, kind, path, mime, size_bytes, duration_sec, meta)
             VALUES (:o, :t, :k, :p, :m, :s, :d, :meta)'
        )->execute([
            'o' => $ownerId, 't' => (string) ($input['title'] ?? 'Untitled'),
            'k' => (string) ($input['kind'] ?? 'video'), 'p' => (string) $input['path'],
            'm' => $input['mime'] ?? null, 's' => isset($input['size_bytes']) ? (int) $input['size_bytes'] : null,
            'd' => isset($input['duration_sec']) ? (int) $input['duration_sec'] : null,
            'meta' => isset($input['meta']) && is_array($input['meta']) ? json_encode($input['meta']) : null,
        ]);

        return (int) $this->db->lastInsertId();
    }

    /** @return list<array<string, mixed>> */
    public function mediaMarkers(int $mediaId, bool $includeResolved = true): array
    {
        $sql = 'SELECT * FROM media_markers WHERE media_id = :m'.($includeResolved ? '' : ' AND resolved = 0').' ORDER BY timestamp_sec, id';
        $stmt = $this->prepare($sql);
        $stmt->execute(['m' => $mediaId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['media_id'] = (int) $r['media_id'];
            $r['timestamp_sec'] = (int) $r['timestamp_sec'];
            $r['resolved'] = (bool) $r['resolved'];
        }

        return $rows;
    }

    public function createMediaMarker(int $mediaId, ?int $userId, int $timestampSec, string $body): int
    {
        $this->prepare(
            'INSERT INTO media_markers (media_id, user_id, timestamp_sec, body) VALUES (:m, :u, :t, :b)'
        )->execute(['m' => $mediaId, 'u' => $userId, 't' => $timestampSec, 'b' => $body]);

        return (int) $this->db->lastInsertId();
    }

    /** @return array<string, mixed>|null */
    public function findMediaMarker(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM media_markers WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function setMediaMarkerResolved(int $id, bool $resolved): void
    {
        $this->prepare("UPDATE media_markers SET resolved = :r, updated_at = datetime('now') WHERE id = :id")
            ->execute(['r' => $resolved ? 1 : 0, 'id' => $id]);
    }

    // ------------------------------------------------------------------
    // Sub-tenants (P12)
    // ------------------------------------------------------------------

    /** @return list<array<string, mixed>> */
    public function tenants(?string $status = null): array
    {
        $sql = 'SELECT * FROM tenants'.($status !== null ? ' WHERE status = :s' : '').' ORDER BY slug';
        $stmt = $this->prepare($sql);
        $stmt->execute($status !== null ? ['s' => $status] : []);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['overrides'] = json_decode((string) $r['overrides'], true) ?: [];
            $r['feature_flags'] = $r['feature_flags'] !== null ? (json_decode((string) $r['feature_flags'], true) ?: []) : [];
        }

        return $rows;
    }

    /** @return array<string, mixed>|null */
    public function findTenant(string $slug): ?array
    {
        $stmt = $this->prepare('SELECT * FROM tenants WHERE slug = :s');
        $stmt->execute(['s' => $slug]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row['overrides'] = json_decode((string) $row['overrides'], true) ?: [];
        $row['feature_flags'] = $row['feature_flags'] !== null ? (json_decode((string) $row['feature_flags'], true) ?: []) : [];

        return $row;
    }

    public function upsertTenant(string $slug, string $name, string $baseDomain, array $overrides, ?array $featureFlags, ?int $createdBy): int
    {
        $existing = $this->findTenant($slug);
        if ($existing !== null) {
            $this->prepare(
                "UPDATE tenants SET name=:n, base_domain=:b, overrides=:o, feature_flags=:f, updated_at=datetime('now') WHERE slug=:s"
            )->execute([
                'n' => $name, 'b' => $baseDomain, 'o' => json_encode($overrides),
                'f' => $featureFlags !== null ? json_encode($featureFlags) : null, 's' => $slug,
            ]);

            return (int) $existing['id'];
        }
        $this->prepare(
            'INSERT INTO tenants (slug, name, base_domain, overrides, feature_flags, created_by) VALUES (:s, :n, :b, :o, :f, :cb)'
        )->execute([
            's' => $slug, 'n' => $name, 'b' => $baseDomain, 'o' => json_encode($overrides),
            'f' => $featureFlags !== null ? json_encode($featureFlags) : null, 'cb' => $createdBy,
        ]);

        return (int) $this->db->lastInsertId();
    }

    public function setTenantStatus(string $slug, string $status): void
    {
        $this->prepare("UPDATE tenants SET status = :s, updated_at = datetime('now') WHERE slug = :slug")
            ->execute(['s' => $status, 'slug' => $slug]);
    }

    // ------------------------------------------------------------------
    // Verifiable credentials (P2 guild federation)
    // ------------------------------------------------------------------

    /** @return list<array<string, mixed>> */
    public function credentialsFor(string $subject, ?string $type = null, bool $validOnly = true): array
    {
        $sql = 'SELECT * FROM credentials WHERE subject = :s'.($type !== null ? ' AND type = :t' : '');
        if ($validOnly) {
            $sql .= " AND revoked = 0 AND (expires_at IS NULL OR expires_at > datetime('now'))";
        }
        $sql .= ' ORDER BY created_at DESC';
        $stmt = $this->prepare($sql);
        $params = ['s' => $subject];
        if ($type !== null) {
            $params['t'] = $type;
        }
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['payload'] = json_decode((string) $r['payload'], true) ?: [];
            $r['valid'] = (int) $r['revoked'] === 0
                && ($r['expires_at'] === null || $r['expires_at'] > gmdate('Y-m-d H:i:s'));
        }

        return $rows;
    }

    /** @return array<string, mixed>|null */
    public function findCredential(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM credentials WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row['payload'] = json_decode((string) $row['payload'], true) ?: [];

        return $row;
    }

    public function issueCredential(string $subject, string $type, string $issuer, array $payload, ?string $expiresAt, ?int $createdBy): int
    {
        $this->prepare(
            'INSERT INTO credentials (subject, type, issuer, payload, expires_at, created_by) VALUES (:s, :t, :i, :p, :e, :cb)'
        )->execute([
            's' => $subject, 't' => $type, 'i' => $issuer,
            'p' => json_encode($payload), 'e' => $expiresAt, 'cb' => $createdBy,
        ]);

        return (int) $this->db->lastInsertId();
    }

    public function revokeCredential(int $id, string $reason, ?int $byUserId = null): void
    {
        $this->prepare(
            "UPDATE credentials SET revoked = 1, revoked_reason = :r, updated_at = datetime('now') WHERE id = :id"
        )->execute(['r' => $reason, 'id' => $id]);
    }

    // ------------------------------------------------------------------
    // Geospatial features (P8)
    // ------------------------------------------------------------------

    /** @return list<array<string, mixed>> */
    public function geoFeatures(?string $collection = null): array
    {
        $sql = 'SELECT * FROM geo_features'.($collection !== null ? ' WHERE collection = :c' : '').' ORDER BY id';
        $stmt = $this->prepare($sql);
        $stmt->execute($collection !== null ? ['c' => $collection] : []);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['geojson'] = json_decode((string) $r['geojson'], true) ?: [];
            $r['properties'] = json_decode((string) $r['properties'], true) ?: [];
        }

        return $rows;
    }

    /** @return array<string, mixed>|null */
    public function findGeoFeature(int $id): ?array
    {
        $stmt = $this->prepare('SELECT * FROM geo_features WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row['geojson'] = json_decode((string) $row['geojson'], true) ?: [];
        $row['properties'] = json_decode((string) $row['properties'], true) ?: [];

        return $row;
    }

    public function createGeoFeature(string $collection, string $kind, array $geojson, array $properties, ?int $createdBy): int
    {
        $this->prepare(
            'INSERT INTO geo_features (collection, kind, geojson, properties, created_by) VALUES (:c, :k, :g, :p, :cb)'
        )->execute([
            'c' => $collection, 'k' => $kind, 'g' => json_encode($geojson),
            'p' => json_encode($properties), 'cb' => $createdBy,
        ]);

        return (int) $this->db->lastInsertId();
    }

    public function deleteGeoFeature(int $id): void
    {
        $this->prepare('DELETE FROM geo_features WHERE id = :id')->execute(['id' => $id]);
    }

    /**
     * Patch a feature: `geojson` replaces the geometry when provided;
     * `properties` merges shallowly over existing keys (null deletes).
     *
     * @param  array<string, mixed>|null  $geojson
     * @param  array<string, mixed>|null  $properties
     */
    public function updateGeoFeature(int $id, ?array $geojson, ?array $properties): void
    {
        $feature = $this->findGeoFeature($id);
        if ($feature === null) {
            return;
        }
        $props = $feature['properties'];
        if ($properties !== null) {
            foreach ($properties as $k => $v) {
                if ($v === null) {
                    unset($props[$k]);
                } else {
                    $props[$k] = $v;
                }
            }
        }
        $this->prepare(
            'UPDATE geo_features SET geojson = :g, properties = :p, updated_at = datetime(\'now\') WHERE id = :id'
        )->execute([
            'g' => json_encode($geojson ?? $feature['geojson']),
            'p' => json_encode($props),
            'id' => $id,
        ]);
    }

    /** @param array<string, mixed> $item */
    private function slugFor(array $item): string
    {
        $raw = $item['slug'] ?? $item['title'] ?? $item['name'] ?? '';
        $slug = strtolower(trim((string) $raw));
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
        $slug = trim($slug, '-');

        return $slug !== '' ? $slug : 'item-'.substr(md5(json_encode($item)), 0, 8);
    }
}
