# Durable distributed internal storage protocol foundation

## Status and isolation

Phase 3.7B-11 extends the Phase 10 in-memory protocol with canonical bounded
JSON and a temporary SQLite-backed dispatcher. It validates durability and
concurrency assumptions for the proposed single-owner service without creating
a network service or changing production composition.

The dispatcher is a synthetic conformance component. It is not referenced by
API, Admin, SQL Parser, startup, `StorageRepositoryFactory`, backup scheduling
or application database drivers. It creates databases only at explicit paths
beneath the system temporary directory. JSON remains authoritative and SQLite
activation remains disabled.

## Canonical JSON specification

`CanonicalJsonCodec` uses a dedicated recursive parser rather than relying on
`json_decode()` for structural validation. This permits duplicate object keys
to fail before decoding could overwrite one value with another.

Default synthetic limits are:

| Limit | Default |
|---|---:|
| Request bytes | 65,536 |
| Response bytes | 65,536 |
| Nesting depth | 16 |
| String/key bytes | 4,096 |
| Items per object/array | 256 |

The decoder requires valid UTF-8, JSON objects for envelopes, unique object
keys, bounded integers representable by PHP, and exact request fields. Floats,
exponents, executable/PHP objects, resources and unsupported value types are
rejected. Syntax, Unicode, depth, collection, string and message-size failures
have stable classifications.

The encoder recursively validates the same constraints, sorts object keys
lexicographically, preserves array order, and emits unescaped UTF-8/slashes.
Canonical request digests therefore do not depend on PHP insertion order.

Production work still needs streaming/bounded transport framing, content type,
request deadlines, decompression prohibition, total parser work limits and
independent interoperability vectors.

## Response validation

`ProtocolResponseValidator` validates the exact common envelope:

- request ID;
- success/error state;
- result object;
- authority epoch;
- storage generation;
- resource revision;
- stable error code;
- retryability; and
- ambiguous-outcome flag.

Successful responses require a revision and cannot carry an error or retry
classification. Error responses require an empty result and stable error code.
Ambiguous outcomes must be retryable and reconciled before retry.

All 26 catalog operations have a response contract. Identity/status receipts,
runtime results, connection-capability metadata and composite receipts have
explicit required/optional fields and types. Read snapshots whose current
domain contract is inherently keyed (`authorization`, Admin configuration,
registry and aggregate availability) remain bounded safe objects rather than
arbitrary mutation documents. Sensitive key names are rejected recursively.

## Durable synthetic schema

The synthetic schema is separate from schema-v6 internal storage. It has one
explicit checksummed migration and these concepts:

| Table | Purpose |
|---|---|
| `protocol_schema_migrations` | Protocol schema version and migration checksum |
| `storage_metadata` | Shared global generation used by `SqliteTransactionManager` |
| `protocol_metadata` | Deployment, owner, epoch, fencing digest and synthetic lease/trust state |
| `protocol_resource_revisions` | Per-domain optimistic revision |
| `protocol_state` | Synthetic domain state documents |
| `protocol_idempotency` | Node/key digest, operation and redacted committed result metadata |
| `protocol_audit` | Secret-free request/outcome metadata |

SQLite uses WAL, `synchronous=FULL`, foreign keys and a 5000 ms busy timeout.
Schema version and migration checksum are validated on every open, followed by
`PRAGMA quick_check`. Incompatible or corrupt databases fail closed.

The local `protocol_metadata.fencing_token_digest` is only a validation mirror.
It is not independent fencing. The external provider remains authoritative.

### Future schema-v6 integration

The test schema deliberately contains a minimal `storage_metadata` row because
the existing `SqliteTransactionManager` advances that canonical generation.
A production implementation must add protocol tables through the existing
schema-v6 migration chain and use the existing storage metadata table; it must
not create a second generation counter. Domain state would use the existing
normalized repositories rather than `protocol_state` JSON documents.

No production or shadow schema was modified in Phase 11.

## Dispatcher and shared domain semantics

`ProtocolDomainStateMachine` holds the synthetic typed semantics shared by the
Phase 10 in-memory owner and Phase 11 durable dispatcher. This avoids separate
behavior for the 26-operation catalog. It supports the three composite commands
defined in Phase 10.

`DurableProtocolDispatcher` performs, in order:

1. Catalog and payload validation.
2. Protocol-version validation.
3. Synthetic workload authorization.
4. External synthetic fencing validation.
5. Durable authority-mirror validation.
6. Idempotency lookup.
7. Generation/revision precondition validation.
8. Shared typed domain execution.
9. Prepared state/revision writes.
10. Redacted idempotency and audit insertion.
11. One transaction-manager generation advancement.
12. Commit and response validation.

It exposes no SQL or generic storage operation. Statements use prepared
parameters for externally derived values.

## Transaction and generation model

Mutations use `SqliteTransactionManager::immediate()`. The dispatcher calls
`markMutation()` only after domain state, every affected revision, idempotency
result and success audit row have been prepared successfully. The manager then
advances the global storage generation exactly once and commits.

An identical durable idempotency replay returns without calling
`markMutation()`, so it does not advance generation. Reads and rejected or
rolled-back mutations also do not advance it. Composite operations update all
affected domain documents/revisions within the same transaction and still
advance generation once.

External control-plane changes, SQL Server and process control remain outside
this transaction boundary.

## Durable idempotency lifecycle

The ledger key is authenticated node identity plus idempotency key. It stores:

- canonical request digest;
- operation identity;
- redacted result JSON;
- authority epoch;
- resulting storage generation;
- resulting resource revision; and
- commit timestamp.

It never stores the raw request, password/API-key hashes, credential envelopes,
keys, fencing tokens or plaintext credentials.

Initial mutation and ledger insert commit atomically. Identical retries return
the recorded result. Conflicting digests fail. A response lost after commit is
reconciled from the ledger after process/database reopen. The reconciliation
response uses a new deterministic reconciliation request identity.

A future service must define retention, capacity, authenticated pruning,
backup/restore behavior, key scope and safe result references for any operation
whose result cannot be durably replayed even after redaction.

## Authority and fencing

Two layers are tested:

1. `SyntheticFencingProvider`, representing the independent control plane.
2. `protocol_metadata`, a local digest/binding mirror used to detect mismatch.

Both validate deployment, owner, authority epoch, fencing token, lease state,
trust availability and conflicting-owner state. Owner replacement requires a
strictly higher epoch and new token. After replacement, old requests fail even
if the former process resumes.

Storing owner or fencing data in SQLite cannot fence a process that can roll
back or replace that same database. Real fencing must remain external and must
stop or reject stale owner writes independently.

## Crash and restart behavior

Deterministic fault injection covers:

- before transaction start;
- after idempotency lookup;
- during domain mutation;
- before generation advancement;
- before commit;
- after commit before response;
- during reconciliation; and
- during owner replacement.

All pre-commit faults roll back domain state, revisions, audit success,
idempotency and generation. Post-commit response loss retains the mutation and
is recoverable after a fresh PDO connection/dispatcher. Owner-replacement
interruption demonstrates why external/local authority reconciliation is
required.

Separate PHP processes issue one identical mutation against WAL. SQLite
serializes the writers; one commits and the other reads the durable idempotency
result. The global generation advances once.

This test does not simulate host power loss or independent network partitions.

## Audit metadata

The durable audit table records only:

- request and correlation IDs;
- domain operation;
- node and deployment identities;
- authority epoch;
- storage generation;
- result classification; and
- database timestamp.

No payload or result is stored. Tests scan audit output for secret-related
fields. Local audit rows are not independently tamper-resistant. Production
requires append-only export to a separately administered audit system,
retention and destruction policy, clock policy, integrity protection and
monitoring for export failure.

## Workload identity contracts

`WorkloadIdentityMapper` maps a future certificate fingerprint to deployment
and node identities, allowed roles, validity period, revocation state and
supported protocol range. The synthetic mapper rejects expired, revoked or
version-incompatible credentials.

It does not parse certificates, provision PKI, open TLS, perform revocation
network checks or establish trust roots. Those are future adapter concerns.

## Synthetic performance measurements

The test executes a bounded batch containing authentication/authorization-style
reads, Admin configuration reads/mutations, registry-capable state and duplicate
reconciliation paths. It reports:

- total operations and elapsed time;
- derived operations per second;
- PHP peak allocated memory;
- database and current WAL bytes; and
- representative canonical request bytes.

One WSL2/PHP 8.4 run observed 120 mixed operations in approximately 508 ms,
about 236 operations/second, 2 MiB PHP peak allocation, a 110,592-byte database,
a 1,503,832-byte WAL at observation time and a 658-byte request. Values vary
between runs and include test construction/audit overhead. They are neither
production throughput nor capacity, RPO or RTO guarantees.

Production qualification requires realistic data volume, independent clients,
latency percentiles, sustained contention, checkpoint policy, disk-full and
power-loss tests on each supported filesystem/platform.

## Security and compatibility results

Synthetic tests reject malformed/duplicate/oversized/deep/invalid-UTF-8 JSON,
unsupported numeric forms, unknown operations, unsupported versions, malformed
responses, unauthorized nodes, stale fencing, missing authority, conflicting
idempotency, leaked sensitive result keys, constraint violations, corruption
and incompatible protocol schema.

Protocol schema versioning is distinct from operation and envelope versions.
All must be compatible before readiness. Migration checksum changes require a
new ordered migration rather than editing version 1.

## Remaining production gaps

- Real transport framing and mTLS/workload identity.
- Independent external lease/fencing provider.
- Integration with normalized schema-v6 repositories.
- Durable idempotency retention and backup policy.
- Independently protected audit export.
- Multi-process authorization/key provider.
- Credential-delivery boundary.
- Rate limiting, deadlines and backpressure.
- Online migration/rolling compatibility policy.
- Linux and real Windows/IIS qualification.
- Host crash, power-loss, disk-full and partition testing.
- Operational monitoring, deployment and recovery procedures.

Nothing in this phase authorizes production activation or startup integration.
