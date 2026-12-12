# SOP-002 — Linux Nginx deployment

## Document control

| Field | Value |
|---|---|
| SOP identifier | SOP-002 |
| Revision | 1.0-draft |
| Document status | Draft |
| Responsible role | Linux deployment administrator |
| Approval status | Pending organizational approval |
| Effective date | Not assigned |
| Review requirements | Review before each PHP, Nginx, ODBC, OS, or Framework release change |

## 1. Purpose

Deploy Framework on one Linux host using Nginx and PHP-FPM without implying
target-host qualification.

## 2. Scope

PHP, ODBC, Nginx/FPM boundaries, filesystem permissions, environment, TLS,
setup, health validation, and rollback. It excludes SQL Server data backup.

## 3. Responsibilities

The Linux administrator owns host and service configuration; the DBA owns SQL
logins and grants; the security operator owns certificates, keys, origins, and
approved exposure.

## 4. Prerequisites

- Approved release and rollback artifacts.
- Supported Linux distribution with Nginx and PHP 8.2+ FPM packages.
- PHP JSON, OpenSSL, session, ODBC, and OPcache modules.
- Microsoft ODBC Driver for SQL Server and network reachability.
- Approved DNS, certificate, runtime paths, secrets, and SQL identity.

## 5. Required permissions

Use privileged host access only for packages, service definitions, ownership,
firewall, and TLS. Run PHP-FPM under a dedicated least-privilege identity.

## 6. Safety considerations

Do not copy live runtime JSON or keys from source control. Back up current
configuration and arrange DBA-owned SQL backup. Keep Admin loopback-only and
Parser internal. Never expose arbitrary PHP files through Nginx.

## 7. Execution procedure

1. Record current versions, service configuration, artifact checksum, and rollback location.
2. Install PHP 8.2+ FPM and required modules, Nginx, unixODBC, and a compatible Microsoft ODBC Driver using approved repositories.
3. Deploy code to a versioned, read-only application directory. Do not deploy development runtime state or secrets.
4. Create external directories for runtime configuration, logs, sessions, security state, backups, PHP errors, and temporary files. Grant only the FPM identity the required access.
5. Create separate FPM pools or equivalent isolated worker definitions for API, Admin, and SQL Parser. Set `GENERIC_APP_ENV=production` and the shared `GENERIC_RUNTIME_CONFIG_DIR`; expose `GENERIC_ADMIN_ENABLED=1` only to Admin. Provide encryption/signing keys only where required.
6. Start from `deployment/nginx-generic-reporting.conf.example`. Replace host, certificate, root, socket, and path placeholders. Preserve fixed entry-point routing, sensitive-path denial, body limits, headers, and loopback restrictions.
7. Validate with `nginx -t`, then reload Nginx and PHP-FPM through the host service manager.
8. Bootstrap runtime configuration using the documented CLI/setup path under the actual FPM identity where applicable.
9. Complete first Admin setup locally, configure exact CORS origins, save an encrypted SQL Server profile/database, test it while disabled, then enable/connect it.
10. Create and verify the first application-configuration backup. Establish separate DBA SQL Server backup and key-recovery arrangements.

## 8. Validation

Run `php scripts/validate-production.php`; verify PHP modules and effective INI;
check `/health/live` and `/health/ready`; inspect API/Admin/Parser/static routes,
TLS and security headers; confirm Admin/Parser exposure restrictions; test the
database from Admin; inspect permissions and logs under the worker identity.

## 9. Expected results

Only approved HTTPS routes are served, runtime state remains outside web roots,
health is successful, credentials are encrypted, and the worker has no broader
filesystem or SQL rights than required.

## 10. Failure handling

Do not continue acceptance after failed Nginx validation, FPM startup, TLS,
permission, route-isolation, configuration, health, or database checks. Use
systemd/journal, Nginx, PHP, and Framework logs with request IDs.

## 11. Rollback or recovery

Restore the previous Nginx/FPM configuration and code release, restore compatible
verified application configuration if needed, validate, reload services, and
repeat health checks. Database recovery remains DBA-owned.

## 12. Escalation criteria

Escalate unresolved service, certificate, firewall, secret, filesystem,
database authentication, or security-boundary failure. Contacts and response
times require organizational approval.

## 13. Related documentation

[System requirements](../System-Requirements.md), [deployment and
operations](../Deployment-and-Operations.md), [security
architecture](../Security-Architecture.md), and [SOP-006](SOP-006-Backup-and-Recovery.md).

## 14. Revision history

| Revision | Date | Summary | Approval |
|---|---|---|---|
| 1.0-draft | Not assigned | Initial stable-product handover procedure | Pending |
