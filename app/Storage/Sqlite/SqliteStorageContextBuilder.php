<?php

require_once __DIR__ . '/../InternalStorageContext.php';
require_once __DIR__ . '/SqliteInstallationRepository.php';
require_once __DIR__ . '/SqliteUserRepository.php';
require_once __DIR__ . '/SqliteApiKeyRepository.php';
require_once __DIR__ . '/SqliteAuthorizationRepository.php';
require_once __DIR__ . '/SqliteAdminConfigurationRepository.php';
require_once __DIR__ . '/SqliteDatabaseRegistry.php';
require_once __DIR__ . '/SqliteDatabaseAvailabilityManager.php';
require_once __DIR__ . '/SqliteApplicationRuntimeManager.php';

/** One canonical mapping from a process-local SQLite connection to eight domains. */
final class SqliteStorageContextBuilder
{
    public static function build(
        PDO $connection,
        SqliteTransactionManager $transactions,
        ?DatabaseCredentialEncryption $encryption = null
    ): InternalStorageContext {
        $registry = new SqliteDatabaseRegistry($connection, $transactions, $encryption);
        return new InternalStorageContext(
            new SqliteInstallationRepository($connection, $transactions),
            new SqliteUserRepository($connection, $transactions),
            new SqliteApiKeyRepository($connection, $transactions),
            new SqliteAuthorizationRepository($connection, $transactions),
            new SqliteAdminConfigurationRepository($connection, $transactions),
            $registry,
            new SqliteDatabaseAvailabilityManager($connection, $transactions, $registry),
            new SqliteApplicationRuntimeManager($connection, $transactions)
        );
    }
}
