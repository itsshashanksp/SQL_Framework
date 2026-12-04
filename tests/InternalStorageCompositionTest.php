<?php

require_once __DIR__ . '/../app/Configuration/InternalStorageConfiguration.php';
require_once __DIR__ . '/../app/Configuration/RuntimeConfiguration.php';
require_once __DIR__ . '/../app/InternalStorage/SqliteConnectionFactory.php';
require_once __DIR__ . '/../app/InternalStorage/SqliteTransactionManager.php';
require_once __DIR__ . '/../app/InternalStorage/SqliteMigrationRunner.php';
require_once __DIR__ . '/../app/Runtime/SqliteRuntimeCapability.php';
require_once __DIR__ . '/../app/Storage/InternalStorageContext.php';
require_once __DIR__ . '/../app/Storage/StorageRepositoryFactory.php';
require_once __DIR__ . '/../app/Storage/Sqlite/SqliteInstallationRepository.php';
require_once __DIR__ . '/../app/Storage/Sqlite/SqliteUserRepository.php';
require_once __DIR__ . '/../app/Storage/Sqlite/SqliteApiKeyRepository.php';
require_once __DIR__ . '/../app/Storage/Sqlite/SqliteAuthorizationRepository.php';
require_once __DIR__ . '/../app/Storage/Sqlite/SqliteAdminConfigurationRepository.php';
require_once __DIR__ . '/../app/Storage/Sqlite/SqliteDatabaseRegistry.php';
require_once __DIR__ . '/../app/Storage/Sqlite/SqliteDatabaseAvailabilityManager.php';
require_once __DIR__ . '/../app/Storage/Sqlite/SqliteApplicationRuntimeManager.php';
require_once __DIR__ . '/../app/Services/SetupService.php';
require_once __DIR__ . '/../app/Services/AuthService.php';
require_once __DIR__ . '/../app/Services/UserManagementService.php';
require_once __DIR__ . '/../app/Services/ApiKeyService.php';
require_once __DIR__ . '/../app/Services/AuthorizationService.php';
require_once __DIR__ . '/../app/Services/AdminService.php';
require_once __DIR__ . '/../app/Database/DatabaseDirectory.php';
require_once __DIR__ . '/../app/Database/DatabaseContextResolver.php';
require_once __DIR__ . '/../app/Security/PasswordHasher.php';
require_once __DIR__ . '/../app/Security/LoginRateLimiter.php';
require_once __DIR__ . '/../app/Security/DatabaseCredentialEncryption.php';
require_once __DIR__ . '/../app/Health/ApplicationHealthMonitor.php';

function internalCompositionAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function internalCompositionRemove(string $path): void
{
    if (!is_dir($path)) { @unlink($path); return; }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    @rmdir($path);
}

$root = sys_get_temp_dir() . '/generic-internal-composition-' . bin2hex(random_bytes(8));
$databasePath = $root . '/sqlite/internal.sqlite';
$oldRuntime = getenv('GENERIC_RUNTIME_CONFIG_DIR');
$oldEnvironment = getenv('GENERIC_APP_ENV');
$connection = null;

try {
    mkdir(dirname($databasePath), 0700, true);
    mkdir($root . '/runtime-config', 0700, true);
    putenv('GENERIC_RUNTIME_CONFIG_DIR=' . $root . '/runtime-config');
    putenv('GENERIC_APP_ENV=development');

    $configuration = new InternalStorageConfiguration([
        'GENERIC_INTERNAL_STORAGE' => 'sqlite',
        'GENERIC_INTERNAL_DATABASE_PATH' => $databasePath,
    ], $root, PHP_OS_FAMILY, []);
    $connection = (new SqliteConnectionFactory($configuration))->createForInitialization();
    $transactions = new SqliteTransactionManager($connection, new ExclusiveSetupWriterAdmission($root), 'setup');
    (new SqliteMigrationRunner($connection, $transactions))->initialize();

    $encryption = new DatabaseCredentialEncryption(base64_encode(str_repeat('c', 32)));
    $installation = new SqliteInstallationRepository($connection, $transactions);
    $users = new SqliteUserRepository($connection, $transactions);
    $keys = new SqliteApiKeyRepository($connection, $transactions);
    $authorization = new SqliteAuthorizationRepository($connection, $transactions);
    $admin = new SqliteAdminConfigurationRepository($connection, $transactions);
    $registry = new SqliteDatabaseRegistry($connection, $transactions, $encryption);
    $availability = new SqliteDatabaseAvailabilityManager($connection, $transactions, $registry);
    $runtime = new SqliteApplicationRuntimeManager($connection, $transactions);

    $password = 'Synthetic-Composition-Password-1!';
    $users->save(['version' => 4, 'users' => [[
        'id' => str_repeat('a', 32),
        'name' => 'Synthetic Admin',
        'username' => 'Synthetic.Admin',
        'mobile' => '+15551234567',
        'email' => 'synthetic@example.test',
        'passwordHash' => password_hash($password, PASSWORD_DEFAULT),
        'enabled' => true,
        'backendRole' => RoleModel::SYSTEM_ADMINISTRATOR,
        'frontendAccess' => true,
        'frontendRole' => RoleModel::APPLICATION_ADMINISTRATOR,
        'createdAt' => '2026-01-01T00:00:00+00:00',
        'authVersion' => 1,
    ]]]);
    $installation->save([
        'version' => 1,
        'installationId' => str_repeat('b', 64),
        'initialized' => true,
    ]);
    $authorization->save(RuntimeConfiguration::authorizationDefaults());
    $admin->save(RuntimeConfiguration::adminDefaults());
    $registry->saveServer('synthetic', 'Synthetic', true, [
        'provider' => 'sqlserver',
        'driver' => 'auto',
        'server' => 'sql.invalid.test',
        'port' => '1433',
        'authentication' => 'sql',
        'username' => 'synthetic_user',
        'password' => 'synthetic-secret',
        'options' => ['encrypt' => true, 'trustServerCertificate' => false, 'loginTimeoutSeconds' => 2],
    ]);
    $registry->saveDatabase('synthetic', 'Synthetic', 'synthetic', true, 'SyntheticCatalog');
    $registry->setDefaultDatabase('synthetic');
    $availability->setAvailable(true, 'synthetic');
    $runtime->importState(['version' => 1, 'generation' => 0, 'services' => [
        'api' => ['enabled' => true, 'updatedAt' => null, 'reloadedAt' => null],
        'sqlParser' => ['enabled' => true, 'updatedAt' => null, 'reloadedAt' => null],
    ]]);

    $storage = new InternalStorageContext(
        $installation,
        $users,
        $keys,
        $authorization,
        $admin,
        $registry,
        $availability,
        $runtime
    );

    internalCompositionAssert($storage->users instanceof UserStorage
        && $storage->databaseRegistry instanceof DatabaseRegistryStorage
        && $storage->applicationRuntime instanceof ApplicationRuntimeStorage,
        'The internal storage context does not expose all domain contracts.');

    $authorizationService = new AuthorizationService($storage->authorization);
    internalCompositionAssert(isset($authorizationService->roles()[RoleModel::SYSTEM_ADMINISTRATOR]),
        'Authorization service did not use injected SQLite storage.');
    internalCompositionAssert((new SetupService(
        $storage->users,
        $storage->installation,
        null,
        $root . '/setup.lock'
    ))->status() === ['initialized' => true], 'Setup service did not use injected SQLite storage.');

    $userService = new UserManagementService($storage->users);
    internalCompositionAssert(count($userService->listUsers()) === 1,
        'User management did not read injected SQLite users.');
    $createdUser = $userService->createUser(
        'Synthetic.Reader',
        'Synthetic-Reader-Password-2!',
        RoleModel::READ_ONLY,
        false,
        null
    );
    internalCompositionAssert($createdUser['username'] === 'Synthetic.Reader'
        && $storage->users->findUser('synthetic.reader') !== null,
        'User management did not mutate injected SQLite users.');

    $keyService = new ApiKeyService($storage->apiKeys, $storage->users, $authorizationService);
    $createdKey = $keyService->create('Synthetic key', 'Synthetic.Admin', [RoleModel::READ_ONLY]);
    internalCompositionAssert(str_starts_with($createdKey['apiKey'], 'gsk_')
        && $keyService->authenticate($createdKey['apiKey']) !== null,
        'API-key management did not use injected SQLite storage.');

    $session = new AuthSessionService('composition_' . bin2hex(random_bytes(4)), [
        'lifetime' => 0, 'path' => '/', 'domain' => '', 'secure' => false,
        'httponly' => true, 'samesite' => 'Lax', 'idleTimeout' => 900, 'absoluteTimeout' => 3600,
    ]);
    $rateLimiter = new LoginRateLimiter($root . '/rate-limit', [
        'enabled' => false, 'maximumAttempts' => 5, 'windowSeconds' => 900, 'lockoutSeconds' => 300,
    ]);
    $auth = new AuthService($storage->users, new PasswordHasher(), $session, $rateLimiter);
    internalCompositionAssert($auth->login('Synthetic.Admin', $password)['authenticated'] === true,
        'Authentication service did not use injected SQLite users.');
    $auth->logout();

    $directory = new DatabaseDirectory($storage->databaseRegistry, $storage->databaseAvailability);
    internalCompositionAssert($directory->databases()[0]['id'] === 'synthetic'
        && $directory->databases()[0]['available'] === true,
        'Database directory did not use injected SQLite registry/availability storage.');
    $context = (new DatabaseContextResolver(
        $storage->databaseRegistry,
        $storage->databaseAvailability
    ))->resolveAvailable('synthetic');
    internalCompositionAssert($context->id === 'synthetic',
        'Database context resolution did not use injected SQLite storage.');

    $sqlServerConnections = 0;
    $health = new ApplicationHealthMonitor([
        'root' => $root,
        'registry' => $storage->databaseRegistry,
        'databaseAvailable' => fn (?string $id = null): bool => $storage->databaseAvailability->available($id),
        'databaseTester' => static function () use (&$sqlServerConnections): void { $sqlServerConnections++; },
        'diskSpace' => static fn (): int => PHP_INT_MAX,
        'production' => false,
    ]);
    $adminService = new AdminService(
        configuration: $storage->adminConfiguration,
        databasePath: $root . '/legacy-database.json',
        connectionTester: static function () use (&$sqlServerConnections): void { $sqlServerConnections++; },
        databaseAvailability: $storage->databaseAvailability,
        healthMonitor: $health,
        applicationRuntime: $storage->applicationRuntime,
        serverInspector: static function () use (&$sqlServerConnections): array {
            $sqlServerConnections++;
            return [];
        },
        databaseRegistry: $storage->databaseRegistry,
        installation: $storage->installation
    );
    $adminService->saveCors([
        'allowedOrigins' => ['https://composition.example.test'],
        'credentialsEnabled' => true,
        'allowedMethods' => ['OPTIONS', 'POST'],
    ]);
    internalCompositionAssert($storage->adminConfiguration->load()['cors']['allowedOrigins']
        === ['https://composition.example.test'], 'Admin service did not use injected SQLite configuration.');
    internalCompositionAssert($adminService->databaseAdministration()->databases()[0]['id'] === 'synthetic',
        'Database administration did not use injected SQLite registry storage.');
    internalCompositionAssert($storage->applicationRuntime->control('api', 'restart')['applicationRuntime']['enabled'] === true,
        'Runtime service did not use injected SQLite state.');
    internalCompositionAssert($sqlServerConnections === 0,
        'Synthetic internal-storage composition opened an application SQL Server connection.');

    $missingPath = $root . '/must-not-be-created.sqlite';
    $inactive = new StorageRepositoryFactory(new InternalStorageConfiguration([
        'GENERIC_INTERNAL_STORAGE' => 'sqlite',
        'GENERIC_INTERNAL_DATABASE_PATH' => $missingPath,
    ], $root, PHP_OS_FAMILY, []));
    try {
        $inactive->context();
        throw new RuntimeException('SQLite composition activated unexpectedly.');
    } catch (LogicException $exception) {
        internalCompositionAssert($exception->getMessage() === 'SQLite internal storage activation is not implemented.',
            'Inactive SQLite composition returned the wrong failure.');
    }
    internalCompositionAssert(!file_exists($missingPath),
        'Inactive composition implicitly created or migrated a SQLite database.');

    $report = (new SqliteRuntimeCapability())->report(new InternalStorageConfiguration([
        'GENERIC_INTERNAL_STORAGE' => 'json',
    ], $root, PHP_OS_FAMILY, []));
    internalCompositionAssert($report['configuredMode'] === 'json'
        && $report['activeBackend'] === 'json'
        && $report['sqliteActivationImplemented'] === false,
        'Operational JSON authority changed during inactive composition preparation.');

    foreach (['database/drivers/DatabaseDriverInterface.php', 'database/drivers/SQLiteDriver.php', 'database/factory/DriverFactory.php'] as $driver) {
        $driverSource = (string)file_get_contents(dirname(__DIR__) . '/' . $driver);
        internalCompositionAssert(!str_contains($driverSource, 'InternalStorageContext')
            && !str_contains($driverSource, 'SqliteConnectionFactory'),
            "Application database driver was coupled to internal storage: {$driver}");
    }

    echo "Internal storage composition tests passed.\n";
} finally {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    $oldRuntime === false ? putenv('GENERIC_RUNTIME_CONFIG_DIR') : putenv('GENERIC_RUNTIME_CONFIG_DIR=' . $oldRuntime);
    $oldEnvironment === false ? putenv('GENERIC_APP_ENV') : putenv('GENERIC_APP_ENV=' . $oldEnvironment);
    unset($connection);
    internalCompositionRemove($root);
}
