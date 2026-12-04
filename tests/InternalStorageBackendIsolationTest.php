<?php

require_once __DIR__ . '/../app/InternalStorage/Installation/SqliteInstallationInitializer.php';
require_once __DIR__ . '/../app/InternalStorage/Runtime/StandaloneServiceGraphBuilder.php';
require_once __DIR__ . '/../app/InternalStorage/Operations/BackendAwareHealthMonitor.php';
require_once __DIR__ . '/../app/InternalStorage/Qualification/StandaloneSqliteReadiness.php';

function backendIsolationAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function backendIsolationRemove(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($path);
}

$root = sys_get_temp_dir() . '/generic-backend-isolation-' . bin2hex(random_bytes(8));
mkdir($root, 0700, true);
$previous = [
    'GENERIC_APP_ENV'=>getenv('GENERIC_APP_ENV'),
    'GENERIC_RUNTIME_CONFIG_DIR'=>getenv('GENERIC_RUNTIME_CONFIG_DIR'),
];

try {
    putenv('GENERIC_APP_ENV=development');
    $jsonDirectory = $root . '/json-operational-state';
    putenv('GENERIC_RUNTIME_CONFIG_DIR=' . $jsonDirectory);
    RuntimeConfiguration::ensure();
    $jsonAdmin = RuntimeConfiguration::adminDefaults();
    $jsonAdmin['authentication']['mode'] = 'api_key';
    JsonFileStore::save($jsonDirectory . '/admin.json', $jsonAdmin);

    $database = $root . '/internal.sqlite';
    (new SqliteInstallationInitializer())->initialize(SqliteInstallationRequest::fromArray([
        'destinationPath'=>$database,
        'name'=>'Isolation Administrator',
        'username'=>'Isolation.Admin',
        'mobile'=>'+15550001911',
        'email'=>'isolation@example.test',
        'password'=>'Isolation-Password-1!',
        'passwordConfirmation'=>'Isolation-Password-1!',
    ]));
    $configuration = new InternalStorageConfiguration([
        'GENERIC_INTERNAL_STORAGE'=>'sqlite',
        'GENERIC_INTERNAL_DATABASE_PATH'=>$database,
    ], $root, PHP_OS_FAMILY, []);
    $connection = (new SqliteConnectionFactory($configuration))->openExisting();
    $transactions = new SqliteTransactionManager(
        $connection,
        new ExclusiveSetupWriterAdmission($root),
        'setup'
    );
    $context = SqliteStorageContextBuilder::build($connection, $transactions);
    $sqliteAdmin = $context->adminConfiguration->load();
    $sqliteAdmin['authentication']['mode'] = 'none';
    $context->adminConfiguration->save($sqliteAdmin);

    backendIsolationAssert(
        SecurityConfiguration::authenticationMode() === 'api_key',
        'JSON authentication did not use JSON operational settings.'
    );
    backendIsolationAssert(
        SecurityConfiguration::authenticationMode($context->adminConfiguration) === 'none',
        'SQLite authentication leaked JSON operational settings.'
    );

    $metadata = SqliteStorageMetadata::load($connection);
    $apiGraph = (new StandaloneServiceGraphBuilder())->build(
        $context,
        $metadata,
        StandaloneSqliteReadiness::DEPLOYMENT_PROFILE,
        $root,
        'api'
    );
    $apiGraph->api['authentication']->handle(['action'=>'select']);
    backendIsolationAssert(
        ($_SERVER['GENERIC_AUTH_PROVIDER'] ?? null) === 'none',
        'SQLite authentication did not resolve its injected backend configuration.'
    );

    $adminGraph = (new StandaloneServiceGraphBuilder())->build(
        $context,
        $metadata,
        StandaloneSqliteReadiness::DEPLOYMENT_PROFILE,
        $root,
        'admin'
    );
    $sqliteHealth = $adminGraph->admin['health']->detailed([]);
    backendIsolationAssert(
        ($sqliteHealth['checks']['configuration']['category'] ?? null) === 'sqlite_operational_state_valid',
        'SQLite health did not validate SQLite operational state.'
    );

    $jsonHealth = new ApplicationHealthMonitor([
        'configurationDirectory'=>$jsonDirectory,
        'registry'=>$context->databaseRegistry,
        'databaseAvailable'=>static fn (?string $id = null): bool => false,
        'runtimeDirectory'=>$root,
        'logDirectory'=>$root,
        'databaseCachePath'=>$root . '/json-health-cache.json',
        'production'=>true,
    ]);
    backendIsolationAssert(
        ($jsonHealth->detailed([])['checks']['configuration']['status'] ?? null) === 'healthy',
        'JSON health did not validate JSON operational state.'
    );

    try {
        $connection->exec("UPDATE admin_configuration SET authentication_mode='invalid'");
        throw new RuntimeException('SQLite accepted an invalid authentication mode.');
    } catch (PDOException) {
        // The schema rejects corruption before repository validation is needed.
    }
    $connection->exec('DELETE FROM admin_configuration WHERE singleton_id = 1');
    try {
        SecurityConfiguration::authenticationMode($context->adminConfiguration);
        throw new RuntimeException('Invalid SQLite configuration silently fell back to JSON.');
    } catch (RuntimeException $exception) {
        backendIsolationAssert(
            $exception->getMessage() !== 'Invalid SQLite configuration silently fell back to JSON.',
            $exception->getMessage()
        );
    }
    backendIsolationAssert(
        ($adminGraph->admin['health']->detailed([])['checks']['configuration']['status'] ?? null) === 'unhealthy',
        'Corrupt SQLite operational configuration did not fail health checks.'
    );

    JsonFileStore::save($jsonDirectory . '/admin.json', ['version'=>6]);
    backendIsolationAssert(
        ($jsonHealth->detailed([])['checks']['configuration']['status'] ?? null) === 'unhealthy',
        'Invalid JSON operational configuration did not fail JSON health checks.'
    );
    echo "Internal storage backend isolation tests passed.\n";
} finally {
    unset($_SERVER['GENERIC_AUTH_PROVIDER']);
    PrincipalContext::clear();
    foreach ($previous as $name => $value) {
        $value === false ? putenv($name) : putenv($name . '=' . $value);
    }
    backendIsolationRemove($root);
    if (file_exists($root)) {
        throw new RuntimeException('Backend isolation fixture cleanup failed.');
    }
}
