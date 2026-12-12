# SOP-007 — Upgrade and rollback

## Document control

| Field | Value |
|---|---|
| SOP identifier | SOP-007 |
| Revision | 1.0-draft |
| Document status | Draft |
| Responsible role | Release/deployment administrator |
| Approval status | Pending organizational approval |
| Effective date | Not assigned |
| Review requirements | Review for every Framework release |

## 1. Purpose

Upgrade Framework code and compatible configuration with a verified rollback path.

## 2. Scope

Single-host Windows or Linux releases. Version-specific migration requirements
remain authoritative in the matching upgrade guide and changelog.

## 3. Responsibilities

The release administrator owns artifacts and validation; system administrators
own the host; DBAs own SQL data protection; security reviewers approve sensitive changes.

## 4. Prerequisites

Approved artifact/checksum, release notes, upgrade guide, maintenance decision,
passing pre-production tests, verified application backup, SQL backup as needed,
current keys, and previous artifact/configuration.

## 5. Required permissions

Deployment/service permissions and System Administrator access for supported
configuration migration. Avoid granting the worker code-write access.

## 6. Safety considerations

Rehearse significant upgrades outside production. Do not mix frontend/backend
versions without compatibility confirmation. Never run undocumented migrations
or discard the only recoverable configuration.

## 7. Execution procedure

1. Record current version, commit/artifact identity, configuration schemas, health, and rollback locations.
2. Read the complete changelog and applicable versioned upgrade guide; resolve breaking IDs and client dependencies.
3. Run the complete automated suite and production validator against the candidate artifact.
4. Create and verify application configuration backup; confirm separate SQL backup when data risk exists.
5. Stop or drain traffic through the supported host mechanism; deploy code atomically to a new versioned location or controlled replacement.
6. Run supported configuration migration/bootstrap actions only as documented.
7. Reload/recycle PHP workers so OPcache cannot serve old code.
8. Validate syntax, configuration, liveness/readiness, Admin isolation, authentication, representative API operations, logs, and backup readiness.
9. Restore traffic and monitor using organizational acceptance criteria.

## 8. Validation

Confirm version, all required automated checks, routes/headers, health, database
selection, authentication/authorization, request IDs, and absence of new artifacts.

## 9. Expected results

All workers serve one approved version, configuration is valid and recoverable,
and supported clients continue according to documented compatibility.

## 10. Failure handling

Stop traffic restoration on failed migration, health, security, or contract
checks. Preserve evidence; do not patch production ad hoc.

## 11. Rollback or recovery

Repoint to the previous artifact, restore the compatible pre-upgrade application
backup where required, recycle workers, revalidate, and invoke DBA rollback only
through its separate procedure.

## 12. Escalation criteria

Escalate irreversible schema/configuration changes, client incompatibility,
security regression, data-integrity concern, or failed rollback.

## 13. Related documentation

[Changelog](../../CHANGELOG.md), [roadmap](../Roadmap.md), [V3 upgrade
guide](../upgrades/Upgrading-to-V3.md), and platform deployment SOPs.

## 14. Revision history

| Revision | Date | Summary | Approval |
|---|---|---|---|
| 1.0-draft | Not assigned | Initial stable-product handover procedure | Pending |
