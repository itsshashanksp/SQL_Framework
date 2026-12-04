# Internal Storage Native Platform Qualification

Phase 3.7B-23 prepares native qualification without deploying an executor or activating SQLite. Production remains JSON-backed. SQL Server remains the application-data database, and the application-data `SQLiteDriver` is separate and unchanged.

## Current architecture

The inactive single-server design uses `DurableWriterAdmissionBarrier`, `SqliteTransactionManager`, the existing authenticated `NativeExecutorProtocol`, and the existing Windows IIS and Linux PHP-FPM maintenance controllers. The protocol exposes only structured allowlisted maintenance operations; it is not a shell or public HTTP endpoint.

`NativeExecutorAgentProfile` binds one platform, service identity, approved operator identities, and the exact maintenance operation set. `NativeExecutorAgentAuthorization` requires an approved operator and externally verified approval. `NativeExecutorTargetPolicy` continues to enforce deployment, installation, database, host, service, and path targets. Replay, expiration, maintenance generation, request authentication, and authenticated response checks remain in the shared protocol.

## Windows executor and named-pipe status

The bounded named-pipe client exists, but a native Windows server is not implemented or tested on this WSL2 host. Correct implementation requires Windows APIs that cannot be safely validated here:

1. `CreateNamedPipeW` with `PIPE_REJECT_REMOTE_CLIENTS`, message/byte framing compatible with the protocol, bounded instances, and explicit timeouts.
2. A `SECURITY_ATTRIBUTES` descriptor built from an explicit DACL allowing only the dedicated service SID and approved IIS/maintenance identities; no permissive default ACL.
3. `ImpersonateNamedPipeClient`, `OpenThreadToken`, and `GetTokenInformation(TokenUser)` before accepting a frame; then `RevertToSelf` on every path.
4. `GetNamedPipeClientProcessId` plus process-token and executable-owner validation for the client.
5. Client use of `GetNamedPipeServerProcessId`, server process-token verification, and protocol HMAC authentication. A pipe name alone is never identity proof.
6. `CancelIoEx`, bounded reads/writes, safe disconnect, audit recording, and endpoint cleanup.

The service must run as a dedicated least-privilege identity. Its handler may validate the configured IIS application pool, block ingress, drain application-owned FastCGI workers, inventory only configured CLI/Scheduled Task/background writers, inspect the configured SQLite/WAL/SHM paths, verify absence, and resume the exact target. Arbitrary PowerShell, executable paths, process termination, and remote pipe access are prohibited.

No Windows service, ACL, IIS change, or handler was installed. Windows native IPC remains **BLOCKED**.

## Linux executor status

The Linux local agent uses the existing protected Unix-domain-socket transport and shared protocol endpoint. It validates protected directory ownership/mode, rejects unsafe or stale paths, verifies peer UID, authenticates the request, validates operator approval, enforces the exact target and operation allowlists, bounds frames and execution, protects replay state, and returns authenticated structured results with secret-free audit records.

The unprivileged agent/dispatcher was exercised through a disposable socket and fake handler on WSL2. No systemd unit was installed and no Nginx or PHP-FPM configuration or process was touched. WSL2 evidence is implementation evidence only; native Linux qualification remains **BLOCKED**.

## Maintenance and writer inventory

The existing maintenance sequence is retained: authorize, validate identities, block ingress, enter the durable maintenance generation, drain admitted writers, inventory CLI/scheduler/background writers, inspect SQLite handles, reach quiescence, seal trusted evidence, and remain closed until authorized resume.

The required writer classes are `api`, `admin`, `sqlParser`, `cli`, `scheduler`, `backup`, and `background`. `DeployedWriterInventory` requires every class to declare its owner, entry point, process/service identity, storage identity, admission participation, maintenance behavior, lifecycle handling, restart behavior, and evidence reference. Missing, invalid, stale, unobservable, or unknown writer classes block qualification. Repository-level coverage is not treated as production-wide exclusion evidence.

## Qualification matrices

| Windows category | Current result |
|---|---|
| NTFS ACL enforcement | NOT_RUN/BLOCKED |
| Native named-pipe security | NOT_RUN/BLOCKED |
| IIS pool identity and FastCGI concurrency | NOT_RUN/BLOCKED |
| Durable admission and worker drain | Synthetic only; BLOCKED |
| CLI and Scheduled Task exclusion | NOT_RUN/BLOCKED |
| WAL/SHM locking and handle release | NOT_RUN/BLOCKED |
| Crash and disk-full recovery | NOT_RUN/BLOCKED |
| Encrypted backup and protected restore | Synthetic only; BLOCKED |
| Antivirus/backup-agent interference | NOT_RUN/BLOCKED |

| Linux category | Current result |
|---|---|
| Native ext4/XFS filesystem | BLOCKED; host is WSL2 |
| Unix-socket security | PASS as WSL2 implementation evidence; gate BLOCKED |
| PHP-FPM identity, Nginx exclusion, worker concurrency | NOT_RUN/BLOCKED |
| Durable admission | PASS as WSL2/synthetic evidence; gate BLOCKED |
| CLI and cron/systemd exclusion | NOT_RUN/BLOCKED |
| WAL/SHM and descriptor release | Disposable SQLite evidence only; BLOCKED |
| Crash, disk-full, restart sequencing | NOT_RUN/BLOCKED |
| Encrypted backup and protected restore | Synthetic/disposable evidence only; BLOCKED |

Every evidence record carries platform, OS/PHP/SQLite/filesystem facts, deployment/installation/database/host binding, test ID, environment classification, result, evidence reference, timestamp, and cleanup result. Only cleanup-verified `native_disposable` or approved `production` evidence can be considered by a release gate. Synthetic and WSL2 PASS inputs are normalized to BLOCKED.

## Independent release gates

`windows_sqlite_standalone` and `linux_sqlite_standalone` are evaluated independently. Both currently report **BLOCKED**. Neither gate can activate SQLite, and evidence from one platform cannot qualify the other.

## Security findings and failure handling

Tests cover unauthorized operators, excluded operations, unsafe/stale IPC endpoints, invalid peer identity, forged/tampered protocol messages, replay, expiration, wrong identities/generation, unknown operations and targets, IPC outage/truncation/timeout, failed host observations, stale/unknown writers, corrupt barriers, unsafe resume, and non-native evidence promotion. All fail closed. No destructive host failure injection was executed.

## Operational blockers and Phase 3.7B-24 prerequisites

The operational audit remains blocked until owners and evidence exist for credential/backup/evidence key custody, rotation/revocation/escrow, host replacement, backup and cleanup scheduling, CLI and availability-monitor ownership, all background writers, integrity/busy/WAL/disk/backup-age/maintenance/generation/key-provider monitoring, and recovery runbooks for failed maintenance, migration, corruption, disk full, restore, host replacement, and safe resume.

Phase 3.7B-24 should begin only with separately authorized disposable native Windows Server and native Linux ext4/XFS hosts. It should implement/review the Windows service boundary, package (but not automatically install) the Linux agent, execute the native matrices, capture independently signed evidence, and leave activation disabled until the selected platform gate and operational approvals pass.
