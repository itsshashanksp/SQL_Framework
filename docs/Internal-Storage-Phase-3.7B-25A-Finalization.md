# Phase 3.7B-25A — WSL2 Finalization and Native Qualification Handoff

This document closes source-level development of the inactive internal SQLite candidate before native qualification. It does not qualify Windows or Linux, install an executor, publish restored authority, change production routing, or activate SQLite. The operational invariants remain `configuredMode=json`, `activeBackend=json`, and `sqliteActivationImplemented=false`.

Authoritative design detail remains in [SQLite storage](Internal-SQLite-Storage.md), [standalone readiness](Internal-Storage-Standalone-SQLite-Readiness.md), [writer admission and IPC](Internal-Storage-Writer-Admission-And-Native-IPC.md), and [dual-platform qualification](Internal-Storage-Dual-Platform-Native-Qualification.md).

## Current architecture and completed implementation

The candidate has eight SQLite repository domains behind one `InternalStorageContext`. Runtime mutation uses `SqliteTransactionManager`, `DurableSqliteWriterAdmission`, and the host-local durable barrier. Setup, migration, and recovery use explicit offline capabilities and never run during production startup. The authenticated native executor accepts structured allowlisted operations only; it is not a shell. Format-6 backup uses a SQLite online snapshot, XChaCha20-Poly1305 secretstream encryption, a separate HMAC key, authenticated manifests, and staging-only restore.

Production `StorageRepositoryFactory` remains JSON-only. Internal SQLite, activation coordinators, native controllers, qualification code, and restoration candidates are unreachable from production entry points by design. Inactive protocol experiments remain isolated and were not removed merely because they are inactive.

## Source-level findings

| ID | Severity | Component and evidence | Risk | Correction / status |
|---|---|---|---|---|
| 25A-SEC-001 | High | `DurableWriterAdmissionBarrier::open()` accepted an existing Unix directory without checking owner or group/world permissions. Lock/state files were chmod'd but not verified. | A locally writable barrier directory could permit state substitution and undermine writer exclusion. | Fixed: directory and lock/state ownership/mode now fail closed on Unix; WSL2 regressions added. |
| 25A-DUR-002 | Medium | Barrier state used fsync-before-rename but did not sync the containing directory. | A power loss could lose the renamed state entry despite a successful operation. | Fixed: state permissions are revalidated and the directory is fsynced after rename on Unix. |
| 25A-IPC-003 | High | Unix IPC validated the protected directory and peer UID, but did not validate the bound socket's file type, owner, and restrictive mode. Replay storage likewise did not revalidate ownership/mode. | Local substitution, overly broad socket access, replay-state replacement, or denial of service. | Fixed: client and agent validate socket type/owner/mode; replay directories/files fail closed; WSL2 regressions added. |
| 25A-MIG-004 | High | `JsonSnapshotCapture` opened source `.io.lock` paths without rejecting symlinks and allowed symlinked source files. | An offline migration invocation could read a substituted source or chmod a symlink target. | Fixed: source directory/file/lock symlinks are rejected and lock ownership/mode is verified on Unix. |
| 25A-EXEC-005 | High | `NativeExecutorTargetPolicy` compared configured scalar targets but did not constrain `inspect_handles.paths`, `verify_writer_absent.processId`, or `workerClass`. | A signed request could direct an otherwise allowlisted handler at arbitrary local paths or an unregistered writer class. | Fixed: core/scalar targets are mandatory, handle paths are exactly database/WAL/SHM, PID must be positive, writer class must be one of seven, and malformed/extra command fields fail in `HostMaintenanceCommand`. |
| 25A-ARCH-006 | Informational | Public low-level transaction APIs can execute schema/lifecycle work without normal runtime admission. | Future misuse could bypass the intended repository mutation boundary. | Intentional for explicit initialization/migration/inspection code. All eight runtime repositories use `write()` and unadmitted repository mutations fail. Retain static/runtime coverage. |
| 25A-WIN-007 | Blocker | Phase 25B now contains an inactive Rust named-pipe server source candidate and a PHP signed server-proof exchange, but it has not compiled or run on Windows and most host operations remain explicitly unsupported. | Windows executor cannot be installed or qualified natively. | Partially implemented at source level. Native build, security review, handlers, signing and qualification remain BLOCKED. |
| 25A-NATIVE-008 | Blocker | Only WSL2 is available; no Windows Server or native Linux fixture/authorization exists. | Filesystem, service identity, crash, and writer-exclusion claims cannot be made. | Handoff prepared; both native gates remain BLOCKED. |
| 25A-OPS-009 | Blocker | Key, scheduler, monitoring, incident, restore, and runbook approvals have no supplied organizational evidence. | Technical readiness could be mistaken for operational approval. | Consolidated register below; operational readiness remains BLOCKED. |

No critical-severity defect was found. No duplicate abstraction was introduced. Existing inactive distributed-protocol and activation candidates remain explicitly isolated rather than being merged into production composition.

## Eight-domain repository audit

| Domain | Mutation boundary | Security and compatibility result |
|---|---|---|
| Installation | Admitted `write()`; setup-only normal use | Installation identity is validated against metadata; mismatch rolls back. |
| Users/authentication | Admitted `write()` | Parameterized SQL; only password hashes persist; tombstones preserve API-key ownership compatibility. |
| API keys | Admitted `write()` | Only secret hashes/fingerprints persist; role and owner foreign keys enforced; plaintext regression passes. |
| Authorization | Admitted `write()` | Dynamic table identifiers are private fixed constants; role/public-assignment validation precedes writes. |
| Admin configuration | Admitted `write()` | Validated document, parameterized values, atomic CORS replacement. |
| Database registry | Admitted `write()` | Credential/catalog envelopes remain encrypted and purpose-bound; no plaintext persistence or silent fallback. |
| Database availability | Admitted `write()` | Validated database IDs, parameterized mutations, atomic import. |
| Application runtime | Admitted `write()` | Fixed service allowlist, atomic state/generation mutation, no host-service control. |

All domains share an outer transaction, advance storage generation once per successful mutation unit, join nested transactions, poison the outer transaction after a nested failure, and roll back partial writes. Read paths do not advance generation. Repository instances without an admission-backed transaction manager reject mutation with `sqlite_writer_admission_required`.

The static mutation inventory covers the eight domains plus setup, migration, lifecycle, backup, recovery, CLI, scheduler, and health paths. No SQL injection path through caller-controlled identifiers was found. Schema validator identifiers originate only from `InternalSchema`; authorization assignment table names are private constants. No unsafe PHP serialization is used.

## Writer admission, transactions, and maintenance

Verified on disposable WSL2 fixtures:

- concurrent writers serialize through SQLite and one admission lease per outer unit;
- writer/maintenance races are serialized by one OS lock;
- maintenance blocks new admissions before quiescence;
- terminated writers remain registered until host-verified stale cleanup;
- corrupt state, unsafe permissions, unavailable paths, unknown classes, wrong identities, stale generations, and missing leases fail closed;
- nested repository writes register once and advance generation once;
- nested failures poison and roll back the owner transaction;
- lock order is admission barrier before SQLite transaction;
- authorized resume requires the same request and a writer-free quiescent state; and
- state replacement is fsync/rename/directory-fsync durable on the tested WSL2 filesystem.

These results are WSL2 development evidence, not native ext4/XFS or NTFS qualification.

## Setup and JSON-to-SQLite migration

Fresh setup uses exclusive destination creation, an owned staging directory, complete schema migration, password hashing, domain verification, checkpointing, immutable readback, and no production-startup integration. Duplicate destinations and interrupted setup fail without replacing existing data.

Migration holds cooperative source locks, validates all eight documents and cross-domain references, preserves password/API-key hashes and encrypted database envelopes, imports atomically, compares canonical exports, revalidates source fingerprints, and leaves the candidate in non-authoritative `shadow`/`cutover_ready` state. Source and lock symlinks now fail closed. JSON remains authoritative; there is no automatic migration, dual-write, fallback, or authority publication.

## Encrypted backup and recovery

The audit verified bounded format-6 parsing, authenticated manifest and payload, purpose-separated keys, wrong-key/corruption/truncation rejection, SQLite online snapshotting, source/authority/generation binding, atomic no-replace archive publication, interruption cleanup, protected staging, staged-database validation, and read-only recovery planning. Invalid schema, missing domains, stale generation, missing trusted state, and invalid approval remain non-operational outcomes. Restore staging never publishes authority or changes runtime selection.

Synthetic/disposable tests cover these behaviors. Native WAL, disk-full, key-provider, and host-recovery evidence remains BLOCKED.

## Linux IPC audit

The Unix transport is local-only, uses a protected directory, rejects symlinks and stale endpoints, verifies socket type/owner/mode, verifies peer UID with `SO_PEERCRED`, bounds frames to 65,536 bytes, enforces timeouts, closes connections, authenticates requests/responses, protects replay state, and binds target/operation/identity/maintenance generation. Error output and audit records contain identifiers/digests rather than keys.

The tests ran on WSL2 only. No systemd, Nginx, or PHP-FPM operation was executed. Native Linux remains unqualified.

## Windows named-pipe helper specification

### Implementation choice

Use a small memory-safe Rust helper built with stable Rust MSVC and a committed `Cargo.lock`, using the official `windows` crate for Win32 calls. PHP communicates only through the existing four-byte network-order length prefix plus canonical JSON protocol. Do not expose shell, arbitrary executable, arbitrary process, arbitrary service, or arbitrary path operations.

Required server APIs and behavior:

1. Create the pipe with `CreateNamedPipeW`, `PIPE_ACCESS_DUPLEX | FILE_FLAG_OVERLAPPED`, byte mode compatible with `LocalIpcFrame`, bounded instances, and `PIPE_REJECT_REMOTE_CLIENTS`.
2. Build `SECURITY_ATTRIBUTES` from an explicit DACL. Allow only the dedicated helper service SID and deployment-approved IIS/maintenance identities. Deny anonymous/network access; do not grant `Everyone`, `Authenticated Users`, or generic Administrators solely by group membership.
3. On connection, call `GetNamedPipeClientProcessId`, `ImpersonateNamedPipeClient`, `OpenThreadToken`, and `GetTokenInformation(TokenUser)`; compare the SID and configured process identity, then always `RevertToSelf`.
4. Validate the client process using `OpenProcess(PROCESS_QUERY_LIMITED_INFORMATION)`, `OpenProcessToken`, and `QueryFullProcessImageNameW`. Treat PID reuse, inaccessible tokens, or mismatches as denial.
5. The PHP client must verify `GetNamedPipeServerProcessId`, the server process token/SID, binary path, and signed deployment manifest before sending secrets.
6. Use overlapped `ConnectNamedPipe`, `ReadFile`, and `WriteFile` with deadlines. Cancel with `CancelIoEx`; flush, disconnect, and close every handle on all paths.
7. Reject zero, partial, oversized, malformed, expired, replayed, wrong-host, wrong-deployment, wrong-installation, wrong-database, stale-generation, and disallowed-operation frames before host control.
8. Preserve the existing HMAC request/response, replay, approval, target, and maintenance-generation checks in `NativeExecutorProtocolEndpoint`.

Build requirements: pinned Rust toolchain and dependencies, reproducible release flags, warnings denied, static analysis, SBOM, source revision embedded in metadata, SHA-256 artifact digest, Authenticode signing through the approved organization identity, signature verification at install/startup, and independent security review. Never download or compile the helper during application startup.

Native tests must cover authorized/unauthorized SIDs, wrong client/server process, remote rejection, impersonation cleanup, malformed/partial/oversized messages, timeout/cancellation, replay, stale generation, server termination, concurrent clients, restart, ACL inheritance, endpoint cleanup, and signature/digest mismatch.

Phase 25B added the isolated source under `native/windows-executor`, explicit
pipe DACL construction, remote rejection, overlapped/cancellable framing,
Windows caller-token/process-image checks, signed PHP server proof, strict
protocol decoding, and persistent authenticated replay state. The current WSL2
host has no Rust/MSVC toolchain, so no `Cargo.lock`, compilation, cross-build,
binary signing, or native execution claim exists. Only `validate_identity` has
a non-mutating implementation; IIS/FastCGI, inventory, handle and resume
operations fail closed as unsupported. Until these source blockers are closed
and the tests pass on disposable Windows Server, the server is **PARTIALLY
IMPLEMENTED / UNVERIFIED / BLOCKED**.

## Consolidated operational blocker register

| ID | Category | Platform | Required owner/role | Required evidence and dependency | Status / resolution |
|---|---|---|---|---|---|
| B25A-WIN-HOST | Native host | Windows | Infrastructure owner | Disposable Windows Server, IIS/FastCGI, NTFS, PDO SQLite, authorization | BLOCKED; provision and authorize for 25B. |
| B25A-WIN-PIPE | IPC | Windows | Security + platform engineering | Reviewed, reproducible, signed helper and native test report; depends on WIN-HOST | BLOCKED; implement specification, then qualify. |
| B25A-WIN-IIS | Writer exclusion | Windows | IIS service owner | Pool/FastCGI identity, ingress/drain, CLI/Task/background inventory | BLOCKED; execute scoped native procedure. |
| B25A-WIN-FS | Filesystem/recovery | Windows | Storage owner | NTFS ACL/locking/WAL/SHM/crash/disk-full/agent evidence | BLOCKED; contained native fixture required. |
| B25A-LNX-HOST | Native host | Linux | Infrastructure owner | Native Linux Nginx/PHP-FPM ext4 or XFS host and authorization | BLOCKED; WSL2 is insufficient. |
| B25A-LNX-FPM | Writer exclusion | Linux | PHP-FPM/Nginx owner | Pool identity, ingress/drain, CLI/cron/timer/background inventory | BLOCKED; execute scoped native procedure. |
| B25A-LNX-FS | Filesystem/recovery | Linux | Storage owner | Filesystem-specific locking/WAL/SHM/crash/disk-full/restart evidence | BLOCKED; qualify ext4 and XFS separately if both are targets. |
| B25A-WRITERS | Deployed inventory | Both | Application operations | Host evidence for all seven classes, admission, lifecycle, restart | BLOCKED; structural repository inventory is not deployment proof. |
| B25A-KEYS | Key custody | Both | Security/key custodian | Approved providers, purpose separation, rotation, revocation, escrow, recovery | BLOCKED; no production keys or approvals supplied. |
| B25A-BACKUP | Backup/restore | Both | Backup and recovery owner | Native format-6, provider outage, staging, approval, cleanup evidence | BLOCKED; synthetic evidence only. |
| B25A-SCHED | Scheduling | Both | Operations scheduler owner | Identities, admission integration, maintenance exclusion, restart/failure evidence | BLOCKED; owners not supplied. |
| B25A-MON | Monitoring | Both | Monitoring/incident owner | Metrics, thresholds, alerts, response tests, active-authority monitoring | BLOCKED; owners and sinks not approved. |
| B25A-RUNBOOK | Operations | Both | Change/incident authority | Reviewed maintenance, migration, corruption, disk, restore, host and JSON-return runbooks | BLOCKED; prepared but not approved. |

No owner names, approval dates, or completion claims are inferred.

## Phase 3.7B-25B native qualification handoff

Replace every `<PLACEHOLDER>` locally. Do not place credentials or keys in command history or evidence reports.

### Common read-only checks

```bash
php -v
php -m
php -r 'var_export(PDO::getAvailableDrivers());'
php -r 'var_export(SQLite3::version());'
git rev-parse HEAD
git status --short
php scripts/internal-storage-dual-platform-qualification.php
```

Collect OS/build, PHP SAPI/version, SQLite version, filesystem, web-server version, service identities, deployment/installation/database/host identities as approved digests, and fixture path. Do not collect secrets.

### Windows Server / IIS / FastCGI / NTFS

Read-only PowerShell commands:

```powershell
Get-ComputerInfo | Select-Object WindowsProductName,WindowsVersion,OsBuildNumber
php -v
php -m
Get-Item -LiteralPath '<FIXTURE_ROOT>' | Format-List FullName,Attributes
Get-Acl -LiteralPath '<FIXTURE_ROOT>' | Format-List
Get-IISAppPool -Name '<APP_POOL>'
Get-CimInstance Win32_Process -Filter "Name='php-cgi.exe'" | Select-Object ProcessId,ExecutablePath,CommandLine
Get-ScheduledTask -TaskPath '<APP_TASK_PATH>'
```

Unprivileged disposable work, after explicit fixture approval:

```powershell
php tests/NativeExecutorIntegrationTest.php
php tests/WriterAdmissionAndNativeIpcTest.php
php tests/NativePlatformQualificationTest.php
php tests/DualPlatformNativeQualificationTest.php
php scripts/internal-storage-native-qualification-plan.php windows native_disposable <64_HEX_HOST_ID>
```

Privileged actions requiring separate approval: install/start/stop the signed helper service, apply the explicit pipe/service DACL, inspect the scoped IIS worker token, block/resume the exact application pool route, and collect scoped handle evidence. Destructive actions requiring separate approval and containment: crash injection, forced worker termination, quota/disk-full simulation, restore drills, and antivirus/backup-agent interference. None were executed in 25A.

Cleanup must verify the disposable service/pipe is stopped and removed under its approved installer, the application pool is restored, the fixture directory contains no database/WAL/SHM/plaintext restore material, and no test process survives. Do not use broad recursive deletion; resolve and verify `<FIXTURE_ROOT>` before the approved cleanup command.

### Native Linux / Nginx / PHP-FPM / ext4 or XFS

Read-only commands:

```bash
uname -a
cat /etc/os-release
php -v
php -m
findmnt -no SOURCE,FSTYPE,OPTIONS -T '<FIXTURE_ROOT>'
stat -c '%U %G %a %n' '<FIXTURE_ROOT>'
nginx -v
php-fpm -v
systemctl status '<PHP_FPM_UNIT>' --no-pager
systemctl list-timers --all --no-pager
```

Unprivileged disposable work, after fixture approval:

```bash
umask 077
mkdir -m 700 '<FIXTURE_ROOT>/qualification'
php tests/WriterAdmissionAndNativeIpcTest.php
php tests/NativeHostMaintenanceQualificationTest.php
php tests/NativePlatformQualificationTest.php
php tests/DualPlatformNativeQualificationTest.php
php scripts/internal-storage-native-qualification-plan.php linux native_disposable <64_HEX_HOST_ID>
```

Privileged actions requiring separate approval: install the least-privilege systemd unit/socket, establish ownership/DACL equivalents, inspect the scoped PHP-FPM identity, block/resume only the approved Nginx route, and enumerate approved cron/timer/background writers. Destructive actions requiring separate approval and containment: process crash, descriptor interruption, filesystem quota/disk-full, restart sequencing, and restore drills. None were executed in 25A.

Approved cleanup must stop/remove only the disposable agent, verify socket removal, restore ingress, confirm no admitted writers, checkpoint and close the fixture, retain signed evidence, then remove the explicitly resolved fixture. Never run a recursive cleanup against `/`, `$HOME`, the repository, or an unresolved variable.

### Evidence and gate evaluation

Each category produces one signed evidence document bound to platform, native environment classification, host, deployment, installation, database, filesystem, OS/PHP/SQLite versions, maintenance generation, test ID, timestamp, cleanup, and issuer. Feed documents to `NativeQualificationHarness::evaluateAuthenticated()`. Reject missing/tampered/mismatched/stale/cleanup-incomplete records. Evaluate `windows_sqlite_standalone` and `linux_sqlite_standalone` independently, then the operational audit. PASS cannot alter production configuration or authorize activation.

Expected failure behavior is fail-closed: leave or return the barrier to its documented safe state, do not resume uncertain writers, preserve evidence, remove plaintext staging, and report FAIL/BLOCKED/NOT_RUN accurately.

## Production isolation and completion state

No production entry point references the Phase 25A audit/handoff components. No live JSON, SQL Server, credentials, service controls, scheduler, migration, restore publication, or production database was touched. No application-data `SQLiteDriver` change was made.

Phase 25A source finalization is complete when its regressions pass. Native and operational outcomes intentionally remain:

```text
windows_sqlite_standalone: BLOCKED
linux_sqlite_standalone: BLOCKED
operational_readiness: BLOCKED
```

Phase 25B should execute only the approved native handoff on disposable hosts, implement/review/sign the Windows helper, collect authenticated evidence, and obtain real operational approvals. It must not migrate or activate production SQLite.
