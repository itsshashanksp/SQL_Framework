<?php

require_once __DIR__ . '/MigrationSourceSet.php';
require_once __DIR__ . '/../../Security/DatabaseCredentialEncryption.php';

final class OfflineMigrationRequest
{
    public function __construct(
        public readonly MigrationSourceSet $sources,
        public readonly string $destinationPath,
        public readonly DatabaseCredentialEncryption $databaseEncryption,
        public readonly string $maintenanceConfirmation,
        public readonly string $maintenanceLockPath,
        public readonly string $maintenanceEvidencePath,
        private readonly string $maintenanceAuthenticationKey,
        public readonly string $attestationPath,
        private readonly string $attestationAuthenticationKey
    ) {
        if ($maintenanceConfirmation !== 'offline_maintenance_confirmed'
            || $maintenanceAuthenticationKey === '' || $attestationAuthenticationKey === '') {
            throw new MigrationException('offline_migration_request_invalid');
        }
    }

    public function maintenanceKey(): string { return $this->maintenanceAuthenticationKey; }
    public function attestationKey(): string { return $this->attestationAuthenticationKey; }
}
