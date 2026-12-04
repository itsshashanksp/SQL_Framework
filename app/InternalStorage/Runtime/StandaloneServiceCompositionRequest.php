<?php

require_once __DIR__ . '/SqliteRuntimeCompositionRequest.php';
require_once __DIR__ . '/../Qualification/StandaloneSqliteReadiness.php';

final class StandaloneServiceCompositionRequest
{
    public function __construct(
        public readonly string $deploymentProfile,
        public readonly SqliteRuntimeCompositionRequest $storage,
        public readonly string $temporaryDirectory
    ) {
        if ($deploymentProfile !== StandaloneSqliteReadiness::DEPLOYMENT_PROFILE
            || !is_dir($temporaryDirectory) || !is_writable($temporaryDirectory)
            || !in_array($storage->writerClass, ['api', 'admin', 'sqlParser'], true)) {
            throw new InternalStorageException('standalone_service_composition_input_invalid');
        }
    }
}
