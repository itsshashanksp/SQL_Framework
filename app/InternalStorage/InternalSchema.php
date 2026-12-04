<?php

require_once __DIR__ . '/SchemaMigration.php';

/** Versioned relational contract for the inactive internal control store. */
final class InternalSchema
{
    /** @return list<SchemaMigration> */
    public static function migrations(): array
    {
        return [
            new SchemaMigration(1, 'storage-foundation', [
                <<<'SQL'
CREATE TABLE schema_migrations (
    version INTEGER PRIMARY KEY CHECK (version > 0),
    name TEXT NOT NULL CHECK (length(name) BETWEEN 1 AND 100),
    checksum TEXT NOT NULL CHECK (length(checksum) = 64 AND checksum NOT GLOB '*[^0-9a-f]*'),
    applied_at TEXT NOT NULL
)
SQL,
                <<<'SQL'
CREATE TABLE storage_metadata (
    singleton_id INTEGER PRIMARY KEY CHECK (singleton_id = 1),
    storage_format_version INTEGER NOT NULL CHECK (storage_format_version > 0),
    state TEXT NOT NULL CHECK (state IN ('initializing', 'active', 'shadow', 'failed')),
    generation INTEGER NOT NULL DEFAULT 0 CHECK (generation >= 0),
    initialized_at TEXT,
    updated_at TEXT NOT NULL
)
SQL,
                "INSERT INTO storage_metadata (singleton_id, storage_format_version, state, generation, updated_at) VALUES (1, 1, 'initializing', 0, CURRENT_TIMESTAMP)",
            ]),
            new SchemaMigration(2, 'identity-and-authorization', [
                <<<'SQL'
CREATE TABLE installation (
    singleton_id INTEGER PRIMARY KEY CHECK (singleton_id = 1),
    installation_id TEXT NOT NULL UNIQUE CHECK (length(installation_id) = 64 AND installation_id NOT GLOB '*[^0-9a-f]*'),
    initialized INTEGER NOT NULL DEFAULT 0 CHECK (initialized IN (0, 1)),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
)
SQL,
                <<<'SQL'
CREATE TABLE roles (
    id TEXT PRIMARY KEY CHECK (id IN ('read-only', 'data-operator', 'api-administrator', 'system-administrator', 'application-administrator')),
    name TEXT NOT NULL CHECK (length(name) BETWEEN 1 AND 128),
    domain TEXT NOT NULL CHECK (domain IN ('backend', 'frontend'))
)
SQL,
                <<<'SQL'
CREATE TABLE role_permissions (
    role_id TEXT NOT NULL REFERENCES roles(id) ON DELETE CASCADE,
    permission TEXT NOT NULL CHECK (permission IN ('admin.manage', 'frontend.read', 'frontend.users.manage', 'data.read', 'data.write', 'metadata.read', 'sql.execute', 'routine.execute')),
    PRIMARY KEY (role_id, permission)
)
SQL,
                <<<'SQL'
CREATE TABLE users (
    id TEXT PRIMARY KEY CHECK (length(id) = 32 AND id NOT GLOB '*[^0-9a-f]*'),
    name TEXT CHECK (name IS NULL OR length(name) BETWEEN 1 AND 120),
    username TEXT NOT NULL CHECK (length(username) BETWEEN 1 AND 128),
    username_canonical TEXT NOT NULL UNIQUE CHECK (username_canonical = lower(username_canonical)),
    mobile TEXT,
    email TEXT,
    password_hash TEXT NOT NULL CHECK (length(password_hash) > 0),
    backend_role_id TEXT REFERENCES roles(id),
    frontend_access INTEGER NOT NULL DEFAULT 0 CHECK (frontend_access IN (0, 1)),
    frontend_role_id TEXT REFERENCES roles(id),
    enabled INTEGER NOT NULL DEFAULT 1 CHECK (enabled IN (0, 1)),
    auth_version INTEGER NOT NULL DEFAULT 1 CHECK (auth_version > 0),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    CHECK (backend_role_id IS NOT NULL OR frontend_access = 1),
    CHECK ((frontend_access = 0 AND frontend_role_id IS NULL) OR (frontend_access = 1 AND frontend_role_id IS NOT NULL))
)
SQL,
                <<<'SQL'
CREATE TABLE api_keys (
    id TEXT PRIMARY KEY CHECK (length(id) = 16 AND id NOT GLOB '*[^0-9a-f]*'),
    owner_user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    name TEXT NOT NULL CHECK (length(name) BETWEEN 1 AND 128),
    secret_hash TEXT NOT NULL UNIQUE CHECK (length(secret_hash) > 0),
    fingerprint TEXT NOT NULL CHECK (length(fingerprint) = 12 AND fingerprint NOT GLOB '*[^0-9a-f]*'),
    enabled INTEGER NOT NULL DEFAULT 1 CHECK (enabled IN (0, 1)),
    revoked_at TEXT,
    created_at TEXT NOT NULL,
    last_used_at TEXT
)
SQL,
                <<<'SQL'
CREATE TABLE api_key_role_assignments (
    api_key_id TEXT PRIMARY KEY REFERENCES api_keys(id) ON DELETE CASCADE,
    role_id TEXT NOT NULL REFERENCES roles(id)
)
SQL,
                <<<'SQL'
CREATE TABLE public_role_assignments (
    role_id TEXT PRIMARY KEY REFERENCES roles(id) ON DELETE CASCADE
)
SQL,
                <<<'SQL'
CREATE TABLE legacy_api_key_role_assignments (
    role_id TEXT PRIMARY KEY REFERENCES roles(id) ON DELETE CASCADE
)
SQL,
                "CREATE INDEX idx_users_enabled ON users(enabled)",
                "CREATE INDEX idx_users_backend_role ON users(backend_role_id)",
                "CREATE INDEX idx_users_frontend_role ON users(frontend_role_id)",
                "CREATE INDEX idx_api_keys_owner ON api_keys(owner_user_id)",
                "CREATE INDEX idx_api_keys_status ON api_keys(enabled, revoked_at)",
                "CREATE INDEX idx_api_key_roles_role ON api_key_role_assignments(role_id)",
                "INSERT INTO roles (id, name, domain) VALUES ('read-only', 'Read Only', 'backend')",
                "INSERT INTO roles (id, name, domain) VALUES ('data-operator', 'Data Operator', 'backend')",
                "INSERT INTO roles (id, name, domain) VALUES ('api-administrator', 'Admin', 'backend')",
                "INSERT INTO roles (id, name, domain) VALUES ('system-administrator', 'System Administrator', 'backend')",
                "INSERT INTO roles (id, name, domain) VALUES ('application-administrator', 'Application Administrator', 'frontend')",
                "INSERT INTO role_permissions (role_id, permission) VALUES ('read-only', 'data.read'), ('read-only', 'metadata.read'), ('read-only', 'sql.execute'), ('read-only', 'routine.execute')",
                "INSERT INTO role_permissions (role_id, permission) VALUES ('data-operator', 'data.read'), ('data-operator', 'data.write'), ('data-operator', 'metadata.read'), ('data-operator', 'sql.execute'), ('data-operator', 'routine.execute')",
                "INSERT INTO role_permissions (role_id, permission) VALUES ('api-administrator', 'data.read'), ('api-administrator', 'data.write'), ('api-administrator', 'metadata.read'), ('api-administrator', 'sql.execute'), ('api-administrator', 'routine.execute')",
                "INSERT INTO role_permissions (role_id, permission) VALUES ('system-administrator', 'admin.manage'), ('system-administrator', 'frontend.users.manage'), ('system-administrator', 'data.read'), ('system-administrator', 'data.write'), ('system-administrator', 'metadata.read'), ('system-administrator', 'sql.execute'), ('system-administrator', 'routine.execute')",
                "INSERT INTO role_permissions (role_id, permission) VALUES ('application-administrator', 'frontend.read'), ('application-administrator', 'frontend.users.manage')",
                "INSERT INTO legacy_api_key_role_assignments (role_id) VALUES ('read-only')",
            ]),
            new SchemaMigration(3, 'administration-registry-and-runtime', [
                <<<'SQL'
CREATE TABLE admin_configuration (
    singleton_id INTEGER PRIMARY KEY CHECK (singleton_id = 1),
    api_port_minimum INTEGER NOT NULL CHECK (api_port_minimum BETWEEN 1 AND 65535),
    api_port_maximum INTEGER NOT NULL CHECK (api_port_maximum BETWEEN 1 AND 65535),
    parser_port_minimum INTEGER NOT NULL CHECK (parser_port_minimum BETWEEN 1 AND 65535),
    parser_port_maximum INTEGER NOT NULL CHECK (parser_port_maximum BETWEEN 1 AND 65535),
    admin_port INTEGER NOT NULL CHECK (admin_port BETWEEN 1 AND 65535),
    bind_address TEXT NOT NULL DEFAULT '127.0.0.1' CHECK (bind_address = '127.0.0.1'),
    authentication_mode TEXT NOT NULL DEFAULT 'session' CHECK (authentication_mode IN ('none', 'session', 'api_key', 'session+api_key')),
    query_timeout_seconds INTEGER NOT NULL CHECK (query_timeout_seconds BETWEEN 1 AND 300),
    api_rate_limit_enabled INTEGER NOT NULL CHECK (api_rate_limit_enabled IN (0, 1)),
    api_rate_limit_requests INTEGER NOT NULL CHECK (api_rate_limit_requests BETWEEN 1 AND 10000),
    api_rate_limit_window_seconds INTEGER NOT NULL CHECK (api_rate_limit_window_seconds BETWEEN 1 AND 86400),
    login_rate_limit_enabled INTEGER NOT NULL CHECK (login_rate_limit_enabled IN (0, 1)),
    login_maximum_attempts INTEGER NOT NULL CHECK (login_maximum_attempts BETWEEN 2 AND 100),
    login_window_seconds INTEGER NOT NULL CHECK (login_window_seconds BETWEEN 60 AND 86400),
    login_lockout_seconds INTEGER NOT NULL CHECK (login_lockout_seconds BETWEEN 30 AND 86400),
    session_idle_timeout_seconds INTEGER NOT NULL CHECK (session_idle_timeout_seconds BETWEEN 60 AND 2592000),
    session_absolute_timeout_seconds INTEGER NOT NULL CHECK (session_absolute_timeout_seconds BETWEEN 300 AND 2592000),
    request_max_body_bytes INTEGER NOT NULL CHECK (request_max_body_bytes BETWEEN 1024 AND 104857600),
    request_default_page_size INTEGER NOT NULL CHECK (request_default_page_size BETWEEN 1 AND 10000),
    request_max_page_size INTEGER NOT NULL CHECK (request_max_page_size BETWEEN 1 AND 10000),
    backup_enabled INTEGER NOT NULL CHECK (backup_enabled IN (0, 1)),
    backup_frequency TEXT NOT NULL CHECK (backup_frequency IN ('hourly', 'daily', 'weekly')),
    backup_time TEXT NOT NULL CHECK (length(backup_time) = 5),
    backup_retention INTEGER NOT NULL CHECK (backup_retention BETWEEN 1 AND 365),
    updated_at TEXT NOT NULL,
    CHECK (api_port_minimum <= api_port_maximum),
    CHECK (parser_port_minimum <= parser_port_maximum),
    CHECK (request_default_page_size <= request_max_page_size),
    CHECK (session_idle_timeout_seconds <= session_absolute_timeout_seconds)
)
SQL,
                <<<'SQL'
CREATE TABLE cors_configuration (
    singleton_id INTEGER PRIMARY KEY CHECK (singleton_id = 1),
    credentials_enabled INTEGER NOT NULL DEFAULT 1 CHECK (credentials_enabled IN (0, 1)),
    updated_at TEXT NOT NULL
)
SQL,
                <<<'SQL'
CREATE TABLE cors_origins (
    origin TEXT PRIMARY KEY CHECK (length(origin) BETWEEN 1 AND 2048),
    position INTEGER NOT NULL UNIQUE CHECK (position >= 0)
)
SQL,
                <<<'SQL'
CREATE TABLE cors_methods (
    method TEXT PRIMARY KEY CHECK (method = upper(method) AND length(method) BETWEEN 1 AND 32),
    position INTEGER NOT NULL UNIQUE CHECK (position >= 0)
)
SQL,
                <<<'SQL'
CREATE TABLE database_server_profiles (
    id TEXT PRIMARY KEY CHECK (length(id) BETWEEN 1 AND 64 AND substr(id, 1, 1) GLOB '[a-z]' AND id NOT GLOB '*[^a-z0-9_-]*'),
    name TEXT NOT NULL CHECK (length(name) BETWEEN 1 AND 128),
    enabled INTEGER NOT NULL DEFAULT 1 CHECK (enabled IN (0, 1)),
    connection_envelope TEXT NOT NULL CHECK (length(connection_envelope) > 0),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
)
SQL,
                <<<'SQL'
CREATE TABLE logical_databases (
    id TEXT PRIMARY KEY CHECK (length(id) BETWEEN 1 AND 64 AND substr(id, 1, 1) GLOB '[a-z]' AND id NOT GLOB '*[^a-z0-9_-]*'),
    name TEXT NOT NULL CHECK (length(name) BETWEEN 1 AND 128),
    server_id TEXT NOT NULL REFERENCES database_server_profiles(id) ON DELETE RESTRICT,
    enabled INTEGER NOT NULL DEFAULT 1 CHECK (enabled IN (0, 1)),
    catalog_envelope TEXT NOT NULL CHECK (length(catalog_envelope) > 0),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
)
SQL,
                <<<'SQL'
CREATE TABLE database_registry_settings (
    singleton_id INTEGER PRIMARY KEY CHECK (singleton_id = 1),
    default_database_id TEXT REFERENCES logical_databases(id) ON DELETE SET NULL,
    generation INTEGER NOT NULL DEFAULT 0 CHECK (generation >= 0),
    updated_at TEXT NOT NULL
)
SQL,
                <<<'SQL'
CREATE TABLE database_availability (
    database_id TEXT PRIMARY KEY REFERENCES logical_databases(id) ON DELETE CASCADE,
    available INTEGER NOT NULL DEFAULT 0 CHECK (available IN (0, 1)),
    updated_at TEXT NOT NULL
)
SQL,
                <<<'SQL'
CREATE TABLE application_runtime (
    singleton_id INTEGER PRIMARY KEY CHECK (singleton_id = 1),
    generation INTEGER NOT NULL DEFAULT 0 CHECK (generation >= 0),
    updated_at TEXT NOT NULL
)
SQL,
                <<<'SQL'
CREATE TABLE application_services (
    service_id TEXT PRIMARY KEY CHECK (service_id IN ('api', 'sqlParser')),
    enabled INTEGER NOT NULL DEFAULT 1 CHECK (enabled IN (0, 1)),
    updated_at TEXT,
    reloaded_at TEXT
)
SQL,
                "CREATE INDEX idx_logical_databases_server ON logical_databases(server_id)",
                "CREATE INDEX idx_logical_databases_enabled ON logical_databases(enabled)",
                "CREATE INDEX idx_database_availability_status ON database_availability(available)",
                "INSERT INTO application_runtime (singleton_id, generation, updated_at) VALUES (1, 0, CURRENT_TIMESTAMP)",
                "INSERT INTO application_services (service_id, enabled) VALUES ('api', 1), ('sqlParser', 1)",
            ]),
            new SchemaMigration(4, 'user-json-shape-preservation', [
                "ALTER TABLE users ADD COLUMN name_present INTEGER NOT NULL DEFAULT 1 CHECK (name_present IN (0, 1))",
                "ALTER TABLE users ADD COLUMN mobile_present INTEGER NOT NULL DEFAULT 1 CHECK (mobile_present IN (0, 1))",
                "ALTER TABLE users ADD COLUMN email_present INTEGER NOT NULL DEFAULT 1 CHECK (email_present IN (0, 1))",
                "ALTER TABLE users ADD COLUMN deleted INTEGER NOT NULL DEFAULT 0 CHECK (deleted IN (0, 1))",
            ]),
            new SchemaMigration(5, 'shadow-import-metadata', [
                <<<'SQL'
CREATE TABLE storage_imports (
    singleton_id INTEGER PRIMARY KEY CHECK (singleton_id = 1),
    migration_id TEXT NOT NULL UNIQUE CHECK (length(migration_id) = 32 AND migration_id NOT GLOB '*[^0-9a-f]*'),
    source_fingerprint TEXT NOT NULL CHECK (length(source_fingerprint) = 64 AND source_fingerprint NOT GLOB '*[^0-9a-f]*'),
    domain_fingerprints_json TEXT NOT NULL,
    consistency_status TEXT NOT NULL CHECK (consistency_status IN ('provisional')),
    completed_at TEXT NOT NULL
)
SQL,
            ]),
            new SchemaMigration(6, 'storage-identity-generation-and-lifecycle', [
                <<<'SQL'
CREATE TABLE storage_metadata_v6 (
    singleton_id INTEGER PRIMARY KEY CHECK (singleton_id = 1),
    storage_format_version INTEGER NOT NULL CHECK (storage_format_version > 0),
    state TEXT NOT NULL CHECK (state IN ('initializing', 'shadow', 'cutover_ready', 'active', 'failed')),
    generation INTEGER NOT NULL DEFAULT 0 CHECK (generation >= 0 AND generation <= 9223372036854775807),
    database_id TEXT NOT NULL UNIQUE CHECK (length(database_id) = 64 AND database_id NOT GLOB '*[^0-9a-f]*'),
    installation_id TEXT CHECK (installation_id IS NULL OR (length(installation_id) = 64 AND installation_id NOT GLOB '*[^0-9a-f]*')),
    authority_id TEXT CHECK (authority_id IS NULL OR (length(authority_id) = 32 AND authority_id NOT GLOB '*[^0-9a-f]*')),
    activation_generation INTEGER CHECK (activation_generation IS NULL OR (activation_generation >= 0 AND activation_generation <= generation)),
    activated_at TEXT,
    lifecycle_updated_at TEXT NOT NULL,
    initialized_at TEXT,
    updated_at TEXT NOT NULL,
    CHECK ((state = 'active' AND authority_id IS NOT NULL AND installation_id IS NOT NULL
        AND activation_generation IS NOT NULL AND activated_at IS NOT NULL)
        OR state <> 'active')
)
SQL,
                <<<'SQL'
INSERT INTO storage_metadata_v6
(singleton_id, storage_format_version, state, generation, database_id, installation_id,
 authority_id, activation_generation, activated_at, lifecycle_updated_at, initialized_at, updated_at)
SELECT singleton_id, storage_format_version,
       CASE WHEN state = 'active' THEN 'initializing' ELSE state END,
       generation,
       '0000000000000000000000000000000000000000000000000000000000000000',
       (SELECT installation_id FROM installation WHERE singleton_id = 1),
       NULL, NULL, NULL, updated_at, initialized_at, updated_at
FROM storage_metadata
SQL,
                'DROP TABLE storage_metadata',
                'ALTER TABLE storage_metadata_v6 RENAME TO storage_metadata',
            ]),
            new SchemaMigration(7, 'api-key-expiration', [
                <<<'SQL'
ALTER TABLE api_keys ADD COLUMN expires_at TEXT
CHECK (
    expires_at IS NULL OR (
        length(expires_at) = 25
        AND substr(expires_at, 5, 1) = '-'
        AND substr(expires_at, 8, 1) = '-'
        AND substr(expires_at, 11, 1) = 'T'
        AND substr(expires_at, 14, 1) = ':'
        AND substr(expires_at, 17, 1) = ':'
        AND substr(expires_at, 20, 6) = '+00:00'
        AND datetime(expires_at) IS NOT NULL
    )
)
SQL,
                "CREATE INDEX idx_api_keys_expiration ON api_keys(enabled, revoked_at, expires_at)",
            ]),
        ];
    }

    public static function latestVersion(): int
    {
        $migrations = self::migrations();
        return $migrations[array_key_last($migrations)]->version;
    }

    /** @return array<string,list<string>> */
    public static function requiredColumns(): array
    {
        return [
            'schema_migrations' => ['version', 'name', 'checksum', 'applied_at'],
            'storage_metadata' => ['singleton_id', 'storage_format_version', 'state', 'generation',
                'database_id', 'installation_id', 'authority_id', 'activation_generation',
                'activated_at', 'lifecycle_updated_at', 'initialized_at', 'updated_at'],
            'storage_imports' => ['singleton_id', 'migration_id', 'source_fingerprint',
                'domain_fingerprints_json', 'consistency_status', 'completed_at'],
            'installation' => ['singleton_id', 'installation_id', 'initialized', 'created_at', 'updated_at'],
            'users' => ['id', 'name', 'username', 'username_canonical', 'mobile', 'email',
                'password_hash', 'backend_role_id', 'frontend_access', 'frontend_role_id',
                'enabled', 'auth_version', 'created_at', 'updated_at', 'name_present',
                'mobile_present', 'email_present', 'deleted'],
            'api_keys' => ['id', 'owner_user_id', 'name', 'secret_hash', 'fingerprint', 'enabled', 'revoked_at', 'created_at', 'last_used_at', 'expires_at'],
            'api_key_role_assignments' => ['api_key_id', 'role_id'],
            'roles' => ['id', 'name', 'domain'],
            'role_permissions' => ['role_id', 'permission'],
            'public_role_assignments' => ['role_id'],
            'legacy_api_key_role_assignments' => ['role_id'],
            'admin_configuration' => ['singleton_id', 'api_port_minimum', 'api_port_maximum',
                'parser_port_minimum', 'parser_port_maximum', 'admin_port', 'bind_address',
                'authentication_mode', 'query_timeout_seconds', 'api_rate_limit_enabled',
                'api_rate_limit_requests', 'api_rate_limit_window_seconds',
                'login_rate_limit_enabled', 'login_maximum_attempts', 'login_window_seconds',
                'login_lockout_seconds', 'session_idle_timeout_seconds',
                'session_absolute_timeout_seconds', 'request_max_body_bytes',
                'request_default_page_size', 'request_max_page_size', 'backup_enabled',
                'backup_frequency', 'backup_time', 'backup_retention', 'updated_at'],
            'cors_configuration' => ['singleton_id', 'credentials_enabled', 'updated_at'],
            'cors_origins' => ['origin', 'position'],
            'cors_methods' => ['method', 'position'],
            'database_server_profiles' => ['id', 'name', 'enabled', 'connection_envelope', 'created_at', 'updated_at'],
            'logical_databases' => ['id', 'name', 'server_id', 'enabled', 'catalog_envelope', 'created_at', 'updated_at'],
            'database_registry_settings' => ['singleton_id', 'default_database_id', 'generation', 'updated_at'],
            'database_availability' => ['database_id', 'available', 'updated_at'],
            'application_runtime' => ['singleton_id', 'generation', 'updated_at'],
            'application_services' => ['service_id', 'enabled', 'updated_at', 'reloaded_at'],
        ];
    }

    /** @return list<string> */
    public static function requiredIndexes(): array
    {
        return ['idx_users_enabled', 'idx_users_backend_role', 'idx_users_frontend_role',
            'idx_api_keys_owner', 'idx_api_keys_status', 'idx_api_keys_expiration', 'idx_api_key_roles_role',
            'idx_logical_databases_server', 'idx_logical_databases_enabled',
            'idx_database_availability_status'];
    }
}
