# System requirements

These requirements describe the supported stable product. They do not prescribe
unverified CPU, memory, storage, throughput, retention, RTO, or RPO values;
operators must establish those values from workload and organizational policy.

## PHP runtime

- PHP 8.2 or newer.
- Required extensions: JSON, OpenSSL, session, and ODBC.
- OPcache is required for the documented production configuration.
- The SQL Parser does not need ODBC or database credentials when isolated in its
  own worker boundary.
- No Composer or npm dependency installation is required by this backend.

Use a maintained runtime compatible with the selected operating system and web
server. The bundled development runtime is not the IIS or PHP-FPM production
runtime.

## Database connectivity

- Microsoft SQL Server is the supported database engine.
- Install a compatible Microsoft ODBC Driver for SQL Server and the PHP ODBC
  extension.
- Provide TCP connectivity from API/Admin workers to each registered SQL Server.
- Choose SQL Server or Windows authentication as supported by the host model.
- Grant the login only the tables, views, routines, and write permissions the
  deployment intends to expose.
- Use SQL Server-native backup and restore for business data.

## Supported hosting models

| Platform | Production model | Procedure |
|---|---|---|
| Windows | IIS, URL Rewrite, PHP FastCGI, HTTPS | [SOP-001](sop/SOP-001-Windows-IIS-Deployment.md) |
| Linux | Nginx, PHP-FPM, HTTPS | [SOP-002](sop/SOP-002-Linux-Nginx-Deployment.md) |
| Development | PHP built-in server on loopback | [Local development](guides/Local-Development.md) |

Production deployment must verify the actual target host. Repository tests
validate templates and application behavior but do not qualify certificates,
DNS, firewall policy, OS ACLs, or live SQL Server behavior.

## Filesystem and runtime directories

The PHP worker requires:

- read/execute access to application code;
- a dedicated external runtime-configuration directory selected by
  `GENERIC_RUNTIME_CONFIG_DIR`;
- writable external directories for logs, security state, sessions, runtime
  state, backups, and temporary files as configured;
- support for local advisory file locking and atomic rename/replacement;
- restrictive access to encryption and backup-signing keys.

All workers for one installation must use the same local runtime files. The
stable implementation does not provide distributed locks or shared multi-host
session/rate-limit state. Network filesystems with unreliable locking are not
supported for operational state.

## Network and TLS

- Production client traffic must use HTTPS.
- IIS or Nginx owns certificates, HTTP-to-HTTPS redirects, HSTS, and static-file
  security headers.
- The Admin Console must remain loopback-only or behind an equivalently protected
  administrative boundary.
- The SQL Parser should remain internal and has no Admin authentication layer.
- CORS origins must be exact approved origins; wildcard credentialed CORS is not
  supported.

## Validation

Before acceptance, run `php scripts/validate-production.php`, the complete test
suite, health checks, and the relevant deployment SOP. See
[deployment and operations](Deployment-and-Operations.md) and
[testing](Testing.md).
