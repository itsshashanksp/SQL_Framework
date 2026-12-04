# Native Linux SQLite fencing qualification plan

## Status

**EXECUTION BLOCKED — AUTHORIZATION OR ENVIRONMENT MISSING**

The current environment is Kali Linux under WSL2, not a disposable native
Ubuntu host. No explicit authorization exists to create users/services,
containers, namespaces, cgroups or mounts; change permissions/ACLs; attach or
detach storage; or run privileged commands. No native-host infrastructure test
was executed in Phase 3.7B-16.

This plan applies only if centralized SQLite remains an approved constrained
multi-server profile after the architecture decision.

## Host prerequisites

Proposed baseline, subject to owner approval:

- a disposable native Ubuntu 24.04 LTS host or VM with no production data or
  workloads;
- an owner-approved exact kernel and PHP/PDO SQLite runtime;
- local ext4 or XFS storage with documented flush/durability behavior;
- no NFS, SMB, distributed filesystem, overlay, or shared SQLite file;
- a dedicated non-login storage-owner identity;
- a trusted supervisor independent from the PHP owner process;
- a complete inventory of API, Admin, CLI, parser, scheduler, backup and
  recovery writers;
- test-owned external authority and exclusive-volume controls;
- bounded secret-free evidence storage; and
- approved cleanup, snapshot and host-disposal procedures.

The supported Ubuntu/filesystem/provider matrix remains an
**OWNER DECISION REQUIRED**. Selecting an LTS does not qualify the host.

## Selected fencing profile

Use combined process and storage fencing:

1. external authority marks transfer pending and closes replacement admission;
2. upstream admission to the old owner is disabled;
3. the trusted supervisor disables respawn and drains/stops the complete writer
   service group;
4. it verifies the cgroup/process tree is empty, including child, CLI,
   scheduled, backup and recovery writers;
5. infrastructure revokes the old host's effective write access to the
   dedicated exclusive volume;
6. the controller verifies revocation, including the mechanism's guarantee for
   already-open handles;
7. external authority monotonically transfers the epoch;
8. storage and write admission are granted to the replacement; and
9. the replacement validates database identity, generation, authority, schema
   and integrity before serving operations.

A replacement must never receive write admission until every prior owner is
effectively excluded. A pre-COMMIT RPC remains defence in depth, not an atomic
fence.

## Trusted supervisor

The proposed native profile uses a trusted supervisor and process group, such
as an owner-approved systemd service and cgroup. Systemd alone is not
distributed fencing. An independent controller must control transfer ordering,
verify the exact service/cgroup identity, and prevent automatic respawn.

Evidence must include unit identity, dedicated UID/GID, cgroup membership,
drain/start/stop timestamps, stop timeout, final empty cgroup, no scheduled or
CLI writers, restart policy state, exit/signal results, and an authenticated
run ID. The owner process cannot attest to its own successful fencing.

## External authority

The provider must supply linearizable acquire/transfer/revoke operations,
monotonic epochs, deployment/database/owner binding, leases, provider proofs,
audit history, bounded calls, and fail-closed health. It must be administered
independently and recover from an external durable source.

Verified old-owner and volume exclusion must precede epoch transfer. Provider
timeouts, ambiguous results, rollback, recovery and competing requests require
documented reconciliation rather than retries that may create two owners.

## Storage exclusion

Qualification requires a provider-controlled single-writer block volume or
equivalent mechanism that proves the old host has lost effective writes before
the replacement gains them. Cross-host failover may require host-level
fencing/power-off before volume reassignment.

The provider must document attach exclusivity, detach completion, stale-host
behavior, existing-handle behavior, ambiguous API results, timeouts, recovery
and audit evidence. Unix `chmod`, ACL changes, file locks and SQLite
`BEGIN IMMEDIATE` are insufficient.

If no mechanism can prove existing-handle exclusion, centralized SQLite
multi-server qualification fails and PostgreSQL remains the recommended
multi-server profile.

## Qualification execution gate

Every gate requires affirmative evidence before infrastructure tests:

| Gate | Required evidence |
|---|---|
| Native Linux | Non-WSL native Ubuntu kernel/virtualization evidence |
| Disposable host | Owner attestation and inventory proving no production data/services |
| Authorization | Approved identities, signals, services, volumes and privilege scope |
| Facilities | Supervisor, process-tree, authority and volume APIs available |
| Bounded resources | CPU, memory, process, disk, duration and timeout limits |
| Cleanup | Service/user/volume/evidence cleanup and host-disposal procedure |
| Recovery | Snapshot/restore point and interrupted-run response |

If any gate is missing, return `EXECUTION BLOCKED — AUTHORIZATION OR
ENVIRONMENT MISSING` without substituting mocks or WSL evidence.

## Native-host scenarios

1. Normal owner operation and one generation increment.
2. Graceful owner drain and replacement.
3. Crash/termination during a transaction.
4. Termination after the pre-COMMIT guard.
5. Paused owner and delayed resume attempt.
6. Surviving child, CLI or scheduled writer.
7. Existing SQLite/WAL descriptor.
8. Authority outage, timeout, restart and epoch rollback.
9. Supervisor outage, restart and respawn race.
10. Actual storage revocation and ambiguous detach.
11. Replacement startup/admission failure.
12. Competing transfer request.
13. WAL recovery, database identity and integrity.
14. Generation, revision, idempotency and audit consistency.
15. Composite repository rollback.
16. Online backup consistency during WAL writes.
17. Verified staged restore and replacement recovery.
18. Bounded host crash/power-loss testing where separately authorized.

Each result must identify infrastructure enforcement, simulation, injected
failure or skipped evidence. After successful replacement admission, every old
owner must be unable to commit at the storage layer, including through an
already-open handle.

## Evidence requirements

Evidence must include environment identity, authorization, run ID, exact PIDs
and process group, authority epochs, supervisor and volume events, exit results,
open-handle observations, generation before/after, integrity, WAL recovery,
backup result, scenario classification and final admission decision.

Store evidence outside source control with integrity protection and retention.
It must contain no credentials, API keys, private keys, connection strings or
domain data.

## Cleanup and rollback

The approved runbook must stop replacement admission, terminate all test-owned
processes, disable test units/timers, detach only the verified test volume,
verify no remaining handles/processes, remove only marked artifacts, revoke
test identities/leases, preserve bounded evidence, and dispose or revert the
host snapshot.

Never use broad process-name matching, unresolved recursive deletion, or
operations against production identities/volumes. Failed cleanup escalates to
the test owner rather than authorizing force against unverified resources.

## Qualification status

Phase 3.7B-15 WSL2 evidence remains regression evidence for process lifecycle,
transaction rollback and WAL recovery only. Phase 3.7B-16 executed no
native-host test. Effective storage fencing, native systemd/cgroup behavior,
exclusive-volume revocation, host crash and Windows behavior remain
unqualified.

Production SQLite activation remains disabled. Completing this plan requires a
separate evidence review and release gate.
