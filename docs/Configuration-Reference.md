# Configuration reference

## Ownership and precedence

Framework code configuration is tracked under `config/`. Deployment runtime
configuration is JSON owned by the installation and should be stored outside
the code tree. `GENERIC_RUNTIME_CONFIG_DIR` selects that directory; when it is
unset, development falls back to `Backend/config`.

Configuration precedence is feature-specific:

1. Explicit supported environment variables override the corresponding runtime
   value where the source code documents an override.
2. Valid runtime JSON supplies installation settings.
3. Bootstrap defaults in `RuntimeConfiguration` apply when the runtime files are
   first created.

Environment variables are not loaded from a repository `.env` file. Set them
through the host service/FastCGI/FPM configuration or an approved secret store.

## Runtime configuration files

The canonical file list and bootstrap defaults are defined by
[`RuntimeConfiguration`](../app/Configuration/RuntimeConfiguration.php).

| File | Schema | Purpose | Backup |
|---|---:|---|---|
| `installation.json` | 1 | Installation identity and setup state | Included |
| `auth.json` | 4 | Local identities and password hashes | Included |
| `authorization.json` | 4 | Fixed role definitions and public/legacy assignments | Included |
| `api-keys.json` | 3 | Managed API-key metadata and hashes | Included |
| `admin.json` | 6 | Server, CORS, authentication, runtime, and backup settings | Included |
| `access-scopes.json` | 1 | Optional access-scope policy | Included when present |
| `database-state.json` | 2 | Per-database runtime availability | Excluded |
| `application-runtime-state.json` | 1 | API and SQL Parser enable/reload state | Excluded |

The SQL Server registry is stored in `database/config/databases.json` beside the
legacy V2 path unless the deployment uses the repository's supported path
layout. Server credentials are encrypted individually. Refer to
[database integration](Database-Integration.md).

## Tracked code configuration

- `config/app.php`: configured name, version, timezone, and application limits.
- `config/constants.php`: code and runtime path constants.
- `config/sql-resources.php`: SQL Resource discovery root and exclusions.
- `config/*.example.json` and `database/config/database.example.json`: safe
  structure examples, not live configuration.

## Environment variables

The application reads the following documented variables directly or through
security/runtime configuration:

| Variable | Purpose | Sensitivity |
|---|---|---|
| `GENERIC_APP_ENV` | `development` or `production` behavior | Non-secret |
| `GENERIC_RUNTIME_CONFIG_DIR` | External runtime JSON directory | Path-sensitive |
| `GENERIC_SQL_API_ENCRYPTION_KEY` | Database credential encryption/decryption | Secret |
| `GENERIC_BACKUP_SIGNING_KEY` | Application-backup manifest signing, when supplied through the environment | Secret |
| `GENERIC_BACKUP_SIGNING_KEY_FILE` | Path to the protected backup-signing key file | Secret path |
| `GENERIC_ADMIN_ENABLED` | Enables the protected Admin boundary | Non-secret, security-relevant |
| `GENERIC_ADMIN_BASE_PATH` | Explicit Admin URL prefix behind a proxy | Non-secret |
| `GENERIC_ADMIN_CONFIG_PATH` | Supported explicit `admin.json` path used by the configuration repository | Path-sensitive |
| `GENERIC_API_ALLOWED_ORIGINS` | Exact API CORS origin override | Non-secret |
| `GENERIC_ALLOW_ANONYMOUS_PRODUCTION` | Explicit production opt-in for `none` authentication | Security-critical |
| `GENERIC_FRONTEND_DASHBOARD_CONFIG_DIR` | Authorized chart-configuration persistence directory | Path-sensitive |
| `GENERIC_SQL_API_KEY` | Legacy API key when that compatibility mode is deliberately used | Secret |
| `GENERIC_MAX_RESULT_ROWS` | Validated limit for unpaginated data reads | Non-secret |
| `GENERIC_SESSION_IDLE_TIMEOUT`, `GENERIC_SESSION_ABSOLUTE_TIMEOUT` | Validated session lifetime overrides | Non-secret, security-relevant |
| `GENERIC_LOGIN_MAX_ATTEMPTS`, `GENERIC_LOGIN_WINDOW_SECONDS`, `GENERIC_LOGIN_LOCKOUT_SECONDS` | Validated login-throttling overrides | Non-secret, security-relevant |
| `DB_QUERY_TIMEOUT_SECONDS` | Validated database query timeout override | Non-secret |
| `GENERIC_LOG_DIR` | General/security log destination used by applicable logger | Path-sensitive |
| `GENERIC_OPERATIONAL_LOG_DIR` | Operational subsystem log destination | Path-sensitive |
| `GENERIC_SECURITY_STORAGE_DIR` | Rate-limit and related security state | Path-sensitive |

Deployment templates may pass additional standard FastCGI/FPM variables such as
`PHPRC`; those belong to the runtime host rather than the application contract.
Always confirm variable usage in source and the selected deployment template.

## Permissions and storage safety

Runtime JSON writes use shared/exclusive lock files and atomic replacement.
POSIX runtime files are restricted to mode `0600` where supported and directories
to `0700`; Windows deployments must enforce equivalent NTFS ACLs. The code tree
should be read-only to PHP workers. Do not place runtime JSON, sessions, keys,
logs, backups, or database credentials under a public document root.

## Sensitive configuration

Passwords, API-key secrets, session identifiers, encryption keys, signing keys,
and database credentials must not be committed or logged. Passwords and managed
API-key secrets are stored as hashes. Database credentials use AES-GCM encrypted
envelopes bound to their owning registry entry.

The encryption key is deliberately separate from encrypted registry data. Losing
that key makes existing encrypted credentials unrecoverable. Do not generate a
replacement key for existing ciphertext.

## Backup inclusion and exclusion

Application backups include validated configuration and the encrypted database
registry. They exclude encryption and signing keys, sessions, availability and
process state, rate-limit state, logs, exports, temporary files, existing backup
files, and SQL Server data. See [backup and recovery](Backup-and-Recovery.md).

## Validation

Repositories validate complete schema versions and migrate supported older
formats. Invalid or incomplete JSON fails closed. Use the Admin Console for
supported mutations, retain a verified application backup before changes, and
run `php scripts/validate-production.php` for production configuration checks.
