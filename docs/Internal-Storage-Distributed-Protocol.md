# Distributed internal storage protocol and conformance harness

## Status

Phase 3.7B-10 defines an isolated protocol model for the future single-owner
SQLite service described in
[`Internal-SQLite-Multi-Server-Architecture.md`](Internal-SQLite-Multi-Server-Architecture.md).
It provides PHP value objects, a closed operation catalog, an in-memory owner,
synthetic identities/fencing, an in-process transport and deterministic tests.

It is not a network service, repository backend, production client, durable
idempotency store, process coordinator or activation component. It opens no
port and has no production entry point. JSON remains authoritative,
`StorageRepositoryFactory` remains JSON-only and SQLite activation is disabled.

## Protocol boundary

The protocol exposes typed domain operations, not arbitrary SQL, PDO objects,
PHP closures, file paths, SQLite files, generic documents or key/value writes.
One future storage-owner service validates identity and fencing before executing
one bounded owner-side transaction.

The in-memory harness mirrors these rules but is deliberately incapable of
proving transport security, durability, cross-process concurrency, service
availability or filesystem behavior.

## Request envelope

`DistributedStorageRequest` has an exact field set:

| Field | Meaning |
|---|---|
| `protocolVersion` | Major/minor protocol version |
| `requestId` | Unique 64-hex request identity |
| `deploymentId` | Independently provisioned deployment binding |
| `nodeId` | Authenticated workload identity |
| `storageOwnerId` | Expected current owner identity |
| `authorityEpoch` | Expected monotonic authority epoch |
| `fencingToken` | Opaque current owner-fencing token |
| `domain` / `operation` | Closed catalog selector |
| `payload` | Operation-specific object |
| `expectedRevision` | Optimistic domain revision for a mutation |
| `expectedGeneration` | Expected global storage generation |
| `idempotencyKey` | Required 64-hex mutation key; forbidden on reads |
| `correlationId` | Cross-component diagnostic identity |

Unknown or missing fields, list payloads, malformed identifiers, unknown
domains, unknown operations and operation-schema violations fail before domain
execution. Production serialization must preserve exact integer and object
types and impose bounded message depth and size.

## Response envelope

`DistributedStorageResponse` contains request identity, success state, a
redacted result object, current authority epoch, storage generation, domain
revision, stable error code, retryability and an explicit ambiguous-outcome
flag. Success never contains an error code. Errors contain no exception text,
payload, path, SQL, credential envelope, password/API-key hash or key material.

## Eight-domain operation catalog

All operations are version `1.0`. `runtime` reads are available to any
authenticated application identity; `administrator` mutations require the
administrative workload role; `operator` commands require the isolated
operator role. The operator role implies lower permissions only in the
synthetic harness and must become explicit policy in a production identity
provider.

| Domain | Operation | Role | Kind and input | Result shape |
|---|---|---|---|---|
| Installation | `read` | runtime | Read | Initialization state without secrets |
| Installation | `initialize_with_first_admin` | operator | Composite mutation: installation ID, username, password hash | Initialization/admin receipt |
| Users | `find_enabled` | runtime | Read by username | Redacted user record |
| Users | `find_by_id` | runtime | Read by ID | Redacted user record |
| Users | `create` | administrator | Typed user mutation | User identity/status receipt |
| Users | `set_enabled` | administrator | ID and enabled state | Updated status |
| Users | `replace_password_hash` | runtime | ID, expected hash, new hash | Boolean replacement receipt |
| Users | `disable_with_api_key_revocation` | administrator | Composite by user ID | User/key revocation receipt |
| API keys | `find_by_id` | runtime | Read by ID | Redacted key metadata |
| API keys | `create` | administrator | ID, owner and secret hash | Identity/owner receipt, never hash |
| API keys | `revoke` | administrator | Mutation by ID | Revocation receipt |
| Authorization | `snapshot` | runtime | Read | Roles and assignments at one revision |
| Authorization | `replace` | administrator | Roles and assignments | Update receipt |
| Admin configuration | `read` | runtime | Read | Configuration at one revision |
| Admin configuration | `update` | administrator | Validated typed change object | Updated safe fields |
| Database registry | `read` | runtime | Read | Registry view; production view must remain privilege-filtered |
| Database registry | `connection_capability` | runtime | Logical database ID | Short-lived opaque capability metadata |
| Database registry | `save_server` | administrator | ID/name/enabled/opaque envelope | Save receipt |
| Database registry | `save_database` | administrator | ID/name/server/enabled/opaque catalog envelope | Save receipt |
| Database registry | `set_default` | administrator | Database ID | Default-selection receipt |
| Database registry | `delete_database_with_availability` | administrator | Composite by database ID | Deletion/cleanup receipt |
| Database availability | `status` | runtime | Optional database ID | One/all availability states |
| Database availability | `set` | administrator | Optional ID and boolean | Updated availability |
| Database availability | `forget` | administrator | Database ID | Cleanup receipt |
| Application runtime | `status` | runtime | Service name | Service status |
| Application runtime | `control` | administrator | Service and start/stop/restart command | Updated status |

These operations correspond to the current contract capabilities. The typed
commands intentionally replace local `update(callable)` and whole-document
mutation shapes without changing the existing interfaces.

## Composite transaction model

Three cross-domain commands are modeled:

1. Installation initialization plus first-administrator creation.
2. User disablement plus owned API-key revocation.
3. Database-registry deletion plus availability cleanup.

Each command validates once, executes against one owner snapshot, increments
the global generation once and increments every affected domain revision. A
fault rolls back all affected state, revisions and generation. Multiple client
requests are never presented as one transaction.

A durable implementation must use the shared SQLite transaction manager and
persist both domain changes and the idempotency result in that same commit.
External registry, SQL Server, process control and network activity must remain
outside SQLite transactions and use journaled reconciliation.

## Idempotency and concurrency

Mutation idempotency is scoped to authenticated node identity plus idempotency
key. The canonical digest excludes request/correlation IDs but includes
operation, payload, deployment, owner, epoch, fencing and concurrency
preconditions.

- First successful execution stores the result with the mutation.
- An identical retry returns the stored result without another mutation or
  generation increment.
- Reusing a key with a different digest returns `idempotency_key_conflict`.
- A transport failure before execution is retryable and unambiguous.
- A timeout after commit is `mutation_outcome_unknown`; the client reconciles
  by authenticated idempotency lookup before retrying.

This is not exactly-once delivery. It is at-most-one committed mutation within
the future configured idempotency-retention window, provided mutation and
result are stored atomically. Retention, pruning, capacity and disaster
recovery for durable idempotency records remain production design work.

Every mutation also supplies expected global generation and expected domain
revision. Stale, delayed, reordered and concurrent requests fail with stable
conflicts. An idempotent replay is resolved before current-generation checks so
the original success remains discoverable.

## Authority, ownership and fencing

The synthetic provider binds deployment, owner identity, authority epoch and
opaque fencing token. Mutations and reads fail closed for unavailable trust,
conflicting owners, expired lease, wrong deployment, replaced owner, stale
epoch or stale fencing token.

Owner replacement requires a strictly greater authority epoch and a new
fencing token. An old request cannot regain authority when a paused process
resumes. The fake provider does not implement a lease; it models only the
validation contract required of a future independent provider.

## Authentication and authorization

Synthetic identities carry explicit roles:

- `runtime`: domain reads and narrow authentication-related operations;
- `administrator`: configuration, registry and operational mutations;
- `storage_owner`: future owner-only lifecycle operations; and
- `operator`: isolated initialization, activation and recovery authority.

Unknown identities and insufficient roles are rejected before execution.
Production authentication requires mTLS or equivalent workload identity,
certificate rotation/revocation, deployment binding and policy supplied by an
independently administered identity provider. Source IP and hostname are not
identities.

Activation and recovery are deliberately absent from this catalog. They remain
separate operator workflows with their existing approvals, journal and trust
contracts.

## Cache consistency

`ProtocolRevisionCache` demonstrates metadata required for suitable read-heavy
data: cache key, authority epoch and resource revision. Cached authorization,
Admin configuration, API-key status or registry data is returned only when the
current trusted epoch and revision match. Epoch/revision mismatch evicts it;
trust unavailability fails closed.

A production cache additionally needs expiry, bounded size, authenticated
invalidation, negative-cache restrictions and protection against out-of-order
events. API-key revocation and disabled-user decisions must never remain
authoritative beyond their validated revision. No production cache was added.

## Credential security boundary

Today `DatabaseRegistry` and `SqliteDatabaseRegistry` store bound encrypted
envelopes and use `DatabaseCredentialEncryption` in the application process to
decrypt connection data. SQL Server drivers ultimately require plaintext
connection values in the process establishing the SQL Server connection.

The protocol accepts opaque envelopes for registry mutations and redacts keys
matching password, secret, token, credential, envelope or hash from responses.
Its synthetic `connection_capability` returns only an opaque short-lived
capability identifier; it does not decrypt anything.

A production design must choose one of these explicit boundaries:

1. Storage owner validates/stores envelopes while an approved secrets service
   issues a short-lived credential lease directly to the authorized node; or
2. Storage owner decrypts and transmits the minimum connection values over
   mutually authenticated transport to the requesting workload identity.

The first minimizes storage-service plaintext handling but requires secrets
service integration. The second preserves current driver behavior but makes
the node and transport part of the plaintext boundary. Application nodes need
plaintext only for the actual SQL Server connection lifetime. Protocol logs,
audit events, errors, idempotency metadata and caches must never store it.

No current SQL Server connectivity or credential code was changed.

## Compatibility policy

Versions use `major.minor`:

- Major changes are breaking and rejected.
- A server may accept a higher minor for a read when the exact operation and
  payload remain understood.
- Mutations from an unknown higher minor are rejected before execution.
- Operation schemas are independently versioned in the catalog.
- Exact request envelopes reject unknown fields in version 1.0.
- Additive fields require a negotiated newer minor, not silent acceptance.
- Removed/renamed fields, semantic changes, changed authorization, altered
  idempotency digest or result meaning require a new operation or major.

Future negotiation should exchange supported protocol and operation ranges at
readiness time. During rolling deployment, incompatible nodes receive no write
admission. Activation and recovery require a single approved cluster version.

## Stable error classifications

Important stable errors include schema/payload/version/operation failures,
`operation_unauthorized`, `external_trust_unavailable`,
`conflicting_storage_owners`, `storage_owner_lease_expired`,
`storage_owner_identity_mismatch`, `authority_epoch_stale`,
`fencing_token_stale`, `storage_generation_conflict`,
`resource_revision_conflict`, `idempotency_key_conflict`,
`transaction_rolled_back`, `transport_unavailable` and
`mutation_outcome_unknown`.

Only explicitly transient transport or trust availability errors are marked
retryable. Conflicts, stale authority, authorization and malformed requests are
not automatically retried. Unknown mutation outcome requires reconciliation.

## Conformance harness

`InMemoryStorageOwner`, `InMemoryProtocolTransport` and
`InMemoryProtocolClient` execute in one PHP process. Fault injection covers
pre-execution transport loss, post-commit response loss and composite-operation
failure. State, revisions, audit events, idempotency records and cache entries
exist only in memory for one test process.

The harness opens no TCP/HTTP listener, performs no service discovery, touches
no SQLite or live JSON, and is absent from API/Admin/SQL Parser composition.

## Remaining production requirements

Before a real service can be considered, owners must approve and implement:

- canonical bounded serialization and independent schema validation;
- real mTLS/workload identity and authorization policy;
- independent durable lease, fencing and trust provider;
- SQLite-backed dispatcher with atomic idempotency records;
- durable audit integration and safe retention;
- transport deadlines, rate limits, backpressure and circuit behavior;
- protocol discovery and rolling-upgrade negotiation;
- credential-delivery and secrets-provider boundary;
- Linux and real Windows/IIS service hosting qualification;
- cache invalidation delivery and security-expiry policy;
- backup/recovery of idempotency and protocol metadata;
- penetration, concurrency, crash and partition testing.

Production startup, routing, `StorageRepositoryFactory`, activation, worker
control and application database drivers remain unchanged.

Phase 3.7B-11 adds canonical bounded serialization, operation-specific response
validation and a temporary SQLite-backed durability harness while preserving
the same isolation. See
[`Internal-Storage-Durable-Protocol.md`](Internal-Storage-Durable-Protocol.md).
