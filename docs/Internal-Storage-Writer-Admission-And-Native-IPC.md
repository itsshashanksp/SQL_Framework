# Internal Storage Writer Admission and Native IPC

Phase 3.7B-22 is an inactive implementation. Production remains JSON-backed, SQLite activation remains disabled, and no HTTP/startup entry point composes these classes.

## Mutation inventory

`SqliteMutationInventory::document()` is the machine-readable source. The eight authoritative repository domains are installation, users/authentication metadata, API keys, authorization, administrative configuration, database registry, database availability, and application runtime. Their public mutations all pass through `SqliteTransactionManager::write()`.

Setup/initialization is setup-only. JSON import and lifecycle publication candidates are maintenance-only. Backup snapshot creation and health inspection are read-only. Backup scheduling/retention metadata is a `backup` writer; CLI administration is `cli`; scheduled cleanup and monitoring updates are `scheduler`/`background`. Restore staging is recovery-only and non-authoritative. Authoritative restore publication remains disabled.

## Admission architecture and lock order

Normal runtime composition must explicitly supply a durable admission directory, deployment identity, host identity, and writer class. `DurableSqliteWriterAdmission` validates database and installation identity, then registers with `DurableWriterAdmissionBarrier`. A missing admission capability fails with `sqlite_writer_admission_required`.

The lock order is durable admission lock and registration, SQLite `BEGIN IMMEDIATE`, repository mutation and generation update, SQLite commit or rollback, then deregistration in `finally`. Nested repository writes share the outer lease. A successful outer unit advances storage generation once; rollback does not advance it. Maintenance cannot report quiescence while a registered writer remains active, and no registration is accepted after draining begins. Longer CLI/scheduler/backup jobs can heartbeat through `SqliteBackgroundWriter`.

## Setup, backup, and recovery

The initializer's atomic `.initializing` directory is the exclusive setup authority independent of SQLite. `ExclusiveSetupWriterAdmission` is constructed only after that directory is exclusively created and admits only setup, migration, or recovery. Interrupted initialization removes the owned candidate; duplicate initialization remains rejected. Production startup never initializes storage.

JSON migration creates a separate exclusive writer-authority directory and removes it on success or failure. Read-only backup snapshots do not acquire mutation admission. Backup metadata uses the `backup` class. Restore staging remains non-authoritative and authoritative restore publication is not implemented.

## Native IPC

The Phase 3.7B-21 authenticated executor protocol remains the only protocol. `UnixDomainSocketNativeExecutorTransport` and `UnixDomainSocketExecutorAgent` add bounded length-prefixed frames, protected socket paths, timeouts, Linux peer credentials (with procfs UID resolution for PHP builds returning only the peer PID), allowlisted dispatch, stale-socket refusal, and cleanup. Tests use a disposable unprivileged socket and fake handler. WSL2 evidence cannot satisfy the native Linux gate.

`WindowsNamedPipeNativeExecutorTransport` provides a constrained local named-pipe client and bounded framing. A Windows service agent, explicit pipe security descriptor, remote-pipe rejection, and native client/server token verification require an authorized Windows host. Windows native IPC therefore remains BLOCKED; synthetic protocol tests are not qualification.

No generic shell, public HTTP endpoint, privileged handler, IIS/PHP-FPM command, service installation, production scheduler, monitoring sink, or production key was introduced.

## Failure injection and qualification

Tests cover unadmitted repository writes, all eight nested domains, one-generation commit, rollback, maintenance racing an active writer, post-seal denial, unsafe and stale sockets, truncated and oversized frames, replay, expiration, forged identity, unauthorized context, stale generation, unknown operation, arbitrary target, tampered response, disconnect, timeout, and synthetic evidence rejection.

Windows and Linux gates independently require native IPC security and peer authorization plus worker inventory, writer exclusion, native locking, concurrency/crash recovery, backup/restore, key custody, scheduler ownership, monitoring, and runbook approval. Synthetic and WSL2 evidence remains insufficient.

## Remaining blockers

- Native Windows named-pipe server/ACL testing on Windows Server.
- Native Linux testing on the approved ext4/XFS production-like host; this host is WSL2.
- Independently reviewed and deployed least-privilege executor agents.
- Production key custody, scheduler ownership, monitoring credentials, worker inventory, backup/recovery evidence, and runbook approval.
- Authoritative restore publication remains disabled.
- Production-wide writer exclusion is not claimed until external processes and native host gates are independently qualified.

The recommended next work is native disposable-host qualification on Windows Server and Linux, followed by independent security review. SQLite must remain inactive.
