# Internal SQLite storage foundation

Framework is preparing an internal SQLite database for application-owned
configuration. This future database is a control store only. Microsoft SQL
Server remains the only business-data engine and continues to execute API
queries, writes, routines, metadata operations, and SQL Resources.

## Current status

**SQLite is not yet an operational configuration backend.** Runtime
configuration, users, API keys, authorization, and the database registry still
use their existing JSON stores. Selecting SQLite reports that activation is not
implemented; it does not initialize a database or silently fall back.

Phase 3.1 provides capability detection and path validation. Phase 3.2 adds
domain-specific [storage interfaces](Storage-Interfaces.md). Phase 3.3 adds an
inactive connection, transaction, migration, and validation foundation. Phase
3.4 adds inactive implementations of all eight storage domains for parity and
transaction testing. Existing JSON repositories remain the only operational
implementations. No application request initializes SQLite and no JSON data is
imported.

Phase 3.5 adds an explicit JSON-to-SQLite shadow-copy and verification
subsystem. It has no startup, request, setup, repository-factory, or capability
detection integration. Creating a shadow does not select it as storage, and
JSON remains authoritative.

Phase 3.6 adds explicit backup, verification, and staging-only restore support
for a Phase 3.5 shadow database. These operator-invoked library operations do
not register an application route or CLI command, replace JSON, activate
SQLite, or provide a production cutover procedure.

Phase 3.7B-1 adds an immutable eight-domain `InternalStorageContext`, retains a
JSON-only operational factory, and routes eligible service, middleware, Admin,
database-resolution, runtime, security, and backup-schedule dependencies
through storage contracts. Isolated tests can inject explicitly initialized
SQLite repositories into these consumers. Production still constructs JSON,
and selecting SQLite still fails with `sqlite_activation_not_implemented`.

A repository-level static guard detects new direct internal-domain JSON access.
Its documented allowlist retains the JSON adapters, legacy migration and backup
code, JSON-specific health/bootstrap paths, and legitimate non-domain JSON.
Startup, installation, authority, migration, and application database-driver
behavior are unchanged.

Phase 3.7B-2 advances the inactive schema to version 6. An ordered,
checksum-protected migration assigns each explicitly initialized or explicitly
upgraded database a 256-bit identifier from PHP `random_bytes()`, adds global
generation and activation-binding metadata, and adds `cutover_ready` to the
lifecycle constraint. Identity is never derived from a path or host and is not
created by open, validation, backup, restore, or request handling.

SQLite domain mutations now use the shared transaction manager's explicit
write boundary. A successful outer unit with one or more marked domain
mutations advances `storage_metadata.generation` exactly once in the same
transaction. Nested writes participate, while reads, unmarked no-op units,
failed writes, rollback-only units, and schema migrations do not advance it.
Generation overflow fails and rolls the domain mutation back.

An inactive authority subsystem parses an explicitly named, owner-protected
local file, rejects symlinks, unsafe or oversized input, duplicate or unknown
fields, and authenticates canonical data using HMAC-SHA-256 with an external
key. Validation binds authority, database, and installation identities, schema,
`active` lifecycle, activation timestamp, and minimum generation. It has no
writer, publication path, startup integration, or runtime activation effect.

## Storage mode

`GENERIC_INTERNAL_STORAGE` accepts:

- `json` — the current and only operational mode. This is the default.
- `sqlite` — reserves SQLite as the configured future mode, but remains
  intentionally inactive in this phase.

Any other value is invalid.

## Database path

The future path is configured with `GENERIC_INTERNAL_DATABASE_PATH`.

Development uses this default when no path is configured:

```text
storage/database/runtime.sqlite
```

Production requires an explicit absolute path. Place it in a protected local
directory outside every web document root. Relative paths, traversal segments,
PHP stream wrappers, web-served paths, Windows device paths, and UNC/network
share paths are rejected. Network-share SQLite deployments are not supported.

Path inspection does not create the target or its parent directory. Runtime
diagnostics report only safe booleans and reason codes; they do not return the
configured filesystem path.

## PHP and SQLite requirements

The future backend uses PHP PDO SQLite. Capability reporting checks:

- PDO availability;
- the `sqlite` PDO driver;
- SQLite runtime version when it can be obtained without opening a database;
- path policy and parent-directory status.

Detection never opens an in-memory or filesystem SQLite database. Missing PDO
SQLite does not affect an existing JSON deployment. Extensions are never
installed or enabled automatically.

An explicit initialization requires PDO SQLite and SQLite 3.35.0 or newer.
Connections are non-persistent, use exception error mode and prepared
statements, enable foreign keys, set a 5000 ms busy timeout, disable trusted
schema objects, use WAL journaling, and use `synchronous=FULL`. If any required
policy cannot be established, initialization fails closed.

Windows deployments must enable and validate `pdo_sqlite` in the PHP runtime
used by IIS/FastCGI. Linux deployments must provide PDO SQLite in the PHP-FPM
and CLI runtimes. This capability alone does not make SQLite production-ready.

## Security boundary

The future SQLite file, and any WAL or SHM files, must be accessible only to
the application service identity and approved administrators. SQL Server
credential encryption keys and backup signing keys remain outside SQLite.
SQLite will not replace SQL Server or store business data.

The database, WAL, and shared-memory files are restricted to the application
identity where the host filesystem supports POSIX permissions. The configured
directory must already exist and must be local; initialization does not create
directory trees and network-share paths are rejected. Encrypted SQL Server
connection and catalog envelopes may be stored unchanged in a future phase,
but their encryption key remains outside SQLite.

## Connection lifecycle and initialization

`SqliteConnectionFactory::openExisting()` verifies that the protected target
exists, is readable, and has the SQLite header before PDO opens it. It never
creates a missing database. `createForInitialization()` is the only creation
entry point; it uses exclusive file creation, applies the connection policy,
and removes the new file if connection initialization fails.

Schema creation is a separate explicit operation through
`SqliteMigrationRunner::initialize()`. It accepts only an empty database and
applies six ordered, transactional migrations:

1. migration history and storage metadata;
2. installation, identity, API-key, role, and permission structures;
3. administration, CORS, database registry, availability, and runtime state.
4. user JSON-shape fields and hidden deletion tombstones that preserve optional
   profile keys and the existing API-key owner-deletion behavior.
5. secret-safe shadow-import metadata and source fingerprints.
6. durable database identity, global generation constraints, `cutover_ready`,
   installation/authority binding, and activation metadata.

Every applied migration records its name and SHA-256 checksum. Gaps, changed
historical migrations and unknown future versions are rejected. Ordinary
validation requires `active`; the explicit shadow verifier requires `shadow`.
Initialization creates schema only: it does not read, transform, or import the
current JSON configuration.

The relational shape follows the current validators: 32-character user IDs,
16-character API-key IDs, the five fixed roles and permission allowlist,
case-insensitive usernames, logical registry IDs, optional user profile fields,
and current runtime/admin ranges. Password hashes, API-key hashes, and encrypted
database envelopes remain opaque text so their existing formats are preserved;
SQLite domain repositories still validate the hash/envelope formats through
the established domain validators.
Likewise, requirements that span rows—such as every API key having exactly one
allowed API-key role and the default database being enabled—remain transaction
and domain-validator invariants rather than generic JSON or SQL triggers.

## Transaction ownership

`SqliteTransactionManager` owns the outer transaction on one internal SQLite
connection. It supports deferred transactions and `BEGIN IMMEDIATE` writes.
Nested repository operations join that transaction and never commit
independently. Any nested exception marks the owner transaction rollback-only;
even when an inner caller catches it, the outer boundary rolls back and
rethrows the original failure. Transactions must not span SQL Server calls or
other network work.

`immediate()` remains an explicit low-level transaction for migration and
lifecycle infrastructure. Framework domain repositories use `write()`, which
marks a domain mutation only after its operation succeeds. Multiple marked
writes under one owner transaction produce one generation increment. A nested
failure poisons the owner and therefore rolls back both data and generation.

## Explicit validation

`SqliteSchemaValidator` checks migration order and checksums, the schema and
metadata version, all required tables, columns, and indexes, foreign-key
integrity, and `PRAGMA quick_check`. The connection factory separately verifies
the file header and runtime policy. Missing, incomplete, future, or damaged
storage is reported as a path-safe internal reason; it is never recreated.

## Controlled shadow migration

The Phase 3.5 subsystem under `app/InternalStorage/Migration/` requires an
explicit map containing the absolute paths of all eight source documents and an
explicit new destination path. It has no default source paths and rejects an
existing destination. Schema initialization uses the existing exclusive-create
connection factory and migration runner; repositories never create schema.

The source domains are installation, users, API keys, authorization, Admin
configuration, database registry, database availability, and application
runtime state. Snapshot capture acquires every source file's existing
`.io.lock` in deterministic path order, holds all shared locks while reading,
records raw SHA-256 fingerprints for each domain, and fingerprints the complete
domain set. It repeats the capture before finalization and rejects added,
removed, or changed required source data.

These per-file locks block cooperating `JsonFileStore` writers during capture,
but the JSON architecture has no global writer transaction spanning all eight
files. A multi-file writer could have completed only part of a logical update
before capture began. Every shadow is therefore **provisional**; fingerprint
stability is not proof of an atomic cross-file snapshot, and activation
eligibility remains false.

Source validation reuses existing domain validators and additionally checks
API-key owners, role references, database availability references, registry
defaults, and authenticated encryption bindings. Invalid or unsupported source
documents are rejected without repair or normalization.

Import order is installation, authorization, users, API keys, Admin
configuration, database registry, database availability, then application
runtime state. All domain writes join one `BEGIN IMMEDIATE` transaction through
the shared transaction manager. Schema initialization is separate. A failure
or interruption rolls the import back and removes only the newly created
destination and its sidecars. Pre-existing destinations are never removed.

After import, domain-aware canonical comparison checks all fields in all eight
domains. Associative keys are canonicalized while list order remains
significant, preserving CORS ordering, identifiers, optional-field presence,
explicit nulls, runtime timestamps and generations, password/API-key hashes,
and encrypted envelopes. Reports contain only counts, fingerprints, status
codes, and equality results; secret-bearing values are never included.

A completed destination is marked `shadow` and records its migration identifier,
source/domain fingerprints, completion time, and provisional consistency state.
Read-only shadow verification opens an explicitly identified existing database
with SQLite `mode=ro`, requires valid schema and `shadow` state, checks the
stored migration record, and compares all domains without creating, repairing,
or updating the database. Neither migration nor verification activates SQLite.

## Shadow backup and staging-only restore

The Phase 3.6 subsystem under `app/InternalStorage/Backup/` accepts only an
explicit existing `shadow` database path and an explicit new archive or staging
path. It does not discover or select operational storage. It uses the SQLite
online backup API to create a transactionally consistent snapshot of committed
data. It never copies only the main database file and does not checkpoint,
truncate, or otherwise modify the source WAL.

Internal SQLite archives use format 5 and contain exactly:

```text
manifest.json
signature.json
storage/internal.sqlite
```

The manifest records the schema version, shadow state, storage generation,
migration identifier, source and domain fingerprints, payload size, and SHA-256
checksum. The canonical manifest is authenticated with the existing external
backup-signing key using HMAC-SHA256. The signing key and SQL Server credential
encryption key are excluded. Verification rejects unexpected or linked ZIP
entries, path traversal, malformed archives, signature or checksum changes,
invalid SQLite headers, schema/migration mismatches, future schemas, integrity
or foreign-key failures, missing shadow metadata, and corrupt databases.

Format 5 is intentionally unchanged. Because the complete SQLite snapshot is
the authenticated payload, schema-v6 database identity and generation survive
backup and staging restore and are revalidated from the database. Format 5 does
not expose or separately bind database/authority identity in its manifest and
therefore remains a shadow-only format; it is not an active-store backup.

The archive is integrity- and authenticity-protected, but it is **not
encrypted**. The SQLite payload may contain password/API-key hashes and opaque
encrypted database envelopes. Store archives in owner-restricted,
access-controlled storage and apply organization-approved encryption at rest
or during off-host transport when required. Keep signing and credential keys in
separate approved custody channels.

Restore writes only a verified database into a caller-selected new staging
directory. It refuses existing destinations, validates the staged database
again, preserves the `shadow` state and migration metadata, and reports that
activation was neither performed nor eligible. It never overwrites configured
storage, converts SQLite back to JSON, changes `GENERIC_INTERNAL_STORAGE`, or
updates a repository factory. Failed operations remove only their private
temporary files and newly created staging content.

The snapshot API requires the PHP `SQLite3` extension in addition to PDO
SQLite. Linux applies owner-only directory/file modes where supported. Windows
must provide equivalent NTFS ACLs for the service identity. Atomic finalization
requires source temporary and destination paths on the same local filesystem;
network filesystems remain unsupported. Open-handle and antivirus behavior must
be exercised with the deployed Windows/IIS or Linux/PHP-FPM identity. The
reused safe ZIP implementation currently limits the SQLite payload entry to
5 MiB; larger shadows fail safely rather than falling back to an unsafe copy.

## Separation from application database drivers

Internal framework SQLite storage is independent of the application database
driver layer. `database/drivers/DatabaseDriverInterface.php` describes
connections for user-configured business databases, and
`database/drivers/SQLiteDriver.php` is currently an unimplemented application
driver skeleton. `DriverFactory` continues to select the supported SQL Server
driver for application data operations.

Phase 3.5 does not implement, rename, delete, instantiate, or route through
`SQLiteDriver`. Internal control-store connections use only
`SqliteConnectionFactory` under `app/InternalStorage/`; they are never registered
as user database connections and never participate in query, metadata, write,
routine, or SQL Resource execution. A future application SQLite driver must
remain a separate feature and must never reuse the internal control database.

## Known limitations

- SQLite domain repositories exist only as inactive implementations and are
  not selected by the operational factory or application request paths.
- Normal entry points do not yet construct and share one
  `InternalStorageContext`; compatibility defaults independently resolve the
  same JSON backend through the factory.
- JSON-specific health, bootstrap, legacy backup/restore, and selected CLI
  inspection paths remain explicitly allowlisted pending later phases.
- Shadow import and verification are operator-invoked library operations only;
  there is no supported production cutover procedure.
- SQLite backup and staging-only restore are explicit library operations only;
  there is no activation, replacement, or production cutover workflow.
- Format 5 currently inherits the safe ZIP layer's 5 MiB per-entry limit.
- WAL is for supported local single-host filesystems, not multi-host or network
  shares.
- The deployment service identity remains responsible for directory ownership
  and equivalent ACL protection on platforms without POSIX modes.

## SQLite-first installation initialization (Phase 3.7B-3)

`SqliteInstallationInitializer` is the only fresh-install creation workflow. It
is explicitly invoked with an absolute, unoccupied local path and a setup
request accepted by the existing username, profile, and password policies. It
is not referenced by startup, request routing, or `StorageRepositoryFactory`.

The initializer works in a private sibling staging directory. It initializes
and validates schema and identity, then seeds the eight existing domains through
one shared transaction manager. The same outer transaction creates the first
system/application administrator and marks installation complete. Nested domain
writes advance storage generation once; the lifecycle transition advances it
once more. The published database is `cutover_ready`, never `active`.

Publication uses a same-filesystem atomic no-replace hard link after WAL
checkpointing and integrity validation. Existing destinations, symlinks,
relative paths, unsafe parent permissions, and concurrent initialization are
rejected. Cleanup is limited to operation-owned artifacts. The registry and API
key defaults are empty, so no business database, SQL Server credential, example
user, or raw API key is created. Results expose no password hash or raw storage
identity.

Production authority publication, activation, startup composition, and JSON
retirement remain later-phase work.

## Inactive runtime composition and inspection (Phase 3.7B-4)

`SqliteRuntimeComposer` is the isolated future runtime boundary. Its request
requires an explicit existing database path, explicit authority-record path,
external authority authentication key, deployment installation identity, and
expected authority identity. It never creates storage, applies migrations,
imports JSON, selects an application database driver, or falls back to JSON.
No production entry point or `StorageRepositoryFactory` calls it in this phase.

Composition first opens the database read-only and validates complete migration
history and checksums, schema, integrity, database and installation identities,
generation, `active` lifecycle, installation completion, required roles, an
enabled system administrator, and all eight domain documents. Encrypted
registry content requires an explicitly supplied database-credential encryption
provider and is authenticated before composition. The external authority record
must have a valid signature and exactly match authority, database, installation,
schema, lifecycle, activation timestamp, and generation policy. After preflight,
the composer opens a new process-local read/write connection and repeats the
complete validation to detect a path swap before returning the immutable
`InternalStorageContext`.

Each composed context owns repositories backed by one PDO connection and one
shared transaction manager for that PHP worker/request lifetime. Independent
workers must compose independent connections; PDO objects and contexts are not
global service locators and must not be shared across processes.

`SqliteRuntimeInspector` is separate and accepts only `cutover_ready` storage.
It uses immutable SQLite URI mode against a fully checkpointed database, creates
no WAL/SHM sidecars, performs no migrations or transitions, authenticates no
operational authority, and returns only a secret-free readiness result. The
result deliberately reports `inspectionReady=true` and
`operationalReady=false`.

Missing, unsafe, corrupt, incomplete, future, stale, inactive, unauthorized, or
cryptographically unverifiable storage fails closed. The composer performs no
repair and cannot discover or construct JSON repositories. Production startup,
HTTP/CLI composition, active backup/restore, authority publication, deployment
qualification, and removal of JSON compatibility defaults remain future work.

## Offline migration preparation (Phase 3.7B-5)

`OfflineMigrationCoordinator` is an explicit library operation around the
existing JSON snapshot, validation, provisional migrator, canonical comparison,
and shadow verifier. It requires all eight absolute legacy source paths, a new
SQLite destination, a caller-created maintenance lock, signed maintenance
evidence, a new attestation path, and external maintenance, attestation, and
database-credential keys. It never enters maintenance, stops workers, changes
routing, activates SQLite, writes legacy JSON, or contacts SQL Server.

### Maintenance ownership and consistency

The protected regular lock file contains a random ownership identifier. The
coordinator verifies its inode, acquires a non-blocking exclusive `flock`, and
holds it throughout the operation. A separate expiring HMAC-SHA256 document
binds that owner and lock fingerprint to the exact source fingerprint and
signed stopped-state observations for Admin, API, SQL Parser, runtime control,
scheduled backup, and CLI writers. A Boolean maintenance flag is insufficient.

Evidence must be issued by a trusted external supervisor after traffic drain.
The framework cannot prove that an uncooperative editor/process, independently
launched CLI, IIS recycle, or unmanaged PHP worker is absent. Linux service
managers, Windows Services/task controls, and IIS application-pool drain each
need deployment-specific evidence producers and qualification.

While the lease is held, the coordinator recaptures and validates the eight
sources, performs the existing provisional shadow migration, revalidates source
fingerprints, and independently compares every destination domain. Password and
API-key hashes and encrypted credential envelopes remain byte-equivalent.

### Offline consistency attestation and lifecycle

After verification, an external signed attestation binds format version,
migration identifier, source and per-domain fingerprints, SQLite database and
installation identities, maintenance-evidence fingerprint, explicit source and
destination verification results, and completion time. Its HMAC key is never
stored in SQLite.

Publication uses a protected same-directory temporary file, flush/fsync,
atomic no-replace hard-link publication, and parent-directory fsync on supported
POSIX systems. Cleanup is limited to the operation-owned temporary file.
Windows PHP cannot portably fsync directories; NTFS ACLs, durable-volume
behavior, antivirus/open-handle behavior, and IIS worker drain require platform
qualification.

Only after read-back authentication does the coordinator invoke the explicit
offline-only lifecycle preparation from `shadow` to `cutover_ready`. The normal
lifecycle transition table still has no such edge. The historical import row
remains `provisional`; the external attestation is the stronger offline claim.
The resulting database remains non-operational and no authority is published.

### Authority publication preparation

`AuthorityRecordPublisher` prepares the existing strict format-1 active record
from explicit deployment/installation, database, activation, schema,
generation-floor, activation-time, predecessor, destination, and external-key
inputs. Deployment and installation identities must match. It can publish only
to a new protected path using the same exclusive protocol. It never changes
SQLite and is not connected to production; a later coordinator must commit
matching activation metadata before publishing or starting runtime.

### Crash recovery matrix

| Last durable step | State | Required action |
|---|---|---|
| Maintenance ownership/source verification | JSON authoritative; no destination | Re-establish drain and new authenticated evidence. |
| Partial migration | New partial database removed by the migrator | Investigate and restart explicitly. |
| Completed migration/verification | Non-operational `shadow` | Verify or remove explicitly; never route to it. |
| Attestation publication | `shadow` plus signed attestation | Authenticate both and use a future explicit resume workflow. |
| Lifecycle preparation | `cutover_ready` plus attestation | Safe but non-operational; activation remains separate. |
| Authority preparation | Unpublished authenticated bytes | Revalidate against the planned activation transaction. |
| Activation, authority commit, restart | Outside B5 | Stay in maintenance and reconcile; never fall back automatically. |

Atomic rename/link alone is not a power-loss guarantee; file and directory
synchronization and the deployed filesystem's durability contract are required.

### Generation and replay limits

A newer authority generation floor rejects an older database. Exclusive
authority paths and expected authority identity prevent unrelated replacement.
However, an older same-identity authority whose floor still meets activation
generation may be accepted against a newer database. Replaying a matching older
database and authority together is internally self-consistent and cannot be
detected from those two artifacts alone.

Complete rollback resistance therefore requires trusted external monotonic
state, such as a deployment control-plane generation, append-only authority
ledger, TPM/HSM counter, or equivalently protected recovery registry. B5 does
not claim or implement that external guarantee.

## Inactive activation-safety foundation (Phase 3.7B-7)

The development/test-only activation foundation now provides external
generation reader/writer contracts, a synthetic immutable local registry,
authenticated append-only journal records, strict authority format 2, a
read-only recovery inspector, and isolated cross-artifact validation. The
complete contracts, classifications, limitations, and key separation are in
[`Internal-SQLite-Activation-Safety-Design.md`](Internal-SQLite-Activation-Safety-Design.md#15-phase-37b-7-inactive-foundation).

These classes are not referenced by production startup, request routing,
`StorageRepositoryFactory`, health, runtime control, or application database
drivers. Format-1 authority and format-5 shadow backups remain unchanged. The
synthetic registry and journal do not constitute production-qualified external
monotonic state, and SQLite activation remains disabled.

## Isolated synthetic activation demonstration (Phase 3.7B-8A)

The test-only coordinator demonstrates the complete journaled activation
sequence inside an explicitly marked private system-temporary harness. It
reuses B5 maintenance, attestation, and lifecycle components and the B7 journal,
authority format 2, registry, recovery inspector, and safety validator. Exact
same-operation resume is tested after every activation boundary, and recovery
planning is read-only.

The coordinator rejects paths outside its temporary harness and is not
referenced by production code. It adds no CLI, feature flag, runtime context,
startup integration, or JSON/SQLite selector. See
[`Internal-SQLite-Activation-Safety-Design.md`](Internal-SQLite-Activation-Safety-Design.md#16-phase-37b-8a-isolated-activation-coordinator).

## Isolated active backup and staged recovery (Phase 3.7B-8B)

Format 6 is a new confidential active-store format implemented only behind the
same marked system-temporary synthetic harness used by B8A. It does not modify
format 5. Creation requires an already active database whose format-2 authority,
external generation, and complete committed journal pass the existing
activation safety validator. It uses SQLite online backup, validates the
snapshot's actual identities, lifecycle, schema, domains, and generation, and
rechecks trusted external state before collision-safe publication.

The encrypted payload uses chunked libsodium XChaCha20-Poly1305 secretstream;
the strict manifest is separately authenticated and records only key
identifiers. Backup keys are separate from all activation and credential keys.
Restore decrypts only into private temporary storage and publishes a new
staging directory after full validation. Recovery planning is read-only and
never replaces storage, changes authority/registry/journal state, reduces a
generation, selects JSON, or changes runtime composition.

No production entry point, `StorageRepositoryFactory`, scheduler, Admin path,
backup service, application database driver, or SQL Server connection uses the
new classes. JSON therefore remains authoritative and SQLite activation remains
disabled. Production key custody, a real monotonic provider, retention,
platform durability, scheduling, worker coordination, recovery approval, and
promotion through a newer authority epoch remain future integration work.

## Inactive production qualification (Phase 3.7B-8C)

Interfaces and read-only evaluators now describe evidence required from a real
monotonic provider, identity/key custodian, worker supervisor, filesystem, and
recovery authority. Synthetic probes use only owned files under a marked
temporary harness and never inspect live configuration, control workers, mutate
trusted state, or return an operational context.

See [`Internal-SQLite-Production-Qualification.md`](Internal-SQLite-Production-Qualification.md).
Even an isolated `ready` result is qualification-only and does not authorize
SQLite activation. JSON remains authoritative.

## Multi-server architecture qualification (Phase 3.7B-9)

Application nodes must not independently open one SQLite database or place WAL
files on SMB/NFS. The recommended SQLite-only cluster architecture uses one
externally fenced storage-owner service on qualified local storage and a
domain-specific authenticated protocol. Existing PDO-backed repositories and
callable update interfaces are local-process contracts and are not directly
transportable. Phase 9 adds no service or runtime integration. See
[`Internal-SQLite-Multi-Server-Architecture.md`](Internal-SQLite-Multi-Server-Architecture.md).

Phase 3.7B-11 uses a separate temporary-only protocol schema to validate atomic
idempotency and generation behavior. It does not modify schema v6, but it reuses
`SqliteTransactionManager` and documents that a future implementation must add
protocol tables through the existing migration chain. See
[`Internal-Storage-Durable-Protocol.md`](Internal-Storage-Durable-Protocol.md).
