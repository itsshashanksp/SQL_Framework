<?php

require_once __DIR__ . '/StandaloneServiceGraphBuilder.php';
require_once __DIR__ . '/StandaloneServiceCompositionRequest.php';
require_once __DIR__ . '/SqliteRuntimeComposer.php';
require_once __DIR__ . '/../InternalSchema.php';
require_once __DIR__ . '/../SqliteConnectionFactory.php';
require_once __DIR__ . '/../SqliteStorageMetadata.php';

/**
 * Inactive service composition candidate. No production entry point references
 * this class and it cannot select or initialize a storage backend.
 */
final class StandaloneServiceComposer
{
    public function compose(StandaloneServiceCompositionRequest $request): StandaloneServiceGraph
    {
        $context = (new SqliteRuntimeComposer())->compose($request->storage);
        $configuration = (new SqliteRuntimePathValidator())->configuration($request->storage->databasePath);
        $connection = (new SqliteConnectionFactory($configuration))->openExistingReadOnly();
        $metadata = SqliteStorageMetadata::load($connection);
        if ($metadata->schemaVersion !== InternalSchema::latestVersion() || $metadata->installationId === null) {
            throw new InternalStorageException('standalone_service_schema_or_identity_invalid');
        }

        return (new StandaloneServiceGraphBuilder())->build(
            $context,
            $metadata,
            $request->deploymentProfile,
            $request->temporaryDirectory,
            $request->storage->writerClass
        );
    }
}
