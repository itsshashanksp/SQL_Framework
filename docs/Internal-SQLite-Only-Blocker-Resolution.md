# Internal SQLite-only blocker resolution

Phase 3.7B-0 resolves the architectural blockers identified by the Phase 3.7A
cutover review. This is a design decision record, not an implementation or an
activation. JSON remains authoritative in the current working tree, SQLite
activation remains disabled, and no production entry point may select SQLite
until the implementation and qualification phases below are complete.

## 1. Final architecture decision

Internal framework state will have one production authority: the existing
internal SQLite store. The completed architecture has these properties:

- SQLite is the only operational repository backend for all eight mutable
  internal storage domains.
- There is no permanent JSON/SQLite runtime selector and no fallback from
  SQLite to JSON.
- A missing, damaged, incompatible, stale, or unauthorized SQLite database is
  a fail-closed startup/readiness condition.
- JSON repository implementations are retained only in explicit legacy import,
  compatibility-test, and recovery-export tooling. They are not available from
  normal production dependency injection.
- JSON remains appropriate for static deployment policy, documentation,
  examples, templates, dashboards, chart/report definitions, SQL Resources,
  request and response payloads, and signed backup manifests.
- The application database-driver layer is unchanged. User-configured SQL
  Server connections and `database/drivers/SQLiteDriver.php` are independent
  from internal framework storage and must never share an internal connection,
  schema, transaction, credential, or lifecycle.

`GENERIC_INTERNAL_STORAGE` is a transitional safety control only. It may remain
while inactive composition work is tested, but the final runtime must remove or
reject backend selection. The configured internal SQLite path and authority
identity select a particular store, not a storage technology.

## 2. Blocker-by-blocker resolution

### 2.1 Access-scope ownership

`access-scopes.json` is classified as immutable, deployment-owned authorization
policy. It is not a ninth framework storage domain.

This classification follows the current contract:

- `AccessScopeConfiguration` reads it directly;
- the application has no supported writer or Admin editor for it;
- operators are already responsible for validating and managing it through
  configuration management;
- it references role identifiers and logical database identifiers but does not
  own either object;
- production absence or invalidity is security-sensitive and must remain
  fail-closed.

The existing path and schema remain compatible. The application service
identity should have read access but not write access. Startup and production
validation must validate references against the selected SQLite authorization
and database-registry snapshot. Cutover captures a fingerprint for audit and
rechecks it before activation, but does not import the file, advance its
generation, or include it in SQLite authority. Its backup and recovery remain
the responsibility of deployment configuration management.

It is mandatory and must use enforcement mode for production readiness.
Existing development compatibility may continue to treat a missing file as the
documented log-only legacy state, but that state is not production-ready. Its
approval, deployment, and rollback lifecycle is independent of internal data
migration; operators must deploy reviewed policy through configuration
management before the SQLite service-readiness gate can pass.

If a future feature introduces application-managed access-scope editing, that
is a new storage-domain design requiring its own interface, schema, migration,
authorization, audit, and backup review. It must not silently turn the current
file into mutable runtime state.

### 2.2 Consistent final JSON snapshot

The migration guarantee is an explicit offline maintenance operation. The
framework will not add a permanent global lock to every ordinary JSON request
solely to support a one-time SQLite cutover.

The cutover coordinator must:

1. enter a durable `migration_pending` maintenance state before reading JSON;
2. remove public traffic and stop or drain Admin, API, SQL Parser, runtime
   control workers, scheduled backup jobs, and all framework CLI writers;
3. verify that the expected processes and worker pools are stopped;
4. make authoritative JSON paths read-only to the service identity where the
   platform supports it and prohibit manual writes operationally;
5. acquire the existing per-file locks in a documented stable order;
6. fingerprint every authoritative source before capture, import the eight
   domains, and fingerprint them again before the authority commit;
7. abort if any fingerprint, path identity, access-scope reference, or process
   liveness check changes.

The migration CLI is the only permitted internal-state participant during this
window. Launchers and the earliest HTTP/CLI bootstrap must detect the durable
maintenance record and refuse normal startup. Existing per-file locks remain
useful for a stable capture but are not presented as protection against an
uncooperative process; process drain, filesystem permissions, and the durable
maintenance state provide that protection.

An interrupted cutover leaves maintenance enabled. It never silently restarts
JSON or SQLite service. Before SQLite authority is committed, an explicit abort
may restore JSON service after verifying the original fingerprints. After
authority is committed, recovery is SQLite-only.

### 2.3 Authority identity and stale-store prevention

SQLite needs an external authority identity record. This record is not a
second configuration database and does not contain domain data. It binds a
deployment to one database identity before untrusted database contents are
accepted, and detects stale replacement, replay, and interrupted activation.

The authority directory is a protected sibling of the configured SQLite path,
outside web roots. Records are immutable and generation-named, for example:

`authority/authority-00000000000000000001-<authority-id>.json`

Each canonical record contains only:

- record format version;
- random authority ID and random database ID;
- installation ID;
- expected schema version;
- minimum accepted storage generation;
- state (`active` only for runtime selection);
- activation timestamp and optional predecessor authority ID;
- an HMAC-SHA-256 signature over the canonical record.

The signing key is deployment-protected and separate from database credentials.
It is supplied by a secret source or an owner-readable key file and is never
stored in the authority record or SQLite database. A deployment setting names
the exact expected authority ID; it is an identity binding, not a backend
selector.

The database stores the matching database ID, authority ID, installation ID,
activation generation, and lifecycle state in storage metadata. Startup:

1. opens only the explicitly configured existing database without creating it;
2. verifies the exact external authority record and its signature;
3. verifies database identity, installation identity, lifecycle state, schema,
   and integrity;
4. rejects a database whose generation is below the authority record's minimum;
5. creates the shared SQLite connection, transaction manager, and repositories
   only after validation succeeds.

The active database file is never renamed over an open database. Immutable
authority records are created exclusively, flushed, permission-restricted, and
referenced explicitly. This avoids relying on mutable-pointer replacement
semantics on Windows. Missing, ambiguous, unsigned, mismatched, or unexpected
records fail closed. Restore creates a new authority transition and requires a
coordinated deployment identity update while service is stopped.

### 2.4 Global generation semantics

SQLite storage metadata gains a monotonically increasing global generation.
Every successful outer write transaction increments it exactly once inside the
same SQLite transaction. Nested repository operations participate in the outer
transaction and do not increment independently. A rollback does not advance it.

Migration, initialization, activation, and restore use explicit documented
generation transitions. Backup manifests record database ID, authority ID,
schema version, and snapshot generation. Restore and activation accept expected
identity/generation preconditions and reject stale or conflicting state.

The generation is an ordering and replay guard, not a substitute for the
authority signature or an audit log.

### 2.5 Lifecycle state machine

The supported SQLite lifecycle is:

`initializing -> cutover_ready -> active`

`shadow` remains a non-operational legacy verification/staging state. `failed`
is terminal for unattended startup and requires explicit operator recovery.

- `initializing`: explicit initializer or migration owns the new database;
  normal runtime rejects it.
- `cutover_ready`: schema, domain data, references, integrity, and equivalence
  checks passed, but external authority is not yet committed.
- `active`: authority binding is committed and normal SQLite-only runtime may
  start.
- `failed`: initialization, migration, activation, or validation needs manual
  investigation; no automatic backend change occurs.

State transitions are explicit operations recorded in the database and the
durable maintenance journal. Re-labeling a Phase 3.5 shadow database as active
is forbidden.

### 2.6 Fresh installation

A fresh installation uses an explicit initializer; normal application startup
never creates a database or schema. The initializer must:

1. validate PHP/PDO SQLite capabilities, SQLite version, the explicit local
   path, parent ownership/permissions, free space, and exclusive nonexistence;
2. exclusively create the database and apply ordered, checksum-verified
   migrations;
3. configure and verify WAL, `synchronous=FULL`, foreign keys, busy timeout,
   schema constraints, and integrity;
4. seed authorization defaults, Admin configuration, empty registry/runtime
   state, and other required domain defaults;
5. create the initial administrator and completed installation state in a
   coordinated transaction;
6. assign database/installation identity and generation, validate every domain,
   transition through `cutover_ready`, and commit authority as a separate
   controlled step;
7. start normal service only after `active` validation passes.

On failure it may remove only artifacts it exclusively created: the exact new
database, its WAL/SHM files, its new authority record, and its migration
temporary directory. It must never clean a parent directory or a pre-existing
path.

### 2.7 Existing-installation cutover

An existing installation follows one offline, non-provisional flow:

1. validate prerequisites and obtain an authenticated, expiring local operator
   approval;
2. enter durable maintenance mode, remove public traffic, drain every writer,
   stop scheduled jobs, and verify no participant remains;
3. create and independently verify the final signed JSON backup/cutover package;
4. lock and fingerprint all eight sources in stable order and validate the
   deployment-owned access-scope policy;
5. create a new SQLite database, never reuse or promote a shadow, then import
   all eight domains in one coordinated migration transaction;
6. validate schema, integrity, constraints, references, domain equivalence,
   identities, and generation; transition only to `cutover_ready`;
7. recheck source fingerprints and stopped-writer evidence;
8. establish SQLite authority, transition to `active`, update the deployment's
   expected authority identity, and restart every worker with a fresh context;
9. verify authentication, authorization, access scopes, Admin, registry,
   database availability, runtime controls, readiness, backup eligibility, and
   no JSON access;
10. retain the final JSON package as a protected legacy archive and make old
    live domain paths inaccessible under the approved retention policy.

Any failed check before the authority commit leaves JSON unchanged and requires
an explicit abort or resume. Any interruption at or after the authority commit
leaves service in maintenance until journal and authority state are reconciled;
it never selects JSON automatically.

### 2.8 Backup, restore, and disaster recovery

Phase 3.6 format 5 remains an inactive shadow/staging format and cannot be used
as an active-store backup. Active SQLite backup requires a new format version
with:

- a transactionally consistent SQLite snapshot produced through SQLite's
  supported backup mechanism;
- authority/database/installation identity, schema version, global generation,
  lifecycle state, and checksums in the signed manifest;
- streaming archive handling without the current 5 MiB in-memory assumption;
- integrity, schema, identity, signature, and generation verification before a
  restore can be considered eligible;
- a deployment-approved confidentiality policy for storage and transport.

The existing Phase 3.6 SQLite snapshot, checksum, signature, and staging
components can be reused after review. Its format-5 orchestration, inactive
state restriction, size assumptions, and restore semantics cannot simply be
relabelled; active backup/restore requires a new dispatcher, manifest, archive
streaming, identity/generation, authority-transition, and recovery workflow.

Restore is always staged to a new path and never overwrites an active database
in place. Promotion requires maintenance mode, stopped workers, expected
authority/generation checks, a new authority transition, and complete startup
validation. Availability and application-runtime rows should be normalized to
safe disconnected/disabled values for disaster recovery unless an explicitly
approved same-environment restore proves that exact process state is valid.

Before authority commit, migration failure can explicitly return to unchanged
JSON. After authority commit, JSON is never an operational rollback target.
Recovery restores a verified SQLite backup and reconciles any newer changes.
A SQLite-to-JSON exporter may be provided for emergency inspection or migration
out, but it is not an automatic fallback and must not be wired into startup.

| Failure | Required recovery |
| --- | --- |
| Migration fails before authority commit | Keep maintenance active, discard only the new candidate, verify the original JSON fingerprints, and explicitly resume or abort to unchanged JSON. |
| Activation is interrupted | Inspect the durable journal, database state, and exact authority record. Resume the one valid transition; never infer a backend from file presence. |
| SQLite is missing or corrupt | Fail startup/readiness closed. Restore a verified staged SQLite backup or use an explicitly approved reconciliation process. |
| Startup validation fails | Remain in maintenance, expose secret-free diagnostics, and repair or restore SQLite; do not construct JSON repositories or defaults. |
| SQLite accepted post-activation writes | JSON is stale by definition. Recover from generation-bound SQLite backup and reconcile newer durable records if available. |
| Restore is requested | Verify and stage to a new path, stop workers, commit a new authority transition, restart, and run complete operational health checks. |

## 3. Runtime composition and dependency inventory

One earliest-entry composition boundary must create an immutable
`InternalStorageContext`. For normal runtime it contains one validated existing
SQLite connection, one shared transaction manager, the eight domain
repositories, and secret-free health metadata. No service may construct a JSON
repository by default.

The audited production dependency inventory is below. Methods named in the
second column either construct a concrete JSON class, trigger JSON bootstrap,
or operate on a dependency that is currently concretely JSON-backed.

| Area | Current file and method/path | Classification and required boundary |
| --- | --- | --- |
| Setup | `app/Services/SetupService.php::__construct`, `status`, `createInitialAdmin`; `app/Services/AdminService.php::status` | Replace defaults with `UserStorage` and `InstallationStorage` from the context. Initial administrator plus installation completion needs one SQLite transaction. |
| Authentication | `app/Services/AuthService.php::__construct` and login password rehash; `app/Middleware/AuthenticationMiddleware.php::__construct`; `app/Security/SecurityConfiguration.php::configuration` | Replace with `UserStorage`, `ApiKeyStorage`, `AuthorizationStorage`, and `AdminConfigurationStorage`. Security configuration must fail closed instead of substituting defaults after active-store failure. |
| Users | `app/Services/UserManagementService.php::__construct`, user create/update/delete/password and role operations | Existing `UserStorage` is sufficient; inject it. Cross-domain owner/API-key behavior must share the context transaction manager. |
| API keys | `app/Services/ApiKeyService.php::__construct`, `create`, usage update, enable/disable/revoke | Existing `ApiKeyStorage` and `UserStorage` are sufficient; inject both. Authentication usage updates are writes. |
| Authorization | `app/Services/AuthorizationService.php::__construct`; principal construction in `AuthenticationMiddleware` | Existing `AuthorizationStorage` is sufficient. `access-scopes.json` remains a legitimate external policy input and is validated against this repository. |
| Admin configuration | `app/Services/AdminService.php::__construct`, `saveServer`, `saveCors`, `saveAuthentication`, `saveRuntime`, `saveBackupSchedule`; `app/Runtime/ApiProcessManager.php::__construct`; `app/Runtime/SqlParserProcessManager.php` | Use `AdminConfigurationStorage`. Process-manager configuration access may need a narrow read-only provider rather than repository construction. |
| Database registry | `app/Database/DatabaseDirectory.php::__construct`; `app/Database/DatabaseContextResolver.php::__construct`; `app/Services/DatabaseAdministrationService.php` create/update/delete/default operations; `app/Services/AdminService.php::saveDatabase` | Use `DatabaseRegistryStorage`/`DatabaseRegistryReader`; do not expose credential rows through a generic configuration interface. |
| Database availability | `app/Runtime/DatabaseAvailabilityManager.php`, including default-registry construction and `RuntimeConfiguration::ensure`; availability middleware; `AdminService::controlDatabase`; database deletion cleanup | Use `DatabaseAvailabilityStorage`. Middleware and database administration must receive it from the same context as the registry. |
| Runtime settings/state | `app/Runtime/ApplicationRuntimeManager.php`, including `RuntimeConfiguration::ensure`; `app/Middleware/ApplicationRuntimeMiddleware.php`; `AdminService::controlApi`, `controlSqlParser`, and internal runtime control | Use `ApplicationRuntimeStorage`. Launch/control CLI needs the same earliest-entry context. |
| Health and production validation | `app/Health/ApplicationHealthMonitor.php::configurationHealth`, `configurationShapeIsValid`, `restoreSafety`; `app/Deployment/ProductionValidator.php` | Requires a narrow `InternalStorageHealthReader` plus domain readers. File-shape checks become SQLite schema/integrity/identity/generation/readability checks; access-scope readiness remains external policy validation. |
| Startup and HTTP composition | `start-linux.sh`, `start-windows.bat`, `api/index.php`, `admin/api.php`, `api/health.php`, `sqlparser/index.php` | Architectural redesign: create/validate one context before configuration, CORS, authentication, health, or middleware. Launchers must stop invoking JSON bootstrap in the final runtime. |
| CLI utilities | `scripts/bootstrap-runtime-configuration.php`; `database-runtime-control.php`; `find-available-port.php`; `prepare-local-encryption-key.php`; `verify-development-runtime.php`; `validate-access-scopes.php`; `report-frontend-reader-accounts.php`; `migrate-database-registry.php` | Runtime utilities use the context or narrow readers. JSON bootstrap/registry migration become legacy migration only. Access-scope validation remains legitimate external JSON plus SQLite readers. Key/port utilities require redesign so they do not construct JSON repositories. |
| Backup and restore | `app/Backup/ApplicationBackupManager.php::create`, source validation, restore activation; `app/Backup/BackupRecoveryService.php::__construct`, `create`, `restore`, schedule provider; `scripts/application-backup.php` | Existing JSON manager/formats are legacy migration only. Add a backend-independent backup dispatcher whose sole normal implementation is active SQLite backup/restore. |
| Factory | `app/Storage/StorageRepositoryFactory.php` repository methods | Transitional composition helper. It must not remain a permanent backend switch; final production composition creates SQLite repositories only, while legacy tooling explicitly creates JSON adapters. |

Tests and isolated validator reuse such as constructing a JSON validator with
`/dev/null` are not production authority bypasses, but implementation should
eventually extract domain document validators where that makes the separation
clear. Where existing interfaces are insufficient, add narrow capabilities; do
not add a generic key/value repository that bypasses domain validation.

### Keep only for explicit legacy operations

- JSON implementations of the eight domain contracts;
- `RuntimeConfiguration::ensure()` and JSON bootstrap behavior;
- JSON registry migration and implicit legacy conversion;
- JSON backup formats and JSON restore activation;
- legacy import, equivalence checking, compatibility fixtures, and optional
  emergency export.

These paths must live behind explicitly named migration/legacy commands and
refuse invocation from normal SQLite runtime.

### Keep as intentional non-database JSON or operational files

- deployment-owned `access-scopes.json`;
- dashboards, reports, charts, SQL Resources, examples, and templates;
- HTTP JSON payloads and signed backup manifests;
- process PID/control files, logs, health caches, rate-limit state, sessions,
  and other ephemeral operational data.

Each retained item needs its own permissions and lifecycle but is not imported
merely because it uses JSON syntax.

## 4. Deployment validation and activation gates

| Environment/concern | Required evidence | Gate classification |
| --- | --- | --- |
| Linux production | Supported PHP/PDO SQLite and SQLite library; local supported filesystem; owner-only database/authority/key paths; WAL, `synchronous=FULL`, foreign keys, busy timeout; multi-worker drain/restart; backup/restore and interruption drill | Blocks activation on every Linux deployment. |
| WSL2 development | The same functional extension, schema, transaction, migration, corruption, and recovery tests in isolated temporary paths | Required development evidence, but never substitutes for Linux service-manager or Windows production evidence. |
| Windows CLI/service | Compatible bundled PHP extensions; NTFS ACLs; exclusive authority creation; WAL/SHM behavior; path/long-path handling; open-handle restart; antivirus interaction; backup/restore and crash tests | Blocks activation on supported Windows deployments. |
| IIS FastCGI | All relevant application pools receive the same database/authority identity; coordinated drain/recycle; stale worker rejection; scheduled task coordination; application-pool identity ACL verification | Blocks IIS production activation. It does not block inactive dependency-injection work. |
| Multiple PHP workers | No worker may serve during maintenance or retain a stale context after authority transition; readiness must reject mismatched identity; busy/concurrency tests must meet limits | Blocks every multi-worker production activation. |
| PHP/process restart | Deterministic fail-closed startup for missing/corrupt/stale state and deterministic recovery from interrupted maintenance/activation | Blocks activation. |
| Filesystem permissions | Service identity has only necessary database/WAL/SHM access; authority/key/archive directories are outside web roots; no network filesystem without explicit SQLite qualification | Blocks activation. Periodic permission drift checks are later operational hardening. |
| SQLite extensions/version | `PDO`, `pdo_sqlite`, and `sqlite3` availability plus the framework minimum SQLite version at install and every startup | Blocks initialization and activation. |
| WAL and durability | Observed WAL mode, full synchronization, checkpoint behavior, disk-full handling, abrupt-stop recovery, and backup consistency on the actual volume | Blocks activation. Long-duration performance tuning may continue later without weakening durability. |
| Antivirus/file locking | Qualified exclusions or demonstrated safe behavior for database, WAL, SHM, authority, and staging paths; no restore promotion races | Blocks Windows/IIS activation if endpoint protection is present. Ongoing vendor-version requalification is later hardening. |

Production activation also requires approved monitoring, retention, key
rotation/custody, recovery objectives, operator runbooks, and a successful
restore drill. Capacity/performance tuning, periodic drills, permission-drift
monitoring, and additional observability can continue as hardening after the
minimum release gate, provided none is being used to compensate for an
unverified correctness or recovery guarantee.

## 5. JSON retirement plan

Retirement is staged and explicit:

1. inventory and route every mutable domain consumer through interfaces;
2. place JSON repositories in a legacy migration namespace/tool boundary;
3. implement fresh initialization and the offline migration coordinator;
4. complete equivalence, activation, active backup, restore, and recovery tests;
5. remove JSON defaults, automatic JSON creation, implicit migrations, normal
   JSON backup/restore, and the backend selector from production startup;
6. archive the final signed JSON cutover package outside live paths under the
   approved retention policy;
7. after an approved retention interval, remove or lock down obsolete live
   domain JSON files through a separate operator action.

No phase silently deletes legacy configuration. Public/static JSON and
deployment policy are not retirement targets.

## 6. Implementation roadmap

### Phase 3.7B-1 — Inactive SQLite-only composition preparation

Scope:

- add the context/composition contracts and convert concrete JSON type hints to
  domain interfaces;
- inventory and remove default concrete construction from services,
  middleware, health, scripts, and process managers;
- add static/runtime tests that identify bypasses;
- continue constructing JSON in current production paths and keep SQLite
  activation hard-disabled.

Likely files: `app/Services/`, `app/Middleware/`, `app/Database/`,
`app/Runtime/`, health/deployment classes, `app/Storage/`, HTTP/CLI entry-point
tests, and composition tests.

Acceptance: all eight domain dependencies can be supplied by one context; no
behavior or authority changes; the full suite passes; static checks enumerate
any deliberately remaining legacy construction.

Required tests: constructor/interface compatibility for all eight domains;
service and middleware behavior with injected JSON test adapters; entry-point
composition tests; static scans for concrete repository construction; the full
database-independent and SQLite repository suites.

Stop if an operation cannot be expressed by an established domain interface or
would require changing business/database-driver behavior.

### Phase 3.7B-2 — Identity, generation, and lifecycle foundation

Implementation status: complete as inactive infrastructure. Schema version 6
adds random database identity, lifecycle/activation metadata, and the global
generation constraint. All inactive SQLite domain repositories mark mutations
through the shared transaction manager. Strict, read-only authority parsing
and HMAC validation are available only to isolated callers and tests. JSON is
still authoritative and production routing remains hard-disabled.

Scope:

- add ordered SQLite migrations for identity, global generation,
  `cutover_ready`, and activation metadata;
- increment generation once per successful outer write transaction;
- implement authority-record parsing/signature validation as inactive
  infrastructure.

Files: a new ordered migration and schema tests under `app/InternalStorage/`;
`SqliteTransactionManager`; storage metadata/context classes; new authority
value-object/validator classes and isolated tests.

Dependencies: 3.7B-1 contracts and existing Phase 3.3 transaction manager.

Acceptance: transaction, nested-write, rollback, stale-generation, record
tamper, identity mismatch, and migration checksum tests pass without production
routing.

Required tests: one generation per outer commit; no generation on rollback;
nested participation; concurrent writers; malformed, tampered, or ambiguous
authority records; wrong database/installation identity; downgrade and stale
generation rejection; migration upgrade and checksum mismatch.

Stop on any ambiguous transaction ownership or platform durability result.

The implemented mutation contract is explicit rather than inferred from
SQLite row counts: `write()` marks a framework-owned mutation only after its
callback succeeds, while `immediate()` supports unmarked migration, read, and
no-op units. Nested repository writes share the owner marker, and the owner
advances generation immediately before commit.

### Phase 3.7B-3 — Explicit fresh-install initializer

Scope:

- implement exclusive initialization, domain seeding, first-admin atomicity,
  validation, and narrowly scoped cleanup;
- do not call it from normal startup.

Files: an explicit initializer command/service under `app/InternalStorage/` and
`scripts/`; schema/default seed definitions; setup transaction integration;
initializer documentation and tests. Existing launchers remain unchanged.

Dependencies: 3.7B-2 identity/lifecycle foundation.

Acceptance: clean install reaches `cutover_ready`; interrupted/invalid installs
remain non-operational; retries and cleanup cannot damage pre-existing paths;
Linux and Windows filesystem tests pass.

Required tests: exclusive create, existing target refusal, all-domain seed
validation, first-admin atomicity, every interruption point, permission and
disk-full failures, narrowly scoped cleanup, and no implicit startup creation.

Stop if exclusive creation, permissions, or secret custody are not enforceable.

### Phase 3.7B-4 — SQLite-only runtime integration, hard-disabled

Scope:

- construct all operational components from a validated SQLite context;
- redesign readiness, production validation, backup dispatch, and launchers;
- add fail-closed missing/corrupt/wrong-authority tests;
- retain a temporary explicit safety gate that cannot enable production by
  default. It is not a permanent backend selector.

Files: HTTP/Admin/health/SQL Parser composition roots; `app/Storage/` context;
services, middleware, database resolution, runtime/process managers,
`SecurityConfiguration`, health and production validation; launcher/CLI code
only where needed to accept the still-disabled context.

Dependencies: 3.7B-1 through 3.7B-3.

Acceptance: isolated integration tests exercise every entry point against an
explicit test database; JSON and SQLite are never mixed in a process; business
database drivers remain independent; real deployment remains disabled.

Required tests: every entry point and eight-domain workflow; setup, login, API
keys, authorization, Admin, database/runtime control, and readiness;
missing/corrupt/stale/wrong-authority fail-closed behavior; no-fallback and
no-create assertions; static mixed-backend scan; application-driver separation.

Stop on any implicit database creation, JSON fallback, or concrete bypass.

### Phase 3.7B-5 — Offline migration and controlled activation

Scope:

- implement the durable maintenance journal, process drain verification,
  stable locked capture, signed final JSON package, fresh import, equivalence,
  access-scope reference validation, authority commit, and crash recovery;
- require explicit local operator authorization and planned downtime.

Files: new maintenance/cutover coordinator and journal classes under
`app/InternalStorage/`; a dedicated local CLI under `scripts/`; launcher
maintenance checks; migration/equivalence components; cutover runbook and
integration tests.

Dependencies: all preceding phases and an approved operational drain procedure.

Acceptance: every crash point has one deterministic recovery path; pre-commit
abort preserves verified JSON; post-commit startup is SQLite-only; concurrency
and manual-change simulations fail safely.

Required tests: in-flight writer drain, new-writer rejection, lock ordering,
fingerprint changes, eight-domain equivalence, invalid access-scope references,
approval expiry/replay, crash at every journal transition, pre-commit abort,
post-commit no-fallback, and Linux/Windows multi-process tests.

Stop on any active writer, changed fingerprint, incomplete validation,
ambiguous journal, or authority mismatch.

### Phase 3.7B-6 — Active backup, restore, and recovery

Scope:

- add the new active-store backup format, streaming archives, signing,
  generation/identity binding, staged restore, safe runtime-state normalization,
  retention, and disaster-recovery runbooks.

Files: `app/InternalStorage/Backup/`, backup dispatcher/service and CLI, signed
manifest/archive streaming code, Admin backup integration, recovery tests, and
backup/recovery documentation. Format 5 remains a legacy shadow format.

Dependencies: active identity/generation semantics and approved key,
confidentiality, and retention policies.

Acceptance: full-size backup/restore drills, corruption/tamper/stale-backup
tests, disk-full interruption, and cross-platform promotion tests pass.

Required tests: concurrent snapshot consistency, signature/checksum/identity
and generation failures, large streaming archives, retention, staged-only
restore, runtime-state normalization, authority transition, corruption,
disk-full, power interruption, and a recovery-time drill.

Stop if confidentiality, key custody, or recovery-time objectives are unmet.

### Phase 3.7B-7 — Legacy runtime retirement

Scope:

- remove the backend selector, JSON defaults, live JSON bootstrap, implicit
  JSON migrations, and JSON runtime backup/restore from production paths;
- retain only explicitly named migration/export tooling and fixtures;
- update documentation and deployment packaging.

Files: `InternalStorageConfiguration`, `StorageRepositoryFactory`, JSON
repositories/bootstrap and registry-migration call sites, launchers, backup
dispatch, packaging, documentation, and static dependency tests. Moving legacy
classes requires an explicit compatibility plan for tooling and fixtures.

Dependencies: production-qualified activation and recovery.

Acceptance: static and dynamic tests prove normal runtime cannot construct or
fall back to a JSON repository; legacy import remains isolated and usable.

Required tests: production dependency graph/static scan, all operational entry
points with JSON absent, import of every supported legacy source version,
emergency-export isolation, packaging scan, and full regression suite.

Stop if any supported production workflow still depends on mutable JSON.

### Phase 3.7B-8 — Deployment qualification and release gate

Scope:

- perform Linux multi-worker and Windows/IIS drain, restart, ACL, locking,
  backup, restore, power/interruption, and disaster-recovery exercises;
- conduct security and operational review and approve release/runbooks.

Files: deployment examples, production validator, approved platform scripts,
operations/runbook documentation, and environment qualification evidence.
Production defaults change only under a separately approved release.

Acceptance: documented evidence meets availability, security, recovery, and
platform requirements. Only this gate may authorize production activation.

Required tests: real Linux multi-worker and supported Windows/IIS matrices,
worker drain/recycle, ACLs, WAL/antivirus/open-handle behavior, abrupt restart,
large backup/restore, stale-worker rejection, monitoring, and disaster recovery.

Stop if any supported production platform lacks repeatable drain, integrity,
authority, permission, backup, or recovery evidence.

## 7. Remaining policy and deployment decisions

The architecture is no longer blocked by an unresolved storage model. These
implementation-time policy inputs still require owner approval before their
respective phases can complete:

- exact protected authority directory and secret/key provider per deployment;
- authenticated local operator approval, expiry, and separation of duties for
  cutover;
- exact service drain/restart procedures for Linux service managers,
  PHP-FPM/Apache, Windows/IIS, scheduled jobs, and runtime-control processes;
- active-backup retention, encryption-at-rest/transport, key custody, maximum
  size, and recovery objectives;
- whether same-environment restore may preserve runtime/availability state;
- legacy JSON archive retention and secure destruction schedule.

These are explicit production gates, not reasons to preserve dual runtime
authority or a backend selector.

## 8. Exact next phase

The next implementation phase is **Phase 3.7B-1 — Inactive SQLite-only
composition preparation**. It may refactor dependency boundaries and add
bypass tests, but must leave JSON authoritative and SQLite activation disabled.
It must not add startup database creation, perform migration, commit authority,
retire JSON files, alter SQL Server behavior, or enable a production selector.

Production activation remains blocked until Phases 3.7B-1 through 3.7B-8 and
their explicit gates are complete.

## Phase 3.7B-3 status: explicit fresh installation complete

The fresh-install blocker is now addressed by the isolated
`SqliteInstallationInitializer`. It reuses the existing setup validator,
password hasher, role model, eight storage contracts, schema runner, identity
metadata, transaction manager, and lifecycle manager. It introduces neither a
parallel setup model nor a ninth domain.

Initialization is fail-closed: the target is a new absolute local path under a
private writable directory, exclusive ownership is represented by an
operation-owned staging directory, and only a fully validated `cutover_ready`
database is atomically published without replacement. First-administrator
creation and installation completion are one transaction. Failure injection at
schema, seeding, administrator, completion, validation, and publication leaves
no partial operational store and never deletes another owner's file.

This completion does not activate SQLite. JSON remains operationally
authoritative, no authority record is published, and startup, the operational
repository factory, and application database drivers remain unchanged. The
next eligible work is the separately reviewed Phase 3.7B-4 production
composition/activation phase; startup must never invoke this initializer.

## Phase 3.7B-4 status: inactive composition gates complete

The inactive `SqliteRuntimeComposer` now proves that a fully active synthetic
store can be validated and composed into all eight interfaces without a
JSON/SQLite selector. It requires explicit database and authority inputs,
performs schema, integrity, domain, identity, lifecycle, generation, encryption,
and authority checks twice around the operational connection open, and fails
closed without repair or fallback.

This is preparation, not activation. Tests create `active` fixtures only through
an explicit controlled lifecycle transition and synthetic signed authority.
Production databases are not transitioned, authority records are not published,
and startup and `StorageRepositoryFactory` remain JSON-based. A separate
immutable read-only inspector validates checkpointed `cutover_ready` databases
without constructing an operational context.

Phase 3.7B-5 may build only on these gates under separate approval. Remaining
work includes coordinated production bootstrap, deployment policy/readiness,
authority publication, active backup/recovery, worker drain and restart, and
eventual removal of JSON compatibility paths.

## Phase 3.7B-5 status: offline migration preparation complete

The inactive coordinator now requires an exclusive caller-owned lock and
authenticated, expiring supervisor evidence for the exact source fingerprint
and all known writer classes. It reuses the Phase 3.5 capture, validation,
import, canonical comparison, and shadow verification components. A signed
external attestation binds source fingerprints, migration and destination
identities, maintenance ownership, and verification results before an explicit
offline-only `shadow → cutover_ready` preparation.

Authority record preparation and exclusive publication exist as isolated
components, but no production code calls them. The coordinator neither
publishes authority nor activates SQLite. Interruption remains fail-closed with
JSON authoritative through this phase.

Generation floors reject a stale database paired with newer authority but do
not detect replay of both matching historical artifacts. Phase 3.7B-6 must not
claim full rollback resistance without approved external monotonic state and a
coordinated backup/recovery generation policy.

## Phase 3.7B-6 status: activation safety design complete

[`Internal-SQLite-Activation-Safety-Design.md`](Internal-SQLite-Activation-Safety-Design.md)
now defines the production trust boundary, practical self-hosted monotonic
registry, authority-key custody, exact non-atomic activation order,
authenticated append-only journal, crash matrix, worker drain/restart runbooks,
recovery contracts, and active-backup prerequisites. This phase is documentation
and threat modeling only; no production route, lifecycle, or authority has been
activated.

The earlier roadmap label describing Phase 3.7B-6 as active-backup
implementation is superseded by this safety-design gate. Active backup remains
a mandatory later implementation prerequisite before production activation.
The next implementation phase must remain hard-disabled and may build the
external-generation, journal, coordinator, and recovery contracts only after
the blocking decisions in the design are approved.

## Phase 3.7B-7 status: inactive activation-safety foundation complete

The narrow external-generation contracts, synthetic protected registry,
authenticated immutable journal, read-only recovery inspector, strict authority
format 2, and isolated activation-safety validator are implemented for tests.
They are not production configuration or a production activation coordinator.
Format 1, JSON routing, the repository factory, startup, application drivers,
and format-5 shadow backup behavior remain unchanged.

Production still requires an approved independent monotonic provider, key
custody, worker/traffic coordination, platform durability qualification,
active backup/recovery, and a separately authorized activation implementation.

## Phase 3.7B-8A status: isolated coordinator complete

The complete activation order and same-operation recovery behavior are now
exercised only inside a marked private system-temporary harness. Exact operator
approval and maintenance ownership are mandatory, and every intermediate effect
is authenticated and read back. A separate planner proposes recovery without
mutation.

This does not satisfy production activation: there is no production provider,
command, routing, startup composition, worker drain, active backup/recovery, or
deployment qualification. JSON remains operationally authoritative.

## Phase 3.7B-8B status: isolated active backup and staging complete

A separate format-6 library now demonstrates encrypted, authenticated,
generation-bound online backup and fail-closed staged restore against the B8A
synthetic active-store harness. It supports payloads above format 5's limit,
validates all eight domains, and provides read-only recovery classifications.
It neither changes format 5 nor integrates with production scheduling, Admin,
startup, routing, repository composition, authority publication, or external
generation mutation.

This resolves the isolated implementation proof, not the operational blocker.
Production still requires approved key custody/rotation, a real independent
monotonic provider, retention and off-host policy, platform-qualified file and
directory durability, worker/traffic coordination, recovery authorization and
promotion, monitoring, and full Linux and Windows/IIS disaster-recovery drills.

## Phase 3.7B-8C status: qualification contracts complete

Inactive contracts and read-only tools now express evidence required for an
external generation provider, deployment identity, key custody, worker drain,
filesystem durability, and authorized recovery. Missing evidence is classified
as blocked, operator-required, or unsupported; success never authorizes
activation.

No real provider, secret source, worker controller, scheduler, production path,
or recovery mutation was introduced. Real deployment selection and evidence
remain blockers documented in
[`Internal-SQLite-Production-Qualification.md`](Internal-SQLite-Production-Qualification.md).

## Phase 3.7B-9 status: multi-server architecture qualified in design only

The repository contracts were assessed for heterogeneous application nodes.
They currently depend on one process-local PDO connection, shared transaction
manager, local paths and callable mutations, so they are not remote-service
contracts. The recommended SQLite-only topology is one externally fenced
storage owner on qualified local storage, reached through a future authenticated
domain protocol. Shared SMB/NFS SQLite and independent node opens are rejected.

Only a read-only synthetic topology evaluator was added. No internal network
service, remote repository, startup integration, owner lease, worker control or
activation path exists. See
[`Internal-SQLite-Multi-Server-Architecture.md`](Internal-SQLite-Multi-Server-Architecture.md).
