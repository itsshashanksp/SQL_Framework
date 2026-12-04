<?php

require_once __DIR__ . '/../InternalSchema.php';
require_once __DIR__ . '/../SqliteStorageMetadata.php';

/**
 * Read-only aggregation contract for a future standalone cutover command.
 * It validates evidence shape only; it does not create, migrate, activate, or
 * route storage and is deliberately absent from production entry points.
 */
final class StandaloneSqliteReadiness
{
    public const DEPLOYMENT_PROFILE = 'single_server_sqlite';
    public const SOURCE_FRESH_INSTALL = 'fresh_install';
    public const SOURCE_JSON_MIGRATION = 'json_migration';

    /** @return array{eligible:bool,profile:string,sourceType:string,blockers:list<string>,authoritativeBackend:string} */
    public function evaluate(SqliteStorageMetadata $metadata, array $evidence): array
    {
        $blockers = [];
        $profile = $evidence['deploymentProfile'] ?? null;
        $sourceType = $evidence['sourceType'] ?? null;
        if ($profile !== self::DEPLOYMENT_PROFILE) $blockers[] = 'deployment_profile_unsupported';
        if (!in_array($sourceType, [self::SOURCE_FRESH_INSTALL, self::SOURCE_JSON_MIGRATION], true)) {
            $blockers[] = 'source_type_invalid';
        }
        if ($metadata->state !== 'cutover_ready') $blockers[] = 'storage_not_cutover_ready';
        if ($metadata->schemaVersion !== InternalSchema::latestVersion()) $blockers[] = 'schema_incomplete';
        if ($metadata->installationId === null) $blockers[] = 'installation_identity_missing';
        foreach (['schemaValidated', 'domainsValidated', 'credentialsValidated'] as $flag) {
            if (($evidence[$flag] ?? null) !== true) $blockers[] = self::snake($flag) . '_missing';
        }
        foreach (['writerDrainEvidenceFingerprint', 'backupRecoveryEvidenceFingerprint',
            'operatorApprovalFingerprint'] as $field) {
            if (!self::fingerprint($evidence[$field] ?? null)) $blockers[] = self::snake($field) . '_invalid';
        }
        if ($sourceType === self::SOURCE_JSON_MIGRATION) {
            foreach (['sourceSnapshotFingerprint', 'migrationAttestationFingerprint'] as $field) {
                if (!self::fingerprint($evidence[$field] ?? null)) $blockers[] = self::snake($field) . '_invalid';
            }
        }
        if (($evidence['conflictingActivation'] ?? null) !== false) $blockers[] = 'conflicting_activation';

        return [
            'eligible' => $blockers === [],
            'profile' => is_string($profile) ? $profile : 'invalid',
            'sourceType' => is_string($sourceType) ? $sourceType : 'invalid',
            'blockers' => $blockers,
            'authoritativeBackend' => 'sqlite',
        ];
    }

    private static function fingerprint(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1;
    }

    private static function snake(string $value): string
    {
        return strtolower((string)preg_replace('/(?<!^)[A-Z]/', '_$0', $value));
    }
}
