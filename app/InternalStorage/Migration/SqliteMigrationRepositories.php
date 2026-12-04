<?php

require_once __DIR__ . '/../../Storage/Sqlite/SqliteInstallationRepository.php';
require_once __DIR__ . '/../../Storage/Sqlite/SqliteUserRepository.php';
require_once __DIR__ . '/../../Storage/Sqlite/SqliteApiKeyRepository.php';
require_once __DIR__ . '/../../Storage/Sqlite/SqliteAuthorizationRepository.php';
require_once __DIR__ . '/../../Storage/Sqlite/SqliteAdminConfigurationRepository.php';
require_once __DIR__ . '/../../Storage/Sqlite/SqliteDatabaseRegistry.php';
require_once __DIR__ . '/../../Storage/Sqlite/SqliteDatabaseAvailabilityManager.php';
require_once __DIR__ . '/../../Storage/Sqlite/SqliteApplicationRuntimeManager.php';

final class SqliteMigrationRepositories
{
    public readonly SqliteInstallationRepository $installation;
    public readonly SqliteUserRepository $users;
    public readonly SqliteApiKeyRepository $apiKeys;
    public readonly SqliteAuthorizationRepository $authorization;
    public readonly SqliteAdminConfigurationRepository $admin;
    public readonly SqliteDatabaseRegistry $databaseRegistry;
    public readonly SqliteDatabaseAvailabilityManager $databaseAvailability;
    public readonly SqliteApplicationRuntimeManager $applicationRuntime;

    public function __construct(PDO $connection, SqliteTransactionManager $transactions, DatabaseCredentialEncryption $encryption)
    {
        $this->installation = new SqliteInstallationRepository($connection, $transactions);
        $this->users = new SqliteUserRepository($connection, $transactions);
        $this->apiKeys = new SqliteApiKeyRepository($connection, $transactions);
        $this->authorization = new SqliteAuthorizationRepository($connection, $transactions);
        $this->admin = new SqliteAdminConfigurationRepository($connection, $transactions);
        $this->databaseRegistry = new SqliteDatabaseRegistry($connection, $transactions, $encryption);
        $this->databaseAvailability = new SqliteDatabaseAvailabilityManager(
            $connection, $transactions, $this->databaseRegistry
        );
        $this->applicationRuntime = new SqliteApplicationRuntimeManager($connection, $transactions);
    }

    public function import(array $documents): void
    {
        // Authorization precedes users and keys; registry precedes availability.
        $this->installation->save($documents['installation']);
        $this->authorization->save($documents['authorization']);
        $this->users->save($documents['users']);
        $this->apiKeys->update(function (array &$value) use ($documents): void { $value = $documents['apiKeys']; });
        $this->admin->save($documents['admin']);
        $this->databaseRegistry->importDocument($documents['databaseRegistry']);
        $this->databaseAvailability->importState($documents['databaseAvailability']);
        $this->applicationRuntime->importState($documents['applicationRuntime']);
    }

    /** @return array<string,array> */
    public function export(): array
    {
        return [
            'installation'=>$this->installation->load(),
            'users'=>$this->users->load(),
            'apiKeys'=>$this->apiKeys->load(),
            'authorization'=>$this->authorization->load(),
            'admin'=>$this->admin->load(),
            'databaseRegistry'=>$this->databaseRegistry->exportDocument(),
            'databaseAvailability'=>$this->databaseAvailability->exportState(),
            'applicationRuntime'=>$this->applicationRuntime->exportState(),
        ];
    }
}
