# Credential security and trust boundaries

## Status

Phase 3.7B-13 completes protocol conformance for all 26 operations through the
actual schema-v6 SQLite repositories. The credential channel, one-time delivery
mailbox, capability issuer, workload mapping, and fencing evidence remain
synthetic test contracts. They are not production authentication, encryption
infrastructure, or authorization to activate SQLite.

JSON remains operational. No production route, listener, startup component,
repository factory, application database driver, or SQL Server connection uses
these contracts.

## Four completed protocol operations

| Operation | Repository integration | Protocol status | Production status |
|---|---|---|---|
| `api_keys.create` | Server-generated ID/secret, existing API-key validation and repository persistence | Implemented with synthetic encrypted first delivery | Blocked on approved recipient identity and delivery provider |
| `database_registry.save_server` | Recipient-bound input is decrypted locally; existing `saveServer` validates plaintext and encrypts it at rest | Implemented with synthetic recipient channel | Blocked on production authenticated transport/key custody |
| `database_registry.save_database` | Recipient-bound catalog input is decrypted locally; existing `saveDatabase` enforces parent/reference and encrypts it at rest | Implemented with synthetic recipient channel | Same production transport blocker |
| `database_registry.connection_capability` | Validates the actual registry profile and issues a bounded authorization artifact | Implemented with synthetic issuer | Blocked on production issuer/redemption and credential-delivery profile |

No operation accepts PHP closures or arbitrary SQL. The transport ciphertext is
not an existing registry envelope and cannot be copied directly into registry
storage. Repository-owned encryption remains the only at-rest credential
representation.

## API-key creation and first delivery

The typed request contains owner ID, display name, one existing API-key role,
declared role scope, nullable expiration, and the delivery recipient identity.
The storage owner:

1. authorizes the administrator workload;
2. verifies that the target owner exists and is enabled;
3. validates one supported role and matching declared scope;
4. generates a 16-hex ID and 256-bit random secret;
5. creates the established `gsk_<id>_<secret>` representation;
6. stores only the one-way password hash and 12-hex fingerprint through the
   existing API-key repository; and
7. commits the domain mutation, revision, audit metadata, safe idempotency
   result, and global generation advancement together.

The ordinary result contains only key ID, owner ID, revoked state, delivery ID,
and delivery status. Plaintext never enters SQLite protocol metadata, audit,
logs, errors, or normal response caches.

The synthetic mailbox encrypts the plaintext for the authenticated recipient
after the database commit. The recipient can redeem the envelope once. An
identical protocol retry returns the same safe delivery reference without
creating another key. `available` means publication completed; it is not a
promise that a previously redeemed envelope remains available.

Database commit and external secret publication cannot be atomic. If the
process fails before publication, the durable outcome becomes
`unrecoverable`; the stored key must be revoked and replaced. A one-way hash
cannot reconstruct the secret. No exactly-once secret-delivery claim is made.

API-key expiration is governed by one backend-neutral policy. A missing or
`null` `expiresAt` value means that the key has no time-based expiration. A
non-null value must be an exact `DATE_ATOM` UTC timestamp ending in `+00:00`;
malformed or non-UTC values are rejected. A key is expired when the current
instant is equal to or later than `expiresAt`. JSON and SQLite repositories use
the same policy, and the SQLite column is protected by schema constraints.

## Registry credential mutation

`save_server` and `save_database` accept short-lived recipient-bound transport
envelopes. Authenticated claims bind the ciphertext to deployment, workload
node, authority epoch, purpose, nonce, issuance time, and expiration. The
synthetic channel rejects wrong audiences, purposes, epochs, expired claims,
tampering, and replay.

After local decryption, the adapter accepts exactly one typed value:

- `connection` for a server profile; or
- `catalog` for a logical database.

It then invokes the existing repository method. Existing connection validation,
physical-name validation, parent-server checks, bound AES-GCM at-rest encryption,
revision preconditions, idempotency, and global generation behavior remain
authoritative. Plaintext exists only briefly in process memory. Tests use
synthetic values and never contact SQL Server.

## Connection capabilities and credential delivery

A capability binds deployment, authenticated node, database profile, purpose,
authority epoch, expiry, and one-time redemption state. It is an authorization
artifact—not a SQL Server password, registry envelope, or connection proxy.
Audience mismatch, expiry, revocation, and replay fail closed.

Two production profiles remain possible:

### Model A: authorized short-lived delivery

The storage owner redeems a capability and sends credentials through a
recipient-bound encrypted channel. This works with Linux PHP-FPM and Windows
IIS/FastCGI without another secrets platform, but expands secret handling into
application workers. It requires certificate-bound encryption, memory
zeroization policy, strict expiry, rotation, revocation, logging exclusion, and
careful worker recycling.

### Model B: external secrets provider

The storage owner authorizes a capability while an independently operated
provider authenticates the workload and supplies the credential. This reduces
credential custody in the SQLite owner and generally improves centralized
rotation/revocation, but adds provider availability, platform integration,
identity federation, and operational dependencies.

Model B is preferred when a qualified provider exists. Model A is an allowed
future deployment profile only after recipient-bound transport and worker
secret-handling controls are qualified. This phase implements neither real
profile and does not build a SQL proxy.

## Workload identity and transport trust

The existing transport-neutral workload record binds certificate fingerprint,
node ID, deployment ID, roles, validity window, revocation state, and supported
protocol range. The mapper demonstrates expiry, revocation, and protocol-version
rejection. A production mTLS or equivalent boundary must additionally provide:

- authenticated certificate-chain validation and rotation overlap;
- immutable deployment/audience mapping;
- revocation distribution with bounded staleness;
- separation of runtime, administrator, operator, and storage-owner identities;
- certificate fingerprint mapping before dispatcher composition; and
- denial of identities outside their validity/protocol range.

No certificates, TLS listener, or network service are provisioned here.

## Authority and fencing

Every dispatcher request still validates deployment, database, installation,
owner, epoch, fencing-token digest, lease, external trust, conflicting-owner
state, lifecycle, and external-generation floor. Credential claims repeat the
relevant deployment, workload, purpose, and epoch bindings.

A pre-transaction lease check cannot prevent an owner from becoming stale
between validation and commit. Production safety requires an independent
linearizable provider whose monotonic fence is enforced at the authoritative
mutation boundary, including compare-and-advance semantics or an equivalent
write permit that a replaced owner cannot use. Capability redemption and secret
delivery must revalidate current authority rather than trusting only stored
claims. The synthetic provider does not supply those guarantees.

## Durable idempotency and secret reconciliation

Normal mutation results and idempotency metadata contain no plaintext API keys,
password hashes, SQL credentials, catalogs, or transport/registry envelopes.
Exact retries return the committed safe result. Conflicting payloads fail.
Concurrent duplicate requests serialize through the existing outer transaction.

Secret publication status may be updated after commit without advancing domain
generation. On restart, a lingering `pending` delivery with no encrypted
mailbox record becomes `unrecoverable`. Safe result retention does not make
secret delivery replayable.

Registry input envelopes are consumed during the authoritative mutation. An
exact retry is handled from durable idempotency before envelope redemption, so
it does not decrypt or mutate twice. Reusing the envelope under a new command is
rejected as replay.

## Evidence and limitations

Focused tests cover repository-backed API-key creation, exact retry, encrypted
one-time redemption, delivery loss, owner/scope/expiry validation, recipient
and envelope replay, registry encryption at rest, unauthorized mutation,
capability audience/expiry/replay, workload expiry/revocation, trust loss, and
secret-free idempotency.

Remaining production blockers are:

- provider selection and qualification for workload identity and revocation;
- mutation-boundary fencing rather than preflight-only lease validation;
- production recipient encryption or external secrets-provider integration;
- API-key expiry schema/repository support;
- secret lifecycle, rotation, memory handling, and recovery runbooks;
- capability persistence/revocation across owner restart;
- transport availability, audit, rate limiting, and cross-platform operations;
- production migration and activation approval.

Protocol completion must not be interpreted as production readiness.
