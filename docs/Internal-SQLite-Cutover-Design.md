# Internal SQLite controlled cutover design

Phase 3.7A is a design review. Nothing described here is an implemented
activation path. JSON remains authoritative, SQLite activation remains
disabled, and normal startup must continue to reject SQLite mode until every
blocking item in this document is implemented and verified.

> **Phase 3.7B-0 resolution:**
> [`Internal-SQLite-Only-Blocker-Resolution.md`](Internal-SQLite-Only-Blocker-Resolution.md)
> is the controlling design for subsequent work. The final architecture has
> SQLite as the sole operational internal store, no permanent backend selector,
> and no JSON fallback. Access scopes are immutable deployment policy outside
> the eight mutable domains. Final migration uses planned offline maintenance
> and process drain rather than a permanent cross-backend write barrier.
> Routing, barrier, rollback, and roadmap text below records the earlier 3.7A
> analysis where it conflicts with that resolution.

## A. Current architecture

### Repository baseline

At the time of this review:

- branch: `dev`;
- HEAD: `e77cee356ee58125e8c04c9be1573e254b4f7bb1`;
- the working tree contains the preserved, unstaged Phase 3.1 through 3.6
  changes;
- `GENERIC_INTERNAL_STORAGE` defaults to `json`; selecting `sqlite` is
  recognized but `StorageRepositoryFactory` rejects it;
- `SqliteRuntimeCapability` always reports `json` as the active backend and
  reports `sqlite_activation_not_implemented` for SQLite mode;
- the internal SQLite schema is version 6;
- application-configuration backup formats 2 and 3 are supported legacy JSON
  formats, format 4 is the current JSON format, and format 5 is the separate
  inactive SQLite-shadow format;
- the Phase 3.5 shadow is provisional, and the Phase 3.6 restore operation can
  only create another non-operational `shadow` staging database.

Internal control storage is unrelated to application database drivers.
`database/drivers/DatabaseDriverInterface.php` and the unimplemented
`database/drivers/SQLiteDriver.php` concern user-configured business database
connections. They must not open, expose, or share the internal control
database. SQL Server remains the business-data engine.

### Production and development entry points

| Entry point | Current storage behavior | Cutover consequence |
| --- | --- | --- |
| `start-linux.sh` | Unconditionally runs `scripts/bootstrap-runtime-configuration.php`, then encryption-key preparation and runtime-control scripts. | Backend selection must be validated before the JSON bootstrap. The launcher must not create JSON in SQLite mode. |
| `start-windows.bat` | Has the same unconditional JSON bootstrap and starts independent API, SQL Parser, database, and Admin processes. | The Windows launcher, bundled PHP, and all child processes must receive one authority epoch and mode. |
| `api/index.php` | Reads `SecurityConfiguration` before constructing middleware; middleware and controllers default to JSON-backed services. | A composition root must run before CORS or authentication reads. |
| `admin/api.php` | Constructs authentication, authorization, setup, user, API-key, and Admin services with JSON defaults. | The Admin boundary must use the same validated storage context as the API boundary. |
| `api/health.php` | `ApplicationHealthMonitor` reads JSON paths and constructs concrete JSON repositories. | Liveness may remain process-only, but readiness and configuration health must use the selected backend and fail closed. |
| `sqlparser/index.php` | `ApplicationRuntimeMiddleware` constructs `ApplicationRuntimeManager`. | SQL Parser workers must use routed runtime storage before serving a request. |
| `scripts/*.php` | Bootstrap, runtime control, backup, access-scope validation, encryption-key preparation, port selection, registry migration, and production validation construct concrete JSON classes. | Every operational script needs the same bootstrap/composition boundary; legacy JSON-only scripts must refuse SQLite mode. |
| IIS FastCGI examples | API and Admin use distinct worker applications and environment sets. | Both worker pools, SQL Parser, scheduled jobs, and CLI recovery must receive the same mode and authority epoch. |
| Nginx/PHP-FPM examples | API, Admin, and SQL Parser are separate routes to PHP workers. | All pools must be drained and restarted together for cutover. |
| OS scheduled backup | Invokes `scripts/application-backup.php`, which constructs `ApplicationBackupManager`. | Backup dispatch must become backend-aware; an active SQLite store cannot be backed up as JSON. |

There is no in-process background daemon. The independent PHP runtime-control
processes and any OS scheduler are nevertheless concurrent participants and
must be stopped or fenced during cutover.

### Eight internal storage domains

| Domain | JSON implementation and path | SQLite implementation | Current production consumers |
| --- | --- | --- | --- |
| Installation | `InstallationRepository`; `config/installation.json` or `GENERIC_RUNTIME_CONFIG_DIR` | `SqliteInstallationRepository` | `SetupService::status`, `SetupService::createInitialAdmin`, `AdminService::status` |
| Users | `AuthRepository`; `auth.json` | `SqliteUserRepository` | `AuthenticationMiddleware`, `AuthService`, `UserManagementService`, `ApiKeyService`, `SetupService` |
| API keys | `ApiKeyRepository`; `api-keys.json` | `SqliteApiKeyRepository` | `ApiKeyService` and API-key authentication in `AuthenticationMiddleware` |
| Authorization | `AuthorizationRepository`; `authorization.json` | `SqliteAuthorizationRepository` | `AuthorizationService`, Admin and frontend authorization middleware, authentication principal construction |
| Admin configuration | `AdminConfigurationRepository`; `admin.json` | `SqliteAdminConfigurationRepository` | `SecurityConfiguration`, `AdminService`, `ApiProcessManager`, `SqlParserProcessManager`, backup scheduling |
| Database registry | `DatabaseRegistry`; `database/config/databases.json`, with legacy `database.json` support | `SqliteDatabaseRegistry` | `DatabaseContextResolver`, `DatabaseDirectory`, query planning, Admin database management, health and deployment validation |
| Database availability | `DatabaseAvailabilityManager`; `database-state.json` | `SqliteDatabaseAvailabilityManager` | availability middleware, context resolution, Admin database control, runtime-control CLI, health |
| Application runtime | `ApplicationRuntimeManager`; `application-runtime-state.json` | `SqliteApplicationRuntimeManager` | API/SQL Parser runtime middleware, Admin runtime control, launch/control scripts |

The Phase 3.2 interfaces cover these domains, but interface availability does
not mean production adoption is complete. The current `StorageRepositoryFactory`
only creates JSON implementations and is not the production composition root.

### Direct construction and bypass inventory

The following paths bypass `StorageRepositoryFactory` today:

- `SetupService`, `AuthService`, `UserManagementService`, `ApiKeyService`, and
  `AuthorizationService` default directly to JSON repository classes.
- `AuthenticationMiddleware` directly defaults to `AuthRepository` and creates
  `ApiKeyService` and `AuthorizationService` with JSON defaults.
- `ApplicationRuntimeMiddleware` and `DatabaseAvailabilityMiddleware` depend on
  concrete JSON manager types.
- `DatabaseContextResolver` and `DatabaseDirectory` default to
  `DatabaseRegistry` and create `DatabaseAvailabilityManager` internally.
- `AdminService`, `DatabaseAdministrationService`, `ApiProcessManager`, and
  `SqlParserProcessManager` use concrete JSON types rather than storage
  contracts.
- `SecurityConfiguration::configuration()` constructs
  `AdminConfigurationRepository`; on failure it currently returns defaults.
  SQLite mode must not turn a missing or damaged active store into defaults.
- `ApplicationHealthMonitor` reads runtime JSON paths directly and constructs
  concrete validators/readers.
- `ApplicationBackupManager` reads and writes JSON sources directly and its
  restore activation writes six configuration domains independently.
- `RuntimeConfiguration::ensure()` creates seven runtime JSON files and is
  unconditionally invoked by both development launchers.
- `DatabaseRegistry` performs implicit legacy conversion and directly removes
  the legacy file. `scripts/migrate-database-registry.php` invokes it directly.
- `ApplicationBackupManager::activateRestore()` directly saves or deletes
  live JSON files during activation and rollback.
- `scripts/prepare-local-encryption-key.php`, `find-available-port.php`,
  `database-runtime-control.php`, `verify-development-runtime.php`,
  `validate-access-scopes.php`, and production validation instantiate JSON
  readers/managers.

Several nominal reads are also writers:

- `AuthRepository::load()` migrates versions 1 through 3;
- `ApiKeyRepository::load()` migrates versions 1 and 2;
- `AuthorizationRepository::load()` migrates versions 1 through 3;
- `AdminConfigurationRepository::load()` migrates versions 1 through 5;
- `RuntimeConfiguration::ensure()` creates missing domain files;
- a first `DatabaseRegistry` mutation can create the V3 registry and retire
  the legacy V2 document;
- `AuthService::login()` can rehash a password after successful login;
- API-key authentication can update API-key usage metadata.

These paths are writers for barrier and routing purposes even when reached by a
read-oriented request.

`config/access-scopes.json` is a separate security-critical issue. It is read
directly by `AccessScopeConfiguration`, references authorization subjects and
logical database IDs, is not one of the eight Phase 3.5 domains, and has no
SQLite schema or application writer. Phase 3.7B-0 classifies it as immutable,
deployment-owned policy outside internal storage. Startup must validate it
against SQLite authorization and registry data, while configuration management
continues to own its backup and recovery. It is not imported as a ninth domain.

Rate-limit files, health caches, process PID/state files, sessions, logs,
dashboard/chart JSON, SQL Resources, and backup operational status are not one
of the eight authoritative domains. They need explicit lifecycle decisions but
must not be accidentally routed into the internal SQLite control store.

## B. JSON write inventory

| Domain | Mutation entry points |
| --- | --- |
| Installation | `SetupService::status` recovery and `createInitialAdmin`; `InstallationRepository::save`; `RuntimeConfiguration::ensure`; JSON restore activation |
| Users | Setup creation/rollback; all `UserManagementService` create/update/delete/password/authorization operations; frontend user operations; password rehash in `AuthService::login`; `AuthRepository::save`, `update`, and legacy migration; JSON restore activation |
| API keys | `ApiKeyService::create`, authentication usage update, enable/disable/revoke; `ApiKeyRepository::update` and legacy migration; JSON restore activation |
| Authorization | `AuthorizationRepository::save` and load-time migration; bootstrap defaults; JSON restore activation. There is currently no normal Admin role-definition editor. |
| Admin configuration | `AdminService::saveServer`, `saveCors`, `saveAuthentication`, `saveRuntime`, `saveBackupSchedule`; `AdminConfigurationRepository::save`, `update`, and load-time migration; bootstrap; JSON restore |
| Database registry | Legacy default save in `AdminService`; all server/database create, edit, enable, disable, default, and delete operations in `DatabaseAdministrationService`; `DatabaseRegistry::mutate`, `migrateLegacy`, and legacy retirement; registry migration CLI; JSON restore |
| Database availability | `AdminService::controlDatabase`; database deletion cleanup; `DatabaseAvailabilityManager::setAvailable` and `forget`; database runtime-control CLI; bootstrap |
| Application runtime | `AdminService` API/SQL Parser controls; `ApplicationRuntimeManager::control`; launch/control scripts; bootstrap |

Every row ultimately uses `JsonFileStore::save`, except direct legacy deletion
and restore rollback deletion. Per-file `.io.lock`, repository `.lock`, setup,
bootstrap, operation, registry, and backup locks protect individual operations,
but no current lock is shared by all eight domains. The Phase 3.5 capture locks
all `.io.lock` files only while reading; it cannot prevent a new multi-domain
writer from starting between captures. The backup/recovery lock likewise is not
a global writer lock.

Application-controlled coordination is therefore **not currently complete**.
Activation is blocked until all table entries above participate and static and
runtime tests demonstrate that no authoritative save/delete path bypasses the
barrier. Manual edits or non-framework processes cannot be coordinated by PHP
advisory locks; production policy must prohibit them during cutover and protect
the paths with service-identity ACLs.

## C. Proposed storage routing

Introduce one early `InternalStorageBootstrap` composition boundary, used by
every HTTP, health, SQL Parser, CLI, scheduler, and launcher entry point. It
must run before `RuntimeConfiguration::ensure`, CORS loading, authentication,
health inspection, or any repository construction.

The bootstrap should produce an immutable per-process/request
`InternalStorageContext` containing:

- selected backend and safe authority epoch/cutover identifier;
- validated `InternalStorageConfiguration`;
- for SQLite, one existing connection, one transaction manager, validated
  schema/state/generation metadata, and all eight repositories;
- for JSON, the eight JSON repositories and write-barrier participant;
- secret-free health/diagnostic information.

Selection rules:

1. No mode plus no non-JSON authority record means JSON, preserving the
   current default.
2. SQLite requires an explicit deployment mode, an explicit activation ID,
   and a matching durable committed authority record.
3. The authority record, database metadata, installation ID, cutover ID,
   schema version, and minimum storage generation must match exactly.
4. Missing extensions, missing database, unsafe path, invalid header,
   migration mismatch, corrupt schema, wrong state, stale generation, or
   authority mismatch fails startup closed.
5. A committed SQLite authority record with missing/JSON deployment intent is
   a conflict and must fail closed; it must never default back to JSON.
6. SQLite startup opens only an existing database and validates `active` before
   constructing repositories. It never creates, repairs, upgrades, or imports.
7. Diagnostics expose backend, state, schema version, generation, and safe
   reason codes, never filesystem paths, keys, hashes, envelopes, or user data.

`StorageRepositoryFactory` should receive the already validated context, not
read environment variables independently. It should return all eight contract
types for either backend and share the SQLite connection/transaction manager.
Its availability and registry parameters must use storage interfaces rather
than `DatabaseRegistry` concrete types.

All service, middleware, health, runtime, backup, and database-planning
constructors must accept the contracts or a deliberately narrow reader
interface. Default `new JsonRepository()` construction must be removed from
production paths. Static validation helpers may remain backend-neutral, but
static methods must not load storage.

`SecurityConfiguration` needs an injected/configured Admin storage provider.
In SQLite mode, storage failure must not return JSON or permissive defaults.
Security-sensitive settings fail closed with a sanitized service-unavailable
reason.

## D. Write coordination

### Shared barrier

Introduce `InternalStorageWriteBarrier` with a fixed protected local lock path,
independent of any one JSON domain. Ordinary authoritative JSON operations
acquire a shared participation lease. Cutover acquires the exclusive lease.
The lease is cross-process and held by an open handle using PHP `flock`.

Participation must begin before a repository or higher-level operation lock is
acquired and last until all related writes and compensating writes finish.
Acquiring the barrier only inside `JsonFileStore::save` would invert existing
lock order and can deadlock a writer against cutover. Multi-domain setup and
restore operations must hold one shared lease across the entire unit.

Required lock order is:

1. global authority/write-barrier lease;
2. operation/lifecycle lock, such as setup, bootstrap, or backup/restore;
3. domain mutation lock, such as `.lock` or `.operation.lock`;
4. per-file `.io.lock`, using canonical path order when more than one is held;
5. SQLite transaction, only for the candidate/import side of cutover.

No code may acquire these in reverse order. Nested calls reuse the current
participation token rather than opening another global lock handle.

`JsonFileStore::save` and an authoritative delete helper should assert that a
valid shared or exclusive participation token exists for protected domain
paths. This low-level assertion turns a missed caller into a safe failure.
Static analysis must forbid direct `unlink`, `rename`, `file_put_contents`, or
uncoordinated `JsonFileStore::save` against those paths.

### Durable crash fence

An advisory lock is released when a process crashes. Therefore the exclusive
coordinator must create a durable, owner-restricted cutover-pending record
before a final snapshot can become activation material. After acquiring a
shared lease, every JSON writer reads the durable record and rejects writes
when a cutover is pending, committed to SQLite, ambiguous, or recovery-required.

The record must be checksummed/authenticated, installation-bound, versioned,
and published with a platform-tested crash-safe protocol. It contains only safe
metadata: authority epoch, cutover ID, backend, phase, expected schema and
generation, source fingerprint, and timestamps. It contains no configuration
values or keys.

Windows cannot be assumed to support rename-over-open-file semantics. The
implementation should use immutable, generation-named journal records and an
explicit expected authority epoch supplied to workers. Startup rejects missing,
duplicate, truncated, out-of-order, or conflicting records. A simple mutable
flag or environment-variable change is insufficient.

Once all application writers participate, an exclusive lease waits for current
shared leases to finish and blocks new leases. External editors remain outside
this guarantee; cutover prerequisites must require an operational write freeze
and ACL control. Until those conditions and the application inventory are
verified, activation remains blocked.

## E. Final migration sequence

The controlled workflow requires planned service drain; it is not a live
in-request toggle.

1. While JSON is active, authenticate a current enabled System Administrator,
   enforce `admin.manage`, CSRF, recent re-authentication, and a one-time
   cutover approval. Bind approval to installation ID, target ID, source
   fingerprint, expiry, and operator identity. A restricted local CLI performs
   the actual transition after approval.
2. Verify PDO SQLite and SQLite3 versions, local filesystem/ACL policy, free
   space, encryption and signing keys, schema compatibility, paths, backup
   storage, clock, and that all worker/scheduler identities share one
   deployment configuration.
3. Create and verify a normal format 4 JSON recovery point before the outage.
   This preserves the existing six configuration-backup domains.
4. Drain API, Admin, SQL Parser, scheduled jobs, and runtime-control workers.
   Acquire the global exclusive barrier and wait for all in-flight shared
   participants to finish.
5. Publish the durable pending fence. Capture and validate all eight JSON
   domains under the exclusive barrier. Create an owner-restricted signed
   cutover recovery package or journal for the exact eight-domain snapshot,
   because normal format 4 intentionally excludes availability and application
   runtime state.
6. Import into a newly created SQLite path. Never reuse a provisional Phase
   3.5 shadow. Schema creation uses its ordered transactions. The eight domain
   writes and import metadata are one `BEGIN IMMEDIATE` transaction while the
   database remains `initializing`.
7. Export all eight domains from the candidate and perform canonical,
   field-preserving comparison. Re-read/re-fingerprint all eight JSON sources
   while the exclusive barrier is still held. Any mismatch aborts.
8. Verify migration history/checksums, required schema/indexes, credential
   envelope bindings, cross-domain references, foreign keys, `quick_check`,
   file permissions, source/candidate fingerprints, and the expected
   installation identity.
9. In a short SQLite `BEGIN IMMEDIATE`, write cutover metadata and transition
   `initializing` to `cutover_ready`. Commit only if the expected state and
   generation match. No ordinary repository may open `cutover_ready`.
10. Re-verify the candidate read-only. Publish a durable commit-intent journal
    entry. At this point recovery must either complete activation or explicitly
    abort while JSON is still frozen.
11. After a second explicit operator confirmation, transition
    `cutover_ready` to `active` in one SQLite transaction, recording the same
    authority epoch/cutover ID and initial global generation. Publish the
    matching immutable SQLite-active authority record.
12. Configure every worker with `GENERIC_INTERNAL_STORAGE=sqlite` and the exact
    activation ID/authority epoch, then recycle all PHP-FPM/FastCGI/CLI worker
    processes. Requests remain drained until startup validation succeeds.
13. Run storage-only startup, authentication, session, API-key, authorization,
    registry, availability, runtime, and backup-readiness checks without
    contacting SQL Server. Only then reopen traffic.
14. The durable SQLite-active record continues to make JSON writes fail. Release
    the advisory barrier only after the authority record and service state are
    unambiguous. Never delete the final JSON recovery material automatically.

Filesystem operations, authorization, backups, worker drain, source capture,
archive verification, and authority-journal publication occur outside SQLite
transactions. Domain import, cutover metadata, state transitions, and global
generation changes occur inside short `BEGIN IMMEDIATE` transactions. No
transaction may span authentication requests, backup I/O, service control, or
SQL Server/network calls.

## F. State machine

Schema version 6 allows `initializing`, `shadow`, `cutover_ready`, `active`, and
`failed`, while import consistency permits only `provisional`. The ordered
migration preserves all five historical checksums and adds database identity,
installation/authority binding, activation generation/timestamp, and lifecycle
timestamps. Production activation and authority publication remain absent.

| State | Allowed | Forbidden | Required metadata and crash behavior |
| --- | --- | --- | --- |
| `initializing` | Explicit creation, schema migrations, one import transaction, validation | Normal startup, ordinary reads/writes, backup as active, activation | Candidate ID and creation metadata. Crash leaves an unusable candidate that may be removed or resumed only by the coordinator. |
| `shadow` | Phase 3.5 verification and format 5 shadow backup/staging | Normal startup, ordinary mutation, direct promotion | Provisional import metadata. It can never be relabeled active without a new barrier-held import. |
| `cutover_ready` | Read-only final verification, active backup preparation, explicit activate or abort | Normal application startup and domain writes | Barrier-consistent source fingerprints, installation ID, approval/cutover ID, authority epoch, verified time, expected generation. Crash recovery consults the journal. |
| `active` | Routed application reads/writes and active backup | JSON fallback, shadow tools that assume provisional state, schema repair at startup | Exact match to committed authority record and deployment activation ID. Every committed domain mutation advances global storage generation in the same transaction. |
| `failed` | Read-only diagnostics, verified backup, operator-directed recovery | Normal startup and mutation | Failure reason code and prior state without secrets. Recovery never silently changes it to active. |

Transitions are limited to `initializing -> shadow` for Phase 3.5,
`initializing -> cutover_ready -> active` for a fresh cutover, and any
pre-active candidate to `failed` when preservation aids diagnosis. `active`
does not automatically return to JSON or `shadow`. Only the restricted cutover
coordinator may perform state transitions, using compare-and-set state and
generation predicates.

All inactive SQLite domain repositories now use a common outer write unit that
increments `storage_metadata.generation` once in the same transaction. Nested
writes share the owner marker; failures and rollbacks do not advance it.
Stale-generation authority validation exists, but production startup and
authority publication remain absent.

## G. Activation atomicity and recovery

No single transaction can atomically update SQLite, deployment environment,
filesystem authority metadata, and multiple PHP worker processes. Safety comes
from service drain, the persistent fence, an idempotent journal, matching
cutover IDs/generations, and fail-closed startup.

| Interruption point | Recovery rule |
| --- | --- |
| Before exclusive barrier | JSON remains authoritative; discard uncommitted work. |
| After exclusive barrier but before persistent fence | Process death releases the lock; JSON can safely resume because no activation material was committed. |
| After pending fence, before final snapshot/import | JSON writers remain rejected after a crash. An operator verifies the journal and explicitly aborts to a new JSON-active epoch or resumes. |
| Candidate `initializing` | It is never accepted by startup. Remove it after verification or resume only through the same cutover ID. |
| Candidate `cutover_ready`, before commit intent | JSON has accepted no later writes because of the fence. Operator may verify and abort or continue. |
| Commit intent written, before SQLite `active` | Recovery completes the matching state transition or explicitly aborts while all services stay drained. |
| SQLite `active`, before active authority record | No worker may use either backend. Recovery verifies IDs/generation and publishes the missing record; it must not start JSON. |
| Active authority record, before worker restart | Workers with old/missing epoch fail closed. Complete deployment configuration and restart all pools. |
| Partial worker restart | Epoch mismatch prevents old workers from serving. Traffic remains drained until every pool reports the same backend/epoch. |
| Health failure before traffic opens | If generation proves no active write occurred, controlled pre-write rollback is possible; otherwise follow post-write recovery. |

The deployment must never depend on replacing an open SQLite file. Candidate
and restore paths are new files, and worker drain closes handles before any
authority change. Windows/IIS requires explicit FastCGI recycle confirmation;
Linux requires PHP-FPM/Apache worker drain and restart confirmation.

## H. Rollback

### Before activation

If no active authority record exists, verify that JSON fingerprints still match
the frozen final snapshot, remove or quarantine only the operation-owned
candidate, append an explicit JSON-active/aborted journal epoch, clear the
pending fence through the coordinator, and reopen JSON writers. Never restore
an older backup over newer JSON merely because migration failed.

### During activation or immediately after activation

Use the authority journal and candidate state as described above. A rollback to
the frozen JSON snapshot is permitted only while services remain drained and
the SQLite global generation proves that no ordinary active write committed.
The rollback itself is a new authenticated authority epoch; it is not deletion
of evidence or an environment-variable-only change.

### After SQLite accepted writes

Automatic rollback is prohibited. The pre-cutover JSON snapshot is stale.
Phase 3.7B must first implement and verify a SQLite-to-JSON exporter for all
eight domains that:

- runs while SQLite writes and workers are exclusively drained/fenced;
- exports one generation-consistent snapshot;
- validates all JSON schemas, encrypted envelopes, references, and permissions;
- canonically compares exported documents with the SQLite repository views;
- writes to a new staging tree, never live JSON paths;
- creates and verifies a signed recovery point/cutover package;
- activates JSON through the same journaled authority protocol;
- retains the SQLite backup and source database for recovery.

Until that exporter and reverse-cutover workflow exist, post-write rollback
requires operator intervention and activation must be considered operationally
irreversible.

## I. Backup integration

Phase 3.6 format 5 accepts only `shadow` and restores only to staging. Active
SQLite requires a separate reviewed extension or new version with:

- `active` state and exact authority epoch/cutover ID validation;
- global storage generation in the manifest and restored metadata;
- online-backup snapshots coordinated with application write transactions;
- active recovery-point history and retention integration;
- staging verification followed by the same drained, journaled activation
  protocol—never in-place file replacement;
- stale-generation and replay rejection;
- Windows/IIS handle closure and service recycle checks;
- removal or deliberate redesign of the current 5 MiB SQLite entry limit;
- a confidentiality decision. Current archives are authenticated but not
  encrypted and may contain password/API-key hashes, user metadata, runtime
  settings, and opaque credential envelopes;
- separate custody of backup-signing and credential-encryption keys.

Legacy JSON formats 2 through 4 remain JSON recovery points. They must never be
silently restored into active SQLite or converted during ordinary startup.

## J. Security and deployment

- Activation authorization must require an enabled System Administrator with
  `admin.manage`, recent re-authentication, CSRF protection for browser steps,
  a short-lived single-use approval, and local OS authorization for the CLI.
- Authentication remains JSON-backed until final authority commit. After
  activation, session identity, username, enabled state, roles, and
  `authVersion` are revalidated from SQLite. Existing sessions may be retained
  only if those values match; otherwise they are invalidated.
- API-key IDs, owner relationships, roles, enabled/revoked state, secret hashes,
  and last-used semantics must compare exactly. No raw API key is exported.
- Credential encryption-key presence and every owner-bound envelope are checked
  before `cutover_ready`; envelopes are never decrypted into the journal or
  backup report.
- SQLite, WAL, SHM, authority journal, locks, approvals, backups, and staging
  paths require local owner-restricted storage outside web roots. Network
  shares remain unsupported.
- Concurrent Admin changes are ordinary writers and are blocked by the fence.
  Activation endpoints must not grant new permissions or bypass existing
  middleware.
- Installation ID, authority epoch, cutover ID, source fingerprint, and minimum
  global generation prevent stale database replay and generation rollback.
- Public errors expose only stable reason codes such as
  `internal_storage_unavailable`, `authority_mismatch`, or
  `cutover_recovery_required`; paths, fingerprints, identities, keys, and SQL
  details stay in restricted audit logs where appropriate.
- Linux CLI/WSL tests can validate locking and crash recovery but do not prove
  production readiness. PHP-FPM/Apache need multi-worker drain/reload tests.
- Windows must enable PDO SQLite and SQLite3 in CLI and FastCGI, use NTFS ACLs,
  validate `flock` behavior on the chosen local volume, recycle every IIS
  application pool, and test antivirus/open-handle and rename behavior.
- Launcher and service definitions must validate SQLite extensions before
  startup in SQLite mode without making them mandatory for JSON mode.
- All application boundaries must report the same safe backend and authority
  epoch before traffic resumes.

## K. Test plan

### Isolated unit and integration tests

1. JSON remains the default only when no committed SQLite authority exists.
2. SQLite requires explicit mode and matching activation ID/epoch.
3. Missing, unreadable, wrong-header, corrupted, incomplete, future, shadow,
   `cutover_ready`, and `failed` databases are rejected by normal startup.
4. No startup path creates or modifies a missing SQLite database.
5. Every factory method routes all eight contracts consistently; no service or
   middleware constructs a concrete JSON implementation in SQLite mode.
6. Security configuration and health fail closed without default/JSON fallback.
7. Every authoritative JSON save/delete requires a participation token.
8. Shared writers run concurrently; an exclusive cutover waits for in-flight
   writers and blocks/rejects new writers.
9. Setup, restore, registry migration, load-time migrations, password rehash,
   API-key usage, runtime controls, and bootstrap all honor the barrier.
10. Deterministic concurrent writers across all eight domains cannot change the
    final snapshot after the exclusive fence.
11. Final import preserves optional-field presence, list order, nulls, hashes,
    encrypted envelopes, timestamps, generations, and all cross-domain links.
12. Source changes, failed validation, interrupted transactions, checksum
    mismatch, and canonical mismatch never produce `cutover_ready`.
13. Crash injection at every journal/state step follows the recovery table and
    never enables both backends or silently resumes JSON.
14. Multiple worker processes with old or conflicting epochs fail closed.
15. Session login/resume, password rehash, API-key authentication/usage,
    permissions, access scopes, and Admin authorization work after activation.
16. Every SQLite domain mutation persists across connection close/restart and
    increments global generation exactly once per outer transaction.
17. Pre-activation abort preserves current JSON; post-activation pre-write
    rollback requires matching generation; post-write automatic rollback is
    rejected.
18. Active online backup, tampering rejection, staging, stale-generation
    rejection, recovery, and retention are tested with synthetic data.
19. Static architecture tests enumerate direct JSON constructors, protected
    path writes/deletes, and entry points; an unregistered bypass fails CI.
20. Application driver tests prove internal SQLite never reaches
    `SQLiteDriver`, `DriverFactory`, SQL Resources, or business queries.

Tests use isolated temporary directories and synthetic identities/envelopes.
They do not use live configuration or SQL Server.

### Deployment-environment tests

The following cannot be claimed from WSL/unit tests:

- IIS FastCGI multi-pool drain, recycle, stale worker rejection, NTFS ACLs,
  open handles, antivirus interaction, and crash recovery;
- PHP-FPM or Apache multi-worker drain/reload and service manager integration;
- Windows and Linux cross-process lock behavior on the selected local volume;
- OS scheduler coordination and disabled stale scheduled jobs;
- power/interruption, disk-full, filesystem durability, and journal recovery;
- production key custody, active-backup size, encryption-at-rest, retention,
  full restore, reverse export, and disaster-recovery exercises.

## L. Phase 3.7B implementation roadmap

Phase 3.7B-0 supersedes the preliminary sequence in this section. The exact
roadmap, dependencies, acceptance criteria, tests, and stop conditions are in
[`Internal-SQLite-Only-Blocker-Resolution.md`](Internal-SQLite-Only-Blocker-Resolution.md#6-implementation-roadmap).

The next implementation phase is **3.7B-1 — Inactive SQLite-only composition
preparation**. It completes interface/context injection and bypass detection
while JSON remains authoritative and SQLite activation remains hard-disabled.
Later phases add identity and generation, explicit fresh installation,
hard-disabled SQLite runtime integration, offline migration and activation,
active backup/recovery, JSON runtime retirement, and deployment qualification.

No technically available routing path may be activated in production before
active backup/recovery and platform qualification are complete.

## M. Resolved architecture and remaining gates

Phase 3.7B-0 resolves the architectural questions above:

- access scopes remain immutable deployment policy, not a ninth domain;
- SQLite becomes the sole operational authority with no permanent selector or
  JSON fallback;
- final migration is an offline, durable-maintenance operation with all writers
  drained, stable ordered locks, and source fingerprint verification;
- an immutable signed external authority record binds one deployment to one
  SQLite database identity;
- every successful outer SQLite write transaction advances one global
  generation;
- post-activation recovery uses verified SQLite backup/restore, never automatic
  JSON fallback.

Production activation is still **blocked by implementation and deployment
qualification**, not by an unresolved dual-storage architecture. Authority-key
custody, operator approval, platform-specific service drain, active-backup
confidentiality/retention, runtime-state restore policy, and legacy archive
retention require owner approval during their documented implementation phases.

Phase 3.7B-1 may begin with explicit approval. It must preserve JSON authority
and disabled SQLite activation, and no later phase may bypass the acceptance and
stop conditions in the Phase 3.7B-0 resolution.

## O. Phase 3.7B-6 activation safety design

The controlling production activation and recovery contract is now
[`Internal-SQLite-Activation-Safety-Design.md`](Internal-SQLite-Activation-Safety-Design.md).
It preserves this document's SQLite-only, no-fallback decision while making the
remaining non-atomic boundaries explicit: database activation, authority
publication, external generation advancement, deployment expectation, journal
completion, and worker restart cannot be treated as one transaction.

The design recommends an operator-owned deployment generation registry plus
immutable authority history as the minimum practical self-hosted default. That
protects against application compromise, stale artifacts, and partial replay,
but not privileged replay of an entire host and all local keys. Strong
whole-deployment replay resistance requires an external control plane,
hardware-backed state, or an externally witnessed ledger.

No implementation or activation is performed by Phase 3.7B-6. JSON remains
authoritative and all production startup paths remain unchanged.

## P. Phase 3.7B-7 inactive safety foundation

The external-generation interfaces, synthetic local registry, authenticated
journal, recovery inspector, authority format 2, and isolated safety validator
now implement the testable portion of the B6 design. They remain disconnected
from production composition and perform no activation or repair. The synthetic
registry is not an external trusted anchor: a complete replay of all local
artifacts remains outside its guarantee.

The next phase must not add a production coordinator until owners select the
real monotonic provider, identity/key custody, platform durability and
drain/restart procedures. Active backup and recovery remain prerequisites for
any production routing change.

## N. Phase 3.7B-5 implemented preparation boundary

The offline coordinator, authenticated maintenance evidence, signed migration
attestation, explicit offline lifecycle preparation, and exclusive authority
record publisher now exist as inactive library components. Synthetic tests
exercise interruption before and after migration, attestation, and lifecycle
preparation. Production routing, worker control, activation, and restart remain
unimplemented.

The durable intended order remains: externally acquire maintenance ownership;
verify stopped writers and sources; migrate and verify SQLite; publish and
authenticate migration attestation; prepare `cutover_ready`; prepare authority
bytes; commit activation; publish authority; restart with full runtime
composition. B5 implements only through `cutover_ready` plus independently
testable authority preparation/publication primitives. It never performs the
last three operational steps.

The tests also confirm the replay boundary: a current authority floor rejects
an old database, but a same-identity older authority may remain valid, and an
old matching database/authority pair can be replayed together. External
monotonic deployment state is therefore a prerequisite for a complete B6
activation/recovery design.

## Q. Phase 3.7B-8A isolated coordinator

An isolated coordinator now demonstrates the exact B6 ordering using only
synthetic artifacts beneath a marked system-temporary test root. It verifies
approval, maintenance ownership, database readiness, optional migration
attestation, journal history, registry predecessor, and authority collision
before applying the journaled lifecycle/authority/registry sequence. Every
crash boundary is resumable only for the same operation or classified for
manual reconciliation.

This is not a production coordinator. It cannot use deployment paths, has no
production entry point, and returns no operational runtime context. Production
activation remains blocked.

## R. Phase 3.7B-9 multi-server boundary

A mixed Linux/Windows cluster cannot share the SQLite file or reuse the current
PDO repositories as network clients. If SQLite-only remains mandatory, one
externally fenced storage-owner service must hold SQLite on qualified local
storage and expose typed domain operations. Distributed maintenance must drain
every node before the existing activation order begins, and the resulting
authority epoch must be acknowledged before traffic resumes. The complete
inactive design is in
[`Internal-SQLite-Multi-Server-Architecture.md`](Internal-SQLite-Multi-Server-Architecture.md).
