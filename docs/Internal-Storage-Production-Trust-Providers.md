# Production trust-provider contracts

## Status and current architecture

Phase 3.7B-14 defines transport-neutral contracts and isolated evidence for
external authority, verified workload identity, revocation, durable connection
capabilities, credential-delivery authorization, and provider health. All
implementations in this phase are synthetic or use disposable temporary
SQLite. They are not production trust infrastructure.

The repository-backed dispatcher still validates synthetic authority before
entering its SQLite write transaction. It now accepts an optional
`MutationCommitGuard`. `SqliteTransactionManager` invokes that guard after the
domain mutation and storage-generation advancement, immediately before its
framework-owned `COMMIT`. Existing composition does not inject the guard, so
production routing is unchanged. JSON remains authoritative and SQLite
activation remains disabled.

## External authority contract

`ExternalAuthorityProvider` exposes acquire, renew, current-authority,
commit-authorization, revoke, transfer, and health operations. Its lease binds
deployment ID, storage database ID, owner ID, monotonically increasing epoch,
provider proof, and expiration. Failures are explicit and fail closed:
unavailability is retryable, while expired lease, conflicting owner, stale
epoch, wrong identity, and invalid proof are denied.

`SyntheticExternalAuthorityProvider` verifies ordering, classifications,
proof replay, transfer, expiration, outage, recovery, and monotonic epochs in
tests. It is in-memory and is not an independent fence. A provider proof stored
only in the protected SQLite file would not be independent and is insufficient.

## Mutation-boundary fencing analysis

The original race is exact:

1. the dispatcher checks synthetic fencing and durable authority metadata;
2. it starts `BEGIN IMMEDIATE`;
3. repositories mutate SQLite and advance generation;
4. ownership may transfer independently; and
5. SQLite commits without consulting an external enforcement point.

The new guard moves a provider check to between steps 3 and 5. Tests transfer
ownership or fail the provider before that check and prove the SQLite mutation
and generation increment roll back. This is simulated denial, not proof that a
stale process is unable to commit. Ownership can still transfer after the RPC
returns and before SQLite completes `COMMIT`; SQLite and an authority service do
not share an atomic transaction.

The evaluated production choices are:

- **A — externally fenced exclusive storage access.** The control plane revokes
  the old owner's effective write access to the authoritative local filesystem
  or volume, confirms that revocation, and only then grants the replacement
  owner writable access. This is the selected target architecture.
- **B — provider RPC before commit.** Useful as defence in depth and for early
  denial, but insufficient alone because it is not atomic with SQLite commit.
- **C — deployment owner isolation.** Sufficient only when verified process
  termination and storage-access revocation are ordered before replacement. In
  that form it is an operational realization of Option A, not merely a
  singleton-process convention.

Assumptions for Option A are a single authoritative local SQLite file, a
linearizable authority epoch, fail-closed control-plane health, bounded lease
time, verified old-owner termination or access revocation, and no shared
network filesystem. None of those infrastructure controls is implemented here.
Therefore stale-owner commits are **not demonstrably prevented in the current
application** and mutation-boundary fencing remains a production blocker.

## Workload identity, rotation, and revocation

`WorkloadIdentityVerifier` accepts only transport-verified evidence constructed
by a future authenticated transport adapter. It maps certificate fingerprint to
deployment, node, storage owner, roles, validity window, protocol range, and
audit correlation. Caller JSON and node names alone are never identities.

`WorkloadRevocationProvider` is an explicit dependency. Revocation-provider
outage makes identity readiness false; there is no anonymous fallback. Tests
cover overlapping old/new certificates, revocation of the old certificate
without invalidating the replacement, wrong deployment and owner, invalid
role, expiry, and protocol compatibility. Real certificate-chain validation,
mTLS termination, certificate issuance, and revocation distribution remain
outside this phase.

## Durable capability lifecycle

`ConnectionCapabilityProvider` now abstracts issuance, redemption, and
revocation. The disposable `DurableConnectionCapabilityStore` persists only
authorization claims: capability ID, deployment, node, database profile,
purpose, authority epoch, timestamps, and lifecycle status. It never stores
SQL credentials and creates neither a registry nor a storage-generation
counter.

Issuance, single redemption, and revocation use explicit `BEGIN IMMEDIATE`
transactions. Schema version/checksum and SQLite integrity are verified on
open. Tests cover restart after issuance, restart after redemption and
revocation, expiry, replay, wrong/current epoch, two independent redemption
workers, and corrupted metadata. The epoch supplied to redemption must come
from the trusted current authority provider; caller-supplied epoch data is not
authoritative.

In production, capability state and authority recovery records require a
documented recovery point. They need not share distributed atomicity, but
restoring capability state older than authority state must fail closed or
invalidate all outstanding capabilities.

## Credential-delivery authorization

Capability issuance, capability redemption, credential retrieval, and
credential delivery remain separate steps. `CredentialDeliveryAuthorizer`
checks verified deployment, node, purpose, and runtime role before delivery.
It returns no credential and contacts no secret provider.

The recommended default production profile is an external secrets provider
using mTLS/workload identity, short-lived recipient-bound delivery, centralized
rotation/revocation, audit redaction, and fail-closed offline behavior. A
recipient-encrypted application channel is a fallback only after key custody,
memory handling, worker recycling, and platform-specific transport have been
qualified. No business SQL proxy is proposed.

## API-key expiration migration status

The inactive version-7 schema migration adds nullable `api_keys.expires_at`,
its status index, repository mapping, and fail-closed authentication semantics.
Existing rows remain non-expiring (`NULL`) and revoked keys remain invalid
regardless of expiration. Values use canonical `DATE_ATOM` UTC timestamps with
the `+00:00` suffix; malformed or non-UTC timestamps are rejected.

The migration remains offline and inactive. Production startup never applies
it automatically, and the operational JSON authority and repository factory
are unchanged.

## Crash, replacement, and provider recovery

- An expired lease or unavailable provider denies new guarded mutations.
- Owner transfer increments the epoch; the superseded owner cannot renew it.
- A paused worker rejected by the final guard rolls back its mutation.
- A capability redeemed or revoked before restart remains so after restart.
- Secret-delivery interruption remains unrecoverable when only a one-way API
  key hash was committed; revoke and rotate rather than reconstruct.
- Provider recovery does not lower an epoch or silently restore revoked
  identities/capabilities.

These rules do not create distributed atomicity. An authority/capability backup
and recovery procedure must restore a consistent authority floor and revoke
capabilities whose issuance point cannot be proved.

## Linux and Windows qualification requirements

Linux qualification requires real Ubuntu and Nginx/PHP-FPM, a local SQLite
filesystem, dedicated non-login storage-owner identity, least-privilege file
mode/ownership, reliable process drain/termination, access revocation before
replacement, restart and crash tests, provider timeout evidence, and backup
recovery. Container or WSL evidence does not substitute for the target host.

Windows qualification requires real Windows Server, IIS/PHP FastCGI, local
NTFS, a dedicated service identity, explicit ACL inheritance and denial tests,
worker drain/termination, access-token revocation before replacement, restart
and crash tests, provider timeout evidence, and backup recovery. WSL2 does not
qualify NTFS, IIS, FastCGI, or Windows service behavior.

Both platforms must prove no network-share SQLite, bounded provider calls,
fail-closed readiness, log/diagnostic redaction, certificate rotation and
revocation, filesystem fencing, and deterministic operator recovery.

## Test evidence and unresolved blockers

Focused synthetic tests exercise valid authority, lease expiry, transfer before
and during a transaction, transfer at the final in-process check, provider
failure, delayed stale workers, competing owners, permit replay, epoch rollback,
provider recovery, verified identity rotation/revocation, delivery denial,
durable capability concurrency/restart/revocation/expiry, schema mismatch,
SQLite rollback, and legacy API-key compatibility. No network listener, SQL
Server connection, live credential, real certificate, or OS service is used.

Production remains blocked on infrastructure-enforced storage fencing, a real
external authority service, real mTLS and revocation, selected secrets provider,
cross-platform host qualification, production capability-store placement and
backup, the versioned API-key expiration migration, and an approved activation
and recovery runbook.
