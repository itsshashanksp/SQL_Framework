# Internal SQLite activation safety design

Phase 3.7B-6 defines the production activation and recovery contract for the
SQLite-only internal store. It is architecture and threat modeling only. It
does not enable SQLite, change routing, migrate live data, or make the inactive
runtime composer operational. JSON remains authoritative.

This design reuses the existing identity, global generation, lifecycle,
authority, runtime-composition, offline-migration, attestation, maintenance,
and exclusive-publication components.

## 1. Authority and safety invariants

SQLite becomes authoritative only when all of these agree:

1. the explicitly configured existing database has the expected database and
   installation identities;
2. its lifecycle is `active`, with activation identity, generation, and time
   committed in SQLite;
3. an immutable authenticated authority record exactly binds those values;
4. the deployment independently expects that authority identity;
5. trusted external monotonic state binds at least that storage generation,
   database, authority, and deployment;
6. the activation journal has a terminal authenticated `committed` disposition,
   or an operator has completed authenticated reconciliation;
7. fresh runtime composition validates schema, integrity, domains, authority,
   external generation, and deployment identity; and
8. every production entry point uses that context with no JSON fallback.

No single file is authority. Missing, stale, ambiguous, or conflicting members
make readiness false. After commitment, legacy JSON is an offline retained
migration artifact and never an automatic recovery backend.

## 2. Trust boundary and threat model

```text
 operator / deployment-control identity
        | provisions deployment ID, approval, keys and generation CAS
        v
 +--------------- protected control boundary ----------------+
 | key providers             monotonic generation registry    |
 | deployment expectation    immutable authority history      |
 | authenticated activation journal and maintenance evidence  |
 +--------------------------+---------------------------------+
                            | authenticated bindings
                            v
 +--------------- application-host boundary -----------------+
 | local SQLite: database/install IDs, lifecycle, authority,  |
 | activation generation and the eight storage domains        |
 | fresh worker -> activation gate -> runtime composer        |
 +--------------------------+---------------------------------+
                            v
                 internal storage interfaces

 Legacy JSON and the migration attestation are not runtime authority.
 Application SQL Server drivers remain a separate architecture.
```

### 2.1 Component responsibilities

| Component | Responsibility |
|---|---|
| Database identity | Detects substitution at the configured path. It is not secret and does not authenticate itself. |
| Installation identity | Binds storage to installed domain state and an independently provisioned deployment expectation. |
| Deployment identity | Independently scopes keys, authority history, monotonic state, approval, and recovery. It must not be learned only from SQLite. |
| Storage generation | Orders committed outer SQLite writes. It is not an audit log or external replay defense. |
| Authority record | Authenticated immutable binding of active database, installation, schema, generation floor, authority identity, and activation time. |
| Authority key | Authenticates authority issuance and must remain outside SQLite and its backups. |
| Migration attestation | Binds the verified JSON snapshot to the verified SQLite destination before activation; it grants no runtime authority. |
| Maintenance lease/evidence | Proves operation ownership and authenticated stopped-writer observations; it cannot stop an unmanaged process. |
| External monotonic state | Supplies the rollback floor that a replayed database/authority pair cannot supply. |
| Activation journal | Makes multi-resource activation recoverable; it is not a monotonic trust anchor. |

### 2.2 Threat coverage

| Threat | Protection and boundary |
|---|---|
| Accidental stale restore | Authority generation floor plus external generation rejects it while protected control state remains current. |
| Database replacement | Exact database and installation IDs reject unrelated files; coordinated replay also needs external state. |
| Authority replacement | HMAC, exact expected ID, and immutable records reject modification or substitution. Historical replay needs external state. |
| Database and authority replay | Requires a trust anchor outside the replay set. Local files alone cannot prevent whole-host replay. |
| Unauthorized activation | OS authorization, short-lived approval, maintenance ownership, separated keys, journal ownership, and CAS operations. |
| Interrupted activation | Authenticated append-only journal and deterministic reconciliation; service remains unavailable when ambiguous. |
| Filesystem corruption | Integrity/schema validation, authenticated records, durable publication, and staged backups detect rather than silently repair it. |
| Compromised application process | Read-only control state and no signing/activation privilege limit damage when identities are separated. In-process HMAC key access weakens this boundary. |
| Compromised host administrator | Outside a file-only trust boundary. Strong protection requires independently administered control-plane or hardware trust. |

The minimum local design protects against accidents, stale artifacts, an
unprivileged service identity, and partial replay. It does not claim resistance
to a privileged attacker controlling the host, clock, processes, keys, database,
and control files.

## 3. External monotonic rollback protection

| Option | Guarantees | Compatibility | Complexity and recovery |
|---|---|---|---|
| A. Protected deployment generation registry | Detects stale database/authority replacement while operator-owned state remains current. Cannot defeat privileged whole-host replay. | Practical on Linux; practical with explicit NTFS ACLs on Windows/IIS; testable in WSL2. | Low/moderate. Needs authenticated compare-and-advance, immutable history, separate key/backup, and explicit lost/ahead-state recovery. |
| B. Append-only authority ledger with independently protected head | Verifiable authority history; detects deletion/replay only when the head or witness is outside the replay set. | Portable, but durable append/locking requires platform qualification. | Moderate. Needs chain/head validation, retention, recovery quorum, and truncation protection. |
| C. TPM/HSM monotonic state | Strong local defense against disk-image replay and key extraction under correct device policy. | Vendor-dependent on Linux/Windows; WSL2 is not production proof. | High. Provisioning, counters, replacement, sealed recovery, integration, and cost. |
| D. External control-plane generation service | Strong cross-host rollback protection with authenticated CAS and independent administration. | OS-neutral; development can use a fake provider only. | Moderate/high. Adds network/workload identity, availability, cost, quorum, and DR. Timeouts fail closed. |

### Recommended self-hosted default

Use **A plus immutable authority history**:

- store the registry outside the repository, SQLite/authority directories, web
  roots, and application backups;
- give PHP read-only access and a separate deployment identity authenticated
  compare-and-advance privilege;
- bind each immutable record to deployment ID, sequence, storage generation,
  database ID, authority ID, predecessor hash, operation ID, and timestamp;
- use a registry key distinct from authority, journal, and maintenance keys;
- protect the expected head independently through deployment control; and
- back up registry history/head to a separately administered recovery channel.

The required provider contract is:

```text
read(deploymentId) -> authenticated current record
compareAndAdvance(expectedSequence, expectedHash, nextRecord) -> exact result
```

It never decrements, overwrites, or creates missing state during runtime. Loss,
ambiguity, or a registry value ahead of storage requires operator recovery.
Without hardware or a control plane this protects operational integrity, not
privileged replay of the entire host and all local secrets.

## 4. Authority-key custody

1. Generate at least 256 random bits per deployment from an approved CSPRNG;
   never derive the key from IDs, passwords, or database credentials.
2. Provision through deployment tooling under an operator identity. Establish
   deployment identity independently of SQLite metadata.
3. Prefer an OS secret store, HSM, or control plane. File fallback must be an
   absolute path outside repository, web roots, SQLite, journals, authority
   files, and backup trees.
4. Load secret bytes directly into activation/runtime requests. Never put them
   in command arguments, process listings, serialized requests, logs, errors,
   environment dumps, SQLite, JSON exports, or backup archives.
5. Prefer a future asymmetric authority format so runtime holds only a public
   verification key. Current HMAC verification also permits signing and thus
   needs strict service-key controls.
6. Rotate under drain: verify predecessor, issue a new authority/key version,
   advance external state, update the exact expectation, restart workers, then
   revoke old signing access. Never overwrite historical records.
7. Escrow encrypted keys in a separately administered secret-backup channel.
   Recovery requires audited dual control or equivalent separation of duties.
8. Revocation enters maintenance and creates a successor epoch; it never edits
   or silently trusts an old record.

Use root/operator ownership, `0700` directories and `0600` files on Linux,
with only essential read access for the service identity. On Windows/IIS use
explicit non-inherited NTFS ACLs for the deployment and required pool identity,
remove broad Users/IIS access, and block web serving. WSL mount permissions do
not qualify Windows ACL safety.

Authority, registry, journal, maintenance, backup-signing, and database
credential-encryption keys must be distinct.

## 5. Activation state machine and exact ordering

```text
cutover_ready
 -> intent_recorded
 -> database_active_authority_absent
 -> authority_published_external_generation_pending
 -> authority_committed
 -> runtime_validated
 -> workers_restarted
 -> health_verified
 -> traffic_resumed

ambiguous edge -> recovery_required (maintenance remains enforced)
pre-database activation failure -> explicit JSON-preserving abort may be eligible
post-database activation failure -> SQLite reconciliation only, never JSON
```

Every durable resource is flushed before its completion event is journaled.

1. Acquire the maintenance lease and authenticate fresh evidence for this
   operation and every writer class.
2. Enforce maintenance outside PHP, remove traffic, disable schedulers and CLI
   writers, drain requests, terminate old workers, and reissue evidence.
3. Revalidate final JSON and access-scope policy and match the attested source.
4. Checkpoint and validate `cutover_ready` SQLite, domains, identities, schema,
   integrity, and generation `G`.
5. Authenticate and bind the migration attestation to the same migration,
   destination, installation, source, and maintenance evidence.
6. Authenticate deployment identity and external registry predecessor; reject
   an existing conflicting authority.
7. Exclusively publish and sync an activation intent for current generation
   `G`, expected active generation `G+1`, new authority ID, and exact artifact
   fingerprints.
8. Use the existing lifecycle CAS for `cutover_ready -> active`, supplying the
   planned authority and installation IDs. It advances SQLite to `G+1`.
   Checkpoint and synchronize under the qualified filesystem contract.
9. Reload and verify the active metadata. Journal the observed activation
   timestamp and generation. The timestamp must be observed because the current
   lifecycle manager creates it inside the transaction.
10. Prepare, sign, exclusively publish, read back, and validate the authority
    record using observed metadata and minimum generation `G+1`.
11. Journal its exact fingerprint. Publication failure leaves service
    unavailable and does not permit JSON rollback.
12. Compare-and-advance external state to bind `G+1`, database, authority,
    operation, and authority fingerprint. Read back and authenticate it. An
    ambiguous result is reconciled with the provider, never guessed or retried
    with a new identity.
13. Publish terminal `committed` only after database, authority, and registry
    agree. Atomically update deployment expectation through deployment control.
14. In a clean process, validate runtime composition plus external generation
    and terminal journal state. Never reuse an activation connection/context.
15. Restart all workers cleanly; each composes independently and reports the
    same authority epoch and acceptable generation.
16. Verify liveness, readiness, authentication, authorization, access scopes,
    Admin, registry, runtime controls, and absence of JSON access.
17. Resume traffic only after every required population passes readiness.
18. Mark JSON retirement eligible. Retention/destruction is a later operation,
    not part of the activation transaction.

SQLite, authority publication, journal files, deployment configuration, and
external generation cannot form one atomic transaction. Fail-closed journaled
recovery is therefore mandatory.

## 6. Authenticated activation journal

The self-hosted default is a protected external directory of immutable,
generation-named event files, outside SQLite, authority storage, web roots,
repository, and application backups. A higher-assurance deployment may use an
external journal with the same contract.

The immutable manifest records format/key version, random operation and owner
IDs, deployment/database/installation/migration/planned-authority IDs, artifact
fingerprints, predecessor authority and registry record, current and expected
generations, approval expiry, and authentication. Each event contains the
operation ID, increasing step, event, prior-event fingerprint, non-secret
observations, timestamp, recovery disposition, and authentication.

Permitted dispositions are `in_progress`, `abort_eligible`,
`recovery_required`, `committed`, and `superseded_by_recovery`.

The journal requires:

- exclusive creation with no overwrite, truncation, deletion, or reuse;
- file and parent-directory synchronization;
- a continuous authenticated hash chain;
- exact lock/ownership binding;
- no secrets, domain values, login/API hashes, or credential envelopes;
- recovery based on independently validated artifacts and the last contiguous
  authenticated step, never a mutable status pointer;
- only the deterministic next step or a separately approved linked recovery;
- manual approval for gaps, conflicts, bad authentication, or unknown states;
- no silent JSON rollback and no automatic activation after ambiguity.

A local journal protects against service compromise and accidents only while
its key and ACL remain separately protected. It is not a whole-host replay
anchor.

## 7. Crash-consistency matrix

`G` is the verified ready generation. Runtime is unavailable in every
nonterminal row.

| Last durable boundary | SQLite | Authority | External state | Journal | Recovery |
|---|---|---|---|---|---|
| Before ownership | ready | absent | predecessor | absent | Begin with new approval/evidence. |
| Drained, before intent | ready | absent | predecessor | absent | Revalidate drain and sources. |
| Intent published | ready at `G` | absent | predecessor | intent | Resume after full validation; explicit abort may restore JSON service. |
| Activation transaction interrupted | ready or active | absent | predecessor | intent | Reopen and inspect. Retry CAS only if ready; exact planned active state may continue; otherwise reconcile. |
| Database active | active `G+1` | absent | predecessor | intent/observed | JSON rollback forbidden. Publish only the exact planned authority after approval. |
| Partial authority temp | active | absent | predecessor | observed | Remove only owned temp after inspection, then retry. |
| Authority link/sync ambiguous | active | maybe present | predecessor | observed | Authenticate exact destination; continue only if exact. Platform reconciliation may be required. |
| Authority published | active | exact | predecessor | authority observed | Retry external CAS; service remains unavailable. |
| External CAS interrupted | active | exact | predecessor or successor | authority observed | Read authenticated provider; continue if exact successor, retry if exact predecessor, otherwise reconcile. |
| External state advanced | active | exact | successor `G+1` | nonterminal | Read back all bindings and append committed. Never decrement. |
| Committed event missing | active | exact | successor | nonterminal | Operator-approved reconciliation may append committed after full validation. |
| Runtime validation failed | active | exact | successor | committed | Keep traffic off; diagnose or stage SQLite recovery. |
| Partial worker restart | active | exact | successor | committed | Stop all old/partial workers, prove clean exit, restart fresh. |
| Health failed | active | exact | successor | committed | Keep maintenance; repair or use SQLite recovery. |
| Traffic resumed then process fails | active | exact | successor | committed | Ordinary fail-closed restart with complete validation. |
| Concurrent activation | one CAS winner at most | one no-replace record | one registry CAS winner | one owner | Reject contender and inspect the winner before retry. |
| Disk full | last durable state | last durable record | last CAS result | last durable event | Preserve evidence, free space, inspect, follow matching row. |
| Power loss | unknown until read-back | unknown | query provider | validate chain | Treat attempted boundary as ambiguous; never auto-advance/fallback. |

Authority-publication or external-advance failure after database activation is
an availability incident, not permission to reverse lifecycle or choose JSON.

## 8. Worker and traffic coordination

### Common contract

1. Remove the deployment from load balancers/reverse proxies.
2. Reject new API, Admin, SQL Parser, mutating CLI, runtime-control, scheduled,
   and backup work at the earliest launcher/bootstrap boundary.
3. Disable supervisors that could restart writers.
4. Drain active requests and transactions to a bounded deadline.
5. Terminate remaining workers and verify their exit.
6. Verify old runtime/JSON handles are absent where the platform permits.
7. Issue supervisor-signed stopped-writer evidence.
8. Keep the gate enforced throughout activation and validation.
9. Restart only fresh processes after committed authority.
10. Require every pool/job to validate the same epoch before traffic resumes.

A signed flag alone is insufficient because old workers may hold repositories,
handles, credentials, or contexts.

### Linux PHP-FPM and Apache

For PHP-FPM, drain upstream traffic, stop timers/cron/CLI units, gracefully stop
the relevant pool, confirm master/workers exited, and terminate after the
approved deadline. For Apache, stop rather than merely graceful-reload because
old children may retain stale state. Activate under a separate operator, start
new processes, run local readiness, then restore traffic.

### Windows/IIS

Drain upstream traffic; disable Task Scheduler, Services, backup, SQL Parser,
and runtime-control writers; stop the site and every related application pool;
verify all relevant `w3wp` processes exited; activate under a separate identity;
start/recycle pools with no overlapped old worker; validate FastCGI extensions,
keys, ACLs, and readiness; then restore traffic.

CLI, SQL Parser, API, and backup launchers need a pre-composition maintenance
and epoch check. Schedulers remain disabled through health completion. Legacy
JSON backup/restore commands must refuse post-commit operation.

## 9. Recovery contracts

| Condition | Contract |
|---|---|
| Failed migration before activation | JSON stays authoritative. Inspect/remove only owned staging; rerun or explicitly abort after original fingerprint verification. |
| Interrupted activation | Validate journal and independently inspect all artifacts; perform only the unique next step or an approved recovery operation. |
| Missing authority | Before active, follow precommit rules. After active, remain unavailable and publish only the exact planned record. |
| Invalid authority signature | Treat as tampering/corruption; preserve evidence and issue a successor through approved reconciliation. |
| Database corruption | Restore a verified active backup to new staging and perform a new authority/generation transition; never replace in place. |
| Stale database restore | Reject against external generation; stage a newer backup or create a strictly newer approved recovery epoch. |
| Stale authority replay | Reject mismatched ID, predecessor, fingerprint, or registry binding; restore expected record or issue successor. |
| Missing authority key | Remain unavailable and recover from separate escrow; never trust unsigned data or mint an ad hoc key. |
| Worker restart failure | Keep traffic/schedulers disabled; repair and restart every affected population cleanly. |
| Health failure | Keep maintenance and recover against SQLite only. |
| Lost monotonic state | Recover from separately protected history/witness or perform quorum-approved re-anchor to a newer epoch. Never infer the floor only from replayable local artifacts. |

Recovery uses a new operation ID, ownership lease, journal, predecessor binding,
and approval. Routine startup performs no repair, migration, activation,
publication, creation, or JSON fallback.

## 10. Active backup prerequisites

Active backup/restore is not implemented here. A future format requires:

- a transactionally consistent SQLite online snapshot;
- database, installation, deployment, authority, activation, schema, lifecycle,
  storage-generation, and external-registry identities;
- authenticated manifest and complete checksums;
- appropriate confidentiality for sensitive stored material;
- streaming operation without the current 5 MiB limit;
- separate signing/encryption keys and immutable/off-host retention;
- restore only to new protected staging followed by full validation;
- rollback checks against current external state;
- explicit recovery approval and a new authority transition;
- approved runtime/availability-state normalization; and
- no in-place replacement, JSON conversion, or fallback.

Archives contain references/fingerprints, never authority, registry, journal,
credential, or encryption keys.

## 11. Platform requirements

### Linux

Use a qualified local filesystem with tested WAL, no-replace link/publication,
`flock`, file and directory `fsync`, distinct service/operator identities,
drain scripts, disk-full tests, and abrupt-power tests. NFS/SMB, shared
multi-host storage, and unqualified overlay/ephemeral filesystems are unsupported.

### Windows/IIS

Use local NTFS, explicit ACLs, separate activation/pool identities, PDO SQLite
and SQLite3 in CLI and FastCGI, and qualified publication, file flush,
directory-durability substitute, `flock`, antivirus, backup-agent, open-handle,
IIS drain, disk-full, and power-loss behavior. PHP cannot portably `fsync` a
Windows directory, so deployment evidence is mandatory.

### WSL2

Linux-native WSL storage can test logic and many crash paths. It does not
qualify NTFS ACLs, IIS/FastCGI, Windows services, antivirus, TPM/HSM, or
production filesystem durability.

## 12. Implementation discrepancies found

1. `SqliteLifecycleManager` already exposes isolated `cutover_ready -> active`,
   increments generation, and chooses activation time internally, but has no
   production coordinator or journal.
2. `AuthorityRecordPublisher` signs and publishes independently; it is not
   coupled to SQLite, external generation, expectations, or recovery.
3. `ExclusiveFilePublisher` flushes and no-replace publishes, with POSIX
   directory sync. Windows directory sync is unavailable, and link/sync
   ambiguity needs read-back reconciliation.
4. `SqliteRuntimeComposer` validates active SQLite plus authority but not
   deployment identity, external generation, migration attestation, or terminal
   journal state.
5. Authority format 1 lacks deployment ID, registry record, operation ID, and
   key version. Its predecessor is parsed but no chain is validated. A versioned
   successor or separately authenticated binding is required; silent
   reinterpretation is forbidden.
6. HMAC gives a runtime verifier signing capability if it receives the key.
7. Maintenance evidence authenticates stopped-writer observations but does not
   enter maintenance, drain, or block workers.
8. No activation component currently revalidates migration attestation.
9. Production entry points and `StorageRepositoryFactory` remain JSON-based;
   no startup gate checks external generation or journal state.

These are incomplete-phase boundaries, not authorization to change production
code during this design phase.

## 13. Implementation sequence

1. Approve deployment identity, monotonic provider, authority format, and
   journal contract.
2. Implement provider interfaces and synthetic/local test providers without
   changing production routing.
3. Implement the append-only journal and recovery inspector.
4. Implement an explicit coordinator around existing lifecycle, attestation,
   authority, and publication components.
5. Extend inactive composition with deployment, external-generation, and
   terminal-journal validation.
6. Test every crash boundary, concurrency, disk-full, tampering, and no-fallback.
7. Implement hard-disabled platform drain/restart adapters and launcher gates.
8. Rehearse end-to-end using isolated synthetic storage and no SQL Server.
9. Implement active backup/recovery before any production default changes.
10. Qualify Linux and Windows/IIS runbooks.
11. Require a separate release approval before routing or JSON retirement.

## 14. Blocking decisions

Owners must approve:

- external monotonic provider and independent recovery source;
- deployment identity source and atomic expected-authority update;
- HMAC continuation versus versioned asymmetric authority signatures;
- key providers, rotation, revocation, and escrow;
- Linux and Windows/IIS drain/restart/stale-worker proof;
- paths, identities, ACLs, and supported local filesystems;
- operator authorization, separation of duties, expiry, and audit;
- authority-publication and registry-CAS ambiguity procedures;
- recovery quorum and monotonic-state re-anchor;
- active-backup confidentiality, retention, scale, and objectives;
- legacy JSON retention/destruction; and
- supported topology. Internal SQLite remains single-host local storage.

Until these decisions and later implementation/qualification gates complete,
JSON remains authoritative and SQLite activation remains disabled.

## 15. Phase 3.7B-7 inactive foundation

Phase 3.7B-7 implements the following isolated components under
`app/InternalStorage/Activation/` without connecting them to startup,
`StorageRepositoryFactory`, HTTP, Admin, SQL Parser, CLI routing, or worker
control:

### External-generation interfaces

`ExternalGenerationReader` exposes only authenticated current-state reads.
`ExternalGenerationProvider` adds the separately authorized
`compareAndAdvance()` capability. The advance request binds the expected
sequence, current record digest, predecessor authority, next storage
generation, database, successor authority, operation, and deployment. Failure
uses stable `InternalStorageException` reasons; ordinary runtime consumers can
be typed only against the reader capability.

`SyntheticProtectedGenerationRegistry` is explicitly development/test-only. It
requires a pre-existing absolute private local directory, a record-authentication
key, and distinct writer-authorization material. Initialization is explicit;
constructors and reads never create state. Records are canonical HMAC-SHA256
documents in immutable sequence-named files with a previous-record digest.
Advances use an exclusive lock, compare-and-advance preconditions, no-replace
publication, read-back authentication, and monotonic storage generation.

The synthetic registry detects malformed records, bad authentication, gaps,
fork filenames, stale updates, conflicting concurrent updates, unsafe paths,
symlinks, and unsafe POSIX permissions. Deletion of the newest registry record
cannot be detected from the same local history without an independently retained
head digest. The local registry therefore remains unqualified for production
durability and does not protect against privileged whole-host replay.

### Journal format and ordering

`ActivationJournal` uses a key distinct from its writer authorization and from
registry/authority keys. Each immutable entry binds:

- format and algorithm;
- deployment, operation, database, installation, optional migration, authority,
  and predecessor-authority identities;
- expected and resulting storage generations;
- strict step name and number;
- previous-entry digest and timestamp; and
- HMAC entry authentication.

The only accepted order is `intent`, `database_active`,
`authority_published`, `registry_advanced`, `committed`. Duplicate steps,
identity changes, gaps, forks, unauthenticated entries, and unexpected files in
an operation history fail closed. An independently retained expected tail
digest detects truncation. Without that independent anchor, deletion of a
local tail remains part of the documented whole-host replay limitation.
Publication uses immutable no-replace files; no append-in-place durability is
claimed.

### Recovery classifications

`ActivationRecoveryInspector` performs read-only correlation and returns only
secret-free classifications and identity fingerprints. It can report:

- `prepared_not_activated`;
- `activation_intent_recorded`;
- `sqlite_active_without_authority`;
- `authority_published_registry_not_advanced`;
- `registry_advanced_journal_not_committed`;
- `fully_committed_activation`;
- `stale_database`;
- `stale_authority`;
- `conflicting_activation`;
- `tampered_journal`;
- `missing_trusted_state`; or
- `ambiguous_recovery`.

The inspector opens an existing database read-only, authenticates the external
records, optionally validates the migration attestation, and never repairs,
creates, transitions, publishes, activates, or selects JSON.

### Authority format 2 and isolated validation

Existing authority format 1 is unchanged. `ActivationAuthorityRecord` is a
separate strict format 2 that additionally binds deployment identity, registry
sequence and storage generation, activation operation identity, key version,
and expected predecessor. It has separate preparation/publication code and is
not accepted by the format-1 parser through reinterpretation.

`ActivationSafetyValidator` is an inactive future runtime gate. Synthetic
fixtures must present matching active SQLite metadata, format-2 authority,
external generation, complete committed journal, deployment identity, authority
identity, schema, key version, generation, timestamp, operation, database,
installation, and predecessor. Missing or mismatched state fails closed. No
production composition root calls this validator.

### Key separation and remaining limits

Tests use distinct authority, registry-authentication, registry-writer,
journal-authentication, and journal-writer values. The implementation contains
no production key provider or configuration. It does not qualify POSIX or
Windows durability, operator custody, registry recovery, worker drain, traffic
control, active backup, or privileged-attacker resistance.

Security tests prove isolated database and authority replay are rejected when
the external registry remains current. They also prove that replaying the
database, authority, journal, registry, and all local keys together remains
internally consistent. Only an independent registry head/control plane or
hardware-backed anchor can reject that complete replay.

## 16. Phase 3.7B-8A isolated activation coordinator

`SyntheticSqliteActivationCoordinator` and the read-only
`SyntheticActivationRecoveryPlanner` demonstrate the B6 protocol without
creating a production activation path. No production entry point, launcher,
command, middleware, service, repository factory, or runtime composer references
them.

### Synthetic execution boundary and request

Every request requires a `SyntheticActivationEnvironment` created for an
explicit private directory strictly below the operating-system temporary
directory. A random protected marker authenticates the harness, and every
database, authority, approval, maintenance, journal, and attestation path must
remain inside it. The coordinator therefore cannot accept configured deployment
paths. This is test isolation, not a sandbox against a privileged process.

`SyntheticActivationRequest` explicitly carries the harness, all paths,
external-generation provider, journal, separate writer authorizations,
deployment/installation/database/migration/operation/new-authority/predecessor
identities, expected registry sequence and generation, authority key version,
secret inputs, and optional database-envelope encryption. It rejects malformed
identities, path escape, missing migration/attestation pairs, selected key
reuse, and journal-location mismatch. There is no Boolean activation input.

`SyntheticOperatorApproval` is a separate expiring HMAC document for the exact
operation. It binds every identity, predecessor registry state, and the
authenticated maintenance-evidence fingerprint. Possession of other protocol
keys is not approval.

### Ordered coordinator protocol

The coordinator holds the existing exclusive maintenance lease throughout and:

1. authenticates maintenance evidence and exact operator approval;
2. validates domains, schema/migration checksums, lifecycle and identities;
3. authenticates an optional migration attestation;
4. rejects conflicting journal, registry, or authority state;
5. appends `intent`;
6. uses `SqliteLifecycleManager` for `cutover_ready -> active`, then reads back
   its activation time and generation;
7. appends `database_active`;
8. publishes, reads back, and compares the exact authority-format-2 record;
9. appends `authority_published`;
10. compare-and-advances and reads back external generation;
11. appends `registry_advanced`;
12. requires the recovery inspector's exact precommit classification;
13. appends `committed`; and
14. repeats recovery inspection and `ActivationSafetyValidator` validation.

Results always state `syntheticOnly=true` and
`runtimeProductionEligible=false`. No operational context is returned.

### Idempotence, interruption and recovery

Same-operation resume verifies each durable effect before proceeding. Journal
steps are never duplicated; active SQLite requires prior same-operation intent
and the planned authority; an existing authority must match every field; and an
advanced registry must match deployment, database, authority, operation,
sequence, and generation. Retrying a committed operation only validates it.

Different operations for the same deployment/database, no-replace authority
collisions, registry conflicts, journal gaps/forks, or ambiguous identities fail
closed. There is no JSON rollback, authority replacement, registry reduction,
journal repair, or ambiguous automatic retry.

The recovery planner authenticates the same approval and maintenance evidence
and proposes only: begin the approved operation, resume the exact SQLite
transition, publish the exact authority, perform the exact registry CAS,
validate and append the exact commit, no action, or manual reconciliation. It
performs no mutation and never permits JSON fallback or generation reduction.

### Atomicity and simulated guarantees

Deterministic injection covers before/after intent, SQLite activation, authority
publication, registry advancement, and journal commitment, plus maintenance
concurrency, bad evidence/approval, conflicting operation, authority collision,
registry conflict, journal/disk-full failure, and SQLite transition failure.

Only the SQLite lifecycle transaction is a SQLite atomic operation. Each
journal, authority, and registry record is a separate no-replace publication;
registry comparison is serialized by its lock. These resources are not one
transaction. Local filesystem synchronization remains platform-dependent, and
Linux/WSL tests do not establish Windows/IIS or power-loss durability.

The harness, local registry, journal, and approval are synthetic. Production
still needs an independent monotonic provider, approved identity/key custody,
worker and traffic drain, platform-qualified durability, active backup/recovery,
and a separately approved production coordinator.

## 17. Phase 3.7B-8B isolated active backup and staged recovery

`ActiveSqliteBackupManager` implements format 6 only for an explicit marked
system-temporary harness. It reuses `ActivationSafetyValidator`, authority
format 2, `ExternalGenerationReader`, `ActivationJournal`, runtime/domain
validation, and SQLite online backup. It is absent from production composition,
routing, scheduling, Admin, CLI, health, and application-driver code.

The manager authenticates the active authority/registry/committed-journal
tuple before snapshotting, validates the snapshot rather than assuming its
generation, and rejects changes to the trusted tuple across the operation. A
format-6 manifest binds the complete activation and snapshot identity. The
SQLite payload is streamed through libsodium XChaCha20-Poly1305 secretstream in
1 MiB chunks and the manifest is authenticated by a distinct HMAC-SHA256 key.
The format contains no keys, credentials, decompression, or variable archive
paths. Format 5 remains byte-contract compatible and shadow-only.

Restore is authentication-first and staging-only. A candidate is fully checked
for migrations, schema, integrity, lifecycle, identities, generation, and all
eight domains. `ActiveBackupRecoveryPlanner` then makes a read-only
classification against current authority, registry, and journal state. No
classification performs promotion, authority publication, registry/journal
mutation, generation reduction, active-file replacement, runtime switching, or
JSON fallback.

Synthetic interruption, disk-full, concurrent WAL writer, large payload,
wrong-key, tamper, identity, stale-generation, missing-trust, corruption,
future-schema, missing-domain, traversal, symlink, and collision tests exercise
the fail-closed boundary. The implementation still does not qualify a
production key provider, independent monotonic service, retention, off-host
storage, Windows/IIS durability, Linux service coordination, abrupt power loss,
or an approved recovery/promotion coordinator.

## 18. Phase 3.7B-8C production qualification boundary

The inactive qualification layer separates future external-generation read,
operator-mutation, and recovery capabilities; validates deployment identity and
key metadata; evaluates declarative worker-drain evidence; performs only safe
synthetic filesystem checks; and validates recovery approval without mutation.
Structured results never authorize activation.

No production provider or secret store is selected. No process is inspected,
stopped, started, or signaled. No backup is scheduled or restore promoted.
WSL/Linux results explicitly do not qualify Windows/IIS. See
[`Internal-SQLite-Production-Qualification.md`](Internal-SQLite-Production-Qualification.md)
and the mixed-platform cluster boundary is defined in
[`Internal-SQLite-Multi-Server-Architecture.md`](Internal-SQLite-Multi-Server-Architecture.md).
for the evidence matrix and remaining owner decisions.
