# Native host maintenance and qualification

## Status and safety boundary

Phase 3.7B-20 provides inactive native-host composition contracts for the
approved single-server architecture. SQLite remains an internal-framework
candidate, application data remains in SQL Server or another configured
application driver, JSON remains authoritative, and production routing remains
unchanged. The application-data `SQLiteDriver` is unrelated and unchanged.

The Windows and Linux adapters have been exercised only with synthetic command
executors. No IIS pool, FastCGI worker, Windows task, Nginx route, PHP-FPM pool,
systemd unit, cron job, or non-test process was inspected or controlled.
Consequently native Windows and native Linux qualification are **BLOCKED**.

## Host-controller architecture

`TrustedMaintenanceController` remains the common application-facing contract.
The native adapters add a separately injected `HostMaintenanceCommandExecutor`:

- `WindowsIisMaintenanceController` targets one allowlisted IIS application
  pool, its expected identity, an application root and task-name prefix.
- `LinuxPhpFpmMaintenanceController` targets one allowlisted PHP-FPM pool,
  Nginx routing boundary, service account, application root and unit prefix.
- `HostMaintenanceCommand` permits only structured platform operations and
  structured scalar/list arguments. It has no shell-string conversion.
- The framework bundles no privileged executor. A future reviewed host agent
  must translate commands to native APIs without invoking a caller-controlled
  shell.
- Entry and resume require an injected authorization decision. Drain evidence
  is signed by an injected signer; caller-provided signing keys are rejected.

Both adapters require observations for web workers, CLI processes, schedulers,
backup jobs, background jobs and SQLite/database/WAL/SHM handles. Missing,
unobservable or active writers fail closed. Stopping a web pool alone is never
treated as complete exclusion.

## Durable writer-admission barrier

`DurableWriterAdmissionBarrier` stores state outside SQLite in a protected host
directory. All local PHP processes use the same stable lock file. Under one
exclusive OS file lock it either registers a writer in normal state or
increments the maintenance generation and changes state to draining.

This closes the check-then-mutate race: admission cannot occur between a state
check and registration, and maintenance cannot declare quiescence while an
admitted writer is absent from the drain set. The barrier remains closed after
evidence sealing and opens only after authorized host resume.

Registrations contain class, PID, generation, start time and heartbeat. A dead
worker is not silently discarded. Its registration can be cleared only during
maintenance, after the staleness threshold, and after a trusted host observer
confirms absence. State publication uses a protected temporary file, flush,
`fsync` where available, and atomic replacement. The barrier does not open or
depend on SQLite, so corruption/recovery cannot bypass exclusion.

Automated tests use multiple independent PHP processes and race admission
against maintenance transition. They also cover crashed registration recovery.
These tests prove process durability in WSL2; they do not qualify Windows
rename/locking semantics or a native Linux filesystem.

## Trusted drain evidence

Native evidence binds deployment, installation, database and host identities;
trusted issuer, platform, request and maintenance generation; barrier
fingerprint and seal; the complete API, admin, SQL Parser, CLI, scheduler,
backup and background inventory; zero database/WAL/SHM handles; and issuance,
expiration, verification and HMAC authentication.

Validation rejects untrusted issuers, invalid signatures, expiry, mismatched
identities or generation, missing worker classes, unknown or active writers,
unknown handles and non-production evidence when production evidence is
required. Synthetic executor evidence is labeled `synthetic` and cannot satisfy
production validation. Evidence never authorizes activation by itself.

## Qualification harnesses and evidence model

The plan-only harness emits a machine-readable report containing platform, OS,
PHP, SQLite, filesystem, host identity, environment classification, test ID,
status, evidence reference, timestamp, failure reason and cleanup result.

Allowed results are `PASS`, `FAIL`, `BLOCKED` and `NOT_RUN`. Environments are
`synthetic`, `wsl2`, `native_disposable` and `production`. PASS requires an
evidence reference and successful cleanup; production PASS additionally
requires an approved evidence reference. Harness existence never yields PASS.

Generate a non-executing plan:

```bash
php scripts/internal-storage-native-qualification-plan.php \
  linux wsl2 <64-hex-disposable-host-id>
```

On a disposable native host use `native_disposable`; tests remain `NOT_RUN`
until an approved native executor records real evidence. The script performs no
service or filesystem mutation.

### Windows disposable-host matrix

The matrix covers NTFS ACLs, IIS identity, concurrent FastCGI workers, WAL/SHM,
transactions, admission, drainage, CLI and Scheduled Task exclusion, crash and
integrity recovery, encrypted backup, staged restore, disk exhaustion, and
antivirus/backup-agent interference.

Prerequisites are a disposable Windows Server, isolated IIS site/pool, dedicated
identity, isolated NTFS volume, synthetic keys and explicit operator approval.
Evidence must include allowlisted target configuration, process/handle snapshots,
SQLite generations and integrity results. Cleanup restores only test-owned
pool/routing/task state and deletes disposable secrets/storage.

**Actual status: BLOCKED. No native Windows host or privileged approval was
available, and no Windows commands were executed.**

### Linux disposable-host matrix

The matrix covers ext4/XFS, PHP-FPM identity, concurrent workers, WAL/SHM,
admission, drainage, CLI, cron/timer exclusion, crash/integrity recovery,
encrypted backup, staged restore, disk exhaustion, descriptor release and
restart ordering.

Prerequisites are a disposable native Linux host, isolated Nginx route and
PHP-FPM pool, dedicated account, local ext4/XFS storage, synthetic keys and
explicit operator approval. WSL2 evidence must remain classified `wsl2`.

**Actual status: BLOCKED. Tests ran in WSL2 with synthetic executors only; no
native Linux service control or privileged qualification was executed.**

## SQLite concurrency and recovery evidence

The isolated suite covers multiple processes/readers/writers, transaction
conflicts and bounded busy timeout, WAL behavior, abrupt worker termination,
reopen/restart, integrity, generation consistency, idempotency, interrupted
composite mutation and maintenance admission races. Successful outer mutations
advance generation once. There is no unlimited retry loop.

Phase 3.7B-20 adds barrier-race and crashed-writer cases. Existing durable
protocol and infrastructure-fencing tests remain synthetic/WSL2 evidence; host
crash and effective native storage revocation remain unqualified.

## Backup and recovery evidence

The format-6 suite covers WAL-aware online snapshots, concurrent writes,
authenticated encryption, archive integrity, generation consistency, wrong-key
and corrupt archive rejection, protected staging restore, operator approval,
interrupted/partial writes and retention. Restore remains staging-only and never
publishes authority or replaces the active database.

No disposable native-host recovery was performed in this phase.

## Key custody and rotation requirements

Use distinct keys and identifiers for database credential encryption, backup
encryption/authentication and host evidence. Production keys must be supplied
by an OS secret store or separately trusted agent, never stored in SQLite,
source control, logs, qualification evidence or command arguments.

Rotation requires a controlled dual-read/single-write transition where
applicable, an inventory of backups by key ID, verified restore using retained
old keys, and explicit retirement/revocation. Key loss fails closed. Recovery
requires operator approval, audited escrow access and validation before
re-encryption. Each service identity receives only the key purpose it needs.

## Scheduler and background-worker ownership

| Writer | Ownership | Maintenance policy |
|---|---|---|
| Backup scheduler/CLI | OS scheduler invokes framework CLI | Stop for migration, recovery, activation and exclusive maintenance; coordinate online backup separately. |
| Backup retention/cleanup | Backup operation owner | Block during recovery/activation and archive publication. |
| PHP session cleanup | PHP protected session subsystem; ephemeral | Not a SQLite writer; preserve independently. |
| Login/API rate-limit cleanup | Protected security-file subsystem | Not a SQLite writer; do not mistake it for repository quiescence. |
| Database availability monitor | Runtime/health scheduler | Stop whenever availability state must be frozen. |
| CLI administration | Operator-owned processes | Enumerate and exclude for migration, recovery, activation and maintenance. |
| API/Admin/SQL Parser | IIS/FastCGI or Nginx/PHP-FPM | Block ingress, drain and verify zero handles. |
| Other repository writers | Deployment service/timer | Register with barrier; unknown writers block evidence. |

Production scheduler configuration is unchanged.

## Monitoring and observability design

Future inactive integration should feed existing health/logger contracts with
secret-free categories and bounded metrics for availability, schema,
`quick_check`, busy/locked frequency, transaction latency, WAL size, disk
thresholds, backup failure/age, restore readiness, maintenance duration, stale
registrations/evidence, authority mismatch and key availability.

Logs contain identifiers only as hashes/fingerprints, never keys, API tokens,
connection strings, SQL contents or database rows. Monitoring does not authorize
repair, fallback or activation. No production monitor was enabled.

## Operator runbook

Every checkpoint requires an authenticated operator and change record.

1. Confirm JSON/SQLite authority and all identities; approve the maintenance
   request and recovery objective.
2. Create the barrier request, then use the allowlisted host controller to
   block ingress and scheduler/background entry points.
3. Drain registered writers and enumerate every worker class. Never clear stale
   registrations without trusted host proof.
4. Verify zero database/WAL/SHM handles and production-class evidence. Stop for
   any unknown identity, generation, issuer or inventory.
5. Create and verify a format-6 backup before migration or repair. Record its
   generation, key ID and integrity fingerprint without secrets.
6. Run read-only migration preflight and `quick_check`; confirm capacity,
   schema v7, authority and generation.
7. Before future cutover, recover failed migration from authoritative JSON and
   never partially publish authority.
8. For future authoritative SQLite corruption, keep writers blocked, preserve
   evidence, stage a verified backup, obtain approval, then validate identity,
   generation and integrity before publication.
9. For restore, prove key availability, authenticate the archive and stage it
   to an isolated target. Never overwrite live storage directly.
10. On key loss remain stopped; use approved escrow. Never substitute a key or
    skip authentication.
11. On disk exhaustion preserve database and WAL, free only approved space,
    then verify integrity and backup.
12. Resume only after approval, health/backup checks and generation
    reconciliation. Open the host route before atomically reopening the barrier
    so early requests remain denied.
13. Treat unexpected generation changes as a possible unknown writer or
    authority breach; preserve evidence and never reset counters.

After a future authorized cutover SQLite must remain authoritative; stale JSON
must never become an automatic fallback.

## Remaining blockers

1. Implement and independently review real privileged executors outside the web
   request trust boundary.
2. Qualify durable file replacement/locking on NTFS and native ext4/XFS.
3. Execute both disposable-host matrices with approved native evidence.
4. Prove complete writer inventory for deployment-specific jobs.
5. Approve key providers, rotation, escrow and revocation procedures.
6. Implement scheduler integration and secret-free operational metrics.
7. Exercise full host crash, disk-full, antivirus interference and recovery.
8. Review operational restore publication and future production composition.

Recommended Phase 3.7B-21: implement separately deployed, least-privilege native
executor agents and execute disposable Windows/Linux qualification. Keep JSON
authoritative and SQLite activation disabled until every native gate passes.
