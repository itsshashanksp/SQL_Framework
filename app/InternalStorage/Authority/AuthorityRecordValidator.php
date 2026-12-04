<?php

require_once __DIR__ . '/AuthorityRecord.php';
require_once __DIR__ . '/AuthorityFileReader.php';
require_once dirname(__DIR__) . '/SqliteStorageMetadata.php';

/** Inactive authentication and deployment/database binding validator. */
final class AuthorityRecordValidator
{
    public function __construct(private readonly ?AuthorityFileReader $files = null) {}

    public function validateFile(
        string $path,
        string $authenticationKey,
        SqliteStorageMetadata $metadata,
        string $deploymentInstallationId,
        string $expectedAuthorityId,
        int $expectedSchemaVersion
    ): AuthorityRecord {
        $record = AuthorityRecord::parse(($this->files ?? new AuthorityFileReader())->read($path));
        return $this->validate($record, $authenticationKey, $metadata, $deploymentInstallationId,
            $expectedAuthorityId, $expectedSchemaVersion);
    }

    public function validate(
        AuthorityRecord $record,
        string $authenticationKey,
        SqliteStorageMetadata $metadata,
        string $deploymentInstallationId,
        string $expectedAuthorityId,
        int $expectedSchemaVersion
    ): AuthorityRecord {
        if (strlen($authenticationKey) < 32) throw new InternalStorageException('authority_key_invalid');
        $expectedMac = hash_hmac('sha256', $record->authenticatedPayload(), $authenticationKey);
        if (!hash_equals($expectedMac, $record->signature())) {
            throw new InternalStorageException('authority_authentication_failed');
        }
        if (preg_match('/^[a-f0-9]{32}$/D', $expectedAuthorityId) !== 1
            || !hash_equals($expectedAuthorityId, $record->authorityId())
            || $metadata->authorityId === null
            || !hash_equals($metadata->authorityId, $record->authorityId())) {
            throw new InternalStorageException('authority_identity_mismatch');
        }
        if (!hash_equals($metadata->databaseId, $record->databaseId())) {
            throw new InternalStorageException('database_identity_mismatch');
        }
        if (preg_match('/^[a-f0-9]{64}$/D', $deploymentInstallationId) !== 1
            || $metadata->installationId === null
            || !hash_equals($deploymentInstallationId, $record->installationId())
            || !hash_equals($metadata->installationId, $record->installationId())) {
            throw new InternalStorageException('installation_identity_mismatch');
        }
        if ($record->schemaVersion() !== $expectedSchemaVersion
            || $metadata->schemaVersion !== $expectedSchemaVersion) {
            throw new InternalStorageException('authority_schema_mismatch');
        }
        if ($metadata->state !== $record->state() || $metadata->state !== 'active') {
            throw new InternalStorageException('authority_lifecycle_mismatch');
        }
        if ($metadata->generation < $record->minimumStorageGeneration()) {
            throw new InternalStorageException('storage_generation_stale');
        }
        if ($metadata->activationGeneration === null
            || $record->minimumStorageGeneration() < $metadata->activationGeneration) {
            throw new InternalStorageException('authority_generation_policy_stale');
        }
        if ($metadata->activatedAt === null || !hash_equals($metadata->activatedAt, $record->activatedAt())) {
            throw new InternalStorageException('authority_activation_mismatch');
        }
        return $record;
    }
}
