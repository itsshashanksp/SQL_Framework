# Infrastructure fencing qualification

## Verdict

**BLOCKED — INFRASTRUCTURE FENCING NOT YET QUALIFIED**

Phase 3.7B-15 implements an isolated fencing-controller contract and exercises
real test-owned process termination on WSL2. It does not provide independent
storage-access revocation, native Linux service qualification, Windows
qualification, or a real external authority provider. JSON remains
authoritative and SQLite activation remains disabled.

## Threat and failure model

The stale owner may be running, paused, delayed inside a transaction, holding
an open SQLite/WAL handle, or past its application pre-COMMIT check when
ownership changes. Application tokens, SQLite locks, local authority rows,
`chmod`, and a provider RPC that completes before SQLite `COMMIT` are not
fences. The required property is: after replacement admission, no old-owner
process can commit a new authoritative mutation.

Host compromise, supervisor compromise, kernel compromise, physical storage
failure, and power loss are outside the local harness. They require separate
host/provider qualification and recovery evidence.

## Environment capability matrix

Observed environment: Kali GNU/Linux Rolling under WSL2, kernel
`6.18.33.2-microsoft-standard-WSL2`, PHP 8.4.24 CLI, PDO SQLite and SQLite3
enabled, SQLite 3.53.4, unprivileged UID 1000, and an ext4 filesystem on the
WSL virtual block device for `/tmp` and the repository.

| Capability | Available | Tested | Limitation |
|---|---:|---:|---|
| Independent PHP worker processes | Yes | Yes | WSL2 CLI only |
| Exclusive owner control | Partial | Process-only | No production admission/routing controller |
| Process termination | Yes | Yes | Test-owned PIDs only; not systemd/PHP-FPM/IIS |
| Effective storage revocation | No qualified facility | No | No mount, volume, ACL-token, or namespace revocation authorized |
| Open-file-descriptor fencing | No | Analysis only | Permission changes cannot revoke an open descriptor |
| SQLite integrity verification | Yes | Yes | Process interruption, not physical power loss |
| Authority transfer | Synthetic | Yes | In-memory monotonic state, not an external provider |
| Host crash simulation | No | No | Process kill is not power loss |

`unshare`, cgroup v2, Docker, `lsof`, and `fuser` are present, but privileged or
container isolation was not assumed or exercised. Availability of a command is
not qualification evidence. WSL2 results do not qualify native Ubuntu,
Windows, NTFS, IIS, or Windows Services.

## Evaluated and selected profiles

### Profile A — terminate before replacement

The harness verifies exact test-owned PIDs, stops the owner, verifies exit,
terminates reported child processes, checks that the test-owned process no
longer has `/proc/<pid>/fd` handles, advances the synthetic epoch, and only then
starts the replacement. This worked for normal, active-transaction,
pre-COMMIT, paused, child-process, and WAL cases on WSL2.

It is insufficient for production unless the supervisor enumerates every
writer class, prevents respawn, controls admission, and proves no independent
writer survived.

### Profile B — exclusive writable storage

This provides the strongest independent fence when a trusted component can
revoke effective write access from already-open handles before granting access
to the replacement. Ordinary Unix mode/ACL changes and SQLite locks do not
provide that property. No authorized facility in this environment could test
volume detachment, mount-namespace replacement, or equivalent handle
revocation, so Profile B is environment-blocked.

### Profile C — combined process and storage fencing

Profile C is selected for the future production architecture: external
authority, admission closure, verified drain/termination of every old-owner
process, independently verified storage exclusion, monotonic epoch transfer,
and replacement admission in that order. It is the simplest defensible profile
for the intended single-owner local-SQLite service because it does not rely on
either process discovery or storage control alone.

Only the process-termination part was infrastructure-tested here. Profile C as
a whole is not qualified.

## Trusted controller architecture

`InfrastructureFencingController` defines initial admission, replacement,
recovery, and evidence recording. `LocalProcessFencingController` runs in the
test parent process, not in the controlled owner. It binds every worker to a
random test-run ID, 64-hex owner ID, epoch, exact PID, known database path, and
controller-owned process handle.

The controller never searches by process name or signals unrelated PIDs. It
accepts only workers it started and verified from their first identity event.
It records bounded JSON-lines evidence under a marked system-temporary
directory and records identifiers/events only—never credentials, keys, or
domain data.

The replacement sequence is:

1. validate controller and synthetic authority availability;
2. reject competing/non-current owner requests;
3. record closure of old-owner admission;
4. request bounded shutdown, then use `SIGTERM`/`SIGKILL` only if required;
5. verify exact owner exit, known child exit, and no remaining test-owned file
   handles;
6. advance the synthetic authority owner and epoch;
7. start and verify the replacement identity; and
8. record replacement admission.

Failure, timeout, provider outage, and admission failure remain fail closed.
The local admission event is evidence-model state, not production load-balancer
or service-manager enforcement.

## Owner-process lifecycle and evidence

The disposable worker opens only a temporary schema-v6 SQLite database and
reports run ID, owner, PID, epoch, database identity, transaction start,
pre-COMMIT boundary, commit/rollback, child PID, and exit outcome. It uses the
actual `SqliteTransactionManager`, including generation advancement.

Tests verified actual exit rather than trusting a successful signal call. A
test-owned child was reported and terminated. A `SIGSTOP`-paused owner required
`SIGKILL` and could not resume. A terminated owner rejected a new transaction
because its verified process no longer existed. No qualification process was
left running.

Evidence is written outside the repository at:

`/tmp/generic-fencing-evidence-<32-hex-run-id>/evidence.jsonl`

Temporary databases and WAL/SHM files are removed; the bounded evidence record
is retained for the current run.

## Mutation-boundary results

| Scenario | Enforcement | Result |
|---|---|---|
| Normal owner mutation | Actual SQLite/process | Committed; generation +1 |
| Termination before transaction | WSL2 process exit | No mutation/generation change |
| Termination during transaction | WSL2 process signals | Rolled back |
| Termination after pre-COMMIT guard | WSL2 process signals | Rolled back |
| Transfer during replacement | Controller ordering + synthetic authority | Old exited before epoch transfer |
| Paused worker after replacement | `SIGSTOP` then verified `SIGKILL` | Could not resume |
| Old owner new transaction | Verified process exit | Impossible |
| Open SQLite handle | `/proc/<verified-pid>/fd` observation | Handle disappeared with process |
| Replacement mutation | Actual SQLite/process | Committed; generation +1 |
| Provider/controller outage | Contract enforcement | No replacement admission |
| Controller timeout/failure | Injected failure | No replacement admission |
| Competing owner | Contract enforcement | Rejected |
| Child process | Actual test child | No surviving child |
| Uncheckpointed WAL | Actual WAL | Replacement recovered; integrity `ok` |
| Replacement start failure | Injected start failure | No false admission; explicit recovery required |
| Authority transfer after app guard, no fence | No infrastructure fence | **Stale owner committed** |

The last result is intentional and critical: it proves the application guard
does not solve the race. Only verified process/storage fencing may authorize
replacement admission.

## SQLite integrity and recovery

The harness preserves the schema-v6 database ID, advances the one existing
`storage_metadata.generation` exactly once per successful outer mutation, and
does not introduce another generation counter. Interrupted mutations and their
generation changes roll back together. `PRAGMA integrity_check` remains `ok`
after abrupt termination and WAL recovery.

Repository protocol regression tests separately retain composite atomicity,
durable idempotency, revision, and audit consistency through the actual eight
repositories. The qualification harness does not create a parallel domain
repository.

Controller reconstruction accepts an existing owner only when owner ID and
epoch still match synthetic authority. Provider restart and real authority
reconciliation remain unqualified. Physical host crash and storage failure were
not simulated.

## Linux production prerequisites

A future qualification must use an approved native Ubuntu release, local
supported filesystem, dedicated non-login service identity, independent
supervisor, enumerated PHP-FPM/CLI/scheduled/backup writers, respawn inhibition,
authenticated drain evidence, verified process-tree/cgroup exit, external
linearizable authority, independently controlled writable storage, bounded
timeouts, durable audit, monitoring, backup/recovery, crash tests, and an
operator escalation procedure. Replacement must never start when exit or
storage exclusion is ambiguous.

## Windows compatibility requirements

Windows requires separate real-host evidence for Windows Server, IIS/PHP
FastCGI, dedicated service identities, application-pool and scheduled-task
drain, no overlapped stale worker, Job Object/process-tree termination, NTFS
ACL and handle behavior, service recovery ordering, credential isolation,
external authority, local storage, backup/recovery, and crash testing. ACL
changes alone cannot be assumed to revoke existing handles. WSL2 supplies none
of this evidence.

## Remaining blockers and recommendation

Production remains blocked on a real external authority provider, real
admission/supervisor integration, exhaustive writer enumeration, independently
enforced storage exclusion including existing handles, native Linux and
Windows qualification, power-loss/storage-failure testing, provider recovery,
and an approved release/activation runbook.

No Phase 3.7B-15 result authorizes SQLite activation. The next phase should
select a concrete native-Linux supervisor and exclusive-storage mechanism,
define its external authority ordering, and execute the same evidence protocol
on a disposable host with explicit operational authorization.
