<?php

require_once __DIR__ . '/StandaloneServiceCompositionRequest.php';
require_once __DIR__ . '/../../Backup/BackupOperations.php';
require_once __DIR__ . '/../Maintenance/TrustedMaintenanceController.php';

final class StandaloneOperationsCompositionRequest
{
    public function __construct(
        public readonly string $deploymentProfile,
        public readonly string $backend,
        public readonly StandaloneServiceCompositionRequest $services,
        public readonly BackupOperations $backup,
        public readonly TrustedMaintenanceController $maintenance
    ) {
        if($deploymentProfile!==StandaloneSqliteReadiness::DEPLOYMENT_PROFILE||$backend!=='sqlite'
            ||$services->deploymentProfile!==$deploymentProfile)throw new InternalStorageException('standalone_operations_composition_input_invalid');
    }
}
