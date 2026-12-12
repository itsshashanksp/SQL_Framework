# SOP-005 — Database administration

## Document control

| Field | Value |
|---|---|
| SOP identifier | SOP-005 |
| Revision | 1.0-draft |
| Document status | Draft |
| Responsible role | Framework System Administrator and database administrator |
| Approval status | Pending organizational approval |
| Effective date | Not assigned |
| Review requirements | Review after registry, ODBC, TLS, or SQL permission changes |

## 1. Purpose

Safely manage SQL Server profiles, logical databases, credentials, default
selection, and runtime availability.

## 2. Scope

Framework registry and connectivity. It does not start/stop SQL Server, create a
connection pool, or perform SQL Server backup.

## 3. Responsibilities

The System Administrator manages Framework configuration. The DBA supplies
server facts, login policy, least-privilege grants, and business-data recovery.

## 4. Prerequisites

Approved database, network route, compatible ODBC driver, TLS decision, SQL
identity, existing encryption key, application backup, and protected Admin access.

## 5. Required permissions

Admin `admin.manage` plus only the SQL Server permissions needed for the intended
queries, metadata, routines, and writes.

## 6. Safety considerations

Use logical IDs, never credentials in documents. Add and test profiles disabled
before enabling. Same-server cross-database reads do not authorize cross-server
or distributed writes.

## 7. Execution procedure

1. Create and verify an application backup and confirm the encryption key is available.
2. In Admin, save a disabled server profile with approved host, port, authentication, driver, TLS, trust, and timeout settings.
3. Test the server profile against its `master` catalog without enabling it.
4. Add a logical database referencing that profile, using the exact SQL Server catalog and an approved stable ID.
5. Test the database while disabled; correct connectivity, authentication, TLS, or permission errors before continuing.
6. Enable the profile/database, set the default only when approved, and use Connect to open/close a test connection and enable request availability.
7. Verify `metadata.databases`, detailed health, a least-privilege read, and any intentionally supported routine/write path.
8. To remove access, Disconnect first, then disable or delete only when dependency review permits it.

## 8. Validation

Confirm encrypted registry shape, enabled/default state, availability, health,
metadata, safe errors, access scopes, and database-login permissions.

## 9. Expected results

The logical ID resolves only to its approved catalog/profile; credentials remain
encrypted; disabled/disconnected databases reject new data requests safely.

## 10. Failure handling

Leave or return the database to disconnected/disabled. Use safe reason codes and
database logs; do not relax TLS or grants merely to pass a test.

## 11. Rollback or recovery

Restore the prior verified application configuration with its matching key,
reconnect only after validation, and use the DBA recovery procedure for SQL data.

## 12. Escalation criteria

Escalate authentication, certificate trust, collation, permission, registry
integrity, cross-database, or data-integrity failures to the responsible owner.

## 13. Related documentation

[Database integration](../Database-Integration.md), [access
scopes](../Access-Scopes.md), and [SOP-006](SOP-006-Backup-and-Recovery.md).

## 14. Revision history

| Revision | Date | Summary | Approval |
|---|---|---|---|
| 1.0-draft | Not assigned | Initial stable-product handover procedure | Pending |
