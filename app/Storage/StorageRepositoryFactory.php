<?php

require_once __DIR__ . '/../Configuration/InternalStorageConfiguration.php';
require_once __DIR__ . '/Contracts/InstallationStorage.php';
require_once __DIR__ . '/Contracts/UserStorage.php';
require_once __DIR__ . '/Contracts/ApiKeyStorage.php';
require_once __DIR__ . '/Contracts/AuthorizationStorage.php';
require_once __DIR__ . '/Contracts/AdminConfigurationStorage.php';
require_once __DIR__ . '/Contracts/DatabaseRegistryStorage.php';
require_once __DIR__ . '/Contracts/DatabaseAvailabilityStorage.php';
require_once __DIR__ . '/Contracts/ApplicationRuntimeStorage.php';
require_once __DIR__ . '/InternalStorageContext.php';
require_once __DIR__ . '/../Repositories/InstallationRepository.php';
require_once __DIR__ . '/../Repositories/AuthRepository.php';
require_once __DIR__ . '/../Repositories/ApiKeyRepository.php';
require_once __DIR__ . '/../Repositories/AuthorizationRepository.php';
require_once __DIR__ . '/../Repositories/AdminConfigurationRepository.php';
require_once __DIR__ . '/../Database/DatabaseRegistry.php';
require_once __DIR__ . '/../Runtime/DatabaseAvailabilityManager.php';
require_once __DIR__ . '/../Runtime/ApplicationRuntimeManager.php';

/**
 * Composition boundary for internal configuration repositories.
 *
 * Phase 3.2 intentionally provides JSON repositories only. Asking this
 * factory for repositories while SQLite is selected fails explicitly; it does
 * not fall back, create a database, or partially activate another backend.
 */
final class StorageRepositoryFactory
{
    public function __construct(private ?InternalStorageConfiguration $configuration = null) {}

    public function installation(?string $path = null): InstallationStorage
    {
        $this->assertJsonOperational();
        return new InstallationRepository($path);
    }

    public function users(?string $path = null): UserStorage
    {
        $this->assertJsonOperational();
        return new AuthRepository($path);
    }

    public function apiKeys(?string $path = null): ApiKeyStorage
    {
        $this->assertJsonOperational();
        return new ApiKeyRepository($path);
    }

    public function authorization(?string $path = null): AuthorizationStorage
    {
        $this->assertJsonOperational();
        return new AuthorizationRepository($path);
    }

    public function adminConfiguration(?string $path = null): AdminConfigurationStorage
    {
        $this->assertJsonOperational();
        return new AdminConfigurationRepository($path);
    }

    public function databaseRegistry(
        ?string $registryPath = null,
        ?string $legacyPath = null,
        ?DatabaseCredentialEncryption $encryption = null
    ): DatabaseRegistryStorage {
        $this->assertJsonOperational();
        return new DatabaseRegistry($registryPath, $legacyPath, $encryption);
    }

    public function databaseAvailability(
        ?string $path = null,
        ?DatabaseRegistryReader $registry = null
    ): DatabaseAvailabilityStorage {
        $this->assertJsonOperational();
        return new DatabaseAvailabilityManager($path, $registry);
    }

    public function applicationRuntime(?string $path = null): ApplicationRuntimeStorage
    {
        $this->assertJsonOperational();
        return new ApplicationRuntimeManager($path);
    }

    /**
     * Compose all operational internal domains from one validated backend.
     *
     * Phase 3.7B-1 remains JSON-only. Supplying paths is intended for isolated
     * compatibility tests; omitted paths retain the established runtime paths.
     */
    public function context(array $paths = [], ?DatabaseCredentialEncryption $encryption = null): InternalStorageContext
    {
        $allowed = [
            'installation', 'users', 'apiKeys', 'authorization',
            'adminConfiguration', 'databaseRegistry', 'legacyDatabase',
            'databaseAvailability', 'applicationRuntime',
        ];
        $unknown = array_diff(array_keys($paths), $allowed);
        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown internal storage path: ' . reset($unknown));
        }

        $this->assertJsonOperational();
        $registry = $this->databaseRegistry(
            $paths['databaseRegistry'] ?? null,
            $paths['legacyDatabase'] ?? null,
            $encryption
        );

        return new InternalStorageContext(
            $this->installation($paths['installation'] ?? null),
            $this->users($paths['users'] ?? null),
            $this->apiKeys($paths['apiKeys'] ?? null),
            $this->authorization($paths['authorization'] ?? null),
            $this->adminConfiguration($paths['adminConfiguration'] ?? null),
            $registry,
            $this->databaseAvailability($paths['databaseAvailability'] ?? null, $registry),
            $this->applicationRuntime($paths['applicationRuntime'] ?? null)
        );
    }

    private function assertJsonOperational(): void
    {
        $mode = ($this->configuration ??= new InternalStorageConfiguration())->mode();
        if ($mode !== InternalStorageConfiguration::MODE_JSON) {
            throw new LogicException('SQLite internal storage activation is not implemented.');
        }
    }
}
