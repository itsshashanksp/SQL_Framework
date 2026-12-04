# Repository-backed distributed storage protocol integration

> Historical Phase 3.7B-12 status: the four operations originally classified
> as unsupported are completed by the isolated synthetic trust contracts in
> [Credential security and trust boundaries](Internal-Storage-Credential-Trust-Boundaries.md).

## Status and boundary

Phase 3.7B-12 is an inactive, transport-neutral integration harness. It maps
the version 1 protocol to the existing schema-v6 SQLite repositories. It is not
referenced by production startup, HTTP routing, `StorageRepositoryFactory`, or
application database drivers. JSON remains the operational backend and SQLite
activation remains disabled.

The dispatcher, adapter, and protocol metadata candidate are under
`app/InternalStorage/Protocol/`. Domain data is stored only in the existing
eight repository schemas. The Phase 3.7B-11 `protocol_state` synthetic model is
not created or read by this integration.

## Operation compatibility inventory

| Operation | Existing repository path | Boundary and revision | Security/result behavior |
|---|---|---|---|
| `installation.read` | `InstallationStorage::load` | read; installation singleton | identity and initialized flag only |
| `installation.initialize_with_first_admin` | installation `save` + users `update` | one outer transaction; installation and user resources | password hash accepted locally, never returned or recorded |
| `users.find_enabled` | `findEnabledUser` | read; username resource | redacted user projection |
| `users.find_by_id` | `findUserById` | read; user ID | redacted user projection |
| `users.create` | typed adapter over `update` | one write; user ID | conservative read-only role defaults; hash not returned |
| `users.set_enabled` | typed adapter over `update` | one write; user ID | increments existing `authVersion` |
| `users.replace_password_hash` | `replacePasswordHash` | one write; user ID | only `replaced` is returned |
| `users.disable_with_api_key_revocation` | users `update` + API keys `update` | one outer transaction; user and owned-key resources | no key hashes returned |
| `api_keys.find_by_id` | `findById` | read; key ID | owner ID and revoked state only |
| `api_keys.create` | **unsupported** | repository record needs name, role, fingerprint, lifecycle fields, and one-time-secret semantics absent from v1 command | prevents incomplete records and unsafe secret replay |
| `api_keys.revoke` | typed adapter over `update` | one write; key ID | hash never returned |
| `authorization.snapshot` | `load` | read; authorization singleton | roles and public/legacy assignments |
| `authorization.replace` | `save` | one write; singleton | existing validator remains authoritative |
| `admin_configuration.read` | `load` | read; singleton | validated configuration; no arbitrary file access |
| `admin_configuration.update` | typed merge through `update` | one write; singleton | existing validator rejects unsupported shapes |
| `database_registry.read` | `metadata` | read; registry singleton | never decrypts or returns envelopes |
| `database_registry.connection_capability` | **unsupported** | no short-lived capability issuer exists | direct credential delivery is prohibited |
| `database_registry.save_server` | **unsupported** | protocol supplies an opaque envelope while repository accepts validated plaintext and encrypts it | avoids bypassing bound encryption validation |
| `database_registry.save_database` | **unsupported** | protocol supplies an opaque envelope while repository accepts validated plaintext catalog and encrypts it | avoids bypassing bound encryption validation |
| `database_registry.set_default` | `setDefaultDatabase` | one write; registry singleton | existing reference validation |
| `database_registry.delete_database_with_availability` | registry `deleteDatabase` + availability `forget` | one outer transaction; registry and availability resource | existing default-database protection remains intact |
| `database_availability.status` | `status` | read; database ID | no connectivity probe |
| `database_availability.set` | `setAvailable` | one write; database ID | persisted state only |
| `database_availability.forget` | `forget` | one write; database ID | persisted state only |
| `application_runtime.status` | `status` | read; service | shared persisted enabled state only |
| `application_runtime.control` | `control` | one write; service | changes persisted intent; it is not remote node/process control |

Transported closures are never accepted. Typed commands are translated to
local repository callbacks at the storage owner.

## Transactions, generation, and revisions

One `SqliteTransactionManager` instance is shared by the dispatcher and all
eight repositories. Repository `write()` calls join the outer immediate
transaction. Successful single and composite mutations therefore advance the
existing `storage_metadata.generation` exactly once. Reads, rejections,
rollbacks, and duplicate idempotency replays do not advance it. No second
generation column exists in protocol metadata.

Protocol revisions are narrow per-resource counters because several existing
repositories have no revision field. Keys identify the actual singleton, user,
key, database availability record, or runtime service. Composite commands
advance each affected key atomically. This is intentionally more precise than
the Phase 3.7B-10/11 synthetic domain-wide revision model; clients still must
satisfy the authoritative global generation precondition.

## Inactive protocol metadata migration

`RepositoryProtocolMetadata::install()` explicitly applies candidate version 1
to an isolated, already-active schema-v6 test database. It creates only:

- checksummed candidate migration history;
- a validation mirror of external authority binding;
- resource revisions;
- safe idempotency results; and
- secret-free audit metadata.

It does not change `InternalSchema`, production migration entrypoints, domain
tables, lifecycle state, or generation. Installation is transactional and
repeat verification checks the version/checksum and required tables.

Idempotency keys are scoped by workload node and operation and bound to the
canonical request digest. The domain mutation, revisions, audit record, safe
result, and generation advancement commit together. Records carry a 30-day
retention horizon, but this phase deliberately implements no deletion: expired
keys remain reserved, preventing unsafe re-execution. Operational pruning needs
a durable tombstone/reuse policy before production use.

## Authority and credential boundary

The synthetic external fencing provider is checked before the SQLite write
transaction, followed by durable deployment, database, installation, owner,
epoch, token-digest, lease, trust, conflict, external-generation, and active
lifecycle checks. This harness cannot eliminate the check/write race: a real
provider must enforce fencing independently at the authoritative write
boundary.

Registry read operations expose metadata only. Option A, delivering short-lived
credentials to authorized Linux PHP-FPM or Windows IIS/FastCGI workers, reduces
owner mediation but expands secret-bearing nodes and needs secure renewal.
Option B, owner-mediated narrowly scoped capabilities, centralizes credential
use but adds a highly available data-plane dependency. Neither option is
selected or implemented here.

## Differential findings and tests

Equivalent success/error envelopes, authorization, idempotency, generation,
composite atomicity, and redaction remain aligned where repository contracts
match. Differences are intentional or contract-driven: resource-specific
revisions replace synthetic domain revisions; admin configuration returns its
real validated shape; runtime control persists shared intent only; and the four
operations above fail explicitly instead of using synthetic behavior.

`RepositoryBackedDistributedProtocolTest.php` exercises all eight domains,
classifies all 26 operations, verifies the three composites and rollback,
idempotent replay, response-loss reconciliation, authority failures, safe
metadata, schema-v6 generation, and absence of parallel domain state. Its
reported timing is a bounded local synthetic observation, not production
capacity evidence.

The Phase 3.7B-12 verification run registered 88 backend test files and all 88
passed. All 421 PHP files passed syntax validation. The repository-backed
sample completed 100 actual-repository authorization reads at approximately
140–236 reads/second with a 4 MiB reported PHP peak; this single-host temporary-file
measurement is diagnostic only and is not a capacity or latency commitment.

## Remaining production blockers

- A production external lease/fencing provider and transport authentication.
- A reviewed capability-based credential-delivery decision.
- Safe API-key creation and one-time secret reconciliation semantics.
- Typed registry write commands compatible with repository-owned encryption.
- Migration integration, retention/tombstone operations, cache invalidation,
  operational monitoring, and cross-platform failure testing.

These blockers prevent production activation but do not alter current JSON
operation.
