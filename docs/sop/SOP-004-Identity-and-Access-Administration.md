# SOP-004 — Identity and access administration

## Document control

| Field | Value |
|---|---|
| SOP identifier | SOP-004 |
| Revision | 1.0-draft |
| Document status | Draft |
| Responsible role | System Administrator |
| Approval status | Pending organizational approval |
| Effective date | Not assigned |
| Review requirements | Review after authentication, role, API-key, or access-scope changes |

## 1. Purpose

Administer users, roles, frontend access, API keys, and access scopes using supported controls.

## 2. Scope

Local identities and API authorization. It excludes SQL Server login grants,
which are covered by SOP-005.

## 3. Responsibilities

The System Administrator performs approved changes; the access owner supplies
the required role/scope decision; security reviewers examine privileged access.

## 4. Prerequisites

Protected Admin access, authenticated System Administrator session, CSRF token,
approved identity and least-privilege request, and current backup.

## 5. Required permissions

`admin.manage` is required for backend identities, roles, and API keys;
`frontend.users.manage` governs frontend-user administration according to the
persisted actor/target policy.

## 6. Safety considerations

Never transmit API-key secrets after the one-time creation response, assign
broader roles as a workaround, or rely on frontend controls as authorization.

## 7. Execution procedure

1. Verify the requestor-approved identity, access domain, role, and scope.
2. Create or update the user through Admin; enable only the required backend role and/or frontend access.
3. For machine access, create a managed API key owned by an enabled user, select one permitted key role, and transfer the one-time secret through an approved secret channel.
4. Configure access scopes in `log-only`, review recorded needs, validate the file, then move to `enforce` only after approval.
5. Test one permitted and one prohibited operation without exposing object existence.
6. Disable/delete users or disable/revoke keys promptly when access ends. Password/role/status changes invalidate affected sessions through `authVersion`.
7. Review audit logs and record completion outside the product using the organization's process.

## 8. Validation

Confirm login/key authentication, effective role permissions, access-scope
enforcement, CSRF on session mutations, denial behavior, and audit events.

## 9. Expected results

Only the approved identity and role remain enabled; prohibited resources return
safe authorization failures; no secret appears in logs or documentation.

## 10. Failure handling

Disable or revoke newly changed access, preserve request IDs/audit evidence, and
restore configuration if the saved state is invalid.

## 11. Rollback or recovery

Revert the specific assignment or restore a verified configuration backup.
Rotate exposed API keys; never attempt to recover their plaintext secret.

## 12. Escalation criteria

Escalate suspected credential compromise, unexplained privileged access,
authorization bypass, or inability to revoke access.

## 13. Related documentation

[Authentication and authorization](../Authentication-and-Authorization.md),
[access scopes](../Access-Scopes.md), and [security architecture](../Security-Architecture.md).

## 14. Revision history

| Revision | Date | Summary | Approval |
|---|---|---|---|
| 1.0-draft | Not assigned | Initial stable-product handover procedure | Pending |
