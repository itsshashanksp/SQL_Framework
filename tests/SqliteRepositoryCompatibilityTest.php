<?php

require_once __DIR__ . '/../app/Configuration/InternalStorageConfiguration.php';
require_once __DIR__ . '/../app/Configuration/RuntimeConfiguration.php';
require_once __DIR__ . '/../app/InternalStorage/SqliteConnectionFactory.php';
require_once __DIR__ . '/../app/InternalStorage/SqliteTransactionManager.php';
require_once __DIR__ . '/../app/InternalStorage/SqliteMigrationRunner.php';
require_once __DIR__ . '/../app/Storage/StorageRepositoryFactory.php';
require_once __DIR__ . '/../app/Storage/Sqlite/SqliteInstallationRepository.php';
require_once __DIR__ . '/../app/Storage/Sqlite/SqliteUserRepository.php';
require_once __DIR__ . '/../app/Storage/Sqlite/SqliteApiKeyRepository.php';
require_once __DIR__ . '/../app/Storage/Sqlite/SqliteAuthorizationRepository.php';
require_once __DIR__ . '/../app/Storage/Sqlite/SqliteAdminConfigurationRepository.php';
require_once __DIR__ . '/../app/Storage/Sqlite/SqliteDatabaseRegistry.php';
require_once __DIR__ . '/../app/Storage/Sqlite/SqliteDatabaseAvailabilityManager.php';
require_once __DIR__ . '/../app/Storage/Sqlite/SqliteApplicationRuntimeManager.php';
require_once __DIR__ . '/../app/Repositories/InstallationRepository.php';
require_once __DIR__ . '/../app/Repositories/AuthRepository.php';
require_once __DIR__ . '/../app/Repositories/ApiKeyRepository.php';
require_once __DIR__ . '/../app/Repositories/AuthorizationRepository.php';
require_once __DIR__ . '/../app/Repositories/AdminConfigurationRepository.php';
require_once __DIR__ . '/../app/Runtime/DatabaseAvailabilityManager.php';
require_once __DIR__ . '/../app/Runtime/ApplicationRuntimeManager.php';
require_once __DIR__ . '/../app/Security/DatabaseCredentialEncryption.php';
require_once __DIR__ . '/../core/JsonFileStore.php';

function sqliteRepositoryAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function sqliteRepositoryFailure(callable $json, callable $sqlite, string $message): void
{
    $failures = [];
    foreach ([$json, $sqlite] as $operation) {
        try { $operation(); $failures[] = null; }
        catch (Throwable $exception) { $failures[] = [$exception::class, $exception->getMessage()]; }
    }
    sqliteRepositoryAssert($failures[0] !== null && $failures[0] === $failures[1], $message);
}

function sqliteRepositoryRemove(string $path): void
{
    if (!is_dir($path)) { @unlink($path); return; }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($path);
}

$root = sys_get_temp_dir() . '/generic-sqlite-repositories-' . bin2hex(random_bytes(8));
$runtime = $root . '/json';
$databasePath = $root . '/sqlite/runtime.sqlite';
mkdir($runtime, 0700, true);
mkdir(dirname($databasePath), 0700, true);
$previousRuntime = getenv('GENERIC_RUNTIME_CONFIG_DIR');
putenv('GENERIC_RUNTIME_CONFIG_DIR=' . $runtime);

try {
    $configuration = new InternalStorageConfiguration([
        'GENERIC_INTERNAL_STORAGE'=>'sqlite', 'GENERIC_INTERNAL_DATABASE_PATH'=>$databasePath,
    ], $root, PHP_OS_FAMILY, []);
    $connection = (new SqliteConnectionFactory($configuration))->createForInitialization();
    $transactions = new SqliteTransactionManager($connection, new ExclusiveSetupWriterAdmission($root), 'setup');
    (new SqliteMigrationRunner($connection, $transactions))->initialize();

    $installationJson = new InstallationRepository($runtime . '/installation-domain.json');
    $installationSqlite = new SqliteInstallationRepository($connection, $transactions);
    $installation = ['version'=>1, 'installationId'=>str_repeat('a', 64), 'initialized'=>false];
    $installationJson->save($installation); $installationSqlite->save($installation);
    sqliteRepositoryAssert($installationJson->load() === $installationSqlite->load(), 'Installation repositories returned different documents.');
    $invalidInstallation = [...$installation, 'installationId'=>'invalid'];
    sqliteRepositoryFailure(fn ()=>$installationJson->save($invalidInstallation), fn ()=>$installationSqlite->save($invalidInstallation),
        'Installation validation errors differ.');

    $usersJson = new AuthRepository($runtime . '/users-domain.json');
    $usersSqlite = new SqliteUserRepository($connection, $transactions);
    $oldHash = password_hash('sqlite-domain-password', PASSWORD_DEFAULT);
    $users = ['version'=>4, 'users'=>[ [
        'id'=>str_repeat('b', 32), 'username'=>'Domain.Admin', 'passwordHash'=>$oldHash,
        'enabled'=>true, 'backendRole'=>'system-administrator', 'frontendAccess'=>true,
        'frontendRole'=>'application-administrator', 'createdAt'=>'2026-01-01T00:00:00+00:00',
        'authVersion'=>1, 'name'=>'Domain Admin', 'mobile'=>'+15551230000', 'email'=>null,
    ], [
        'id'=>str_repeat('c', 32), 'username'=>'Legacy.Shape', 'passwordHash'=>password_hash('legacy-shape-password', PASSWORD_DEFAULT),
        'enabled'=>true, 'backendRole'=>'read-only', 'frontendAccess'=>false,
        'frontendRole'=>null, 'createdAt'=>'2026-01-02T00:00:00+00:00', 'authVersion'=>2,
    ]]];
    $usersJson->save($users); $usersSqlite->save($users);
    sqliteRepositoryAssert($usersJson->load() === $usersSqlite->load(), 'User document shapes differ after persistence.');
    sqliteRepositoryAssert($usersSqlite->findUser('domain.admin') === $users['users'][0]
        && $usersSqlite->findEnabledUser('DOMAIN.ADMIN') !== null
        && $usersSqlite->findUserById(str_repeat('c', 32)) === $users['users'][1], 'SQLite user lookup compatibility failed.');
    $duplicate = $users; $duplicate['users'][1]['username'] = 'DOMAIN.ADMIN';
    sqliteRepositoryFailure(fn ()=>$usersJson->save($duplicate), fn ()=>$usersSqlite->save($duplicate), 'Username uniqueness errors differ.');
    $newHash = password_hash('sqlite-domain-password-new', PASSWORD_DEFAULT);
    sqliteRepositoryAssert($usersJson->replacePasswordHash('DOMAIN.ADMIN', $oldHash, $newHash)
        && $usersSqlite->replacePasswordHash('DOMAIN.ADMIN', $oldHash, $newHash), 'Password hash replacement differs.');
    foreach ([$usersJson, $usersSqlite] as $repository) $repository->update(function (array &$document): void { $document['users'][0]['authVersion']++; });
    sqliteRepositoryAssert($usersJson->load() === $usersSqlite->load(), 'User update or authVersion behavior differs.');

    $keysJsonPath = $runtime . '/keys-domain.json';
    JsonFileStore::save($keysJsonPath, ['version'=>3, 'keys'=>[]]);
    $keysJson = new ApiKeyRepository($keysJsonPath);
    $keysSqlite = new SqliteApiKeyRepository($connection, $transactions);
    $rawKey = 'never-store-this-plaintext-api-key';
    $keyRecord = ['id'=>str_repeat('d', 16), 'name'=>'Domain key', 'ownerUserId'=>str_repeat('b', 32),
        'roles'=>['read-only'], 'secretHash'=>password_hash($rawKey, PASSWORD_DEFAULT),
        'fingerprint'=>str_repeat('e', 12), 'enabled'=>true, 'revokedAt'=>null,
        'createdAt'=>'2026-01-03T00:00:00+00:00', 'lastUsedAt'=>null];
    foreach ([$keysJson, $keysSqlite] as $repository) $repository->update(function (array &$document) use ($keyRecord): void { $document['keys'][]=$keyRecord; });
    sqliteRepositoryAssert($keysJson->load() === $keysSqlite->load() && $keysSqlite->findById($keyRecord['id']) === $keyRecord,
        'API-key repositories differ.');
    foreach ([$keysJson, $keysSqlite] as $repository) $repository->update(function (array &$document): void {
        $document['keys'][0]['enabled']=false; $document['keys'][0]['revokedAt']='2026-01-04T00:00:00+00:00';
    });
    sqliteRepositoryAssert($keysJson->load() === $keysSqlite->load(), 'API-key revocation behavior differs.');
    sqliteRepositoryAssert(!str_contains((string)file_get_contents($databasePath), $rawKey), 'Plaintext API key was stored in SQLite.');

    $authorizationJsonPath = $runtime . '/authorization-domain.json';
    JsonFileStore::save($authorizationJsonPath, RuntimeConfiguration::authorizationDefaults());
    $authorizationJson = new AuthorizationRepository($authorizationJsonPath);
    $authorizationSqlite = new SqliteAuthorizationRepository($connection, $transactions);
    sqliteRepositoryAssert($authorizationJson->load() === $authorizationSqlite->load(), 'Seeded authorization documents differ.');
    $authorization = $authorizationJson->load(); $authorization['publicRoles']=['read-only'];
    $authorizationJson->save($authorization); $authorizationSqlite->save($authorization);
    sqliteRepositoryAssert($authorizationJson->load() === $authorizationSqlite->load()
        && $authorizationJson->roleIds() === $authorizationSqlite->roleIds(), 'Authorization persistence differs.');
    $unsafe = $authorization; $unsafe['publicRoles']=['system-administrator'];
    sqliteRepositoryFailure(fn ()=>$authorizationJson->save($unsafe), fn ()=>$authorizationSqlite->save($unsafe), 'Authorization invariant errors differ.');

    $adminJson = new AdminConfigurationRepository($runtime . '/admin-domain.json');
    $adminSqlite = new SqliteAdminConfigurationRepository($connection, $transactions);
    $admin = RuntimeConfiguration::adminDefaults();
    $adminJson->save($admin); $adminSqlite->save($admin);
    sqliteRepositoryAssert($adminJson->load() === $adminSqlite->load(), 'Admin configurations differ.');
    foreach ([$adminJson, $adminSqlite] as $repository) $repository->update(function (array &$document): void {
        $document['cors']['allowedOrigins']=['https://one.example','https://two.example'];
        $document['cors']['allowedMethods']=['OPTIONS','POST'];
    });
    sqliteRepositoryAssert($adminJson->load() === $adminSqlite->load(), 'CORS order differs.');
    $invalidAdmin=$admin; $invalidAdmin['server']['adminPort']=70000;
    sqliteRepositoryFailure(fn ()=>$adminJson->save($invalidAdmin), fn ()=>$adminSqlite->save($invalidAdmin), 'Admin validation errors differ.');

    $encryption = new DatabaseCredentialEncryption(base64_encode(str_repeat('k', 32)));
    $registryJson = new DatabaseRegistry($runtime . '/registry-domain.json', $runtime . '/legacy-domain.json', $encryption);
    $registrySqlite = new SqliteDatabaseRegistry($connection, $transactions, $encryption);
    $serverConnection=['provider'=>'sqlserver','driver'=>'ODBC Driver 18 for SQL Server','server'=>'127.0.0.1','port'=>'1433',
        'authentication'=>'sql','username'=>'domain_user','password'=>'registry-plaintext-secret',
        'options'=>['encrypt'=>true,'trustServerCertificate'=>false,'loginTimeoutSeconds'=>2]];
    foreach ([$registryJson,$registrySqlite] as $registry) {
        $registry->saveServer('primary','Primary',true,$serverConnection);
        $registry->saveDatabase('company','Company','primary',true,'CompanySecretCatalog');
        $registry->saveDatabase('reporting','Reporting','primary',true,'ReportingCatalog');
        $registry->setDefaultDatabase('reporting');
    }
    sqliteRepositoryAssert($registryJson->metadata() === $registrySqlite->metadata()
        && $registryJson->connectionConfiguration('company') === $registrySqlite->connectionConfiguration('company'),
        'Database registry behavior differs.');
    sqliteRepositoryAssert($registrySqlite->source()===DatabaseRegistry::SOURCE_REGISTRY
        && $registrySqlite->fingerprint()!==null && $registrySqlite->usesEncryption()
        && $registrySqlite->requiresEncryptionKey() && $registrySqlite->configurationState()==='configured',
        'SQLite registry state reporting differs.');
    $registrySqlite->verify();
    $envelopeBefore=(string)$connection->query("SELECT connection_envelope FROM database_server_profiles WHERE id='primary'")->fetchColumn();
    $registryJson->saveDatabase('reporting','Reporting Updated','primary',true,'ReportingCatalog');
    $registrySqlite->saveDatabase('reporting','Reporting Updated','primary',true,'ReportingCatalog');
    $envelopeAfter=(string)$connection->query("SELECT connection_envelope FROM database_server_profiles WHERE id='primary'")->fetchColumn();
    sqliteRepositoryAssert(hash_equals($envelopeBefore,$envelopeAfter), 'Unrelated registry mutation replaced an encrypted server envelope.');
    $databaseBytes=(string)file_get_contents($databasePath);
    sqliteRepositoryAssert(!str_contains($databaseBytes,'registry-plaintext-secret') && !str_contains($databaseBytes,'CompanySecretCatalog'),
        'Plaintext SQL Server credentials or catalog were stored in SQLite.');
    sqliteRepositoryFailure(fn ()=>$registryJson->deleteDatabase('reporting'), fn ()=>$registrySqlite->deleteDatabase('reporting'),
        'Default-database deletion errors differ.');
    $registryJson->deleteDatabase('company'); $registrySqlite->deleteDatabase('company');
    sqliteRepositoryAssert($registryJson->metadata() === $registrySqlite->metadata(), 'Registry deletion behavior differs.');

    $availabilityJsonPath=$runtime . '/availability-domain.json';
    JsonFileStore::save($availabilityJsonPath, DatabaseAvailabilityManager::defaultState());
    $availabilityJson=new DatabaseAvailabilityManager($availabilityJsonPath,$registryJson);
    $availabilitySqlite=new SqliteDatabaseAvailabilityManager($connection,$transactions,$registrySqlite);
    $jsonAvailability=$availabilityJson->setAvailable(true,'reporting');
    $sqliteAvailability=$availabilitySqlite->setAvailable(true,'reporting');
    sqliteRepositoryAssert($jsonAvailability['available']===$sqliteAvailability['available']
        && $availabilityJson->available('reporting')===$availabilitySqlite->available('reporting'), 'Availability behavior differs.');
    $availabilityJson->forget('reporting'); $availabilitySqlite->forget('reporting');
    sqliteRepositoryAssert(!$availabilityJson->available('reporting') && !$availabilitySqlite->available('reporting'), 'Availability forget differs.');

    $runtimeJsonPath=$runtime . '/application-runtime-domain.json';
    JsonFileStore::save($runtimeJsonPath,['version'=>1,'generation'=>0,'services'=>[
        'api'=>['enabled'=>true,'updatedAt'=>null,'reloadedAt'=>null],
        'sqlParser'=>['enabled'=>true,'updatedAt'=>null,'reloadedAt'=>null],
    ]]);
    $runtimeJson=new ApplicationRuntimeManager($runtimeJsonPath);
    $runtimeSqlite=new SqliteApplicationRuntimeManager($connection,$transactions);
    sqliteRepositoryAssert($runtimeJson->status('api')===$runtimeSqlite->status('api'), 'Initial runtime statuses differ.');
    $generationBefore=(int)$connection->query('SELECT generation FROM application_runtime WHERE singleton_id=1')->fetchColumn();
    $jsonStopped=$runtimeJson->control('api','stop'); $sqliteStopped=$runtimeSqlite->control('api','stop');
    $generationAfter=(int)$connection->query('SELECT generation FROM application_runtime WHERE singleton_id=1')->fetchColumn();
    sqliteRepositoryAssert($jsonStopped===$sqliteStopped && !$runtimeSqlite->enabled('api')
        && $generationAfter===$generationBefore+1 && is_string($sqliteStopped['applicationRuntime']['updatedAt']),
        'Runtime control, generation, or timestamp behavior differs.');

    $beforeRollback=$usersSqlite->load();
    try {
        $transactions->admitted('setup', function () use ($usersSqlite,$keysSqlite): void {
            $usersSqlite->update(function (array &$document): void { $document['users'][0]['authVersion']++; });
            $keysSqlite->update(function (array &$document): void { $document['keys'][0]['lastUsedAt']='2026-01-05T00:00:00+00:00'; });
            throw new DomainException('cross-domain rollback');
        });
    } catch (DomainException $exception) {
        sqliteRepositoryAssert($exception->getMessage()==='cross-domain rollback','Original cross-domain failure was not preserved.');
    }
    sqliteRepositoryAssert($usersSqlite->load()===$beforeRollback && $keysSqlite->load()['keys'][0]['lastUsedAt']===null,
        'Cross-domain nested operations partially committed.');

    $connectionTwo=(new SqliteConnectionFactory($configuration))->openExisting();
    $connectionTwo->exec('PRAGMA busy_timeout=50');
    $usersTwo=new SqliteUserRepository($connectionTwo,new SqliteTransactionManager($connectionTwo,new ExclusiveSetupWriterAdmission($root),'setup'));
    $locked=false;
    try {
        $transactions->immediate(function () use ($usersTwo): void {
            $usersTwo->update(function (array &$document): void { $document['users'][0]['authVersion']++; });
        });
    } catch (PDOException) { $locked=true; }
    sqliteRepositoryAssert($locked,'Concurrent SQLite writer did not respect the owning write transaction.');
    $usersTwo->update(function (array &$document): void { $document['users'][0]['authVersion']++; });

    foreach ([$usersJson, $usersSqlite] as $repository) {
        $repository->update(function (array &$document): void { array_splice($document['users'], 0, 1); });
    }
    sqliteRepositoryAssert($usersJson->load() === $usersSqlite->load()
        && $keysJson->load() === $keysSqlite->load()
        && $usersSqlite->findUserById($keyRecord['ownerUserId']) === null,
        'User deletion did not preserve JSON API-key ownership behavior.');

    $inactiveFactory=new StorageRepositoryFactory($configuration);
    try { $inactiveFactory->users(); throw new RuntimeException('SQLite activation unexpectedly succeeded.'); }
    catch (LogicException) {}

    echo "SQLite repository compatibility tests passed.\n";
} finally {
    $previousRuntime===false ? putenv('GENERIC_RUNTIME_CONFIG_DIR') : putenv('GENERIC_RUNTIME_CONFIG_DIR='.$previousRuntime);
    unset($connectionTwo,$connection);
    sqliteRepositoryRemove($root);
}
