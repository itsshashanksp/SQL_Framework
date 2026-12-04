# Internal SQLite multi-server architecture

## Status and decision record

Phase 3.7B-9 evaluates a mixed Linux and Windows application cluster while
preserving the approved SQLite-only internal-store direction. It adds
qualification-only topology evidence; it does not create a network service,
activate SQLite, change startup or routing, modify `StorageRepositoryFactory`,
or alter the independent application-database drivers. JSON remains the
operational internal backend.

**Decision:** if SQLite remains mandatory, use **Option A: one fenced,
centralized internal-storage service**. SQLite and its WAL/SHM files reside on
the service owner's qualified local filesystem. Linux/Nginx/PHP-FPM and
Windows/IIS/PHP FastCGI nodes call domain-specific operations over an
authenticated internal protocol. They never open the database file.

This option is technically feasible but requires new remote contracts,
service/client implementations, request composition, operational fencing and
real-host qualification. The current interfaces cannot simply be transported.
It is not implemented or production-qualified.

| Option | Feasibility | Contract impact | Assessment |
|---|---|---|---|
| A. Central SQLite owner service | Feasible with one active owner and fail-closed fencing | Significant new domain protocol and composition work | Recommended when SQLite-only is an owner constraint |
| B. Single active application/storage node | Feasible for small deployments | Routing restrictions, unavailable internal mutations on other nodes | Transitional only; undermines active/active application scaling |
| C. Client/server operational database | Best native multi-writer/HA fit | New repository backend, migration, backup and authority redesign | Architecturally preferable at larger scale, but outside the approved SQLite-only scope and not selected |

Option B can keep public read-only or stateless traffic on other nodes, but
authentication, API-key use, authorization updates, runtime controls and
database administration all consult or mutate internal state. Restricting them
to one application node creates complex load-balancer affinity and failure
behavior. It is not the target architecture.

Option C avoids a custom owner service and SQLite failover protocol. PostgreSQL
or another qualified transactional client/server store is therefore the
simpler distributed-state architecture in general. Implementing it would
reverse the explicit SQLite-only decision and requires separate owner approval.

## Existing local-process assumptions

The existing inactive implementation is intentionally local:

- `AbstractSqliteRepository` holds a live in-process `PDO` object.
- `SqliteStorageContextBuilder` gives all eight repositories the same `PDO` and
  `SqliteTransactionManager`; nested operations join one outer transaction.
- Repository `update(callable)` methods execute caller closures against a
  locally loaded document. Closures are neither serializable nor safe remote
  request contracts.
- `SqliteRuntimeComposer`, validators, recovery inspectors and backup managers
  accept absolute local paths and open SQLite directly.
- Lifecycle changes, schema validation, `PRAGMA` operations, online backup and
  WAL checkpointing require a local SQLite connection.
- Authority publication, activation journal, maintenance lease and staged
  restore currently use protected local filesystem objects.
- Database credential envelopes are decrypted in the registry repository with
  an in-process `DatabaseCredentialEncryption` capability.
- Synchronous service methods assume a mutation has committed or failed before
  returning. They have no idempotency key or ambiguous-network-result model.

Consequently, the eight PHP interfaces define domain semantics, not a wire
protocol. A remote implementation must not tunnel PDO, PHP callables, arbitrary
SQL, file paths, or encryption keys.

## Reference topology

```text
                         external trust/control plane
                      generation, epoch, identity, keys
                                    |
                                    v
  clients -> load balancer -> Linux Nginx/PHP-FPM nodes -----+
                          -> Windows IIS/FastCGI nodes -------+-- mTLS -->
                                                               internal storage service
                                                               single fenced owner
                                                                      |
                                                    qualified local SQLite + WAL/SHM
                                                                      |
                                                    encrypted immutable off-host backup

  Application/business SQL Server remains independent and is never accessed
  through the internal storage service.
```

The service can run on Linux or Windows only after that exact runtime,
filesystem and service identity pass qualification. Application nodes may be
heterogeneous. The load balancer is not the storage fencing mechanism.

## SQLite ownership and fencing

Exactly one owner process on one owner host may open the operational SQLite
database read/write. The database must be on a qualified local filesystem.
SMB, NFS, clustered shares, synchronized folders and independent multi-host
opens are unsupported, including when a distributed lock is present.

Ownership requires all of:

1. Authenticated deployment, database and owner-node identity.
2. A current external authority epoch and generation record.
3. An exclusive, expiring external lease carrying an opaque fencing token.
4. Storage-service admission checks that bind every mutation to that epoch.
5. Immediate write rejection after lease loss or ambiguous renewal.
6. New-owner compare-and-advance before accepting writes.
7. Old-owner isolation or termination plus independent stale-owner evidence.

A distributed lock without a monotonic fencing token cannot stop a paused old
owner from resuming. Every request and durable audit event therefore carries
the expected authority epoch. Split-brain evidence fails closed, blocks writes,
and requires an operator-controlled recovery. Reads also fail closed when they
could return authority-sensitive stale state.

Owner-host loss makes internal-state writes unavailable until a staged,
validated replacement is fenced in. SQLite itself supplies no multi-host HA.
The design favors consistency over write availability during partitions.

## Eight-domain compatibility matrix

| Domain | Read/write and transactions | Sensitivity and cache | Remote suitability and required changes |
|---|---|---|---|
| Installation | Rare reads; initialization must be atomic with the first administrator | Installation identity; cache only after epoch binding | Good as explicit get/initialize operation. Replace document `save` and shared local setup transaction with one server-side command |
| Users/authentication | Frequent login reads; password rehash and user mutations are synchronous | Password hashes and identity state; short cache only with auth-version/generation invalidation | Suitable, but login availability depends on service. Use typed find/compare-password-hash operations; never transport `update(callable)` |
| API keys | Frequent lookup/use; create, revoke and ownership changes | Secret hashes and ownership; negative caching is risky | Suitable with typed create/revoke/find operations, constant-time handling, generation/owner invalidation and idempotent mutations |
| Authorization | Frequent reads, less frequent role/assignment writes; one consistent snapshot | Security-critical; cache by authorization generation and authority epoch | Highly cacheable read snapshot, but fail closed on expiry/epoch mismatch. Save must be server-side atomic |
| Admin configuration | Frequent reads, occasional validated updates | Security/CORS/runtime/backup policy; cache by revision | Suitable with get/update-if-revision. Replace callable updates; validate on owner and audit changes |
| Database registry | Reads on database resolution; sensitive mutations and default selection | Encrypted SQL Server envelopes; plaintext credentials must not leave trusted boundary unnecessarily | Suitable only through domain operations. Prefer connection capability/short secret lease rather than document export; keep envelope key at owner or approved secrets service |
| Database availability | Frequent status reads and runtime mutations; consistency with registry deletion/default rules | Operational state; short-lived cache | Suitable, but volatile semantics and owner restart policy must be explicit. Registry/availability cross-domain mutations execute in one owner transaction |
| Application runtime | Frequent status/control operations | Operational controls; generally no broad caching | Suitable as command/status API. Actual process control remains node-local and needs a separate authenticated coordinator |

### Cross-domain consistency

The owner service must expose explicit commands for operations that require one
SQLite transaction, including initial installation plus first administrator,
user deletion plus API-key ownership/revocation, authorization snapshot
replacement, registry deletion plus availability cleanup, and complete import.
No distributed transaction may include SQL Server, application nodes, the
external registry or a backup destination. Those are journaled workflows with
idempotent reconciliation.

Current service code also performs sequences across separate repository
methods. Remote clients must not emulate a local shared transaction with
multiple network calls; the service needs a domain command for each invariant.

## Internal storage service contract

### Boundary

The service owns SQLite connection creation, migrations, transaction manager,
domain validation, credential-envelope cryptography, storage generation,
authority checks, online snapshot and local journal participation. It exposes
domain operations only. It never exposes arbitrary SQL, PDO concepts, SQLite
paths, WAL files, raw database downloads or generic key/value mutation.

### Transport and identity

- TLS 1.2 or later with mutual authentication on a private network.
- Per-node workload identity bound to deployment and allowed operations.
- Separate operator identity for activation, recovery, key and backup actions.
- Certificate/credential rotation with overlapping verification and explicit
  revocation; no identity inferred only from source IP or hostname.
- Firewall/network policy permits only application nodes, approved operators,
  health systems and backup control components.

### Request envelope

Every request contains protocol version, operation name, request ID,
idempotency key for mutations, authenticated node identity, deployment ID,
expected authority epoch, expected storage generation or entity revision,
deadline and body digest. Responses contain request ID, result revision,
storage generation, authority epoch and a stable error code. Secret values are
excluded from errors and logs.

Mutations use an idempotency ledger scoped by deployment, caller and operation.
Retries with an identical key and digest return the original result. Reuse with
a different digest is rejected. Optimistic concurrency prevents lost updates.
Ambiguous timeout results are resolved by querying the idempotency outcome,
never by blindly repeating a non-idempotent operation.

### Transactions and generation

One request maps to one bounded owner-side transaction. Explicit composite
commands cover cross-domain invariants. Successful outer mutations advance the
global storage generation once; reads and no-ops do not. Long network calls,
external registry calls and process drain are never held inside SQLite
transactions.

### Errors, retry and limits

Stable classifications include validation failure, authentication failure,
authorization failure, stale authority epoch, optimistic conflict,
idempotency conflict, owner fenced, maintenance active, unavailable, deadline
exceeded and incompatible protocol. Retry only unavailable/timeout responses
when the idempotency outcome is reconcilable. Use bounded exponential backoff
with jitter and a caller deadline. Do not retry validation, permission, stale
epoch or conflict errors automatically.

Apply payload, request-rate, concurrent-request and mutation-rate limits by
identity and operation. Reads may use bounded connection pooling; SQLite writes
remain serialized. Backpressure returns an explicit retryable result rather
than unbounded queues.

### Health, readiness and compatibility

Liveness proves only that the service loop responds. Readiness requires the
correct deployment identity, current external epoch, valid owner lease,
qualified local path, active schema/authority/journal consistency, keys and
write capability. Readiness must fail after fencing loss. Health endpoints
return no paths, registry content, credentials or key metadata.

Protocol compatibility is explicit. Nodes present a supported version range;
mutating requests from an older incompatible version are rejected. Rolling
deployment may allow compatible reads, but activation and recovery require one
approved version across all participants.

Audit events bind caller identity, operation, request/idempotency identifiers,
authority epoch, prior/result revisions, outcome and safe reason. They exclude
passwords, API-key material, credential envelopes, SQL text and keys.

## Linux reference deployment

- Supported target: Ubuntu Server, Nginx, PHP-FPM and systemd.
- CLI and FPM runtimes must both load compatible PDO SQLite and SQLite3 when
  the storage service itself is PHP-based.
- Dedicated service identities own protected application, storage, journal and
  temporary directories; directory/file modes are normally `0700`/`0600`.
- SQLite uses a qualified local filesystem with WAL, foreign keys,
  `synchronous=FULL`, busy timeout and verified locking/durability behavior.
- systemd ordering starts trust/key dependencies before readiness and removes
  readiness before drain. Restart limits must not create two owners.
- Nginx blocks new write admission, PHP-FPM drains in-flight work, and separate
  controls stop SQL Parser, CLI, timers/cron and backup writers.
- Backup begins only after owner identity and generation checks and uses the
  online backup path; off-host publication is outside the SQLite transaction.

Implemented checks are limited to synthetic filesystem operations and
declarative evidence evaluation. No service or process command is executed.

## Windows/IIS reference deployment

- Supported target: Windows Server, IIS, PHP FastCGI, NTFS and a dedicated
  application-pool/service identity.
- CLI and FastCGI must independently prove compatible PDO SQLite/SQLite3.
- NTFS ACLs grant only required service/operator identities; inheritance,
  web-root placement and broad local-user access are prohibited.
- IIS overlapped recycling must not leave an old worker authorized for the old
  epoch. Drain evidence must cover sites, pools, `w3wp`, FastCGI children,
  Services and Task Scheduler.
- Antivirus, EDR, backup agents and open-handle behavior require real-host
  qualification and documented exclusions where approved.
- Atomic publication, file flush, directory durability, WAL locking and
  replacement behavior must be tested on the selected NTFS volume.

WSL2 results do not qualify IIS, NTFS ACLs, Windows service lifecycle,
overlapped recycle, antivirus or Windows durability. Phase 9 performs no IIS or
Windows configuration.

## External monotonic trust comparison

| Provider model | Stale restore | Compromised app | Owner failure | Whole-host rollback | Notes |
|---|---|---|---|---|---|
| Operator-managed protected registry | Yes if independent and CAS-capable | Only if app has read-only credentials | Available according to registry host design | Yes if registry and keys are outside host | Operationally simple, but HA and durable CAS must be proven |
| Dedicated control-plane service | Strong with authenticated CAS and immutable audit | Strong with least-privilege workload identities | Can be independently HA | Strong if separately administered | Recommended provider shape for the cluster |
| External transactional database | Strong with serializable/CAS record and protected admin | Strong if credentials cannot advance generation | Native HA depends on selected service | Strong when independently backed up and administered | Practical implementation of the control plane, not the internal domain store |
| Hardware-backed trust only | Protects keys, not monotonic state by itself | Strong signing isolation | Hardware/service dependent | Strong key protection; still needs durable counter/registry | Combine with a durable control-plane record |

Recommendation: an independently administered control-plane provider backed by
a transactional durable record, optionally using hardware-backed signing. It
must bind deployment identity, authority epoch, storage generation, database
identity, predecessor digest and operation ID; authenticate reads; serialize
compare-and-advance; acknowledge durable commitment; and support separately
authorized recovery re-anchoring.

No provider is selected here. A provider cannot prevent privileged rollback if
the same administrator controls application hosts, registry history, all keys
and backups. Administrative separation is part of the trust model.

## Cross-platform key custody

Use an external secrets/KMS service where available, authenticated by per-node
workload identity. Linux protected files and Windows DPAPI/certificate stores
may bootstrap identity or support constrained deployments, but replicated
long-lived shared secrets increase revocation and audit risk.

Separate keys and permissions for authority verification/signing, registry
authentication, journal authentication, format-6 encryption/authentication,
maintenance evidence, operator approval and SQL Server credential envelopes.
Application nodes receive only the minimum verification or short-lived use
capability. Authority signing, recovery, re-anchor and backup decryption remain
operator/control-plane permissions. SQL Server plaintext credentials are never
stored by application nodes beyond the minimum connection lifetime.

Provisioning records owner, purpose, key ID/version and allowed identities.
Rotation supports overlapping verification but one active writer version.
Revocation propagates to every node and blocks stale versions. Encrypted escrow
requires quorum-controlled recovery and regular restore drills. Every use,
denial, rotation and recovery is audited without secret material.

## Distributed maintenance protocol

1. An explicitly authorized operator acquires expiring maintenance ownership
   from the independent control plane.
2. The load balancer and every node block new internal-state writes.
3. Each Linux and Windows node drains in-flight web/Admin/API requests.
4. SQL Parser, CLI, scheduled and backup writers stop and acknowledge the
   maintenance ID and authority epoch.
5. The storage service stops mutation admission, completes/rolls back active
   transactions and acknowledges generation plus owner fencing token.
6. The coordinator verifies all expected node identities; absence is failure,
   not success.
7. Stale workers are fenced by epoch even if process shutdown evidence was
   incomplete.
8. Signed evidence is committed externally with expiry and operator identity.

A declaration or process list alone is insufficient. If one node is
unreachable, maintenance cannot authorize activation. Normal traffic may remain
available only for operations explicitly proven safe and non-authoritative.

## Distributed activation protocol

The conceptual order is:

1. Acquire authenticated distributed maintenance ownership.
2. Block write admission at load balancer and nodes.
3. Drain all writer classes and collect node acknowledgments.
4. Fence the current storage owner externally.
5. Verify final source and migration snapshot.
6. Validate SQLite, all domains, identity, schema and generation.
7. Validate migration attestation and operator approval.
8. Commit activation intent to the external journal.
9. Transition SQLite lifecycle on the sole owner.
10. Publish the successor authority record.
11. Compare-and-advance the external generation registry.
12. Commit the activation journal.
13. Distribute and authenticate the new epoch to every node.
14. Start workers cleanly; old epochs remain rejected.
15. Validate storage service and cluster readiness.
16. Resume traffic only after all mandatory nodes acknowledge the new epoch.

An unreachable or incompatible-version node is removed from service and must
later perform a clean epoch-aware start; it cannot acknowledge activation or
continue from cached state. No application node can activate SQLite.

## Backup and disaster recovery

The fenced storage owner creates format-6 snapshots through SQLite's online
backup API, binds the manifest to authority, registry and journal state, and
publishes an encrypted authenticated archive. Archives move to access-separated
off-host immutable retention with inventory, retention and deletion audit.
Backup failure does not change authority, but it affects readiness according to
owner-defined recovery objectives.

Recovery stages and verifies a candidate at a new path. It reconciles external
generation, obtains expiring recovery approval, publishes a distinct authority
epoch, fences the failed owner, installs a replacement owner, commits the
recovery journal, synchronizes every node and only then resumes traffic. An
older generation cannot silently replace the trusted floor.

RPO and RTO are deployment-owner inputs. No guarantee is inferred from test
duration or backup frequency. Promotion, scheduling and production retention
remain unimplemented.

## Failure-mode matrix

| Scenario | Availability and write policy | Consistency/recovery owner | Classification and action |
|---|---|---|---|
| Linux application node fails | Other qualified nodes serve; failed node accepts nothing | Cluster coordinator | Degraded; replace and require current epoch before admission |
| Windows application node fails | Same as Linux node failure | Cluster coordinator | Degraded; clean FastCGI/pool restart and epoch validation |
| Storage service crashes, host intact | Reads/writes unavailable until same owner safely restarts and validates lease | Storage operator | Unavailable; fail closed and reconcile idempotency outcomes |
| Storage-owner host fails | Internal authoritative operations unavailable | Recovery operator | Blocked; fence old owner, restore/stage replacement, new epoch |
| Network partition | Partition without owner quorum/lease rejects writes | Control plane | Fenced/unavailable; never prefer availability over ambiguity |
| Load balancer fails | Direct service access prohibited; availability follows LB design | Network operator | Infrastructure unavailable; restore qualified LB |
| External registry unavailable | Existing bounded reads may continue only by approved policy; mutations stop | Trust-provider operator | Blocked for writes/activation/recovery |
| Authority key unavailable | Verification may continue with public/verification material; publication stops | Key custodian | Blocked for activation/recovery |
| Backup destination unavailable | Runtime may continue; backup publication fails | Backup operator | Degraded; alert against owner RPO |
| Split-brain owners | Both must reject or be isolated; no writes accepted | Recovery/operator quorum | Critical blocked; reconcile external lease/generation and issue new epoch |
| Stale worker reconnects | Rejected before domain access | Node supervisor | Blocked node; clean restart with current epoch |
| Concurrent deployment | Incompatible writers rejected; compatible rollout follows version policy | Release coordinator | Conflict or degraded; one activation version only |
| Interrupted activation | Traffic stays blocked; inspect durable SQLite/authority/registry/journal boundaries | Activation operator | Recovery classification from existing inspector; never JSON fallback |
| Corrupt SQLite | Owner readiness fails and writes stop | Recovery operator | Blocked; stage verified backup and authorized new epoch |
| Older SQLite restore | Candidate rejected below external generation floor | Recovery operator | Stale restore blocked unless explicit re-anchor policy permits it |
| Key revocation during operation | New use fails; ambiguous operation reconciled by durable records | Key custodian/operator | Blocked until approved successor version |
| One node runs old protocol | Node receives no write admission | Release coordinator | Unsupported version; remove or upgrade |

## Security boundaries and trade-offs

The public load balancer never authenticates storage ownership. The internal
service is private and mutually authenticated. The external trust provider and
key custodian are independent of application/storage hosts. Backup storage is
separate again. SQL Server remains the business database and is not part of
SQLite transactions or authority.

The design centralizes sensitive state and key use, improves auditability and
allows heterogeneous application nodes. It also adds a network hop to login,
authorization misses and mutations; creates a service that must be operated;
serializes SQLite writes; and cannot provide write availability during owner
failure or ambiguous partitions. Read caching reduces latency only when bound
to a short expiry, domain revision and current authority epoch.

## Implemented versus proposed

Implemented in Phase 9:

- this architecture and compatibility analysis;
- secret-free `ClusterNodeEvidence`, `StorageOwnerEvidence` and a read-only
  `MultiServerTopologyQualifier`;
- synthetic checks for conflicting owners, stale epochs, invalid identities,
  missing maintenance acknowledgments, missing fencing, unsupported arbitrary
  SQL proxying and incompatible protocol versions.

Proposed, not implemented:

- internal network service or client;
- remote repositories or protocol schemas;
- service discovery, mTLS provisioning or load-balancer integration;
- external lease/fencing provider;
- distributed maintenance/activation coordinator;
- production backup scheduling, promotion or owner failover;
- production startup/routing/factory integration.

## Owner decisions

Owners must approve: SQLite-only versus a client/server internal database;
storage-service hosting platform and availability target; external control-plane
provider and quorum; service identity and PKI; key/secrets provider; supported
protocol/version policy; cache and fail-closed policy per domain; node inventory
and maintenance quorum; owner lease duration; filesystem and platform matrix;
backup RPO/RTO, retention and immutability; recovery approval roles; and whether
the database-registry service may decrypt credentials or issue short-lived
connection capabilities.

## Implementation roadmap

Recommended Phase 3.7B-10 scope is an **inactive protocol specification and
in-memory conformance harness**:

1. Replace callable/document mutation shapes with typed commands and revisions.
2. Define versioned request, response, stable error and idempotency contracts.
3. Define explicit composite commands for cross-domain invariants.
4. Build an in-memory fake transport/client and contract tests only.
5. Model owner lease/epoch rejection through a fake external provider.
6. Measure representative call counts and cache correctness without opening a
   port or changing production composition.

Later owner-approved phases may implement a loopback-only prototype, followed
by Linux and real Windows qualification. Production routing and activation must
remain separate release gates.

Phase 3.7B-10 implements the first roadmap step as an isolated in-process
protocol and conformance harness. It still creates no network service or
production repository. See
[`Internal-Storage-Distributed-Protocol.md`](Internal-Storage-Distributed-Protocol.md).

The next synthetic durability proof, including codec bounds, atomic
idempotency, restart recovery and multi-process WAL serialization, is documented
in [`Internal-Storage-Durable-Protocol.md`](Internal-Storage-Durable-Protocol.md).
