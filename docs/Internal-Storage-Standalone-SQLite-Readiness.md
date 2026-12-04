# Standalone SQLite internal-storage readiness

## Status and approved architecture

The approved current target is one authoritative Framework application server
using SQLite for framework-owned internal operational state. SQL Server remains
the application/business-data engine. The server may run many concurrent IIS
FastCGI or PHP-FPM workers; "single server" never means "single PHP process."

This phase provides inactive integration evidence only. JSON remains the
operational authority, `StorageRepositoryFactory` remains JSON-only, and the
`sqlite_activation_not_implemented` guard remains in force. No startup, HTTP,
Admin, SQL Parser, application database driver, or live configuration path
selects SQLite.

Multi-server SQLite ownership and distributed-protocol work is retained as
research for the future multi-server roadmap. It is not a prerequisite for the
approved standalone profile. A future multi-server release requires a
separately approved shared-storage architecture, currently expected to use
PostgreSQL or another client/server store.

## Eight-domain readiness matrix

| Domain | SQLite repository | Offline migration | Candidate runtime consumer | Security boundary | Readiness |
|---|---|---|---|---|---|
| Installation | `SqliteInstallationRepository` | Exact JSON document import | `SetupService` accepts injected contract | 64-hex installation identity; one-shot initialization | Inactive functional |
| Users/authentication | `SqliteUserRepository` | Password hashes preserved; plaintext never imported | Auth/user services accept injected contract | One-way password hashes; enabled state and auth version | Inactive functional |
| API keys | `SqliteApiKeyRepository` | Hashes, fingerprints, lifecycle and optional expiry preserved | `ApiKeyService` accepts injected contract | One-way secret hashes; revocation; canonical UTC expiration | Inactive functional |
| Authorization | `SqliteAuthorizationRepository` | Roles and assignments preserved | `AuthorizationService` accepts injected contract | Existing role/permission validator | Inactive functional |
| Admin configuration | `SqliteAdminConfigurationRepository` | Validated settings and ordered CORS values | Admin/security services accept injected contract | Strict schema; no credential material | Inactive functional |
| Database registry | `SqliteDatabaseRegistry` | Existing encrypted envelopes preserved | Registry readers accept injected contract | Independent encryption key; bound envelopes; no plaintext credentials | Inactive functional |
| Database availability | `SqliteDatabaseAvailabilityManager` | Per-database state preserved | Middleware/managers accept injected contract | Registry-bound database identifiers | Inactive functional |
| Application runtime | `SqliteApplicationRuntimeManager` | Service state and generation preserved | Runtime middleware/managers accept injected contract | Transactional service controls | Inactive functional |

All eight domains have working SQLite repository implementations and are
composed by `SqliteStorageContextBuilder` with one process-local connection and
one shared `SqliteTransactionManager`. The isolated `SqliteRuntimeComposer`
validates an already-active database and authenticated authority record. It is
functional in tests but is not wired to production.

## Schema and API-key expiration

The current inactive schema is version 7. It contains storage identity,
installation identity, lifecycle, global generation, normalized domain tables,
foreign keys, uniqueness constraints, migration checksums, and encrypted
database-registry envelope columns. Resource revisions and distributed
idempotency metadata remain separate inactive protocol tables; they are not a
parallel copy of domain state.

Migration 7 adds nullable `api_keys.expires_at` and an enabled/revoked/expiry
index. Timestamps use canonical PHP `DATE_ATOM` UTC form ending in `+00:00`.
Existing rows receive `NULL` and remain valid until disabled or revoked. An
expiry at the current instant is expired. Invalid and non-UTC values are
rejected. Authentication requires enabled, non-revoked, unexpired state and a
valid secret hash; revocation wins regardless of expiration.

Migration application remains explicit and offline. Runtime composition never
applies pending migrations.

## Fresh installation sequence

`SqliteInstallationInitializer` is functional in isolated tests:

1. validate an absolute destination on supported local storage;
2. require a protected, owner-controlled parent directory;
3. acquire a no-replace operation directory;
4. exclusively create a staging database and apply the schema;
5. create random database and installation identities;
6. seed secure defaults for all eight domains;
7. hash the supplied first-administrator password and create the administrator
   in the same outer transaction as installation completion;
8. advance global generation once for the composite mutation;
9. validate schema, constraints and every domain;
10. transition to `cutover_ready`, checkpoint WAL, fsync, and atomically publish
    without replacing an existing destination.

There is no default administrator password, plaintext password persistence,
secret-bearing result, automatic reinitialization, or partially active result.
Failure removes only operation-owned staging artifacts and is retry-safe. The
initializer is not connected to first boot.

## Existing-install JSON migration

The offline coordinator is functional against disposable copies. Its contract
requires an authenticated maintenance lease, complete writer-drain evidence,
source fingerprint, consistent snapshot, validated JSON documents, SQLite
import, canonical eight-domain comparison, source revalidation, shadow
verification, signed migration attestation, and `cutover_ready` preparation.

For the standalone profile, no distributed storage-owner fencing is required.
Complete local writer drain remains mandatory because API, Admin, CLI/runtime
control, schedulers, backup jobs, SQL Parser, and already-running PHP requests
can otherwise mutate JSON. Stale requests must finish or be terminated before
the final snapshot. Duplicate destinations, source changes, partial imports,
invalid credentials, interrupted publication, and second activation fail
closed. Live JSON files are never modified by the migration tooling.

## Runtime composition

The candidate runtime path is explicit and inactive:

`SqliteRuntimeCompositionRequest` → existing-file/path validation → read-only
preflight → complete schema and lifecycle validation → authenticated authority
binding → reopen read/write → repeat identity checks → build one
`InternalStorageContext`.

It never creates a database, initializes schema per request, chooses a backend
from an HTTP value, or falls back to JSON. A future production integration must
create this context once per worker/request composition boundary and inject the
eight contracts into every current consumer. It must not modify the
application-data `database/drivers/SQLiteDriver.php`.

`StandaloneSqliteReadiness` is a read-only evidence aggregator for the future
cutover command. It accepts only `single_server_sqlite`, requires schema/domain/
credential validation, writer-drain, backup/recovery, operator approval, and no
conflicting activation. JSON migration additionally requires source snapshot
and migration-attestation fingerprints. It performs no activation.

## Local concurrency and transactions

Each worker opens a non-persistent connection with foreign keys enabled, WAL
mode, `synchronous=FULL`, trusted schema disabled, and a bounded 5000 ms busy
timeout. `BEGIN IMMEDIATE` serializes writers. Reads continue under WAL.

Nested repository writes join the owning transaction. A nested failure poisons
the outer transaction. Exactly one successful outer mutation advances global
generation once; rollback does not advance it. Multi-process tests exercise
concurrent writers, contention, timeout, WAL recovery, abrupt worker exit,
generation overflow, composite rollback, idempotency, and revision conflicts.
There is no unlimited retry or hidden mutation replay; `SQLITE_BUSY` is exposed
after the bounded SQLite timeout.

## Authentication and credential security

- Passwords use one-way password hashes and are never reversibly encrypted.
- Managed API-key secrets are generated server-side, stored only as password
  hashes, and delivered once through the separately qualified channel.
- API-key fingerprints are non-secret audit identifiers.
- Disabled, revoked, expired, malformed, missing-owner, and disabled-owner keys
  fail closed.
- SQL Server connection profiles and catalogs remain authenticated encrypted
  envelopes bound to their logical identifiers.
- The registry encryption key is independent of SQLite and is not stored in
  the database.
- Runtime composition fails when encrypted envelopes exist but the independent
  key is unavailable or incorrect.
- Logs and readiness reports contain no passwords, API-key secrets, connection
  credentials, encryption keys, or raw storage identities.

Rotation updates the intended bound envelope only; tests verify unrelated
registry envelopes are unchanged.

## Database registry compatibility

Synthetic tests cover server profiles, logical database profiles, parent-child
foreign keys, enable/disable state, default database selection, deletion
restrictions, availability state, encrypted SQL Server credentials/catalogs,
registry generation and global storage generation. They perform no SQL Server
connection. Plaintext synthetic passwords and catalogs are absent from SQLite
bytes.

## Backup and recovery

The isolated format-6 active backup implementation uses SQLite online backup,
WAL-consistent snapshots, XChaCha20-Poly1305 secretstream encryption, separate
HMAC authentication, independent key identifiers/material, canonical manifests,
identity/schema/generation binding, corruption detection, and no-replace
publication. Restore decrypts only into protected non-operational staging and
validates integrity, schema and authority metadata.

Standalone operational recovery must:

1. stop and prove drainage of every application writer;
2. verify archive authentication and selected backup identity;
3. restore into a protected staging directory;
4. validate SQLite integrity, schema, domains and credential envelopes;
5. compare authority and generation with trusted current evidence;
6. obtain explicit recovery approval;
7. publish replacement authority/state through the controlled recovery journal;
8. restart workers only after final validation.

This phase does not restore live storage. After activation there is no automatic
fallback to old JSON. Recovery uses an authenticated SQLite backup or a
separately approved reverse migration with explicit consistency controls.

## Platform requirements

### Windows Server, IIS and FastCGI

- Use a local NTFS volume, never SMB/NFS, for the authoritative database.
- Grant the dedicated IIS application-pool identity only the protected storage
  directory and database/WAL/SHM access it needs.
- Deny interactive/shared identities and inherited broad write ACLs.
- Ensure every FastCGI worker can create and lock WAL/SHM files.
- Grant the separately identified backup process only its required source and
  destination permissions.
- Qualify antivirus, indexing, backup agents, file locking, disk-full behavior,
  abrupt worker termination, service restart ordering, and restore replacement.

### Linux, Nginx and PHP-FPM

- Use local ext4 or XFS, never NFS/SMB, for the authoritative database.
- Run PHP-FPM under a dedicated application identity with a `0700` directory
  and `0600` database/WAL/SHM files (or an equally restrictive approved ACL).
- Ensure all pool workers share the intended UID/GID and no unrelated service
  can write the directory.
- Separate and minimize backup identity permissions.
- Stop ingress, drain/terminate workers, complete migration/recovery, then
  restart PHP-FPM before Nginx accepts traffic.
- Qualify disk-full, power-loss, abrupt termination, WAL recovery, antivirus or
  endpoint agents, backup agents and restore ordering on the target platform.

Current evidence is PHP 8.4/SQLite 3.53.4 under WSL2. WSL2 is neither native
Windows Server/IIS nor native supported-Linux production qualification. No
native Windows or Linux qualification was performed in this phase.

## Activation and rollback safety

A future standalone activation command must require the supported profile,
verified installation/database identity, complete version-7 schema, valid
migration attestation when applicable, revalidated source snapshot, complete
local writer drain, consistent generation, valid credential envelopes,
verified backup/recovery readiness, authenticated operator approval, and no
conflicting activation. It must atomically publish one authority and leave
exactly one authoritative backend.

Before activation, cancellation may remove only disposable staging artifacts.
During activation, recovery follows the authenticated activation journal and
authority metadata. After activation, old JSON is stale and cannot be selected
automatically. The current production guard remains unchanged, so no activation
is possible in this phase.

## Test evidence and remaining blockers

Automated evidence covers schema/checksums, version-6 upgrade, version-7 fresh
installation, all repositories, JSON migration/shadow comparison, isolated
composition, multi-process transactions, generation consistency, authentication,
expiration boundaries, encrypted registry state, online backup/staged restore,
activation failure/recovery, unsupported profile rejection and production
isolation.

Production activation is **not ready** until all of these are approved and
completed:

1. production dependency-injection wiring for every listed consumer;
2. a real maintenance/drain controller for IIS and PHP-FPM;
3. native target-platform filesystem, concurrency, crash and recovery tests;
4. production encryption/authority/approval key custody and rotation;
5. approved backup destination, retention, monitoring, restore drill, RPO/RTO;
6. operational migration and activation commands with release-gated review;
7. monitoring, alerting and runbooks for busy timeout, corruption, disk space,
   backup failure and authority mismatch;
8. an explicit irreversible-authority acknowledgement and rollback drill.

The distributed protocol, trust-provider, fencing and multi-server documents
remain preserved as inactive future-roadmap research. They do not authorize or
block a correctly qualified single-server SQLite deployment.
