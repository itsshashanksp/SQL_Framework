# Native executor integration and dual-platform qualification

## Status

Phase 3.7B-21 implements an inactive, authenticated native-executor protocol
and integrates it with the Phase 3.7B-20 maintenance controllers. It does not
install an executor agent, open an IPC endpoint, control a service, change
production routing, or activate SQLite.

Current authority remains:

- JSON for framework operational state;
- SQL Server or another configured application driver for business data;
- SQLite only as an inactive single-server internal-storage candidate.

Windows and Linux release gates remain **BLOCKED**. No native qualification was
executed and no production readiness is claimed.

## Approved architecture

One authoritative application server may contain several PHP web workers, CLI
processes, scheduled jobs and background processes. The host-side executor is a
separately trusted least-privilege agent. Application PHP is an authenticated
client, never a generic privileged command runner.

The inactive flow is:

```text
operator approval
  -> durable admission barrier
  -> Windows/Linux maintenance controller
  -> authenticated typed executor client
  -> restricted local IPC transport
  -> separately trusted protocol endpoint
  -> allowlisted native operation handler
  -> signed structured observation
```

There is no public HTTP endpoint and no shell-command interface.

## Trust model and executor protocol

Requests bind protocol and request IDs, operation, deployment, installation,
database and host identities, maintenance request/generation, authorization
context, issued/expiry times, exact parameters and HMAC. Responses bind the
request/operation, status, stable result code, host, observed state, evidence
reference, timestamp, redacted diagnostic and HMAC.

The protocol enforces:

- exact field and operation schemas;
- 64 KiB request/response limits;
- 100–5000 ms client timeout bounds;
- two-minute maximum request lifetime;
- durable request-ID replay protection outside SQLite;
- current maintenance request/generation verification;
- exact deployment/installation/database/host identities;
- operator/approval scope and injected authorization;
- platform and host-target allowlists;
- canonical HMAC authentication;
- structured results and stable failure classifications;
- secret-free audit records.

Unknown versions, operations, arguments, paths, identities, targets, issuers,
expired/replayed requests and stale generations fail closed. No caller can
supply an executable path or shell fragment.

## IPC design and current limitation

`NativeExecutorTransport` is the minimum transport boundary. It accepts one
bounded authenticated frame, a timeout and a maximum response size. Automated
tests use an in-memory loopback transport.

Production candidates are:

- Windows: a restricted named pipe or protected local-service IPC endpoint,
  ACLed to the application-pool identity and executor service identity.
- Linux: an `AF_UNIX` socket owned by the executor identity, with a dedicated
  group, restrictive mode and peer-credential verification.

No native helper, Windows service or systemd unit is installed or enabled.
Phase 25B adds an isolated Windows Rust source candidate and signed server-proof
exchange, but the helper has not compiled or executed and privileged operations
remain fail-closed. The real IPC boundary remains BLOCKED and requires
independent security review.

## Windows executor integration

`WindowsNativeExecutor` is an authenticated client compatible with
`WindowsIisMaintenanceController`. Exact operations cover target/identity
validation, ingress blocking, FastCGI drainage, CLI/Scheduled Task/background
inventory, database/WAL/SHM handle inspection, stale-writer verification and
approved resume.

A future agent must use a dedicated identity and explicit pool, root and task
prefix allowlists. IIS read/control rights, process-query rights, NTFS access
and audit-log write rights must be granted individually. Blanket administrator
membership is not an accepted substitute.

Only the protocol/client and synthetic operation handler were tested. No IIS
commands, application-pool changes or task modifications occurred.

## Linux executor integration

`LinuxNativeExecutor` is the equivalent client for
`LinuxPhpFpmMaintenanceController`. It covers PHP-FPM/Nginx target validation,
route blocking, worker drainage, CLI/cron/systemd-timer/background inventory,
file-descriptor observation, stale-writer verification and approved resume.

A future agent must run as a dedicated identity behind a restricted Unix
socket. Any systemd policy must name only the test/approved services; process
inspection and evidence storage must use minimal permissions. An unrestricted
root command interface is prohibited.

Only synthetic handler integration ran. No Nginx, PHP-FPM, systemd or cron
operation occurred.

## Maintenance-controller sequence

The existing controllers bind a maintenance-capable executor to the proposed
next generation for target validation and ingress blocking, then atomically
enter that exact barrier generation. Subsequent executor operations are
rejected unless the same request/generation remains closed. The tested sequence
is authorization, identity validation, ingress block, barrier transition,
worker drainage/inventory, handle observation, quiescence, evidence,
verification and approved resume.

Ingress, drainage, IPC or resume failures leave the durable barrier closed.

## Writer-admission coverage audit

`BarrierAwareMutationRunner` is the inactive contract for future authoritative
SQLite writers. It admits and registers a class before mutation and completes
the registration in `finally`. `WriterAdmissionCoverageAudit` inventories:

- installation and setup;
- users, API keys and authorization;
- admin configuration;
- database registry and availability;
- application runtime;
- backup and scheduler work;
- CLI administration.

The audit currently reports every item as a bypass because production remains
JSON-backed and the inactive SQLite repositories have not been wrapped at all
mutation entry points. This is deliberate: wiring a few paths would create a
false completeness claim. Until a future phase integrates and tests every path,
complete writer exclusion is **not proven**.

## Independent release gates

The evaluators are independent:

- `windows_sqlite_standalone`
- `linux_sqlite_standalone`

Each requires executor security review, trusted IPC, complete inventory and
exclusion, filesystem locking, SQLite concurrency, crash recovery, backup,
restore, key custody, scheduler ownership, monitoring and approved runbooks.
Missing evidence becomes `NOT_RUN`; non-native PASS becomes `BLOCKED`.
Synthetic or WSL2 evidence can never promote either gate. Neither gate
authorizes activation even if all checks eventually pass.

Current Windows gate: **BLOCKED**.

Current Linux gate: **BLOCKED**.

## Qualification evidence security

Signed qualification evidence binds platform and versions, filesystem, host,
deployment, installation, database, maintenance generation, test ID,
environment, result, evidence reference, issuer, time/expiry and cleanup.
Trusted issuer verification and canonical HMAC are mandatory. A PASS is accepted
only for `native_disposable` or `production` evidence with successful cleanup
and a non-empty evidence reference. WSL2/synthetic promotion is rejected.

Signing keys never appear in reports or audit events.

## Native qualification runners

The Linux plan retains 15 categories. The Windows plan retains its 15 host
categories and adds 15 helper-specific native categories for pipe creation,
DACLs, remote rejection, identities, impersonation, framing, authentication,
replay, concurrency, cancellation, cleanup, IIS allowlists and writer-drain
integration. Evidence validation does not turn plans into PASS.

Windows still requires an authorized disposable Windows Server with test-owned
IIS/FastCGI/NTFS resources. Linux still requires an authorized native ext4/XFS
host with test-owned Nginx/PHP-FPM resources. WSL2 remains non-native evidence.

No privileged, crash, disk-full, antivirus or native recovery test ran.

## SQLite filesystem, concurrency and recovery

Existing disposable suites cover WAL, bounded busy behavior, concurrent
readers/writers, transaction rollback, abrupt test-worker termination, reopen,
integrity, identity and generation. The durable barrier suite covers
cross-process races, stale registrations and fail-closed corruption.

NTFS and native ext4/XFS locking, replacement, crash and descriptor semantics
remain unqualified. SMB/NFS are unsupported for authoritative SQLite.

## Backup and authoritative recovery gap

Format-6 tests cover WAL-aware online backup, authentication/encryption,
manifest/identity/generation, wrong keys, corrupt/partial/interrupted archives,
retention, approval and staging restore.

Staging is not publication. A future operational restore still requires closed
writer admission, native handle proof, authority/journal reconciliation,
generation validation, atomic publication, post-publication integrity checks,
monitoring and approved resume. No restored database was published.

## Key-provider contracts

`PlatformKeyProvider` and purpose-bound `PlatformKeyMaterial` separate:

- credential encryption;
- backup encryption;
- evidence authentication.

Tests use synthetic keys and enforce purpose. Provider unavailability fails
closed. Production selection remains pending evaluation of service-identity
access, rotation, revocation, escrow, key loss, host replacement and disaster
recovery.

Windows candidates include DPAPI, certificate/key stores and managed providers.
Linux candidates include tightly owned key files, host-bound providers and
external secret managers. No provider is production-approved and no real key
was generated or inspected.

## Scheduler and background writers

Future backup scheduling, availability monitoring, cleanup, CLI administration,
runtime maintenance and every repository mutation must execute through the
barrier wrapper. Jobs must heartbeat, complete in `finally`, reject maintenance
admission, support host inventory and define restart/recovery behavior.

No production scheduler configuration changed. Current coverage remains an
explicit blocker as described in the writer audit.

## Monitoring integration

`InternalStorageMonitoringAdapter` is inactive and reuses injected health,
metric, key-health and logging boundaries. It emits only bounded, secret-free
state for availability/category, schema, integrity, busy failures, transaction
latency, WAL bytes, disk capacity, backup age, restore readiness, maintenance
duration, stale writers, generation anomalies, authority and key-provider
availability.

It never logs credentials, API keys, encryption/signing keys, SQL, database
contents or raw authority material. No production scheduler or monitor was
enabled.

## Security and failure injection

Automated tests cover unauthorized, malformed, expired, replayed and identity-
mismatched requests; unknown commands; arbitrary paths; stale generations;
IPC unavailability; executor crash; partial/tampered responses; failed ingress,
drain and resume; barrier corruption; unsafe replay storage; forged/wrong-key
evidence; missing worker inventory; key-provider outage; synthetic evidence
promotion; and secret-free audit/monitor output.

Existing suites retain SQLite/backup corruption and filesystem safety coverage.
All failures remain closed and classified.

## Security review findings and remaining blockers

1. Real Windows named-pipe and Linux Unix-socket implementations are absent.
2. No privileged agent package, service identity or OS policy has been reviewed.
3. All authoritative SQLite mutation paths still require barrier integration.
4. Native worker inventory and handle proof are not qualified.
5. NTFS/ext4/XFS locking, crash, disk-full and recovery evidence is absent.
6. Production key providers and rotation/escrow are unapproved.
7. Scheduler integration and production monitoring are inactive.
8. Authoritative restore publication remains undesigned/unauthorized.
9. Both platform release gates remain BLOCKED.

Recommended next phase: wire every inactive SQLite mutation source through the
barrier and independently implement/review local IPC agents before executing
authorized disposable-host qualification. Keep JSON authoritative and SQLite
activation disabled.
