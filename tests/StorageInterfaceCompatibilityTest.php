<?php

require_once __DIR__ . '/../app/Storage/StorageRepositoryFactory.php';
require_once __DIR__ . '/../app/Services/SetupService.php';
require_once __DIR__ . '/../app/Services/UserManagementService.php';
require_once __DIR__ . '/../app/Services/ApiKeyService.php';
require_once __DIR__ . '/../app/Services/AuthorizationService.php';
require_once __DIR__ . '/../core/JsonFileStore.php';

function storageContractAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function storageContractFailure(callable $operation, string $message, string $expected = Throwable::class): void
{
    try {
        $operation();
    } catch (Throwable $exception) {
        storageContractAssert($exception instanceof $expected,
            $message . ' Unexpected exception: ' . get_class($exception));
        return;
    }
    throw new RuntimeException($message);
}

function removeStorageContractFixture(string $path): void
{
    if (!is_dir($path)) { @unlink($path); return; }
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') removeStorageContractFixture($path . DIRECTORY_SEPARATOR . $entry);
    }
    @rmdir($path);
}

$root = sys_get_temp_dir() . '/generic-storage-contracts-' . bin2hex(random_bytes(8));
$oldKey = getenv(DatabaseCredentialEncryption::ENVIRONMENT_VARIABLE);
$oldRuntimeDirectory = getenv('GENERIC_RUNTIME_CONFIG_DIR');

try {
    mkdir($root, 0700, true);
    putenv('GENERIC_RUNTIME_CONFIG_DIR=' . $root . '/runtime-config');
    $factory = new StorageRepositoryFactory(new InternalStorageConfiguration([
        'GENERIC_INTERNAL_STORAGE' => 'json',
    ], $root, PHP_OS_FAMILY, []));

    $installationPath = $root . '/installation.json';
    $authPath = $root . '/auth.json';
    $apiKeyPath = $root . '/api-keys.json';
    $authorizationPath = $root . '/authorization.json';
    $adminPath = $root . '/admin.json';
    $registryPath = $root . '/databases.json';
    $legacyPath = $root . '/database.json';
    $availabilityPath = $root . '/database-state.json';
    $runtimePath = $root . '/application-runtime-state.json';

    $installation = $factory->installation($installationPath);
    $users = $factory->users($authPath);
    $keys = $factory->apiKeys($apiKeyPath);
    $authorization = $factory->authorization($authorizationPath);
    $admin = $factory->adminConfiguration($adminPath);

    storageContractAssert($installation instanceof InstallationStorage
        && $installation instanceof InstallationRepository
        && $users instanceof UserStorage && $users instanceof AuthRepository
        && $keys instanceof ApiKeyStorage && $keys instanceof ApiKeyRepository
        && $authorization instanceof AuthorizationStorage && $authorization instanceof AuthorizationRepository
        && $admin instanceof AdminConfigurationStorage && $admin instanceof AdminConfigurationRepository,
        'JSON repositories do not satisfy their domain storage interfaces.');

    $installationValue = ['version' => 1, 'installationId' => str_repeat('a', 64), 'initialized' => false];
    $installation->save($installationValue);
    $users->save(['version' => 4, 'users' => []]);
    JsonFileStore::save($apiKeyPath, ['version' => 3, 'keys' => []]);
    $authorization->save(RuntimeConfiguration::authorizationDefaults());
    $admin->save(AdminConfigurationRepository::defaults());

    storageContractAssert($installation->load() === $installationValue
        && $users->load() === ['version' => 4, 'users' => []]
        && $users->findUser('missing') === null
        && $keys->load() === ['version' => 3, 'keys' => []]
        && $authorization->roleIds() === array_keys(RuntimeConfiguration::authorizationDefaults()['roles'])
        && $admin->load() === AdminConfigurationRepository::defaults(),
        'JSON repository return values changed behind the interfaces.');

    $updated = $users->update(static function (array &$value): string {
        $value['users'] = [];
        return 'user-update-result';
    });
    $keyUpdated = $keys->update(static fn (array &$value): string => 'key-update-result');
    $adminUpdated = $admin->update(static function (array &$value): string {
        $value['runtime']['query']['timeoutSeconds'] = 46;
        return 'admin-update-result';
    });
    storageContractAssert($updated === 'user-update-result'
        && $keyUpdated === 'key-update-result'
        && $adminUpdated === 'admin-update-result'
        && (new AdminConfigurationRepository($adminPath))->load()['runtime']['query']['timeoutSeconds'] === 46,
        'JSON mutation return values or persistence changed.');

    storageContractFailure(fn () => $installation->save(['version' => 99]),
        'Invalid installation storage was accepted.', RuntimeException::class);
    storageContractFailure(fn () => $users->save(['version' => 4, 'users' => [['id' => 'invalid']]]),
        'Invalid user storage was accepted.', RuntimeException::class);
    storageContractFailure(fn () => $keys->validate(['version' => 3, 'keys' => [['id' => 'invalid']]]),
        'Invalid API-key storage was accepted.', RuntimeException::class);
    storageContractFailure(fn () => $authorization->save(['version' => 4]),
        'Invalid authorization storage was accepted.', RuntimeException::class);
    storageContractFailure(fn () => $admin->save(['version' => 6]),
        'Invalid Admin storage was accepted.', RuntimeException::class);

    $encryption = new DatabaseCredentialEncryption(base64_encode(random_bytes(32)));
    $registry = $factory->databaseRegistry($registryPath, $legacyPath, $encryption);
    storageContractAssert($registry instanceof DatabaseRegistryStorage
        && $registry instanceof DatabaseRegistryReader
        && $registry instanceof DatabaseRegistry,
        'DatabaseRegistry does not satisfy its storage and reader interfaces.');
    $connection = [
        'provider' => 'sqlserver', 'driver' => 'auto', 'server' => 'sql.test.internal', 'port' => '1433',
        'authentication' => 'sql', 'username' => 'contract_user', 'password' => 'contract-secret',
        'options' => ['encrypt' => true, 'trustServerCertificate' => false],
    ];
    $registry->saveServer('default', 'Default', true, $connection);
    $registry->saveDatabase('default', 'Default', 'default', true, 'ContractDb');
    storageContractAssert($registry->defaultDatabaseId() === 'default'
        && $registry->metadata()['databases']['default']['server'] === 'default'
        && $registry->connectionConfiguration()['database'] === 'ContractDb',
        'Database registry behavior changed behind the storage interface.');
    storageContractFailure(fn () => $registry->saveServer('../unsafe', 'Unsafe', true, $connection),
        'Database registry validation changed.', InvalidArgumentException::class);

    JsonFileStore::save($availabilityPath, DatabaseAvailabilityManager::defaultState());
    $availability = $factory->databaseAvailability($availabilityPath, $registry);
    storageContractAssert($availability instanceof DatabaseAvailabilityStorage
        && $availability instanceof DatabaseAvailabilityManager
        && $availability->available('default') === false,
        'Database availability JSON storage does not satisfy its interface.');
    $availabilityResult = $availability->setAvailable(true, 'default');
    storageContractAssert($availabilityResult['available'] === true
        && (new DatabaseAvailabilityManager($availabilityPath, $registry))->available('default') === true,
        'Database availability mutation did not persist.');

    JsonFileStore::save($runtimePath, [
        'version' => 1,
        'generation' => 0,
        'services' => [
            'api' => ['enabled' => true, 'updatedAt' => null, 'reloadedAt' => null],
            'sqlParser' => ['enabled' => true, 'updatedAt' => null, 'reloadedAt' => null],
        ],
    ]);
    $runtime = $factory->applicationRuntime($runtimePath);
    storageContractAssert($runtime instanceof ApplicationRuntimeStorage
        && $runtime instanceof ApplicationRuntimeManager
        && $runtime->enabled('api') === true,
        'Application runtime JSON storage does not satisfy its interface.');
    $runtimeResult = $runtime->control('api', 'stop');
    storageContractAssert($runtimeResult['applicationRuntime']['enabled'] === false
        && (new ApplicationRuntimeManager($runtimePath))->enabled('api') === false,
        'Application runtime mutation did not persist.');
    storageContractFailure(fn () => $runtime->status('unknown'),
        'Unsupported application runtime service was accepted.', InvalidArgumentException::class);

    $context = $factory->context([
        'installation' => $installationPath,
        'users' => $authPath,
        'apiKeys' => $apiKeyPath,
        'authorization' => $authorizationPath,
        'adminConfiguration' => $adminPath,
        'databaseRegistry' => $registryPath,
        'legacyDatabase' => $legacyPath,
        'databaseAvailability' => $availabilityPath,
        'applicationRuntime' => $runtimePath,
    ], $encryption);
    storageContractAssert($context instanceof InternalStorageContext
        && $context->users->load() === $users->load()
        && $context->databaseRegistry->metadata() === $registry->metadata()
        && $context->databaseAvailability->available('default') === true
        && $context->applicationRuntime->enabled('api') === false,
        'The centralized JSON storage context changed operational behavior.');
    storageContractFailure(fn () => $factory->context(['unexpected' => $root . '/unexpected.json']),
        'The storage context accepted an unknown domain path.', InvalidArgumentException::class);

    // Existing services accept the concrete JSON implementations through the
    // new contracts without changing their public behavior.
    $authorizationService = new AuthorizationService($authorization);
    storageContractAssert((new SetupService($users, $installation, null, $root . '/installation.lock'))->status()
            === ['initialized' => false]
        && (new UserManagementService($users))->listUsers() === []
        && (new ApiKeyService($keys, $users, $authorizationService))->list() === []
        && isset($authorizationService->roles()['read-only']),
        'Existing authentication or authorization services are incompatible with storage interfaces.');

    // Direct construction remains valid for callers that have not adopted the
    // composition factory.
    storageContractAssert(new AuthRepository($authPath) instanceof UserStorage
        && new InstallationRepository($installationPath) instanceof InstallationStorage
        && new AdminConfigurationRepository($adminPath) instanceof AdminConfigurationStorage,
        'Existing repository constructor compatibility changed.');

    $futurePath = $root . '/runtime.sqlite';
    $sqliteFactory = new StorageRepositoryFactory(new InternalStorageConfiguration([
        'GENERIC_INTERNAL_STORAGE' => 'sqlite',
        'GENERIC_INTERNAL_DATABASE_PATH' => $futurePath,
    ], $root, PHP_OS_FAMILY, []));
    storageContractFailure(fn () => $sqliteFactory->users($root . '/unused-auth.json'),
        'The repository factory silently activated or fell back from SQLite.', LogicException::class);
    storageContractFailure(fn () => $sqliteFactory->context(),
        'The context factory silently activated or fell back from SQLite.', LogicException::class);
    storageContractAssert(!file_exists($futurePath), 'Repository selection created a SQLite database.');

    echo "Storage interface compatibility tests passed.\n";
} finally {
    $oldKey === false
        ? putenv(DatabaseCredentialEncryption::ENVIRONMENT_VARIABLE)
        : putenv(DatabaseCredentialEncryption::ENVIRONMENT_VARIABLE . '=' . $oldKey);
    $oldRuntimeDirectory === false
        ? putenv('GENERIC_RUNTIME_CONFIG_DIR')
        : putenv('GENERIC_RUNTIME_CONFIG_DIR=' . $oldRuntimeDirectory);
    removeStorageContractFixture($root);
}
