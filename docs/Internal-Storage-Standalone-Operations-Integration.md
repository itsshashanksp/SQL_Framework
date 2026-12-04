# Standalone internal-storage operations integration

## Status and safety boundary

Phase 3.7B-19 completes an **inactive** operations composition candidate for
the approved single-server SQLite architecture. JSON remains authoritative,
`sqliteActivationImplemented` remains false, and the active factory and HTTP
entry points do not reference the candidate. SQLite is for framework state;
SQL Server remains the application/business database.

## Backend-aware architecture

Narrow health, backup, process-control and runtime-information contracts are
implemented by the existing JSON classes. They remain constructor defaults,
so current production behavior is unchanged. Candidate adapters are selected
explicitly; there is no discovery, dual-write or fallback.

```text
StandaloneOperationsCompositionRequest
  -> explicit single_server_sqlite + sqlite
  -> existing active database and authenticated authority
  -> one process-scoped InternalStorageContext / SqliteTransactionManager
  -> eight SQLite repositories
  -> backend-aware health + encrypted format-6 backup
  -> inactive process/runtime adapters
  -> exactly one API, Admin or SQL Parser writer-scoped graph
```

## Health integration

JSON health delegates directly to `ApplicationHealthMonitor`. SQLite health
opens only an existing read-only database and checks:

- availability, readability, writability and restrictive file permissions;
- schema version 7 and all repository domains;
- installation/database identity fingerprints, lifecycle and generation;
- `PRAGMA quick_check` corruption status;
- busy/locked versus unavailable failures;
- backup readiness and maintenance state.

It never creates, migrates, checkpoints or writes authoritative storage. Its
configuration and application-runtime probes use the injected SQLite domain
contracts and do not execute JSON operational-state checks. Missing or invalid
SQLite rows fail closed; there is no JSON fallback. Tests compare the database
hash and generation before and after inspection.

## Backup and recovery integration

JSON operations delegate unchanged to `BackupRecoveryService`. The inactive
SQLite adapter reuses `ActiveSqliteBackupManager` and encrypted format-6
archives. It requires explicit database/installation authority, protected
generation and journal state, independent encryption/authentication keys,
schedule, retention and operator approval.

Restore is protected staging only. It verifies the archive, requires explicit
confirmation and injected operator approval, then writes an isolated candidate.
It never publishes authority, advances external generation, switches runtime
storage or activates the restored database. No production schedule or route is
changed.

## AdminService compatibility

The real `AdminService` is constructed with SQLite repositories and explicit
adapters. Tests execute status, system information, settings, CORS/runtime
configuration mutation, registry listing, backup creation/history/download,
restore preview, approval rejection and staged restore. API-key settings use
the injected service and do not silently instantiate the JSON factory.

Deliberately unsupported operations are SQL Server connection tests,
development process start/stop/restart, production worker control and
operational restore activation. These require external infrastructure or
future approved host/recovery controllers.

## Setup and first boot

`StandaloneSetupComposer` exposes the existing initializer only for explicit
`single_server_sqlite` and `sqlite` inputs. It creates schema v7, eight domains,
one password-hashed administrator, installation identity and generation-2
`cutover_ready` state atomically. Tests cover initialization, interruption
cleanup and retry, and duplicate rejection. Startup and HTTP setup are not
connected.

## Session and rate-limit ownership

| State | Classification and ownership decision |
|---|---|
| PHP session payload/cookie identity | Ephemeral security state owned by PHP's protected local session subsystem; remains outside SQLite. |
| Session timeout policy | Authoritative deployment/security policy in Admin configuration/environment. |
| Login failures and lockout timestamps | Short-lived security-enforcement state in protected login rate-limit files; must be visible to all local workers. |
| API request counters | Ephemeral abuse-control state in protected API rate-limit files; preserve and monitor current behavior. |
| API keys, expiration and revocation | Authoritative identity state in the internal repository; SQLite candidate is compatible. |

No session or rate-limit file is migrated in this phase.

## Trusted maintenance-controller contract

`TrustedMaintenanceController` adds writer admission/completion, per-class
worker observation, handle-release proof, authenticated evidence and safe
resume. The synthetic adapter tests complete enumeration, in-flight drainage,
stale-worker rejection and evidence binding. It does not control IIS,
PHP-FPM, Nginx, systemd, cron, Scheduled Tasks or CLI processes, and evidence
remains classified `synthetic`.

## Windows Server / IIS / FastCGI qualification plan

Prerequisites: a disposable production-matching Windows Server, IIS/FastCGI,
PHP 8.4 with PDO SQLite/SQLite3, dedicated app-pool identity, isolated NTFS
storage, disposable keys/database, and approved PowerShell, `icacls`, `appcmd`,
handle and disk-fault tooling. No live SQL Server is used.

Planned procedure (not executed):

1. Capture PHP/SQLite versions, `icacls`, volume type and pool/FastCGI config.
2. Run bounded concurrent workers; record PIDs, WAL/SHM, generations and HTTP results.
3. Block ingress, stop the test pool with approved `appcmd`, exclude CLI and
   Scheduled Tasks, and prove all SQLite/WAL/SHM handles released.
4. Terminate disposable workers during transactions; verify rollback,
   integrity, monotonic generation and restart recovery.
5. Create/verify format-6 backup and stage restore without activation.
6. Simulate disk full on a disposable quota volume and verify atomic failure.

Pass criteria: least-privilege ACLs, bounded busy failures, complete drain,
clean crash/disk recovery, authenticated backup, staging-only restore and no
partial artifact. Cleanup restores pool/quota state, deletes test keys/storage
and retains only redacted evidence.

## Linux / Nginx / PHP-FPM qualification plan

Prerequisites: a disposable matching Linux host, Nginx/PHP-FPM, PHP 8.4 with
PDO SQLite/SQLite3, dedicated account, local ext4/XFS storage mode 0700/0600,
disposable keys/database, and approved `systemctl`, `lsof`/`fuser`, process and
quota/fault tooling.

Planned procedure (not executed):

1. Capture PHP/SQLite versions, `stat`, `findmnt`, mount and pool/upstream config.
2. Run concurrent HTTP/CLI workers; record PIDs, descriptors, WAL/SHM,
   generations and busy-timeout results.
3. Close ingress, drain/stop the test pool with approved `systemctl`, exclude
   cron/timers/CLI and prove no SQLite descriptors with `lsof`/`fuser`.
4. Kill disposable workers at transaction boundaries; validate rollback,
   `quick_check`, monotonic generation and restart recovery.
5. Verify format-6 backup and protected staged restore.
6. Simulate disk full on disposable loop/quota storage and verify cleanup.

Pass criteria: supported local filesystem, correct owner/mode, complete drain,
no open descriptors, bounded concurrency, clean crash/disk recovery and valid
backup/staging evidence. Cleanup restores Nginx/pool/timer state, removes
loop/quota resources and destroys test secrets/fixtures.

## Remaining blockers and next phase

1. Implement and independently review native IIS and PHP-FPM host controllers.
2. Execute both qualification plans on real target operating systems.
3. Approve authority/registry/journal/backup key custody and rotation.
4. Define scheduler ownership and durable backup-status policy.
5. Approve operational recovery activation and reconciliation runbooks.
6. Review a production composition root only after every gate passes.
7. Add disk, busy, corruption, backup and maintenance monitoring/alerts.

Recommended Phase 3.7B-20: native host-controller implementation and platform
qualification, without changing the active backend until evidence and operator
recovery procedures are approved.
