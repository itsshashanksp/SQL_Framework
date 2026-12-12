# Dual-Platform Native Qualification and Operational Readiness

Phase 3.7B-24 adds executable, fail-closed qualification preparation. It does not activate SQLite, install an executor, change routing, or qualify either platform from WSL2 evidence. Production remains `configuredMode: json`, `activeBackend: json`, and `sqliteActivationImplemented: false`.

## Architecture and evidence boundary

The existing authenticated executor protocol, durable writer barrier, IIS/PHP-FPM maintenance controllers, and independent release gates remain the architecture. `NativeQualificationHarness::evaluateAuthenticated()` is the only path added for promoting signed native evidence into a native report. It authenticates and binds platform, environment, host, deployment, installation, database, filesystem, OS, PHP, SQLite, maintenance generation, and test ID. Missing, tampered, stale, mismatched, non-native, or cleanup-incomplete evidence fails closed.

Run the secret-free local status report with:

```bash
php scripts/internal-storage-dual-platform-qualification.php
```

On the current WSL2 host it emits a 30-category Windows matrix (15 host plus 15 native-helper checks), a 15-category Linux matrix, both release gates, operational audits, and unchanged production invariants. WSL2 is never classified as native Linux.

## Native host prerequisites

Windows requires a separately authorized disposable Windows Server host with IIS, PHP FastCGI, NTFS, PDO SQLite, a reviewed and signed native pipe helper, a dedicated least-privilege identity, isolated test data, and permission to exercise only the target application pool. Linux requires a separately authorized native host with Nginx, PHP-FPM, PDO SQLite, Unix sockets, an ext4 or XFS disposable fixture, dedicated identities, and isolated test data. A result on ext4 does not qualify XFS.

No such hosts or separate native-execution authorization were available in this workspace. No cloud resources, services, agents, production secrets, or privileged fixtures were provisioned.

## Windows named-pipe server status

The PHP named-pipe client remains implemented. The server remains **BLOCKED**, not implemented. PHP does not expose the full required Windows security API safely in the verified runtime, and no reviewed native helper or native Windows host was supplied. A helper may be accepted only when its signed build manifest proves all capabilities checked by `WindowsNamedPipeServerReadiness`:

- `CreateNamedPipeW` with local-only `PIPE_REJECT_REMOTE_CLIENTS`;
- an explicit restricted DACL and authorized client SID;
- server identity plus client impersonation/token/process validation;
- bounded frames, timeouts, `CancelIoEx`, safe disconnect, and cleanup;
- protocol replay and maintenance-generation enforcement; and
- reviewed source revision, binary digest, signing identity, approved security review, and native Windows tests.

Source or synthetic tests alone cannot set this status to PASS. No binary is bundled or approved for production installation.

## Linux executor status

The test-owned Unix-domain-socket dispatcher and client are complete for repository integration: protected directory/path checks, socket mode, peer UID verification, bounded frames, timeouts, authenticated requests/responses, replay protection, target allowlists, and endpoint cleanup. It ran unprivileged on WSL2 only. No systemd service was installed and no Nginx or PHP-FPM control was executed. Native Linux status remains **BLOCKED**.

## Qualification procedures

For either platform, an authorized operator must:

1. Record non-sensitive host facts and bind deployment, installation, database, host, and maintenance generation.
2. Confirm the disposable fixture and authorization scope before any host control or failure injection.
3. Verify all seven writer declarations and current host processes/services.
4. Enter maintenance through the durable barrier, block only the scoped ingress, drain writers, and inspect database/WAL/SHM handles.
5. Run each platform category independently; mark unsafe or unauthorized cases BLOCKED or NOT_RUN.
6. Clean up the fixture and endpoint, then sign each result with the approved evidence key.
7. Feed signed records to `evaluateAuthenticated()` and evaluate only that platform's gate.
8. Retain the report, raw references, approval, cleanup evidence, and audit trail without secrets.

Windows categories are NTFS ACL, named-pipe security, IIS identity, FastCGI concurrency, admission, drain, CLI exclusion, Scheduled Task exclusion, WAL/SHM locking, handle release, crash recovery, disk full, encrypted backup, protected restore, and agent interference. Linux categories are native ext4/XFS, Unix-socket security, PHP-FPM identity, Nginx exclusion, worker concurrency, admission, CLI exclusion, cron/systemd exclusion, WAL/SHM, descriptor release, crash recovery, disk full, encrypted backup, protected restore, and restart sequence.

## Deployed writer inventory

Every host must account for `api`, `admin`, `sqlParser`, `cli`, `scheduler`, `backup`, and `background`. Each declaration now requires owner, entry point, process/service identity, storage identity, admission participation, maintenance behavior, lifecycle/heartbeat handling, restart behavior, and evidence reference. Unknown, missing, stale, unobservable, or incomplete classes block qualification. Repository coverage alone never proves production-wide writer exclusion.

## Filesystem, concurrency, recovery, and backup

Native qualification must observe multiple readers/writers, busy timeout, WAL checkpoints, interrupted transactions, restart, stale cleanup, integrity, generation consistency, permissions, and database/WAL/SHM release on the actual filesystem. Crash and disk-full cases require separately authorized containment; they remain BLOCKED otherwise.

Format-6 encrypted backup and protected staging restore may be tested only with disposable data. Required evidence includes snapshot/WAL consistency, authentication, wrong-key and corruption rejection, interruption handling, integrity, staged restore verification, approval binding, and key-provider outage. Staging is not authority publication and cannot change the active backend.

## Key custody, schedulers, and monitoring

`NativeKeyCustodyReadinessAudit` separately requires approved evidence for SQL Server credential, SQLite backup, and maintenance-evidence keys, including generation, access control, rotation, revocation, recovery, escrow, host replacement, restore, audit, and purpose separation. No production keys were generated or inspected.

`NativeSchedulerOwnershipAudit` covers backup, cleanup, CLI administration, availability monitoring, runtime maintenance, and other background jobs. Each requires owner, execution identity, scheduling mechanism, storage access, writer class, admission/maintenance behavior, restart/failure policy, monitoring, and evidence.

`NativeMonitoringReadinessAudit` covers availability, integrity, schema, busy failures, transaction latency, WAL growth, disk, backup age/integrity, maintenance duration, stale writers, generation anomalies, key provider, and active authority. Each requires a stable metric, severity, threshold (or explicitly approved pending threshold), owner, incident action, and test evidence. Production sinks and schedulers remain disabled.

All three audits currently report **BLOCKED** because real owners, provider approvals, and operational evidence were not supplied.

## Operational runbooks

The required runbooks are maintenance entry/cancellation, failed ingress blocking, drain timeout, stale writer, interrupted migration, corruption, disk full, failed encrypted backup, protected staging restore, key-provider outage, host replacement, failed resume, safe return to JSON, and qualification rerun. `NativeRunbookReadinessAudit` requires every runbook to contain preconditions, permissions, operator role, safety checks, steps, verification, recovery, evidence retention, and approval evidence.

The safe procedure template is:

1. Confirm named operator role, approved change/incident, target identities, current JSON authority, and isolated scope.
2. Verify backups, key availability, disk capacity, monitoring, and rollback path before control actions.
3. Execute only allowlisted controller operations; stop on any identity, admission, drainage, handle, generation, or evidence mismatch.
4. Verify the intended state and SQLite integrity without publishing authority.
5. On failure, retain the durable barrier, preserve evidence, and use the scenario-specific recovery or JSON-authority path.
6. Resume only with explicit authorization and a verified quiescent generation; record cleanup and evidence retention.

These are prepared procedures, not organizationally approved runbooks. Approval status is **BLOCKED**.

## Independent gates and blocker register

`windows_sqlite_standalone` and `linux_sqlite_standalone` require native IPC security, executor authorization, complete inventory, writer exclusion, native filesystem locking, SQLite concurrency, crash recovery, backup integrity, restore readiness, approved key custody, scheduler ownership, monitoring readiness, and runbook approval. PASS requires every check to carry valid native evidence. A Windows result cannot qualify Linux or vice versa, and neither gate can activate SQLite.

Current blockers:

- no native Windows Server or native Linux qualification host;
- no separate authorization for native/privileged execution or destructive cases;
- no Windows named-pipe server helper, security review, signing, or native test evidence;
- no installed least-privilege executor on either platform;
- no IIS/PHP-FPM controls or host-level seven-class inventory evidence;
- no native NTFS/ext4/XFS locking, concurrency, crash, disk-full, backup, or restore evidence;
- no approved production key providers, scheduler/monitoring owners, or runbooks; and
- no production-wide writer-exclusion evidence.

Therefore the Windows gate, Linux gate, and operational readiness gate are all **BLOCKED**. Phase 3.7B-25 should be limited to separately authorized native-host execution, Windows helper implementation/review, signed evidence collection, and organizational approvals. Production migration, authority publication, and SQLite activation remain out of scope.
