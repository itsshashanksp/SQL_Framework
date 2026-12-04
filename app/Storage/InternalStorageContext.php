<?php

require_once __DIR__ . '/Contracts/InstallationStorage.php';
require_once __DIR__ . '/Contracts/UserStorage.php';
require_once __DIR__ . '/Contracts/ApiKeyStorage.php';
require_once __DIR__ . '/Contracts/AuthorizationStorage.php';
require_once __DIR__ . '/Contracts/AdminConfigurationStorage.php';
require_once __DIR__ . '/Contracts/DatabaseRegistryStorage.php';
require_once __DIR__ . '/Contracts/DatabaseAvailabilityStorage.php';
require_once __DIR__ . '/Contracts/ApplicationRuntimeStorage.php';

/**
 * Immutable, request/process-local composition of the eight internal domains.
 *
 * This object does not choose a backend, open a database, initialize schema, or
 * migrate data. Production currently receives JSON implementations from
 * StorageRepositoryFactory; isolated tests may explicitly supply SQLite
 * implementations of the same contracts.
 */
final class InternalStorageContext
{
    public function __construct(
        public readonly InstallationStorage $installation,
        public readonly UserStorage $users,
        public readonly ApiKeyStorage $apiKeys,
        public readonly AuthorizationStorage $authorization,
        public readonly AdminConfigurationStorage $adminConfiguration,
        public readonly DatabaseRegistryStorage $databaseRegistry,
        public readonly DatabaseAvailabilityStorage $databaseAvailability,
        public readonly ApplicationRuntimeStorage $applicationRuntime
    ) {}
}
