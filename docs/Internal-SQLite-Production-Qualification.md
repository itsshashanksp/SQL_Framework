# Internal SQLite production qualification

Phase 3.7B-8C adds inactive contracts and non-destructive qualification tooling
for the future SQLite-only internal store. It does not activate SQLite, select a
production trust provider, provision secrets, stop workers, promote a restore,
change startup/routing, or integrate backup scheduling. JSON remains
authoritative and the production SQLite gate remains disabled.

`ProductionReadinessEvaluator` aggregates evidence into `ready`, `blocked`,
`requires_operator_evidence`, or `unsupported_platform`. A `ready` result means
only that the supplied qualification checks passed. Every result explicitly
states `scope=qualification_only` and `productionActivationAuthorized=false`.

## 1. Trust-provider selection

The existing `ExternalGenerationReader` remains the narrow runtime read
contract, and `ExternalGenerationProvider` remains the compare-and-advance
contract. Phase 8C adds capability separation without replacing those records:

- `QualifiedExternalGenerationReader` exposes authenticated current-state reads
  plus secret-free trust-anchor evidence;
- `OperatorAuthorizedExternalGenerationProvider` adds the existing CAS mutation
  capability and durable-commit acknowledgement; and
- `ExternalGenerationRecoveryCapability` is a separately authorized
  initialization/re-anchoring qualification boundary.

A production provider must bind deployment identity, authenticate reads,
validate predecessor authority and record digest, serialize competing writers,
perform monotonic compare-and-advance, and return an unambiguous durable
acknowledgement. Initialization, runtime reads, ordinary advancement, and
disaster-recovery/re-anchoring require distinct permissions.

The trust anchor must be independently administered and outside the repository,
SQLite database/sidecars, authority and journal directories, and application
backups. Selection criteria include recovery availability, authenticated
workload/operator identities, immutable audit history, CAS semantics,
ambiguous-result reconciliation, an independent witness, and a tested
loss/re-anchor procedure. The synthetic local registry does not qualify.

No cloud, HSM, TPM, or self-hosted product is selected here. Provider
credentials, endpoint configuration, and recovery quorum remain owner choices.

## 2. Deployment identity and key custody

`DeploymentIdentityProvider` supplies an independently provisioned, versioned
64-hex identity. It must not be inferred only from SQLite, a backup, authority
record, hostname, or mutable application configuration.

`KeyCustodyProvider` exposes metadata only: purpose, identifier, version,
active/revoked state, runtime/operator visibility, and rotation/revocation
evidence. It never returns, serializes, or logs secret bytes. Actual secret
leases require a later provider-specific design.

| Purpose | Expected permission boundary |
|---|---|
| Authority verification | Runtime verification; no publication privilege |
| Authority signing | Operator-only signing |
| Registry authentication | Provider-scoped authentication |
| Journal authentication | Runtime verification; separate writer privilege |
| Backup encryption/authentication | Backup/recovery operator only |
| Maintenance evidence | External supervisor/operator only |
| Operator approval | Approval authority only |
| Database credential encryption | Existing runtime envelope contract |

Key identifiers cannot be reused across purposes. Every version needs approved
rotation and revocation evidence. Missing, revoked, wrong-version, or
incorrectly exposed keys block qualification. Startup never generates a key,
chooses a default, accepts a revoked version, or changes existing HMAC formats.
An asymmetric migration requires a separate versioned compatibility design.

Custody must define provisioning, least privilege, audit, rotation, revocation,
encrypted escrow, disaster recovery, and destruction. Keys remain outside
databases and archives and distinct across all purposes.

## 3. Worker drain and maintenance

Linux PHP-FPM, Apache/PHP, and Windows/IIS adapters are declarative read-only
evaluators. They execute no service-manager, web-server, scheduler, firewall,
or process-control command. Profiles cover web/API/Admin workers, SQL Parser,
CLI writers, scheduled jobs, and backup processes.

Every worker class requires evidence that new requests were blocked, existing
requests drained, background writers stopped, termination was verified, stale
workers are absent, maintenance ownership is authenticated, and restart
readiness was checked. Existing authenticated `OfflineMaintenanceEvidence`
binds maintenance ownership. Platform evidence requires a stable fingerprint
from an approved external supervisor.

A process list alone cannot prove shutdown: uncooperative editors, workers with
open handles, scheduled tasks, service-manager restarts, IIS overlapped recycle,
and independently launched CLI processes remain outside that observation.

Linux evidence must name upstream drain, PHP-FPM/Apache stop policy,
systemd/cron units, CLI controls, stale-epoch checks, and clean restart. Windows
evidence must name IIS sites/pools, Task Scheduler, Services, relevant `w3wp`
exit checks, no overlapped stale pool, FastCGI identity, and restart readiness.

## 4. Filesystem and platform matrix

Non-destructive checks operate only inside a marked system-temporary harness.
Operation-owned files test file flush, no-replace hard links, directory sync
where PHP supports it, SQLite WAL, and competing `BEGIN IMMEDIATE` locking.
All artifacts are removed.

| Requirement | Automatic | Operator evidence | Destructive/platform test |
|---|---|---|---|
| Absolute path and no symlink ancestors | Yes | Deployment path inventory | — |
| Owner-only POSIX directory/current owner | Linux/WSL | Drift control | — |
| NTFS ACL and IIS identity | No | Required | Real Windows/IIS |
| PDO SQLite and SQLite3 | Current CLI | FastCGI/FPM parity | Each runtime |
| WAL and local locking | Synthetic | Volume identity | Multi-process |
| Atomic no-replace publication | Synthetic | Filesystem identity | Crash/agent tests |
| File sync | Where PHP exposes `fsync` | Volume policy | Power-loss test |
| Directory sync | POSIX synthetic | Required on Windows | Power-loss test |
| Local filesystem | No portable proof | Required | Selected host/volume |
| Antivirus/backup-agent/open handles | No | Required | Production agents |
| Disk full and abrupt power | Not run | Evidence required | Disposable host |

WSL2 does not qualify NTFS ACLs, IIS/FastCGI, Windows Services, Task Scheduler,
antivirus, open handles, or Windows directory durability. Windows/IIS returns
`unsupported_platform` here. Network shares, multi-host SQLite, web-root paths,
symlinked storage, and unqualified overlay/ephemeral filesystems are unsupported.

## 5. Backup and recovery qualification

Format 6 remains the isolated encrypted active-store format. Required evidence
covers online snapshot consistency under WAL writes, actual snapshot generation,
authority/journal/registry binding, chunked XChaCha20-Poly1305 encryption,
manifest authentication, key separation, nonce uniqueness, collision-safe
publication/read-back, temporary cleanup, large databases, and complete
schema/migration/domain/integrity validation.

Operational recovery requires a new operation. `RecoveryAuthorization` is an
expiring HMAC approval binding the exact backup, candidate database, deployment,
current authority, registry sequence/generation, planned successor authority,
recovery ID, and recovery journal. It preserves the existing HMAC model.

`RecoveryQualificationPlanner` is read-only. It requires current authority,
registry preconditions, an exact candidate, committed recovery intent, and no
conflicting recovery. It blocks stale generations, identity conflicts, invalid
approval, missing trusted state, and concurrent recovery. Even a consistent
candidate still needs operator evidence for successor authority publication
and operational outcome verification.

No 8C component stages/promotes an archive, replaces an active database,
advances/re-anchors a registry, publishes authority, appends a journal, changes
routing, normalizes runtime rows, or starts workers.

## 6. Failure and readiness criteria

| Failure | Required evidence |
|---|---|
| Disk full/partial publication | Owned cleanup, exact boundary read-back, no false completion |
| Power loss | Selected-filesystem interruption matrix and journal recovery |
| Interrupted registry CAS | Authenticated read and ambiguous-result reconciliation |
| Journal truncation | Independent expected head/witness and reconciliation |
| Authority replay | Exact ID/predecessor plus external monotonic anchor |
| Database rollback | Candidate generation versus trusted external floor |
| Key loss/revocation | Escrow, audited recovery, successor version |
| Backup corruption | Cryptographic and database validation, newer recovery point |
| Stale worker | Epoch-aware startup rejection and supervisor evidence |
| Conflicting recovery | One owner, immutable journal, exact conflict rejection |

Statuses are conservative:

- `unsupported_platform`: this environment cannot produce relevant evidence;
- `blocked`: a required identity, provider, key, binding, or safety condition
  is missing, stale, revoked, or conflicting;
- `requires_operator_evidence`: automatic checks passed but deployment or
  destructive evidence is absent; and
- `ready`: supplied checks passed, but activation is still unauthorized until
  a separate release gate approves the real evidence bundle.

No missing evidence becomes success. Results contain reason codes only, never
keys, credentials, paths, domain data, or raw approvals.

## 7. Required evidence package

Release review requires:

- provider architecture, independent anchor, CAS and re-anchor drill;
- deployment identity provisioning and expectation distribution;
- key inventory, versions, ACLs, rotation, revocation, escrow and recovery;
- signed drain evidence for every process class and platform;
- filesystem, ownership/ACL, WAL/locking, sync, no-replace, open-handle,
  antivirus, disk-full and power-loss results;
- large format-6 backup, corruption, retention, off-host transfer and restore;
- authorized recovery, successor authority, journal, restart and health drill;
- evidence that later production integration has no JSON fallback or stale
  worker path.

## 8. Owner decisions and activation blockers

Owners must select the real monotonic provider and SLA; deployment identity
source; secret provider and administrators; Linux and Windows drain/restart
procedures; supported filesystems and service identities; antivirus/backup-agent
policy; backup destination, retention, immutability, RTO/RPO and key recovery;
recovery approval authority and audit retention; runtime-state normalization;
and supported-platform release evidence.

Until approved real-host evidence exists, status is at best
`requires_operator_evidence`. SQLite activation, production routing, scheduled
format-6 backup, and restore promotion remain blocked.

## 9. Implemented versus unqualified

Implemented: capability interfaces, descriptor validation, declarative worker
profiles, safe synthetic filesystem exercises, strict recovery approval,
read-only recovery qualification, structured results, and synthetic tests.

Not implemented: real providers/secrets, service control, process enumeration,
OS changes, production probes, destructive durability tests, recovery mutation,
backup scheduling, startup integration, routing, or an activation release gate.

## 10. Multi-server qualification boundary

Mixed Linux/Windows application clusters require one fenced SQLite owner and a
domain-specific internal service; application nodes must never share or open
SQLite over SMB/NFS. Phase 3.7B-9 adds only secret-free topology evidence and a
read-only evaluator. It does not create that service, acquire an external
lease, drain a node, or change runtime composition. See
[`Internal-SQLite-Multi-Server-Architecture.md`](Internal-SQLite-Multi-Server-Architecture.md).
