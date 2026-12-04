# Backup and recovery

The framework provides one application-configuration backup system shared by the
Admin Console and CLI. It extends `ApplicationBackupManager`; it is not a SQL
Server backup engine, scheduler, cloud-sync client, or arbitrary file archiver.

> **Application Backup is not SQL Server Database Backup.** Use SQL
> Server-native full, differential, and transaction-log backups for database
> data and test those restores independently.

## Scope and ZIP format

The official artifact is `backup-<recovery-point-id>.zip`. The current
(format 4, V3) ZIP has exactly:

```text
manifest.json
signature.json
config/auth.json
config/installation.json
config/admin.json
config/authorization.json
config/api-keys.json
database/config/databases.json
```

These are logical paths: the `config/*.json` entries are read from and
restored to the runtime configuration directory (`GENERIC_RUNTIME_CONFIG_DIR`),
and `database/config/databases.json` to its fixed location. The database
registry is backed up as stored — server profiles, databases, the default
database, enabled flags, and every encrypted envelope — and must validate as a
registry. Recovery points of formats 2 and 3 (V2), which contain
`database/config/database.json` instead, remain verifiable and restorable:
restoring one converts its database configuration into the registry and
removes the V2 file, so the result is always a V3 installation. Password
hashes and API-key secret hashes are configuration state, but plaintext
passwords and one-time raw API-key secrets are never stored and therefore cannot
enter a backup. The manifest contains the recovery-point ID, UTC creation time,
application and format versions, application-configuration scope, creation
trigger (`manual` or `scheduled`), non-personal creator type (`user` or
`scheduler`), logical file paths, schema versions, byte sizes, and SHA-256 checksums. It contains no
configuration values or secrets.

The strict allowlist excludes database/signing encryption keys, PHP sessions,
availability/PID/process/lock/rate-limit state, logs, uploads, exports,
temporary files, backup files, unrelated configuration, and SQL Server data.
Runtime availability is host state and is neither backed up nor restored.

## Internal SQLite shadow archives (format 5)

Phase 3.6 adds a separate, inactive backup format for the internal SQLite
`shadow` produced by the controlled JSON migration. It does not replace or
extend `ApplicationBackupManager`: JSON configuration recovery points remain
formats 2 through 4, keep their existing Admin/CLI behavior, and remain the
only operational configuration restore mechanism. JSON remains authoritative
and SQLite activation remains disabled.

A format 5 SQLite shadow archive contains exactly:

```text
manifest.json
signature.json
storage/internal.sqlite
```

Creation uses the SQLite online backup API, not a raw copy of the main database
file. The resulting payload is a consistent snapshot of committed data even
when the source uses WAL or concurrent reads/writes occur. Creation does not
force a source checkpoint and does not alter the source database, WAL, or SHM
files. Only a schema-valid Phase 3.5 `shadow`, with its provisional migration
record and all eight domain fingerprints, is accepted.

The format 5 manifest records schema/migration metadata and the payload's size
and SHA-256 checksum. The canonical manifest is signed with the same external
backup-signing-key mechanism using HMAC-SHA256. Verification validates the
strict ZIP allowlist, signature, checksum, SQLite header, migration history and
checksums, required schema, storage metadata, shadow import metadata,
foreign-key integrity, and `PRAGMA quick_check`. Unsupported future schemas,
corrupt payloads, linked entries, traversal, and unexpected content fail
closed.

Format 5 archives are signed but **not encrypted**. Their database payload may
contain password/API-key hashes and opaque encrypted SQL Server envelopes.
Signature and checksum protection provide authenticity and integrity, not
confidentiality. Store these archives in access-controlled owner-restricted
storage, use organization-approved encryption at rest and for off-host transfer
when policy requires it, and keep signing and credential-encryption keys in
separate custody. Neither key is included in the archive.

Format 5 is limited to migration/shadow recovery before authority publication.
It cannot restore an active authority, operational generation registry or
activation journal. Format 6 is the separate encrypted operational snapshot
for an already active SQLite authority and is restored only into protected
staging. The formats are intentionally non-interchangeable; neither format
activates storage or replaces the authoritative JSON recovery workflow while
JSON mode remains active.

Restore is staging-only. It verifies the archive before writing, creates a new
private staging directory, validates the staged database again, and preserves
the `shadow` state, generation, and migration metadata. It refuses existing
destinations and never overwrites configured storage, activates SQLite, changes
runtime mode, converts data back to JSON, or modifies live JSON configuration.
Failure cleanup is limited to operation-owned temporary or newly staged files.

The SQLite snapshot path requires both PDO SQLite and the PHP `SQLite3` online
backup API. Use a protected local filesystem: network shares are unsupported.
Linux should enforce `0700` directories and `0600` files; Windows deployments
must apply equivalent NTFS ACLs. Atomic publication/staging renames require the
temporary and final locations to share a filesystem. Validate open-handle,
antivirus, disk-full, interruption, and service-identity behavior on the actual
IIS/Windows or PHP-FPM/Linux deployment before relying on the workflow. Format
5 currently inherits the safe ZIP reader's 5 MiB per-entry limit; an oversized
shadow is rejected without an unsafe raw-copy fallback.

## Integrity and authenticity

SHA-256 file checksums detect missing or changed content. A HMAC-SHA256
signature over the canonical manifest proves that the recovery point was
produced with this installation's trusted backup-signing key. The signing key is
resolved from `GENERIC_BACKUP_SIGNING_KEY` (base64, 32 bytes),
`GENERIC_BACKUP_SIGNING_KEY_FILE`, or the owner-restricted
`runtime/secrets/backup-signing.key`; it is never written to the ZIP, manifest,
signature document, database configuration, logs, or Admin response.

The database encryption key is also separate. Verification for recovery
requires both the backup signing key and the matching
`GENERIC_SQL_API_ENCRYPTION_KEY`. A missing or wrong key fails safely. Preserve
both keys through separate approved custody channels. Authenticity protects
portable artifacts from modification; it does not protect live files against a
privileged infrastructure administrator who can replace application code,
configuration, or keys.

ZIP processing has no optional PHP extension dependency. Only stored entries
are accepted. Validation rejects corrupt archives, encryption/compression,
duplicate or unexpected entries, `..` traversal, absolute/UNC/drive paths,
backslashes, linked entries, malformed local/central records, CRC mismatches,
oversized entries, excessive total expansion, and excessive archive/entry
counts. Untrusted ZIPs are never extracted into live configuration.

## Admin Console workflow

Only a session-authenticated System Administrator (shown as **Super Admin**) can
reach **Backup & Recovery**. The backend enforces `admin.manage`; hiding controls
is not the security boundary. Creation, download, upload/preview, and restore
actions are CSRF protected and use the normal sanitized Admin error model.

**Create Backup** acquires the shared lifecycle lock, validates the allowlist and
keys, builds and signs the manifest, writes a private temporary ZIP, verifies it,
and atomically publishes it. The browser receives the completed ZIP as a Blob
and invokes its normal download/save behavior. No server path is exposed.

**Restore Backup** is a standard `<input type="file" accept=".zip">`. The browser
and operating system provide the native Windows/Linux picker. Selection uploads
the ZIP into a controlled owner-restricted temporary area, but never restores it.
The server verifies structure, signature, manifest, checksums, JSON schemas, the
encrypted database envelope, and key compatibility, then returns a secret-free
preview showing changed/unchanged files, versions, compatibility, and
verification/authenticity state. A second explicit **Restore Configuration**
confirmation is mandatory.

The browser preserves the verified upload token through confirmation and captures
the restore button before awaiting the native dialog. Confirming immediately
shows **Restoring configuration...**, prevents a duplicate submission, and sends
only the server-issued token. Success is displayed only after activation and the
health callback complete. A safe failure includes the response request ID. If a
restored `auth.json` invalidates the current session through identity, role,
enabled-state, or `authVersion` changes, the console returns to sign-in without
bypassing session validation.

Confirmed restore re-verifies the upload, validates every staged value, and activates configuration under the
shared lock using the existing atomic per-document writer. If any activation or
post-restore configuration/encryption health check fails, the prior complete
configuration set is rewritten and the operation reports failure. Sessions,
runtime state, logs, and SQL Server data are untouched.

Recovery-point history is file-backed and exposes only ID, filename, timestamp,
size, application/format version, recovery-point type, and verification and
authenticity results. Version-2 recovery points without creation metadata remain
valid and are shown as **Legacy**. No database or in-process scheduler is introduced. Uploaded restore
files are short-lived and cleaned after restore/failure or expiry.

## Manual and scheduled recovery points

Configuration changes do not automatically create a backup. User,
authentication, authorization, API-key, database, runtime, security, and restore
mutations proceed through their existing validation, atomic-write, and audit
paths without creating or requiring a recovery point.

Recovery points are created manually or by the configured scheduler. Manual
creation records `trigger=manual` and `createdBy=user`. The operating system can
invoke the scheduled CLI, which records `trigger=scheduled` and
`createdBy=scheduler`. The application does not run a PHP daemon and saving a
schedule does not install an operating-system task.

The Admin **Automatic Backups** settings are stored in `admin.json` (schema
version 6) in the runtime configuration directory: `enabled` is boolean, `frequency` is `hourly`, `daily`, or
`weekly`, `time` is `HH:MM`, and `retention` is an integer from 1 through 365.
The page reports the latest scheduled attempt and the next configured run.

The shared lock serializes backup/restore operations; existing configuration
locks serialize their mutations. Temporary names are never reported as recovery
points, so interrupted creation/restore cannot expose a completed artifact.

## CLI

All paths must be absolute and resolve beneath the repository's dedicated
`backups/` directory:

```text
php scripts/application-backup.php create <absolute-new-backup.zip>
php scripts/application-backup.php scheduled-create
php scripts/application-backup.php verify <absolute-backup.zip>
php scripts/application-backup.php stage-restore <absolute-backup.zip> <absolute-new-target>
```

`create` produces and re-verifies a caller-selected manual ZIP.
`scheduled-create` reads the validated schedule, refuses to run when disabled,
and uses the managed backup directory and shared recovery service. Configure it
in Windows Task Scheduler or Linux cron/systemd at the desired interval; the OS
controls when it runs. `verify` modifies nothing.
`stage-restore` consumes the ZIP directly and copies only the verified allowlist,
manifest, and signature into a new staging directory under `backups/`. Manual extraction
is neither required nor supported.

Example Linux cron entry (daily at 02:00, with absolute paths):

```cron
0 2 * * * /usr/bin/php /opt/generic-sql-api/Backend/scripts/application-backup.php scheduled-create
```

A systemd timer may invoke the same command. On Windows, create a Task Scheduler
task whose program is the production `php.exe` and whose arguments are the
absolute script path followed by `scheduled-create`. Run it as the restricted
application service identity, set the Backend directory as **Start in**, and
provide the same signing/encryption-key environment available to the hosted
application. Align the OS trigger with the saved frequency/time; the saved
configuration validates and reports intent but does not wake or install a task.

## System Health

The Admin `admin.health` response carries a `backup` check built from this same
service; the System Health page does not display it. It verifies
only the newest recovery point (signature, checksums, and schema, without
requiring the database key) and reports the recovery-point count, latest backup
time, schedule, next run, and last scheduled attempt. Its states are `healthy`
(`verified`), `not_configured` (`no_backups`: no recovery point yet, which is not
a failure), `degraded` (`backup_failed`, `backup_overdue`), and `unhealthy`
(`storage_unavailable`, `configuration_invalid`, `verification_failed`,
`signing_key_unavailable`). Backup state never changes the overall System Health
status or readiness, never creates storage, backups, or keys, and never returns
paths or key material. See [Monitoring and Health](Monitoring-and-Health.md).
For the IIS identity, NTFS permissions, and Task Scheduler notes, see
[Windows Server IIS deployment](Windows-IIS-Deployment.md#21-backups-and-restore).

## Audit events

Structured JSONL audit records include request ID and safe actor context where
available. Events include `backup.created`, `backup.verified`, `backup.failed`,
`backup.scheduled.failed`, `restore.previewed`, `restore.started`,
`restore.completed`, and `restore.failed`. Records may contain operation,
outcome, reason, and recovery-point ID, but never archives, full configuration,
paths, passwords, keys, raw API keys, decrypted credentials, or sessions.
The separate Admin operational log records the detailed preview, confirmation,
activation, and health-check lifecycle for troubleshooting.

## Storage, retention, and operations

Runtime recovery points are stored in the Backend repository's dedicated
`backups/` directory. The directory is tracked only through `.gitkeep`; all
generated ZIPs, restore uploads, schedule status, and staging artifacts are
ignored by Git. Path resolution rejects destinations outside this directory,
including traversal and symlink escapes. Keep the Backend repository itself
outside public document roots and restrict the `backups/` directory to the
application service identity.
After each successful manual or scheduled creation, retention keeps the newest
configured number of valid managed recovery points. The just-created recovery
point is protected, invalid/unrelated files are ignored, and deletion is limited
to recognized recovery-point filenames inside the managed directory. Failed
scheduled attempts produce audit/operational records and status but no fake
Verified recovery point. The framework has no cloud synchronization, internal
scheduler daemon, or remote deletion feature. Copy verified ZIPs to access-separated
off-host and, where policy requires, immutable/offline organizational storage.
Apply NTFS ACLs on Windows or owner-only `0700` directories and `0600` files on
Linux. Define retention from recovery objectives, regulation, and tested
destruction policy.

After a disaster, deploy the matching trusted application release, provision
the backup signing and database encryption keys separately, verify the ZIP,
preview/stage it, restore configuration, start with empty sessions and fresh
runtime availability, then validate authentication, authorization, audit
logging, database connectivity, API/Parser health, and representative reads and
writes. Restore SQL Server independently when database recovery is required.

Production validation must still exercise IIS/NTFS and Nginx/PHP-FPM/POSIX
identities, browser download/file-picker behavior, key custody and rotation,
off-host transfer, interrupted operations, full host rebuild, and an isolated
end-to-end restore. A backup is proven only after a successful restore exercise.

## Isolated active SQLite format 6

Phase 3.7B-8B adds a separate, synthetic-harness-only active SQLite backup and
staged-recovery library. It is not called by this document's scheduler, Admin
Console, HTTP/CLI routes, startup, health checks, or production backup service.
Format 5 remains the unchanged plaintext shadow format; format 6 is never
accepted as format 5 and is not a replacement for the current JSON recovery
points while JSON remains authoritative.

Format 6 is a strict non-compressed streaming container. It contains one
canonical manifest, one HMAC-SHA256 manifest authenticator, and one
chunk-framed encrypted SQLite payload. It has no extractable entry names or
path resolution. The manifest binds the backup, deployment, installation,
database, authority, activation operation, authority-key version, schema,
snapshot storage and activation generations, activation time, external
registry record, committed journal head, payload lengths and SHA-256 digests,
creation time, and cryptographic key identifiers. Unknown or missing fields,
unsupported versions, and inconsistent metadata fail closed.

The payload uses libsodium's XChaCha20-Poly1305 secretstream construction with
a new random header/nonce for every encryption and 1 MiB plaintext chunks. The
manifest is authenticated with a separate HMAC key and binds the ciphertext
digest. Backup encryption and authentication keys must each contain at least
256 bits and must be distinct from each other and from authority, registry,
journal, maintenance, approval, and database-credential keys. Archives contain
key identifiers only. Key custody, escrow, rotation, and revocation remain a
deployment-control responsibility; this phase does not invent a production
secret provider. Restoring an older key version requires separately approved
key recovery, never an embedded archive key.

Before snapshotting, the library validates the active database, all eight
domains, authority format 2, external generation, and the complete committed
activation journal. SQLite's online-backup API creates the snapshot while WAL
writes may continue. It uses a 5000 ms busy timeout and three bounded attempts.
The snapshot is then independently validated, and authority, registry, and
journal fingerprints are re-read after encryption. A concurrent ordinary
database write may make the snapshot generation differ from the source's later
generation; the manifest deliberately records the validated snapshot's actual
generation. A concurrent authority/registry/journal transition makes the
binding ambiguous and fails the operation.

Restore authenticates the manifest before using its metadata, decrypts in
bounded chunks into an owner-restricted operation directory, and validates the
SQLite header, migration history/checksums, schema, integrity, foreign keys,
active lifecycle, identities, generations, and all eight domains. It then
publishes only a new non-operational staging directory. It never overwrites an
active database, publishes authority, changes the external registry or journal,
switches runtime storage, or falls back to JSON. The read-only planner reports
whether the candidate matches current authority, is older than trusted
generation, needs authority reconciliation or registry re-anchoring, lacks
trusted state, conflicts in identity, or needs manual approval. Staging is not
operational recovery.

Memory use is bounded primarily by the SQLite native online-backup operation,
one 1 MiB encryption/decryption chunk, and small control documents. Temporary
disk requires approximately one plaintext snapshot plus one encrypted payload
during creation, and one decrypted database during staging. Synthetic tests
with a payload above the old 5 MiB format-5 limit record archive bytes,
duration, restore-validation duration, and the 1 MiB chunk ceiling. These are
test observations, not production capacity or recovery-time guarantees.

Publication uses an owner-restricted same-filesystem temporary file, file
flush, no-replace hard-link publication, read-back authentication, and POSIX
parent-directory synchronization. Restore similarly uses an explicitly new
owner-restricted directory. PHP cannot portably synchronize Windows directory
metadata, and neither WSL tests nor these calls prove power-loss durability,
NTFS ACL behavior, antivirus/open-handle behavior, retention, off-host
immutability, or production recovery objectives. Those remain release gates.

The inactive evidence and recovery-authorization requirements are defined in
[Internal SQLite production qualification](Internal-SQLite-Production-Qualification.md).
Phase 3.7B-8C does not connect format 6 to scheduling or promote staged data.

For a multi-server deployment, the single fenced storage owner is responsible
for snapshot creation. Application nodes never copy SQLite/WAL files. Owner
replacement, external-generation reconciliation, a successor authority epoch,
and cluster-wide restart are described in
[Internal SQLite multi-server architecture](Internal-SQLite-Multi-Server-Architecture.md).
