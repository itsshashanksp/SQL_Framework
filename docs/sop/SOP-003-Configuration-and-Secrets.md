# SOP-003 — Configuration and secrets

## Document control

| Field | Value |
|---|---|
| SOP identifier | SOP-003 |
| Revision | 1.0-draft |
| Document status | Draft |
| Responsible role | Application configuration administrator |
| Approval status | Pending organizational approval |
| Effective date | Not assigned |
| Review requirements | Review after configuration-schema, secret-store, or deployment changes |

## 1. Purpose

Safely initialize, change, validate, and recover Framework runtime configuration and secrets.

## 2. Scope

External runtime JSON, environment settings, database-encryption key,
backup-signing key, session storage, permissions, and configuration backups.

## 3. Responsibilities

The configuration administrator performs supported changes; the security
operator governs secret custody; deployment administrators enforce host access.

## 4. Prerequisites

Approved change, current verified application backup, protected runtime path,
key-recovery arrangement, and access to the Admin Console or supported CLI.

## 5. Required permissions

System Administrator rights for Admin changes and narrowly scoped host/secret
permissions for files and worker environment. Do not share production keys with
ordinary application users.

## 6. Safety considerations

Never commit secrets, edit live JSON concurrently, expose runtime paths, or
replace a lost encryption key for existing ciphertext. Ordinary backups exclude
encryption/signing keys; protect them separately.

## 7. Execution procedure

1. Record the change and create/verify an application backup.
2. Confirm `GENERIC_RUNTIME_CONFIG_DIR` is external, protected, shared by the installation's workers, and writable only where required.
3. Set environment variables in the service/FastCGI/FPM configuration, not in source or a public `.env` file.
4. Use the Admin Console for supported settings, identity, database, runtime, CORS, and backup changes; use tracked examples only as structure references.
5. For database credentials, save through Admin so values are encrypted with the existing key and bound to their registry owner.
6. Apply service-environment changes by the platform's supported reload/recycle operation.
7. Run production validation and health checks; inspect logs without exposing values.

## 8. Validation

Validate JSON schemas, effective environment, restrictive permissions, encrypted
database entries, health, expected authentication/CORS behavior, and a verified
configuration backup.

## 9. Expected results

All workers read one valid configuration generation; secrets remain separate
and unreadable to unauthorized identities; previous configuration remains
recoverable.

## 10. Failure handling

Stop on validation, encryption, write, permission, or health failure. Preserve
the failed artifact and safe logs; do not repeatedly rewrite configuration.

## 11. Rollback or recovery

Restore the previous verified application backup and the matching externally
protected keys, reload workers, and revalidate. Lost keys require the approved
key-recovery process; generating a new key cannot decrypt old ciphertext.

## 12. Escalation criteria

Escalate suspected disclosure, missing key material, corrupted configuration,
unexpected schema migration, or inability to restore. Organizational contacts
and recovery objectives must be supplied separately.

## 13. Related documentation

[Configuration reference](../Configuration-Reference.md), [security
architecture](../Security-Architecture.md), and [SOP-006](SOP-006-Backup-and-Recovery.md).

## 14. Revision history

| Revision | Date | Summary | Approval |
|---|---|---|---|
| 1.0-draft | Not assigned | Initial stable-product handover procedure | Pending |
