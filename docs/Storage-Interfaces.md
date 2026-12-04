# Internal storage interfaces

Framework uses domain-specific storage interfaces to separate application
operations from the current JSON persistence mechanism. This is a compatibility
foundation for a future internal SQLite control store. Inactive SQLite domain
repositories now implement the same contracts for isolated verification;
activation is not implemented. Explicit provisional JSON shadow migration is
available only through the separate Phase 3.5 migration subsystem.

## Interface mapping

| Storage contract | Operational JSON implementation | Inactive SQLite implementation |
|---|---|---|
| `InstallationStorage` | `InstallationRepository` | `SqliteInstallationRepository` |
| `UserStorage` | `AuthRepository` | `SqliteUserRepository` |
| `ApiKeyStorage` | `ApiKeyRepository` | `SqliteApiKeyRepository` |
| `AuthorizationStorage` | `AuthorizationRepository` | `SqliteAuthorizationRepository` |
| `AdminConfigurationStorage` | `AdminConfigurationRepository` | `SqliteAdminConfigurationRepository` |
| `DatabaseRegistryStorage` and `DatabaseRegistryReader` | `DatabaseRegistry` | `SqliteDatabaseRegistry` |
| `DatabaseAvailabilityStorage` | `DatabaseAvailabilityManager` | `SqliteDatabaseAvailabilityManager` |
| `ApplicationRuntimeStorage` | `ApplicationRuntimeManager` | `SqliteApplicationRuntimeManager` |

The existing JSON classes implement these contracts directly. Their constructors,
paths, array shapes, validation, legacy migrations, file locks, atomic writes,
and database-credential encryption are unchanged.

`StorageRepositoryFactory` is the current JSON-only composition boundary. Its
`context()` method creates an immutable `InternalStorageContext` containing all
eight contracts from one operational backend. If
`GENERIC_INTERNAL_STORAGE=sqlite` is selected, both individual repository
resolution and context creation fail explicitly because SQLite activation is
not implemented; neither path falls back, creates a database, or migrates data.

Tests may explicitly construct `InternalStorageContext` from the inactive
SQLite repositories after initializing a temporary schema themselves. That is
dependency injection, not factory selection, and cannot make SQLite
operational.

Phase 3.5 migration code composes the inactive SQLite repositories with one
shared transaction manager. It is a separate, explicit shadow-copy workflow and
does not alter interface selection or request composition. Internal storage is
also separate from `database/drivers/DatabaseDriverInterface.php`; the
application `SQLiteDriver.php` skeleton is not an internal-storage
implementation and remains unchanged.

Existing public constructor calls remain supported. Setup, authentication,
user management, API-key management, authorization, Admin management, database
directory/resolution, database administration, runtime middleware, and process
management accept the relevant storage contracts. Compatibility defaults route
through `StorageRepositoryFactory`, which still creates the same JSON adapters.

## Phase 3.7B-1 composition status

The following consumers no longer construct concrete internal JSON repositories
as their default dependency:

- `SetupService`, `AuthService`, `UserManagementService`, `ApiKeyService`, and
  `AuthorizationService`;
- `AuthenticationMiddleware`, `ApplicationRuntimeMiddleware`, and
  `DatabaseAvailabilityMiddleware`;
- `AdminService`, `DatabaseAdministrationService`, `ApiProcessManager`, and
  `SqlParserProcessManager`;
- `DatabaseDirectory` and `DatabaseContextResolver`;
- registry access in `ApplicationHealthMonitor`, Admin configuration access in
  `SecurityConfiguration`, and backup-schedule configuration in
  `BackupRecoveryService`;
- eligible runtime/status CLI utilities.

Injection remains constructor-local and explicit. There is no mutable global
service locator. Existing positional constructor signatures remain compatible;
new optional dependencies were appended where necessary.

`InternalStorageBypassTest` statically scans production PHP sources for direct
construction of the eight JSON implementations, `JsonFileStore` access,
runtime-domain path/bootstrap access, and direct filesystem operations naming a
domain file. Diagnostics contain file, line, bypass kind, and source text. Its
reviewed allowlist distinguishes:

- the eight JSON adapters and JSON-only factory;
- explicit legacy import, backup/restore, and registry migration;
- inactive SQLite validators that reuse established document validators;
- remaining JSON health checks and access-scope subject inventory;
- legitimate non-domain JSON such as dashboard configuration, rate-limit
  state, process state, and backup operational status.

`access-scopes.json` is deliberately absent from the eight-domain patterns. It
remains deployment-owned immutable policy.

### Remaining direct JSON work

Phase 3.7B-1 does not change startup or production routing. The launchers and
HTTP entry points still rely on compatibility defaults rather than constructing
one shared request/process context. `ApplicationHealthMonitor` still validates
the live JSON files directly, `ApplicationBackupManager` remains the legacy
JSON backup/restore implementation, and `RuntimeConfiguration::ensure()` plus
the explicit JSON bootstrap/registry migration tools remain active. The
encryption-key preparation utility and the read-only access-scope subject
inventory also retain reviewed legacy registry/domain reads.

These paths are allowlisted with reasons so a new bypass fails the static
guard. Later phases must add SQLite identity/generation and health boundaries,
runtime composition, offline migration, authority, active backup/restore, and
eventual JSON runtime retirement. Production activation remains disabled.

## Phase 3.7B-2 identity and transaction status

The SQLite implementations now route every domain mutation through
`SqliteTransactionManager::write()`. The shared owner transaction advances one
global storage generation for any number of nested repository mutations and
rolls that increment back with the data. Reads, explicit no-op transactions,
schema migrations, and failed operations do not advance it.

Schema-v6 storage metadata provides a random database identity, installation
binding, lifecycle state, generation, and nullable activation/authority fields.
The inactive authority validator is deliberately outside
`InternalStorageContext`: it validates external deployment authority before a
future context may be composed, but it neither selects SQLite nor publishes an
authority record. The operational factory remains JSON-only.

## Why the contracts are domain-specific

A generic key/value interface would conceal important differences between
users, API keys, authorization, runtime controls, and the database registry.
The domain contracts preserve existing operations and leave validation with
the domain that owns it. Static JSON utilities and file paths are deliberately
not part of the future storage contracts.

## Future transaction boundaries

SQLite implementation work must provide shared transactions for operations
that currently span files or related domains:

1. **Initial setup:** creating the first user and marking installation state
   initialized must commit or roll back together.
2. **Users and API keys:** owner deletion or identity changes must preserve API
   key ownership and revocation rules.
3. **Authorization:** role definitions, permissions, public assignments, user
   roles, and API-key roles require one consistent authorization snapshot.
4. **Database administration:** registry changes, default-database rules, and
   availability-row removal must remain consistent.
5. **Configuration import:** all validated JSON domains must be imported in one
   transaction before storage authority changes.
6. **Backup restore:** staged configuration replacement and post-restore
   validation require rollback to the previous complete state on failure.

The inactive SQLite implementations share `SqliteTransactionManager`. Every
mutation uses an immediate write transaction; nested repositories join the
owner transaction and a nested failure prevents the outer commit. Callers can
pass one connection and manager to several repositories for atomic
cross-domain work. No transaction may include SQL Server or network work.

For multi-server analysis, these PHP interfaces remain local semantic
contracts: their PDO objects and `update(callable)` methods are not wire-safe.
The isolated Phase 3.7B-10 catalog replaces callable mutations with typed
commands without modifying these interfaces or production composition. See
[`Internal-Storage-Distributed-Protocol.md`](Internal-Storage-Distributed-Protocol.md).

Validation remains domain-owned: SQLite repositories delegate public document
validation to the established JSON repository validators before persistence,
then relational constraints protect identifiers, roles, references, and
uniqueness. Current JSON operations retain their established file locks and
explicit recovery behavior.

These SQLite classes are not returned by `StorageRepositoryFactory` and are
not constructed by application request paths. Tests create an isolated schema
explicitly and seed required configuration; repositories never create a file
or schema themselves.

## Phase 3.7B-4 inactive runtime composition

`SqliteStorageContextBuilder` is now the single mapping from one PDO SQLite
connection and shared transaction manager to the eight interfaces. The fresh
installer and inactive runtime composer both reuse it.

`SqliteRuntimeComposer` validates an explicitly named, existing `active`
database and its exact authenticated external authority record before returning
that immutable context. It has no backend selector and no JSON branch. It is
not used by `StorageRepositoryFactory`, startup scripts, HTTP entry points, or
CLI runtime paths. Existing services can already receive all eight members by
constructor injection, as covered by composition tests.

`SqliteRuntimeInspector` provides a distinct read-only `cutover_ready` check and
never returns an operational context. Its immutable connection requires a
checkpointed database and never creates sidecars.

Remaining production boundaries still use compatibility defaults and therefore
JSON: HTTP/Admin/SQL Parser bootstrap, launch and runtime-control scripts,
health/production readiness, legacy backup/restore, and any constructor called
without an injected domain contract. These paths must be changed only in the
later coordinated activation phase; B4 adds no production routing.

Phase 3.7B-5 adds no storage interface or production implementation. Its
offline coordinator imports through the same eight SQLite repositories and
shared transaction manager. Maintenance evidence, migration attestation, and
authority records remain external authenticated control documents. The JSON
factory and all compatibility constructor defaults are unchanged.

## Current boundaries

Access scopes, SQL Resources, dashboard JSON, static PHP configuration,
process state, health caches, logs, backup archives, environment variables,
cryptographic keys, and PHP sessions remain outside the interface-backed
internal configuration store.
