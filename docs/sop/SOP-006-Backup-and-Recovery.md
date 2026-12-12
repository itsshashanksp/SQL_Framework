# SOP-006 — Backup and recovery

## Document control

| Field | Value |
|---|---|
| SOP identifier | SOP-006 |
| Revision | 1.0-draft |
| Document status | Draft |
| Responsible role | Application backup operator and database administrator |
| Approval status | Pending organizational approval |
| Effective date | Not assigned |
| Review requirements | Review after backup-format, key, registry, or recovery changes |

## 1. Purpose

Create, verify, retain, and restore Framework application configuration while
preserving the separate recovery responsibilities for SQL Server data and keys.

## 2. Scope

Application backup format 4, preview/staged recovery, signing, and configuration
restore. SQL Server business data and external secret recovery are dependencies,
not archive contents.

## 3. Responsibilities

The application backup operator manages Framework recovery points; the security
operator protects encryption/signing keys; the DBA manages SQL Server backups.

## 4. Prerequisites

Healthy configuration, protected backup root, available signing/encryption keys,
sufficient space, approved retention/transfer policy, and an independently tested
SQL Server backup plan. RTO, RPO, schedule, and retention require organizational approval.

## 5. Required permissions

System Administrator for Admin backup actions and narrowly scoped filesystem or
scheduler access for the backup identity.

## 6. Safety considerations

Application archives contain sensitive hashed identities and encrypted database
credentials. They exclude encryption/signing keys, sessions, logs, runtime
state, other backups, and SQL Server data. Store keys separately.

## 7. Execution procedure

1. Confirm health, key availability, backup root protection, free space, and the separate SQL backup state.
2. Create a manual recovery point in Admin or run the documented CLI command for an authorized scheduled task.
3. Let the application atomically finalize and re-verify the signed archive; never edit archive contents.
4. Record the recovery-point ID, version, trigger, creation time, storage location, and organizational retention classification without recording secrets.
5. Copy off-host only through an approved protected channel and verify the copy before retention processing.
6. For recovery, preserve current state, obtain matching external keys, preview the archive, review compatibility and changes, then use staged restore.
7. Recycle/reload workers if required and validate configuration, authentication, database registry, health, and expected access.
8. Restore SQL Server business data through the independent DBA procedure when the incident includes data loss.

## 8. Validation

Verify signature, hashes, manifest, schema versions, safe paths, recovery-point
identity, restored health, encrypted registry access, and application behavior.

## 9. Expected results

A signed, verified configuration recovery point exists and is recoverable only
with separately protected keys. SQL data protection remains independently proven.

## 10. Failure handling

Do not overwrite good state with an unverified archive. Quarantine corrupt or
unexpected artifacts, preserve logs/request IDs, and investigate key, schema,
permission, space, or storage failures.

## 11. Rollback or recovery

Restore the pre-operation recovery point if a staged restore fails. Reapply the
matching keys and validate. Invoke DBA recovery for SQL Server data.

## 12. Escalation criteria

Escalate signature/hash mismatch, missing key, suspected archive disclosure,
restore incompatibility, repeated backup failure, or inability to meet approved
recovery objectives.

## 13. Related documentation

[Backup contract](../Backup-and-Recovery.md), [configuration
reference](../Configuration-Reference.md), and [security architecture](../Security-Architecture.md).

## 14. Revision history

| Revision | Date | Summary | Approval |
|---|---|---|---|
| 1.0-draft | Not assigned | Initial stable-product handover procedure | Pending |
