# Internal storage architecture decision

## Decision status

The project owner subsequently approved **single-server SQLite internal
storage as the current implementation target**. Multi-server shared internal
storage is a future roadmap item. The comparison below is retained as the
decision record; its multi-server options are inactive research, not current
implementation requirements.

For the current target:

- one authoritative application server may run many concurrent PHP workers;
- SQLite stores framework-owned internal operational state;
- SQL Server continues to store business/application data; and
- JSON remains operational until a separately approved activation phase.

The earlier comparison concluded:

- SQLite remains the preferred embedded store for a standalone installation.
- PostgreSQL is the preferred internal-state store for a multi-server
  installation.
- A centralized SQLite storage-owner service remains only a constrained option
  after separate infrastructure-fencing qualification.

No PostgreSQL backend, production routing, or SQLite activation is implemented
or authorized by this decision. See the
[standalone readiness assessment](Internal-Storage-Standalone-SQLite-Readiness.md).

## Requirements inventory

The eight internal domains are installation, users, API keys, authorization,
Admin configuration, database registry, database availability, and application
runtime. They hold control-plane state rather than business reporting data.

The versioned protocol exposes 26 typed operations. Mutations require atomic
transactions, one global storage generation, resource revisions, durable
idempotency, composite rollback, audit consistency, and explicit authority.

| Requirement | Available evidence | Decision status |
|---|---|---|
| Data volume and growth | The control-plane model is known; production row counts, retention and growth are not | **OWNER DECISION REQUIRED** |
| Write frequency | Read/write operations are known; production rate and bursts are not | **OWNER DECISION REQUIRED** |
| Application-node count | Multi-server support is a requirement; minimum and maximum are unknown | **OWNER DECISION REQUIRED** |
| Concurrent requests | Multi-process tests exist; production concurrency and latency objectives are unknown | **OWNER DECISION REQUIRED** |
| Availability | No approved uptime, failover or degraded-mode objective | **OWNER DECISION REQUIRED** |
| RPO/RTO | SQLite backup/recovery contracts exist; numeric objectives are absent | **OWNER DECISION REQUIRED** |
| Backup | Authenticated encrypted SQLite backup and staged recovery are inactive | Provider, retention, immutability and schedule required |
| Secrets | Encryption, capability and delivery contracts exist | Real PKI, provider, custody and rotation required |
| Linux | Linux/WSL synthetic evidence exists | Native Ubuntu qualification required |
| Windows | IIS/FastCGI is a product concern | Real Windows qualification required |
| Deployment complexity | Standalone simplicity and multi-server operation both matter | Product-profile policy required |
| Maintenance | One-versus-two-backend trade-off is architectural judgment | Long-term support decision required |
| Operational cost | No provider pricing or staffing data supplied | **OWNER DECISION REQUIRED** |

No numeric throughput, data-size, availability, RPO, RTO or cost assumption is
invented for this decision.

## Model A — centralized SQLite storage owner

One authenticated owner service exclusively accesses a local SQLite database.
Linux and Windows application nodes call typed operations and never open the
file directly.

Advantages are reuse of the eight SQLite repositories, strong local
transactions, a small embedded footprint, and no database-server dependency.
The existing protocol already supports authorization, idempotency, revisions,
generation, and atomic composites.

The operational cost is a custom stateful service and control plane: transport,
discovery, monitoring, workload identity, external authority, complete writer
drain, split-brain prevention, storage fencing, volume failover, credential
delivery, and recovery ordering. The owner is a write-availability bottleneck
until a replacement can be safely fenced and admitted. Phase 3.7B-15 proved
that an application pre-COMMIT check alone does not prevent stale commits.

This model is viable only for bounded control-state workloads when one owner is
acceptable and infrastructure can prove process-tree and storage exclusion.
SQLite must never be shared over SMB, NFS, or another multi-host filesystem.

## Model B — PostgreSQL internal storage

Application nodes access PostgreSQL through an approved internal data-access
layer. PostgreSQL supplies native client/server concurrency and established
transaction, backup, replication and HA mechanisms.

This removes distributed ownership of a SQLite file, but does not remove HA
engineering, TLS, workload authentication, pooling, credentials, migrations,
backup validation, monitoring, split-brain-safe cluster management, or disaster
recovery. Outages must fail closed without falling back to stale JSON/SQLite.

The current SQLite schema and repositories are not a PostgreSQL implementation.
This model requires new reviewed adapters, migrations, conformance evidence and
offline migration tooling.

## Model C — deployment-profile storage

- SQLite serves standalone installations.
- PostgreSQL serves multi-server installations.

This preserves simple standalone deployment while using a client/server store
for clustered concurrency and availability. It avoids building a custom
SQLite ownership control plane as the normal multi-server solution.

Its cost is permanent parity work: two schema/migration families, transaction
conformance, backup formats, recovery procedures, upgrades, tests and support.
The profile must be selected explicitly at installation and remain immutable
without a verified offline migration. It must never be request-selectable or
silently fall back.

## Weighted decision matrix

Scores are architectural judgments from 1 (poor) to 5 (strong), not benchmark
results. The matrix covers both standalone and multi-server product profiles.
Weights emphasize correctness and availability because the store controls
authentication, authorization, registry, and runtime state.

| Criterion | Weight | A: SQLite owner | B: PostgreSQL | C: profiles |
|---|---:|---:|---:|---:|
| Data consistency | 16 | 4 | 5 | 5 |
| Availability | 14 | 2 | 5 | 5 |
| Recovery complexity | 10 | 3 | 4 | 3 |
| Security | 10 | 3 | 4 | 4 |
| Cross-platform compatibility | 8 | 4 | 5 | 5 |
| Operational cost | 8 | 3 | 2 | 4 |
| Development complexity | 8 | 4 | 2 | 2 |
| Maintainability | 8 | 3 | 3 | 2 |
| Deployment simplicity | 7 | 3 | 2 | 5 |
| Scalability | 7 | 2 | 5 | 5 |
| Commercial supportability | 4 | 2 | 5 | 5 |
| **Weighted total / 500** | **100** | **307** | **395** | **414** |
| **Normalized / 100** |  | **61.4** | **79.0** | **82.8** |

Consistency and availability receive the largest weights because corruption or
unavailability affects all identities and policy. Recovery and security follow
because authority, secrets and rollback protection are mandatory. Platform,
cost, implementation and maintenance represent product burden. Deployment,
scale and support distinguish embedded and clustered use.

Model C wins only if standalone and multi-server deployments are both product
requirements. If every supported deployment will have managed database
infrastructure, Model B should be reconsidered. If multi-server availability is
not required, Model A may remain appropriate after fencing qualification.

## Current canonical architecture

The approved implementation target is **single-server internal SQLite**. One
application server may run multiple process-scoped API, Admin, SQL Parser, CLI,
scheduler, backup and background workers. Each runtime writer receives its own
trusted writer-class composition and process-local SQLite connection. SQL
Server remains the application/business database.

JSON remains authoritative until a separately approved controlled activation.
SQLite activation is disabled, no production entry point selects SQLite, and
no automatic migration, dual-write or fallback is authorized.

## Future research, not an approved target

Model C, PostgreSQL-backed internal storage, distributed coordination and
multi-server profiles are retained as research for a possible later product
decision. They are not prerequisites for single-server SQLite qualification,
are not production dependencies, and are not authorized for implementation or
activation by this decision. Centralized multi-server SQLite is likewise not
an approved default deployment model.

## Security and recovery implications

Every model requires workload identity, least privilege, revocation, audit
protection, encryption, rotation, backup key custody, recovery authorization,
rollback detection and fail-closed partition behavior.

Model A additionally requires linearizable authority, admission control,
complete process-tree termination, independently enforced storage exclusion,
and proof that an old owner cannot use an existing handle. Models B/C require
PostgreSQL TLS, approved authentication, pooling, schema ownership, HA policy,
credential rotation, migration serialization and tested restore.

## Migration implications

Any PostgreSQL implementation must preserve the eight contracts, 26 typed
operations, storage identity/generation, revisions, idempotency, composites,
authorization and audit semantics. SQLite DDL cannot be treated mechanically as
PostgreSQL DDL: constraints, timestamps, conflict handling, isolation,
sequences, locking and backup formats require backend-specific review and a
shared conformance suite. No online automatic conversion is approved.

## Owner decisions required

1. Whether standalone and multi-server are both supported products.
2. Maximum nodes, state size, write/read rate and latency objectives.
3. Availability, RPO and RTO targets.
4. Managed versus self-hosted PostgreSQL and supported versions/platforms.
5. HA topology, pooling, TLS, identity and secrets provider.
6. Backup retention, immutability, key custody and restore drills.
7. Whether constrained centralized SQLite remains supported.
8. Native Linux and Windows qualification scope.
9. Migration compatibility and rollback support window.
10. Staffing, cost and commercial-support expectations.

## Production blockers

Blockers include these owner decisions, no PostgreSQL repository/schema
implementation, no PostgreSQL conformance or migration evidence, unresolved
native-host SQLite fencing, real identity/secrets providers, production backup
and recovery approval, cross-platform qualification, and an activation release
gate.

Phase 3.7B-21 adds an inactive authenticated native-executor protocol and
independent Windows/Linux release gates. The IPC agents are not installed,
native qualification remains blocked, authoritative writer coverage is
incomplete, JSON remains active, and this architecture decision does not
authorize SQLite activation. See
`Internal-Storage-Native-Executor-Integration.md`.
