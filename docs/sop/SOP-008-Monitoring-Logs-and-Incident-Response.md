# SOP-008 — Monitoring, logs, and incident response

## Document control

| Field | Value |
|---|---|
| SOP identifier | SOP-008 |
| Revision | 1.0-draft |
| Document status | Draft |
| Responsible role | Application operations administrator |
| Approval status | Pending organizational approval |
| Effective date | Not assigned |
| Review requirements | Review after health, logging, hosting, or incident-process changes |

## 1. Purpose

Monitor Framework health, inspect redacted logs, triage incidents, and recover
without exposing sensitive information.

## 2. Scope

Liveness, readiness, Admin detailed health, operational/audit logs, request IDs,
common application/database failures, and handoff to infrastructure/DB/security owners.

## 3. Responsibilities

Operations monitors and triages; system administrators own IIS/Nginx/FPM;
DBAs own SQL Server; security personnel own suspected security incidents.

## 4. Prerequisites

Approved monitoring locations, protected Admin/log access, log-retention and
time-synchronization policy, backup/recovery access, and organization-defined
severity/escalation contacts.

## 5. Required permissions

Public probes need no authentication. Detailed health requires System
Administrator access. Filesystem logs require read-only access to protected log
directories; incident responders receive only necessary privileges.

## 6. Safety considerations

Never copy credentials, cookies, API keys, session IDs, raw request bodies, or
encrypted-secret keys into tickets. Preserve evidence and request IDs; avoid
destructive cleanup during investigation.

## 7. Execution procedure

1. Monitor `/health/live` for process response and `/health/ready` for serving readiness using organization-defined intervals and thresholds.
2. On failure, record UTC time, host, boundary, status/code, request ID, recent change, and scope without recording secrets.
3. Check Admin detailed health when safely reachable; distinguish application, configuration, database, logging, encryption, process, and backup states.
4. Correlate the request ID across `logs/api`, `logs/admin`, `logs/database`, `logs/sqlparser`, and audit JSONL as applicable; also inspect IIS/Nginx/FPM/system logs.
5. Classify the owner: application/configuration, host/service/TLS, SQL connectivity/permissions, security, or client contract.
6. Use supported containment: disconnect/disable an affected database, disable an application boundary, revoke a key/session, or remove traffic only with appropriate authority.
7. Recover through SOP-003, SOP-005, SOP-006, SOP-007, or the platform deployment SOP; do not invent an ad hoc state edit.
8. Revalidate health and representative operations, then preserve a sanitized incident record and lessons under organizational policy.

## 8. Validation

Confirm probes, detailed health, expected log event and redaction, request-ID
correlation, restored operation, and no accidental secret disclosure.

## 9. Expected results

The incident is assigned to the correct boundary, safely contained, recovered
through a supported process, and documented without sensitive data.

## 10. Failure handling

If Admin or local logs are unavailable, use infrastructure logs and protected
offline inspection. Do not mark ready solely because liveness succeeds.

## 11. Rollback or recovery

Undo temporary containment only after the underlying issue is corrected and
validated. Restore configuration/code from verified recovery points; SQL data
recovery remains DBA-owned.

## 12. Escalation criteria

Immediately escalate suspected compromise, secret disclosure, authorization
bypass, data corruption/loss, repeated readiness failure, missing keys, or
unrecoverable backup. Severity, contacts, and response times require approval.

## 13. Related documentation

[Monitoring and health](../Monitoring-and-Health.md), [logging](../Logging.md),
[security architecture](../Security-Architecture.md), and [SOP-006](SOP-006-Backup-and-Recovery.md).

## 14. Revision history

| Revision | Date | Summary | Approval |
|---|---|---|---|
| 1.0-draft | Not assigned | Initial stable-product handover procedure | Pending |
