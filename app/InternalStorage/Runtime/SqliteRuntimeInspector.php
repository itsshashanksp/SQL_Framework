<?php

require_once __DIR__ . '/SqliteRuntimeInspectionResult.php';
require_once __DIR__ . '/SqliteRuntimePathValidator.php';
require_once __DIR__ . '/SqliteRuntimeValidator.php';
require_once __DIR__ . '/../SqliteConnectionFactory.php';

/** Read-only staging inspection; it never authenticates or returns a context. */
final class SqliteRuntimeInspector
{
    public function inspectCutoverReady(
        string $databasePath,
        ?DatabaseCredentialEncryption $databaseEncryption = null
    ): SqliteRuntimeInspectionResult {
        $configuration = (new SqliteRuntimePathValidator())->configuration($databasePath);
        $connection = (new SqliteConnectionFactory($configuration))->openExistingImmutableReadOnly();
        $transactions = new SqliteTransactionManager($connection);
        $validated = (new SqliteRuntimeValidator())->validateDomains(
            $connection, $transactions, 'cutover_ready', $databaseEncryption
        );
        $metadata = $validated['metadata'];
        return new SqliteRuntimeInspectionResult(
            $metadata->state, $metadata->schemaVersion, $metadata->generation
        );
    }
}
