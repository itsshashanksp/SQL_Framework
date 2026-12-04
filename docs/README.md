# Framework documentation

Every document here describes the current release unless stated otherwise.
Planned work appears only in the [Roadmap](Roadmap.md); release history is in
the [changelog](../CHANGELOG.md). Start with the repository
[README](../README.md) for an overview.

## Using the API

| Document | Covers |
|---|---|
| [HTTP API](API.md) | Endpoint, transport, request flow, and the Universal JSON Contract |
| [Action reference](Action-Reference.md) | Every public data action with examples |
| [JSON request reference](JSON-Request-Reference.md) | Exact accepted fields and shapes |
| [Response reference](Response-Reference.md) | Success and write envelopes, per-action messages |
| [Errors and validation](Errors-and-Validation.md) | Error envelope, every error code, failure handling |
| [Frontend integration](Frontend-Integration.md) | Turning UI state into requests |
| [Capability matrix](Capability-Matrix.md) | What each mode supports, side by side |
| [Limitations](Limitations.md) | Intentional boundaries and known gaps |

## Query modes

| Document | Covers |
|---|---|
| [JSON Query Mode](Query-Mode.md) | Client-composed SELECT, joins, CTEs, windows, set operations |
| [Query functions](Query-Functions.md) | The complete function allowlist |
| [Filtering, sorting, and pagination](Filtering-Sorting-Pagination.md) | Operators, sort rules, and paging across modes |
| [Query examples](Query-Examples.md) | Worked requests |
| [Metadata and routines](Metadata-and-Routines.md) | Metadata actions and routine calls |
| [SQL Resource Mode](SQL-Resource-Mode.md) | Executing server-owned SQL files by ID |
| [SQL Resource authoring](SQL-Resource-Authoring.md) | Adding and reviewing SQL Resource files |
| [Example library](Example-Library.md) | Tracked examples, local runtime SQL, activation, and validation |
| [Write API](Write-API.md) | INSERT, UPDATE, DELETE, and UPSERT on any user table |
| [SQL Parser](SQL-Parser-Generator.md) | Converting SQL into request JSON |

## Operating the backend

| Document | Covers |
|---|---|
| [Architecture](Architecture.md) | Components, request flow, and process model |
| [Local development](Local-Development.md) | Launchers, bundled runtimes, local troubleshooting |
| [Production security and deployment](Production-Security-and-Deployment.md) | Production hosting for IIS and Nginx, permissions, secrets, operator checklists |
| [Windows Server IIS deployment](Windows-IIS-Deployment.md) | Step-by-step Windows installation |
| [Database configuration](Database-Configuration.md) | The database registry, encryption, ODBC, key rotation |
| [Upgrading to V3](Upgrading-to-V3.md) | V2 → V3 migration, compatibility changes, verification, rollback |
| [Admin Console](Admin-Console.md) | Pages, availability controls, every Admin API action |
| [Authentication and authorization](Authentication-and-Authorization.md) | Modes, sessions, API keys, roles, user management |
| [Access scopes](Access-Scopes.md) | Per-role database, table, column, SQL Resource, filter, and metadata limits; rollout; least privilege |
| [Runtime and performance controls](Runtime-and-Performance-Controls.md) | Timeouts, rate limits, sessions, request and page limits |
| [Internal SQLite storage foundation](Internal-SQLite-Storage.md) | Inactive connection, transaction, schema migration, validation, secure initialization, runtime composition, and read-only inspection |
| [Internal storage interfaces](Storage-Interfaces.md) | Domain repository contracts, JSON mappings, and future transaction boundaries |
| [Internal SQLite cutover design](Internal-SQLite-Cutover-Design.md) | Cutover analysis, offline migration constraints, authority protocol, crash recovery, and replay limitations |
| [Internal SQLite-only blocker resolution](Internal-SQLite-Only-Blocker-Resolution.md) | Final SQLite-only authority decision, migration consistency, recovery, implementation roadmap, and explicit fresh-install status |
| [Internal SQLite activation safety design](Internal-SQLite-Activation-Safety-Design.md) | Production trust model plus inactive safety foundation and isolated synthetic activation/recovery demonstration |
| [Internal SQLite production qualification](Internal-SQLite-Production-Qualification.md) | Inactive trust-provider, key-custody, worker-drain, filesystem, backup, and recovery evidence contracts |
| [Internal SQLite multi-server architecture](Internal-SQLite-Multi-Server-Architecture.md) | Mixed Linux/Windows topology decision, single-owner service boundary, domain compatibility, fencing, maintenance, activation, and disaster recovery design |
| [Distributed internal storage protocol](Internal-Storage-Distributed-Protocol.md) | Inactive versioned eight-domain protocol, in-memory transport, fencing, idempotency, concurrency, authorization, and cache conformance harness |
| [Durable distributed storage protocol](Internal-Storage-Durable-Protocol.md) | Canonical bounded codec, response contracts, temporary SQLite dispatcher, atomic idempotency, crash/restart, multi-process, audit, and workload-identity tests |
| [Repository-backed distributed storage protocol](Internal-Storage-Repository-Protocol-Integration.md) | Inactive mapping from all 26 protocol commands to the actual eight SQLite repositories, atomic composites, schema-v6 generation, revisions, idempotency, and explicit compatibility limits |
| [Credential security and trust boundaries](Internal-Storage-Credential-Trust-Boundaries.md) | Synthetic recipient-bound credential ingress, one-time API-key delivery, scoped capabilities, workload identity, fencing requirements, and production blockers |
| [Production trust-provider contracts](Internal-Storage-Production-Trust-Providers.md) | External authority, pre-COMMIT guard limits, verified workload identity, durable capabilities, delivery authorization, expiration proposal, and host qualification blockers |
| [Infrastructure fencing qualification](Internal-Storage-Infrastructure-Fencing-Qualification.md) | WSL2 process-fencing evidence, open-handle and pre-COMMIT race analysis, selected combined production profile, and explicit infrastructure blockers |
| [Internal storage architecture decision](Internal-Storage-Architecture-Decision.md) | SQLite owner, PostgreSQL, and deployment-profile comparison; weighted decision; owner decisions; migration and production blockers |
| [Standalone SQLite readiness](Internal-Storage-Standalone-SQLite-Readiness.md) | Approved single-server target, eight-domain matrix, schema 7/API-key expiration, initialization, migration, composition, concurrency, security, backup, platform and activation gates |
| [Standalone SQLite runtime integration](Internal-Storage-Standalone-Runtime-Integration.md) | Production consumer inventory, dependency graph, inactive real-service composition, JSON coupling, maintenance/drain evidence, host adapters and read-only preflight |
| [Standalone operations integration](Internal-Storage-Standalone-Operations-Integration.md) | Backend-aware health/backup, full AdminService candidate, setup recovery, maintenance-controller contract and native qualification plans |
| [Native host maintenance and qualification](Internal-Storage-Native-Host-Qualification.md) | Inactive IIS/PHP-FPM adapters, durable writer barrier, trusted evidence, qualification matrices, key custody, monitoring and recovery runbooks |
| [Native executor integration](Internal-Storage-Native-Executor-Integration.md) | Authenticated executor protocol, replay protection, platform clients, writer coverage audit, independent release gates, key and monitoring contracts |
| [Writer admission and native IPC](Internal-Storage-Writer-Admission-And-Native-IPC.md) | Central SQLite mutation admission, setup ownership, mutation inventory, Unix socket transport, Windows pipe boundary, failure injection, and native qualification blockers |
| [Native platform qualification](Internal-Storage-Native-Platform-Qualification.md) | Windows server specification, Linux local-agent boundary, writer inventory, platform matrices, evidence classification, release gates, and operational blockers |
| [Dual-platform native qualification](Internal-Storage-Dual-Platform-Native-Qualification.md) | Authenticated native evidence, host procedures, Windows server blocker, operational audits, runbooks, independent gates, and blocker register |
| [Phase 3.7B-25A finalization](Internal-Storage-Phase-3.7B-25A-Finalization.md) | Source/security audit findings, WSL2 hardening, Windows helper specification, consolidated blockers, and native 25B handoff |
| [Native Linux fencing plan](Internal-Storage-Native-Linux-Fencing-Plan.md) | Ubuntu combined-fencing profile, supervisor/authority/storage ordering, execution gates, evidence, cleanup, and blocked status |
| [Monitoring and health](Monitoring-and-Health.md) | Liveness, readiness, detailed health |
| [Logging](Logging.md) | Operational and audit logs |
| [Backup and recovery](Backup-and-Recovery.md) | Application configuration backups plus isolated active SQLite format-6 and staged-recovery contracts |

## Security

| Document | Covers |
|---|---|
| [Security model](security/Security-Model.md) | Current trust boundaries, controls, and accepted risks |
| [Security verification](security/Security-Verification.md) | Verification history, findings register, deferred work |
| [Penetration-test preparation](security/Penetration-Test-Preparation.md) | Handoff for the outstanding external penetration test |

## Maintaining the repository

| Document | Covers |
|---|---|
| [AI development guide](AI-Development-Guide.md) | Repository boundaries and invariants for maintainers and coding agents |
| [Testing](Testing.md) | Running the suite, coverage, static checks, deployment validation |
| [Contributing](../CONTRIBUTING.md) | Change expectations and pull requests |
| [Roadmap](Roadmap.md) | Current, upcoming, and deferred work |
| [Documentation audit inventory](DOCUMENTATION-AUDIT.md) | DOCS-0020 review scope, ownership, and consolidation decisions |

## Terminology

- **Universal JSON Contract:** the shared request dispatch (`action`) and
  response envelope.
- **JSON Query Mode:** the backend builds a validated SELECT from
  client-supplied structure.
- **SQL Resource Mode:** the client runs a server-owned, read-only SQL file by
  ID, optionally with validated `execution` metadata.
- **Execution metadata:** the request's declaration of approved SQL Resource
  output columns, filter mappings, and default sort; never arbitrary SQL.
- **Write API:** single-object INSERT, UPDATE, DELETE, or UPSERT on a table
  named in the request.
- **Principal:** the authenticated caller (session user, API key, legacy key, or
  anonymous), whose role permissions decide every authorization.
- **Runtime configuration directory:** the directory named by
  `GENERIC_RUNTIME_CONFIG_DIR` holding users, roles, API keys, Admin settings,
  and availability state.
