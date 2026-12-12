# Product overview

## Product identity

**Generic SQL REST API Framework** is a configurable PHP backend that exposes
Microsoft SQL Server data through an authenticated, authorized JSON API. The
short display name is **Framework**, and the public interface is the
**Framework API**. The current released version is `3.0.0`, as defined in
[`config/app.php`](../config/app.php).

The repository is licensed under the [MIT License](../LICENSE).

## Intended users

- Application developers integrate browser, reporting, or service clients.
- Backend maintainers extend validated requests, builders, and SQL Resources.
- System administrators deploy and operate the API, Admin Console, and SQL Parser.
- Database administrators grant the SQL Server login only the required rights.
- Security reviewers assess controls, evidence, and documented limitations.

## Components

| Component | Purpose | Exposure |
|---|---|---|
| Framework API | Validated JSON queries, SQL Resources, writes, metadata, and routines | Application clients |
| Admin Console | Setup, identities, database registry, settings, health, and application backup | Loopback or protected administrative boundary |
| SQL Parser / SQL-to-API JSON Generator | Converts supported SQL syntax into API JSON; never executes SQL | Internal developer boundary |
| Health endpoints | Lightweight liveness and readiness signals | Monitoring boundary |

## Supported capabilities

The stable product supports JSON Query Mode, reviewed read-only SQL Resources,
single-object write operations, metadata discovery, stored routines, managed
sessions and API keys, role permissions, access scopes, several logical SQL
Server databases, application-configuration backup, and structured operational
and security logging. See the [capability matrix](Capability-Matrix.md).

## Product boundaries

Microsoft SQL Server through PHP ODBC is the only supported database engine.
The MySQL, PostgreSQL, Oracle, and SQLite classes under `database/drivers/` are
empty compatibility stubs and are not supported integrations. The stable
product does not use SQLite for internal operational storage.

The framework does not provide arbitrary client SQL, SQL Server data backup,
database connection pooling, distributed runtime state, cross-server queries,
distributed writes, per-row or per-column authorization, infrastructure
monitoring, or process supervision. These and other boundaries are recorded in
[current limitations](Limitations.md).

## Deployment model

Production uses IIS with PHP FastCGI on Windows or Nginx with PHP-FPM on Linux.
The web server terminates TLS and owns process lifecycle. Runtime configuration,
logs, backups, sessions, and secrets reside outside public web roots. Local
development can use the included PHP built-in-server launchers.

## Related documentation

- [System requirements](System-Requirements.md)
- [Architecture](Architecture.md)
- [Security architecture](Security-Architecture.md)
- [Configuration reference](Configuration-Reference.md)
- [Database integration](Database-Integration.md)
- [Framework API reference](api/HTTP-API.md)
- [Deployment and operations](Deployment-and-Operations.md)
- [Operational SOPs](sop/README.md)
