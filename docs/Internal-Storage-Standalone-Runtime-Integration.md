# Standalone SQLite runtime integration

## Status

This phase prepares real dependency injection for the approved single-server
SQLite profile without changing production behavior. JSON remains the active
backend. `StorageRepositoryFactory`, API/Admin/SQL Parser entry points, startup,
and application-data drivers do not reference the candidate composer.

`StandaloneServiceComposer` is an inactive composition harness. It requires an
explicit `single_server_sqlite` profile, an existing active schema-version-7
database, authenticated authority binding, installation/database identities,
and any independent database-registry encryption key. It cannot create,
migrate, select, or activate storage.

## Production consumer inventory

| Entry point / consumer | Current construction and JSON dependency | Operations | SQLite equivalent / candidate status | Transaction and activation dependency |
|---|---|---|---|---|
| `api/index.php` middleware chain | Services default to `StorageRepositoryFactory` | Authentication, authorization, availability, runtime checks | Candidate injects SQLite contracts into the real middleware/services | Per-request context; requires active authority |
| `admin/api.php` | Controllers/services use default constructors | Setup, users, API keys, settings, registry, availability, runtime | Domain services are compatible; full Admin orchestration still contains process/backup/health JSON coupling | Shared SQLite transaction manager; activation required |
| `sqlparser/index.php` | Authorization/runtime/registry defaults are JSON | Authorization, logical database resolution, runtime gate | Candidate constructs authorization, directory, resolver and SQL Parser runtime middleware | Read-only until external SQL connection; activation required |
| `AuthenticationMiddleware` | Default factory for users, roles and keys | User/session/API-key lookup; key last-used update | Fully injectable and composed | Key authentication mutation advances generation once |
| `AuthService` | Injected `UserStorage`; security/session files remain external | Login, password rehash, session state | Repository-compatible; constructed in candidate | Password rehash is transactional; session/rate-limit state remains file-based |
| `ApiKeyService` | Injected key/user/authorization contracts | List, create, enable, revoke, authenticate | Fully compatible including expiration | Repository write transaction |
| `AuthorizationService` and authorization middleware | Injected authorization contract | Role and permission reads | Fully compatible | Read-only |
| `UserManagementService` | Injected user contract | User/profile/role/password lifecycle | Fully compatible | Repository write transaction |
| `SetupService` | User/installation contracts plus file lock | Installation status/first admin | Status compatible; fresh install should use SQLite initializer, not live setup mutation | Existing two-repository method is not one SQLite outer transaction; initializer owns fresh setup |
| `DatabaseDirectory` / `DatabaseContextResolver` | Registry and availability contracts | Metadata, profile resolution, availability | Fully compatible and tested without SQL Server | Reads; no connection opened |
| `DatabaseAdministrationService` | Registry, availability, health and external callbacks | Profile CRUD, availability and tests | Registry/listing compatible; connection callbacks simulated | Writes are transactional; connectivity remains external |
| `AdminService` | Multiple injected contracts plus process, health and backup defaults | Settings, status, runtime/process control, backup | Inactive operations composition injects SQLite repositories, backend-aware health/backup and fail-closed process adapters | Requires native host qualification before routing |
| `ApplicationRuntimeMiddleware` | Application runtime contract | Fail-closed service admission | Fully injectable and composed for API and SQL Parser | Read-only |
| `DatabaseAvailabilityMiddleware` | Resolver/availability contracts | Request admission | Fully injectable and composed | Read-only |
| `ApplicationHealthMonitor` | JSON defaults plus injectable authoritative configuration/runtime probes | Readiness, detailed health, restore safety | SQLite composition injects SQLite probes; JSON production retains direct JSON validation | Backend-specific probe required; no cross-backend fallback |
| `BackupRecoveryService` / `ApplicationBackupManager` | JSON file manifests and restore paths | JSON backup/restore | Legitimate for JSON authority today; active SQLite uses separate format-6 manager | Must select exactly one authoritative backup contract after activation |
| CLI runtime scripts | Factory or direct JSON reads | Availability, ports, validation, reports | Some factory consumers are interface-compatible; direct-file tools require review | Must receive explicit context or remain JSON resource tools |
| Background/scheduled backup | Backup configuration and status files | Timed mutations and backups | Must be blocked during maintenance; SQLite backup path remains inactive | Host-controller drain required |

## JSON-specific coupling findings

### Authoritative internal state requiring migration or backend-aware handling

- The production-default `ApplicationHealthMonitor` reads and validates the
  seven JSON state files directly. Inactive SQLite composition supplies
  backend-specific probes and does not execute those JSON readers.
- `ApplicationBackupManager` backs up and restores authoritative JSON files.
- `BackupRecoveryService` stores backup job/status state in JSON.
- `SetupService` uses a file lock and a compensating two-repository setup flow;
  SQLite fresh installation already has a stronger atomic initializer.
- Process/runtime scripts construct the active JSON factory directly.
- `scripts/migrate-database-registry.php` and
  `scripts/prepare-local-encryption-key.php` instantiate `DatabaseRegistry`
  directly and are JSON-era operator tools.

### Legitimate JSON that remains JSON

- SQL Resources and their tracked/runtime definitions.
- Dashboard/report/chart definitions managed by the frontend configuration
  writer.
- Deployment policy, access-scope policy and static application configuration.
- Logs, audit logs, backup archives/manifests and non-authoritative evidence.
- SQL Parser request input and HTTP request bodies.
- Rate-limit/session operational files unless a separate design migrates them.

### Diagnostic or compatibility-only JSON access

- JSON repository validators instantiated with `/dev/null` by SQLite
  repositories to preserve validation parity.
- Migration snapshot capture and shadow comparison.
- Health/cache/process diagnostic files.
- Test fixtures and synthetic authority/maintenance documents.

### Requires owner review

- Whether rate-limit and session state must survive worker/server restart as
  authoritative internal state.
- Whether backup schedule/status belongs in SQLite or remains operational file
  state.
- Which legacy registry/encryption preparation scripts remain supported after
  activation.
- Native operational qualification for the backend-aware health and
  restore-safety checks.

## Dependency graph

```text
inactive test/operator harness
  -> StandaloneServiceCompositionRequest
     -> explicit single_server_sqlite profile
     -> SqliteRuntimeCompositionRequest
        -> existing database/path validation
        -> read-only preflight validation
        -> authority + installation + database + schema binding
        -> one process-local SQLite connection
        -> one writer-class-bound SqliteTransactionManager
        -> SqliteStorageContextBuilder
           -> eight repository interfaces
              -> real API/Admin/SQL Parser services and middleware
```

The resulting process-scoped graph exposes only the API, Admin or SQL Parser
services owned by its trusted writer class, together with backend, schema,
lifecycle, generation and hashed identity fingerprints. API-key last-used
updates are therefore admitted as `api`, Admin mutations as `admin`, and SQL
Parser composition cannot impersonate either. Nested transactions preserve the
outer writer identity; unknown or cross-class writes fail closed. The graph
stores no mutable global backend selection and has no hidden JSON fallback.

## Integration status

### API

Fully executed with synthetic state:

- managed API-key creation, authentication, expiration and revocation;
- authorization-role reads;
- logical database listing and availability;
- pre-connection database profile resolution;
- real authentication, availability and runtime middleware construction.

Session HTTP behavior and SQL execution are outside the harness. No SQL Server
connection is made.

### Admin Console

Fully executed:

- installation status;
- user listing and user creation;
- API-key management;
- authorization roles;
- server/database registry listing;
- availability and application runtime repository contracts.

Constructor/contract validation only:

- full `AdminService` process control, health aggregation and backup
  orchestration, because those paths include intentionally external or
  JSON-specific dependencies.

### SQL Parser

The harness constructs the real authorization service, logical database
directory, context resolver and SQL Parser runtime middleware. It decrypts a
synthetic bound registry envelope and resolves the pre-connection context.
Parser execution and SQL Server connectivity are not invoked.

## Standalone maintenance coordinator

`StandaloneMaintenanceCoordinator` defines process-local semantics:

1. admit known writer classes only in `normal` state;
2. issue a maintenance request and increment maintenance generation;
3. deny new writers immediately;
4. report outstanding writer tokens/classes;
5. block background admission;
6. enter `quiescent` only after known writers drain;
7. authorize offline preparation only after `verifyQuiescent()`;
8. resume only for the matching request.

This is not infrastructure fencing. A flag and cooperative tokens cannot find
or terminate uncooperative, paused or orphaned processes. Production requires a
trusted host controller to stop ingress, enumerate and drain/terminate the
complete worker set, exclude schedulers/CLI jobs, prove handle release, and
issue authenticated evidence.

## Writer-drain evidence

The authenticated evidence binds:

- deployment, installation and database identities;
- maintenance request and generation;
- host and issuer identities;
- all required worker classes (`api`, `admin`, `sqlParser`, `cli`, `scheduler`,
  `backup`, `background`);
- zero-active status, per-class observations and proofs;
- issue/expiry times; and
- explicit `synthetic` or `production` classification.

Unknown/missing workers, active writers, expired evidence, binding/generation
mismatch, invalid authentication, unavailable controller evidence, or
synthetic evidence in production mode fail closed. A later writer admission is
prevented by maintenance state and invalidates generation-bound evidence.

## Host adapter requirements

### Windows IIS/FastCGI

The future signed adapter must identify the IIS application-pool identity,
block new requests, enumerate FastCGI workers and in-flight requests, stop the
pool when required, exclude Scheduled Tasks and CLI writers, verify process
termination and SQLite handle release, issue short-lived authenticated drain
evidence, and restart the pool before reopening ingress. It must use approved
Windows APIs/PowerShell under least privilege. No IIS command was executed.

### Linux Nginx/PHP-FPM

The future signed adapter must block Nginx ingress, drain the PHP-FPM queue,
enumerate master/pool workers and in-flight requests, stop/terminate the target
pool, exclude cron/systemd timers and CLI writers, verify process and SQLite
handle release, issue short-lived authenticated evidence, restart PHP-FPM, then
reopen Nginx ingress. No systemd, Nginx, cron or PHP-FPM command was executed.

WSL2 does not qualify either adapter.

## Operator preflight and dry run

The read-only command is:

```bash
php scripts/internal-storage-standalone-preflight.php \
  --database=/absolute/path/internal.sqlite \
  --profile=single_server_sqlite \
  --state=cutover_ready \
  --dry-run \
  --temporary-directory=/isolated/writable/path
```

It reports each check with identifier, `PASS`/`FAIL`/`BLOCKED`/
`NOT_APPLICABLE` status, reason, required action, evidence classification and
timestamp. Overall readiness never converts missing evidence to PASS.

The CLI intentionally has no activation or migration option. Without external
credential, maintenance, backup and recovery evidence it reports BLOCKED or
FAIL. Dry run additionally constructs the same real service graph around the
read-only repository context and invokes safe setup, user, API-key,
authorization, database-directory, runtime and configuration reads. Encrypted
registry candidates require the class-level harness to receive an explicit
independent key; the CLI does not read secret material from arguments. Reports
expose only identity fingerprints, schema/lifecycle/generation and reason
codes.

Preflight uses an existing-file, read-only SQLite connection. Tests compare
database hash and generation before/after and verify missing paths are not
created. It never writes JSON, changes lifecycle/generation, opens SQL Server,
starts services, migrates, or activates.

## Security and failure review

- Password/API-key hashes and expiration/revocation behavior are preserved.
- Registry credential envelopes remain encrypted with an independent key.
- Wrong/missing storage identities, schema, authority or encryption keys fail
  closed through the existing runtime composer.
- Candidate logs use an explicit disposable directory and reports redact raw
  identities and secrets.
- Maintenance admission rejects unknown writer classes and all writers after a
  maintenance request.
- SQLite missing/unavailable state fails without implicit creation.
- Busy timeout, rollback, generation and crash behavior remain covered by the
  existing multi-process SQLite suites.

## Remaining blockers

1. Backend-aware health/configuration validation.
2. Backend-aware application backup scheduling/status and restore safety.
3. Reviewed production composition root for all controllers/middleware.
4. Real signed IIS and PHP-FPM host-controller implementations.
5. Native Windows and Linux qualification of admission, drainage and handles.
6. Production authority/evidence/key custody and rotation.
7. Operator-approved activation command and recovery runbook.
8. Monitoring for database availability, busy timeout, disk space, corruption,
   backups, maintenance and authority mismatch.

The isolated service graph demonstrates compatibility; it does not establish
that every production consumer is integrated or that activation is ready.
